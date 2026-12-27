<?php

namespace MediaWiki\Extension\TranslationQA\Storage;

use MediaWiki\Extension\TranslationQA\Domain\Stage;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/** Aggregate scan activity without reading model content or explanations. */
final readonly class ScanReport {
	private const LATENCY_SAMPLE_LIMIT = 500;
	private const PROVIDER_BATCH_CAPACITY = 50;

	public function __construct( private IReadableDatabase $db ) {
	}

	/** Counts for the worker without scanning the full request history. */
	public function queueCounts( int $id, int $now ): array {
		$counts = [ 'ready' => 0, 'superseded' => 0, 'needs-confirmation' => 0 ];
		$rows = $this->db->newSelectQueryBuilder()->select( [ 'tqi_state', 'n' => 'COUNT(*)' ] )
			->from( 'tqa_item' )->where( [ 'tqi_scan' => $id, 'tqi_state' => array_keys( $counts ) ] )
			->groupBy( 'tqi_state' )->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $item ) {
			$counts[$item->tqi_state] = (int)$item->n;
		}
		$deferred = (int)$this->db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( 'tqa_item' )
			->where( [ 'tqi_scan' => $id, 'tqi_state' => 'ready',
				$this->db->expr( 'tqi_due', '>', $this->db->timestamp( $now ) ),
			] )->caller( __METHOD__ )->fetchField();
		return [
			'ready' => $counts['ready'] - $deferred,
			'deferred' => $deferred,
			'pending' => $counts['ready'] + $counts['needs-confirmation'],
			'superseded' => $counts['superseded'],
		];
	}

	public function read(
		int $now, int $size, bool $groups = false, bool $fixture = false, string $mode = 'dry-run'
	): array {
		$mode = $fixture ? 'fixture' : $mode;
		$row = $this->db->newSelectQueryBuilder()->select( '*' )->from( 'tqa_scan' )
			->where( [ 'tqs_mode' => $mode === 'collect' ? 'live' : $mode ] )->caller( __METHOD__ )->fetchRow();
		if ( !$row ) {
			return [ 'mode' => $mode, 'status' => 'no-run' ];
		}
		$id = (int)$row->tqs_id;
		$operational = $this->operational( $id, $now );
		if ( $mode !== 'dry-run' ) {
			return [ 'mode' => $mode, 'status' => 'ok', 'operational' => $operational ];
		}
		$states = [];
		$reasons = [];
		$documented = 0;
		$missing = 0;
		$omissions = [];
		$rows = $this->db->newSelectQueryBuilder()
			->select( [
				'tqi_state', 'tqi_state_reason', 'n' => 'COUNT(*)',
				'documented' => 'COUNT(tqi_documentation_rev)',
			] )->from( 'tqa_item' )
			->where( [ 'tqi_scan' => $id ] )->groupBy( [ 'tqi_state', 'tqi_state_reason' ] )
			->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $item ) {
			$states[$item->tqi_state] = ( $states[$item->tqi_state] ?? 0 ) + (int)$item->n;
			if ( $item->tqi_state === 'grouped' ) {
				$documented += (int)$item->documented;
				if ( $item->tqi_state_reason === null ) {
					$missing += (int)$item->n - (int)$item->documented;
				} else {
					$omissions[$item->tqi_state_reason] =
						( $omissions[$item->tqi_state_reason] ?? 0 ) + (int)$item->n;
				}
			} elseif ( $item->tqi_state_reason !== null ) {
				$reasons[$item->tqi_state_reason] = ( $reasons[$item->tqi_state_reason] ?? 0 ) + (int)$item->n;
			}
		}
		$stages = [];
		foreach ( $operational['stages'] as $name => $stage ) {
			$stages[$name] = [
				'requests' => $stage['requests'], 'items' => $stage['requestItems'],
				'meanFill' => $stage['meanItemsPerRequest'], 'pending' => $stage['pending'],
				'oldestReadySeconds' => $stage['oldestDueSeconds'] ?? ( $stage['pending'] ? 0 : null ),
			];
		}
		return [
			'mode' => 'dry-run', 'status' => 'ok', 'runId' => $id,
			'started' => ScanStore::unix( $row->tqs_started ),
			'watermark' => ScanStore::unix( $row->tqs_watermark ),
			'scanned' => (int)$row->tqs_scanned,
			'excluded' => json_decode( $row->tqs_exclusions, flags: JSON_THROW_ON_ERROR ),
			'documentation' => [
				'included' => $documented,
				'missing' => $missing,
			],
			'contextOmissions' => (object)$omissions,
			'admitted' => array_sum( $states ),
			'states' => (object)$states,
			'stateReasons' => (object)$reasons,
			'stages' => $stages,
			'batchSize' => $size,
			'operational' => $operational,
		] + ( $groups ? [ 'groups' => $this->groups( $id ) ] : [] );
	}

	public function requestItems( int $id, Stage $stage ): int {
		return (int)$this->db->newSelectQueryBuilder()->select( 'COUNT(*)' )
			->from( 'tqa_request' )->join( 'tqa_member', null, 'tqm_request = tqr_id' )
			->where( [ 'tqr_scan' => $id, 'tqr_stage' => $stage->value ] )
			->caller( __METHOD__ )->fetchField();
	}

	private function operational( int $id, int $now ): array {
		$db = $this->db;
		$batch = $db->newSelectQueryBuilder()->select( [
			'batches' => 'COUNT(DISTINCT tqr_batch)', 'requests' => 'COUNT(tqr_batch)',
		] )->from( 'tqa_request' )->where( [ 'tqr_scan' => $id ] )
			->caller( __METHOD__ )->fetchRow();
		$hasBatch = (int)$batch->batches === 1;
		$stages = [];
		foreach ( Stage::cases() as $stage ) {
			$stages[$stage->value] = $this->operationalStage( $id, $stage, $now, $hasBatch );
		}
		return [
			'currentBatch' => $hasBatch ? [
				'requests' => (int)$batch->requests, 'capacity' => self::PROVIDER_BATCH_CAPACITY,
			] : null,
			'stages' => $stages,
		];
	}

	private function operationalStage( int $id, Stage $stage, int $now, bool $hasBatch ): array {
		$db = $this->db;
		$state = $stage === Stage::SCREENING ? 'ready' : 'needs-confirmation';
		$due = $db->newSelectQueryBuilder()->select( [ 'n' => 'COUNT(*)', 'oldest' => 'MIN(tqi_due)' ] )
			->from( 'tqa_item' )->where( [
				'tqi_scan' => $id, 'tqi_state' => $state,
				$db->expr( 'tqi_due', '<=', $db->timestamp( $now ) ),
			] )->caller( __METHOD__ )->fetchRow();
		$deferred = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( 'tqa_item' )
			->where( [
				'tqi_scan' => $id, 'tqi_state' => $state,
				$db->expr( 'tqi_due', '>', $db->timestamp( $now ) ),
			] )->caller( __METHOD__ )->fetchField();
		$outcomes = array_fill_keys(
			[ 'grouped', 'valid', 'provider-failure', 'malformed', 'stale', 'awaiting', 'restricted', 'other' ], 0
		);
		// Group requests before counting members so a full request counts only once.
		$rows = $db->newSelectQueryBuilder()->select( [
			'outcome' => "CASE WHEN tqr_restricted IS NULL THEN tqr_state ELSE 'restricted' END",
			'n' => 'COUNT(*)', 'oldest' => 'MIN(tqr_created)', 'batched' => 'COUNT(tqr_batch)',
		] )->from( 'tqa_request' )->where( [ 'tqr_scan' => $id, 'tqr_stage' => $stage->value ] )
			->groupBy( 'outcome' )->caller( __METHOD__ )->fetchResultSet();
		$oldest = null;
		$batchRequests = 0;
		foreach ( $rows as $row ) {
			$key = $row->outcome;
			$outcomes[array_key_exists( $key, $outcomes ) ? $key : 'other'] += (int)$row->n;
			$batchRequests += (int)$row->batched;
			if ( $key === 'awaiting' ) {
				$oldest = max( 0, $now - ScanStore::unix( $row->oldest ) );
			}
		}
		$total = array_sum( $outcomes );
		$items = $this->requestItems( $id, $stage );
		return [
			'pending' => (int)$due->n + $deferred,
			'due' => (int)$due->n,
			'deferred' => $deferred,
			'oldestDueSeconds' => $due->oldest === null ? null : max( 0, $now - ScanStore::unix( $due->oldest ) ),
			'requests' => $total,
			'requestOutcomes' => $outcomes,
			'oldestOutstandingSeconds' => $oldest,
			'requestItems' => $items,
			'meanItemsPerRequest' => $total ? round( $items / $total, 3 ) : null,
			'currentBatchRequests' => $hasBatch ? $batchRequests : null,
			'localObservedElapsedSeconds' => $this->latency( $id, $stage ),
		];
	}

	/** Recent valid correlated requests, sampled once per complete request. */
	private function latency( int $id, Stage $stage ): array {
		$rows = $this->db->newSelectQueryBuilder()->select( [
			'tqr_created', 'decided' => 'MAX(tqd_decided)',
			'members' => 'COUNT(tqm_id)', 'decisions' => 'COUNT(tqd_member)',
		] )->from( 'tqa_request' )->join( 'tqa_member', null, 'tqm_request = tqr_id' )
			->leftJoin( 'tqa_decision', null, 'tqd_member = tqm_id' )
			->where( [
				'tqr_scan' => $id, 'tqr_stage' => $stage->value, 'tqr_state' => 'valid',
				'tqr_restricted' => null, $this->db->expr( 'tqr_correlation', '!=', null ),
			] )->groupBy( [ 'tqr_id', 'tqr_created' ] )
			->orderBy( [ 'tqr_created', 'tqr_id' ], SelectQueryBuilder::SORT_DESC )
			->limit( self::LATENCY_SAMPLE_LIMIT )->caller( __METHOD__ )->fetchResultSet();
		$count = 0;
		$total = 0;
		$max = null;
		foreach ( $rows as $row ) {
			if ( (int)$row->members !== (int)$row->decisions ) {
				continue;
			}
			$elapsed = ScanStore::unix( $row->decided ) - ScanStore::unix( $row->tqr_created );
			if ( $elapsed < 0 ) {
				continue;
			}
			$count++;
			$total += $elapsed;
			$max = max( $max ?? 0, $elapsed );
		}
		return [
			'samples' => $count, 'mean' => $count ? round( $total / $count, 3 ) : null, 'max' => $max,
			'limit' => self::LATENCY_SAMPLE_LIMIT,
		];
	}

	/** Break down documentation coverage only when explicitly requested. */
	private function groups( int $id ): array {
		$groups = [];
		$rows = $this->db->newSelectQueryBuilder()
			->select( [
				'tqi_group', 'tqi_state_reason', 'n' => 'COUNT(*)',
				'documented' => 'COUNT(tqi_documentation_rev)',
			] )->from( 'tqa_item' )
			->where( [ 'tqi_scan' => $id, 'tqi_state' => 'grouped' ] )
			->groupBy( [ 'tqi_group', 'tqi_state_reason' ] )
			->orderBy( 'tqi_group' )->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $item ) {
			$key = $item->tqi_group;
			$groups[$key] ??= [
				'group' => $key, 'items' => 0, 'included' => 0, 'missing' => 0, 'omissions' => new \stdClass(),
			];
			$groups[$key]['items'] += (int)$item->n;
			$groups[$key]['included'] += (int)$item->documented;
			if ( $item->tqi_state_reason === null ) {
				$groups[$key]['missing'] += (int)$item->n - (int)$item->documented;
			} else {
				$groups[$key]['omissions']->{$item->tqi_state_reason} = (int)$item->n;
			}
		}
		return array_values( $groups );
	}
}
