<?php

namespace MediaWiki\Extension\TranslationQA\Storage;

use MediaWiki\Extension\TranslationQA\Domain\Stage;
use Wikimedia\Rdbms\IReadableDatabase;

/** Aggregate over the dry run without reading model content or stored reasons. */
final readonly class ScanReport {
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

	public function read( int $now, int $size, bool $groups = false ): array {
		$row = $this->db->newSelectQueryBuilder()->select( '*' )->from( 'tqa_scan' )
			->where( [ 'tqs_mode' => 'dry-run' ] )->caller( __METHOD__ )->fetchRow();
		if ( !$row ) {
			return [ 'mode' => 'dry-run', 'status' => 'no-run' ];
		}
		$id = (int)$row->tqs_id;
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
		foreach ( Stage::cases() as $stage ) {
			$stages[$stage->value] = $this->stage( $id, $stage, $now );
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
		] + ( $groups ? [ 'groups' => $this->groups( $id ) ] : [] );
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

	private function stage( int $id, Stage $stage, int $now ): array {
		$counts = $this->db->newSelectQueryBuilder()->select( [
			'requests' => 'COUNT(DISTINCT tqr_id)', 'items' => 'COUNT(*)',
		] )->from( 'tqa_request' )->join( 'tqa_member', null, 'tqm_request = tqr_id' )
			->where( [ 'tqr_scan' => $id, 'tqr_stage' => $stage->value ] )
			->caller( __METHOD__ )->fetchRow();
		$queue = $this->db->newSelectQueryBuilder()->select( [
			'pending' => 'COUNT(*)', 'oldest' => 'MIN(tqi_due)',
		] )->from( 'tqa_item' )->where( [
			'tqi_scan' => $id, 'tqi_state' => $stage === Stage::SCREENING ? 'ready' : 'needs-confirmation',
		] )->caller( __METHOD__ )->fetchRow();
		$requests = (int)$counts->requests;
		return [
			'requests' => $requests, 'items' => (int)$counts->items,
			'meanFill' => $requests ? round( (int)$counts->items / $requests, 3 ) : null,
			'pending' => (int)$queue->pending,
			'oldestReadySeconds' => $queue->oldest === null ? null : max( 0, $now - ScanStore::unix( $queue->oldest ) ),
		];
	}
}
