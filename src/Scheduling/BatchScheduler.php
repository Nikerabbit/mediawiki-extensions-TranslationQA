<?php

namespace MediaWiki\Extension\TranslationQA\Scheduling;

use Closure;
use Generator;
use LengthException;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ExclusionType;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelRequest;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;

final readonly class BatchScheduler {
	public function __construct(
		private RequestStore $store,
		private RevisionDiscovery $reader,
		private ContextBuilder $builder,
	) {
	}

	/**
	 * @param int $scan
	 * @param Stage $stage
	 * @param int $now
	 * @param int $size
	 * @param int $limit Max rows examined, including skipped and deferred items
	 * @param Closure|null $fixture Synthetic tests only. Receives a ModelRequest and returns a ModelResponse.
	 * @return array Per-tick counts and byte totals for committed groups only
	 */
	public function group(
		int $scan, Stage $stage, int $now, int $size, int $limit, ?Closure $fixture = null
	): array {
		$totals = [
			'grouped' => 0,
			'requests' => 0,
			'bytes' => [ 'source' => 0, 'translation' => 0, 'documentation' => 0, 'body' => 0 ],
		];
		foreach ( $this->batches( $scan, $stage, $now, $size, $limit ) as [ $request, $prefix, $pending ] ) {
			/** @var ModelResponse|null $response */
			$response = $fixture ? $fixture( $request ) : null;
			if ( $response && !$this->stillCurrent( $prefix, $pending, $stage, $now ) ) {
				break;
			}
			if ( !$this->store->record( $scan, $stage, $prefix, $now, $response ) ) {
				break;
			}
			$totals['grouped'] += count( $prefix );
			$totals['requests']++;
			$totals['bytes']['body'] += strlen( $request->body );
			foreach ( $request->payload() as $item ) {
				foreach ( [ 'source', 'translation', 'documentation' ] as $field ) {
					$totals['bytes'][$field] += strlen( $item[$field] ?? '' );
				}
			}
		}
		return $totals;
	}

	/** Reserve one screening batch before the caller writes to the provider pipe. */
	public function exportScreening( int $scan, int $now, int $size, int $limit ): ?string {
		$requests = $this->reserveScreening( $scan, $now, $size, $limit, 1 );
		if ( !$requests ) {
			return null;
		}
		return json_encode( $requests[0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
	}

	/** @return list<array{id:string,body:object}> */
	public function reserveScreening( int $scan, int $now, int $size, int $limit, int $maxRequests = 50 ): array {
		if ( !$this->store->isFixtureScan( $scan ) ) {
			return [];
		}
		$requests = [];
		$stage = Stage::SCREENING;
		foreach ( $this->batches( $scan, $stage, $now, $size, $limit ) as [ $request, $prefix ] ) {
			if ( !$this->store->record( $scan, $stage, $prefix, $now, null, $request->requestId ) ) {
				break;
			}
			$requests[] = [
				'id' => $request->requestId,
				'body' => json_decode( $request->body, false, 32, JSON_THROW_ON_ERROR ),
			];
			if ( count( $requests ) >= $maxRequests ) {
				break;
			}
		}
		return $requests;
	}

	/** Invalid envelopes cannot consume a request. */
	public function importScreening( int $scan, int $now, string $json ): string {
		$envelope = strlen( $json ) <= ModelRequest::MAX_BYTES ? json_decode( $json, false, 10 ) : null;
		if ( !$envelope instanceof \stdClass || count( get_object_vars( $envelope ) ) !== 2 ||
			!is_string( $envelope->id ?? null ) ||
			!property_exists( $envelope, 'response' )
		) {
			return 'invalid-envelope';
		}
		return $this->importScreeningDecoded( $scan, $now, $envelope->id, $envelope->response );
	}

	/** Import a correlated result after the caller validates batch membership. */
	public function importScreeningDecoded(
		int $scan, int $now, string $id, mixed $response, bool $providerFailure = false
	): string {
		if ( !preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
			return 'invalid-envelope';
		}
		$rows = $this->store->awaiting( $scan, $id );
		if ( !$rows ) {
			return 'ignored';
		}
		$original = $this->store->dependencies( (int)$rows[0]->tqr_id );
		$failure = $this->checkVisibility( $original, $now );
		if ( $failure ) {
			return $failure->type === ExclusionType::UNAVAILABLE ? 'retry' : 'ignored';
		}
		$current = [];
		$response = $providerFailure
			? ModelResponse::providerFailure() : ModelResponse::fromDecoded( count( $rows ), $response );
		foreach ( $rows as $row ) {
			$context = $this->prepare( $row, Stage::SCREENING, $now );
			if ( $context instanceof Exclusion && $context->type === ExclusionType::UNAVAILABLE ) {
				return 'retry';
			}
			if ( $context instanceof Exclusion || $context->input->fingerprint() !== $row->tqm_fingerprint ||
				$context->documentationRevisionId !== ( $row->tqi_documentation_rev === null
					? null : (int)$row->tqi_documentation_rev )
			) {
				$response = null;
				break;
			}
			array_push( $current, ...$context->revisionIds );
		}
		if ( array_diff( $current, $original ) || array_diff( $original, $current ) ) {
			$response = null;
		}
		if ( !$this->store->finish( $rows, $response, $now ) ) {
			return 'ignored';
		}
		return $response ? $response->status->value : 'stale';
	}

	/** @return Generator<int,array{ModelRequest,array<int,PreparedContext>,array}> */
	private function batches( int $scan, Stage $stage, int $now, int $size, int $limit ): Generator {
		$pending = [];
		$rows = array_reverse( $this->store->ready( $scan, $stage, $now, $limit ) );
		while ( $rows || $pending ) {
			// Fill once before encoding. Retain the first non-fitting item for the next group.
			while ( $rows && count( $pending ) < $size ) {
				$row = array_pop( $rows );
				$id = (int)$row->tqi_id;
				$context = $this->prepare( $row, $stage, $now );
				if ( $context instanceof Exclusion ) {
					$this->store->exclude( $id, $stage, $context, $now );
					continue;
				}
				$pending[$id] = [ $row, $context ];
			}
			$contexts = array_map( static fn ( array $entry ): PreparedContext => $entry[1], $pending );
			$inputs = array_map( static fn ( PreparedContext $item ): ModelInput => $item->input, $contexts );
			try {
				$request = ModelRequest::nextFull(
					bin2hex( random_bytes( 16 ) ), array_values( $inputs ), $size,
					$stage === Stage::SCREENING ? 'none' : 'low'
				);
			} catch ( LengthException ) {
				$first = array_key_first( $pending );
				$why = new Exclusion( ExclusionType::PERMANENT, 'body-oversize' );
				$this->store->exclude( $first, $stage, $why, $now );
				unset( $pending[$first] );
				continue;
			}
			if ( !$request ) {
				break;
			}
			$prefix = array_slice( $contexts, 0, $request->itemCount(), true );
			yield [ $request, $prefix, $pending ];
			$pending = array_diff_key( $pending, $prefix );
		}
	}

	private function prepare( \stdClass $row, Stage $stage, int $now ): PreparedContext|Exclusion {
		$original = [];
		if ( $stage === Stage::CONFIRMATION ) {
			$original = $this->store->dependencies( (int)$row->tqm_request );
			$failure = $this->checkVisibility( $original, $now );
			if ( $failure ) {
				return $failure;
			}
		}
		$candidate = new Candidate(
			(int)$row->tqi_page, (int)$row->tqi_translation_rev, (int)$row->tqi_source_rev,
			ScanStore::unix( $row->tqi_edit_timestamp ), $row->tqi_group, $row->tqi_source_lang, $row->tqi_target_lang
		);
		$check = $this->reader->recheck( $candidate );
		if ( $check instanceof Exclusion ) {
			return $check;
		}
		$result = $this->builder->prepare( $candidate );
		if ( $stage === Stage::CONFIRMATION && $result instanceof PreparedContext &&
			( $result->input->fingerprint() !== $row->tqm_fingerprint ||
				array_diff( $result->revisionIds, $original ) ||
				$result->documentationRevisionId !== ( $row->tqi_documentation_rev === null
					? null : (int)$row->tqi_documentation_rev ) )
		) {
			return new Exclusion( ExclusionType::STALE, 'context-changed' );
		}
		return $result;
	}

	private function checkVisibility( array $ids, int $now ): ?Exclusion {
		if ( !$ids ) {
			return new Exclusion( ExclusionType::UNAVAILABLE, 'missing-dependencies' );
		}
		$restricted = $this->reader->nonPublicRevisions( $ids );
		if ( $restricted instanceof Exclusion ) {
			return $restricted;
		}
		if ( $restricted ) {
			$this->store->restrict( $restricted, $now );
			return new Exclusion( ExclusionType::PERMANENT, 'restricted' );
		}
		return null;
	}

	/** @param array<int,PreparedContext> $items */
	private function stillCurrent( array $items, array $pending, Stage $stage, int $now ): bool {
		$ids = [];
		foreach ( $items as $context ) {
			array_push( $ids, ...$context->revisionIds );
		}
		$failure = $this->checkVisibility( array_unique( $ids ), $now );
		if ( $failure ) {
			return false;
		}
		foreach ( $items as $id => $context ) {
			$current = $this->prepare( $pending[$id][0], $stage, $now );
			if ( $current instanceof Exclusion ) {
				$this->store->exclude( $id, $stage, $current, $now );
				return false;
			}
			if ( $context->revisionIds !== $current->revisionIds ||
				$context->input->fingerprint() !== $current->input->fingerprint()
			) {
				$why = new Exclusion( ExclusionType::STALE, 'context-changed' );
				$this->store->exclude( $id, $stage, $why, $now );
				return false;
			}
		}
		return true;
	}
}
