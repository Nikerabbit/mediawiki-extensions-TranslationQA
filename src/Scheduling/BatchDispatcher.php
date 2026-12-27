<?php

namespace MediaWiki\Extension\TranslationQA\Scheduling;

use Closure;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Extension\TranslationQA\Storage\BatchReceipt;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use stdClass;
use Wikimedia\Rdbms\IDatabase;

/** One single-writer tick. No database transaction spans a transport call. */
final readonly class BatchDispatcher {
	// Match transport/batch.py and leave room for the ID and status in a 64 KiB envelope.
	private const MAX_RESPONSE_BYTES = 65400;

	/**
	 * @param IDatabase $db
	 * @param BatchScheduler $scheduler
	 * @param Closure $exchange Receives an operation and returns a decoded response or null
	 * @param Closure $commit Commit the maintenance transaction round before handoff
	 * @param Closure|null $discover Advance discovery only when new submissions are possible
	 */
	public function __construct(
		private IDatabase $db,
		private BatchScheduler $scheduler,
		private Closure $exchange,
		private Closure $commit,
		private ?Closure $discover = null,
	) {
	}

	public function tick( int $scan, int $now, int $size, ?Settings $live = null ): string {
		$store = new RequestStore( $this->db );
		if ( ( $live && ( !$live->usesLiveQueue() || !$this->discover ) ) ||
			!$store->isScan( $scan, $live ? 'live' : 'fixture' )
		) {
			return 'disabled';
		}
		$receipt = new BatchReceipt( $this->db, $scan );
		$operation = $receipt->resume();
		if ( $operation['action'] === 'inspect' ) {
			return 'inspect';
		}
		if ( $operation['action'] === 'idle' ) {
			if ( $live ) {
				( $this->discover )();
			}
			if ( count( $store->ready( $scan, Stage::SCREENING, $now, $size ) ) < $size ) {
				return 'idle';
			}
			if ( $live && $live->mode !== 'live' ) {
				return 'ready';
			}
			$policy = [ 'expectedModel' => $live?->screeningModel ?? 'synthetic/model' ];
			$budget = $this->call( [ 'action' => 'budget' ] + $policy );
			if ( ( $budget->state ?? null ) !== 'ready' ) {
				return 'budget-blocked';
			}
			$requests = $this->scheduler->reserveScreening( $scan, $now, $size, 500, model: $live?->screeningModel );
			if ( !$requests ) {
				return 'idle';
			}
			$answer = $this->call( [ 'action' => 'submit', 'requests' => $requests ] + $policy );
			$ids = array_column( $requests, 'id' );
			if ( $answer && count( get_object_vars( $answer ) ) === 1 &&
				in_array( $answer->state ?? null, [ 'not-sent', 'budget-blocked' ], true )
			) {
				return $receipt->releaseUnsent( $ids ) ? $answer->state : 'inspect';
			}
			if ( ( $answer->state ?? null ) !== 'accepted' || !is_string( $answer->batch ?? null ) ) {
				// The outstanding local IDs block another submission even if the acknowledgement was lost.
				return 'inspect';
			}
			return $receipt->acknowledge( $answer->batch, $ids ) ? 'accepted' : 'inspect';
		}

		if ( !is_string( $operation['batch'] ) ) {
			return 'inspect';
		}
		$answer = $this->call( $operation );
		if ( !$answer || ( $answer->batch ?? null ) !== $operation['batch'] ) {
			return 'retry';
		}
		$state = $answer->state ?? null;
		if ( $state === 'inspect' ) {
			return 'inspect';
		}
		if ( $operation['action'] === 'cleanup' ) {
			return $state === 'deleted' && $receipt->deleted( $operation['batch'] ) ? 'deleted' : 'retry';
		}
		if ( in_array( $state, [ 'waiting', 'retry' ], true ) ) {
			return $state;
		}
		if ( !in_array( $state, [ 'completed', 'expired', 'cancelled', 'failed' ], true ) ||
			!is_array( $answer->replies ?? null ) || count( $answer->replies ) !== count( $operation['ids'] )
		) {
			return 'inspect';
		}
		// The gateway normalizes provider order. Validate the entire membership before applying any item.
		foreach ( $answer->replies as $i => $reply ) {
			if ( !$reply instanceof stdClass || ( $reply->id ?? null ) !== $operation['ids'][$i] ) {
				return 'inspect';
			}
		}
		foreach ( $answer->replies as $reply ) {
			$fields = count( get_object_vars( $reply ) );
			$providerFailure = $fields === 2 && ( $reply->status ?? null ) === 'provider-failure';
			$response = null;
			if ( $fields === 3 && ( $reply->status ?? null ) === 'response' &&
				property_exists( $reply, 'response' )
			) {
				// Bound each decoded response without decoding it again.
				$json = json_encode( $reply->response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 8 );
				if ( $json !== false && strlen( $json ) <= self::MAX_RESPONSE_BYTES ) {
					$response = $reply->response;
				}
			}
			$status = $this->scheduler->importScreeningDecoded(
				$scan, $now, $reply->id, $response, $providerFailure
			);
			if ( $status === 'retry' || $status === 'invalid-envelope' ) {
				return 'retry';
			}
		}
		return 'processed';
	}

	private function call( array $operation ): ?stdClass {
		( $this->commit )();
		return ( $this->exchange )( $operation );
	}
}
