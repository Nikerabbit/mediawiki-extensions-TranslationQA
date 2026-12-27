<?php

namespace MediaWiki\Extension\TranslationQA\Maintenance;

use MediaWiki\Extension\TranslationQA\Context\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Context\DocumentationMetrics;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWiki\Maintenance\Maintenance;
use Throwable;

/** Rebuild context for saved screening members without advancing the scan. */
final class Compare extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Compare saved dry-run coverage with current documentation.' );
		$this->addOption( 'limit', 'Oldest screening items to inspect (1–2000, default 250)', false, true );
		$this->requireExtension( 'TranslationQA' );
	}

	public function execute(): bool {
		$limit = filter_var( $this->getOption( 'limit', 250 ), FILTER_VALIDATE_INT );
		if ( !$limit || $limit < 1 || $limit > 2000 ) {
			$this->output( json_encode( [ 'status' => 'invalid-limit' ], JSON_THROW_ON_ERROR ) . "\n" );
			return false;
		}
		try {
			$services = $this->getServiceContainer();
			/** @var Settings $settings */
			$settings = $services->getService( 'TranslationQA.Settings' );
			if ( $settings->mode !== 'dry-run' ) {
				$this->output( json_encode( [ 'mode' => 'off', 'status' => 'disabled' ], JSON_THROW_ON_ERROR ) . "\n" );
				return true;
			}
			$result = $this->compare( $limit, $services->getService( 'TranslationQA.Discovery' ),
				$services->getService( 'TranslationQA.Context' ) );
			$this->output( json_encode( $result, JSON_THROW_ON_ERROR ) . "\n" );
			return true;
		} catch ( Throwable ) {
			$this->output( json_encode(
				[ 'status' => 'failed', 'operation' => 'compare' ], JSON_THROW_ON_ERROR
			) . "\n" );
			return false;
		}
	}

	private function compare( int $limit, RevisionDiscovery $reader, ContextBuilder $builder ): array {
		$start = hrtime( true );
		$metrics = new DocumentationMetrics();
		$rows = $this->getReplicaDB()->newSelectQueryBuilder()
			->select( [ 'tqi_page', 'tqi_translation_rev', 'tqi_source_rev', 'tqi_edit_timestamp', 'tqi_group',
				'tqi_source_lang', 'tqi_target_lang', 'tqi_documentation_rev', 'tqi_state_reason' ] )
			->from( 'tqa_scan' )
			->join( 'tqa_request', null, 'tqr_scan = tqs_id' )
			->join( 'tqa_member', null, 'tqm_request = tqr_id' )
			->join( 'tqa_item', null, 'tqi_id = tqm_item' )
			->where( [ 'tqs_mode' => 'dry-run', 'tqr_stage' => 'screening', 'tqr_state' => 'grouped' ] )
			->orderBy( [ 'tqr_id', 'tqm_number' ] )->limit( $limit )->caller( __METHOD__ )->fetchResultSet();
		$result = [
			'status' => 'ok', 'selected' => 0, 'compared' => 0, 'excluded' => [],
			'before' => [], 'after' => [], 'transitions' => [], 'groups' => [],
			'documentationBytes' => 0, 'maxDocumentationBytes' => 0,
		];
		foreach ( $rows as $row ) {
			$result['selected']++;
			$candidate = new Candidate(
				(int)$row->tqi_page, (int)$row->tqi_translation_rev, (int)$row->tqi_source_rev,
				ScanStore::unix( $row->tqi_edit_timestamp ), $row->tqi_group,
				$row->tqi_source_lang, $row->tqi_target_lang
			);
			$check = $reader->recheck( $candidate );
			$context = $check instanceof Exclusion ? $check : $builder->prepare( $candidate, $metrics );
			if ( $context instanceof Exclusion ) {
				self::increment( $result['excluded'], $context->reason );
				continue;
			}
			$result['compared']++;
			$before = $row->tqi_documentation_rev !== null ? 'included' : ( $row->tqi_state_reason ?? 'missing' );
			$after = $context->documentationRevisionId !== null ? 'included' : ( $context->omissionCode ?? 'missing' );
			self::increment( $result['before'], $before );
			self::increment( $result['after'], $after );
			self::increment( $result['transitions'], "$before -> $after" );
			$result['groups'][$candidate->groupId] ??= [];
			self::increment( $result['groups'][$candidate->groupId], "$before -> $after" );
			$bytes = strlen( $context->input->fields()['documentation'] ?? '' );
			$result['documentationBytes'] += $bytes;
			$result['maxDocumentationBytes'] = max( $result['maxDocumentationBytes'], $bytes );
		}
		$result['elapsedMs'] = round( ( hrtime( true ) - $start ) / 1e6 );
		return $result + $metrics->report();
	}

	private static function increment( array &$counts, string $key ): void {
		$counts[$key] = ( $counts[$key] ?? 0 ) + 1;
	}
}
