<?php

namespace MediaWiki\Extension\TranslationQA\Storage;

use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ExclusionType;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Evaluation\Decision;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelRequest;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse;
use MediaWiki\Extension\TranslationQA\Evaluation\ResponseStatus;
use MediaWiki\Extension\TranslationQA\Evaluation\Severity;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use Wikimedia\Rdbms\IDatabase;

/** Dry runs record groups only. Only synthetic tests supply decisions. */
final readonly class RequestStore {
	public function __construct( private IDatabase $db ) {
	}

	public function isFixtureScan( int $scan ): bool {
		return $this->db->newSelectQueryBuilder()->select( 'tqs_id' )->from( 'tqa_scan' )
			->where( [ 'tqs_id' => $scan, 'tqs_mode' => 'fixture' ] )->caller( __METHOD__ )->fetchField() !== false;
	}

	private static function pending( Stage $stage ): string {
		return $stage === Stage::SCREENING ? 'ready' : DecisionDisposition::NEEDS_CONFIRMATION->value;
	}

	/** @return list<\stdClass> */
	public function ready( int $scan, Stage $stage, int $now, int $limit ): array {
		$query = $this->db->newSelectQueryBuilder()->select( '*' )->from( 'tqa_item' )
			->where( [
				'tqi_scan' => $scan,
				'tqi_state' => self::pending( $stage ),
				$this->db->expr( 'tqi_due', '<=', $this->db->timestamp( $now ) ),
			] )->orderBy( [ 'tqi_due', 'tqi_translation_rev' ] )->limit( $limit );
		if ( $stage === Stage::CONFIRMATION ) {
			$query->join( 'tqa_member', null, [
				'tqm_item = tqi_id', 'tqm_stage' => Stage::SCREENING->value, 'tqm_attempt' => 1,
			] );
		}
		return iterator_to_array( $query->caller( __METHOD__ )->fetchResultSet(), false );
	}

	public function exclude( int $id, Stage $stage, Exclusion $why, int $now ): void {
		$update = [ 'tqi_state_reason' => $why->reason ];
		if ( $why->type === ExclusionType::UNAVAILABLE ) {
			// Let later items enter the bounded ready page before retrying this one.
			$update['tqi_due'] = $this->db->timestamp( $now + 300 );
		} else {
			$update['tqi_state'] = $why->type === ExclusionType::STALE ? 'superseded' : 'excluded';
		}
		$this->db->newUpdateQueryBuilder()->update( 'tqa_item' )->set( $update )
			->where( [ 'tqi_id' => $id, 'tqi_state' => self::pending( $stage ) ] )->caller( __METHOD__ )->execute();
	}

	/** @return list<int> */
	public function dependencies( int $request ): array {
		return array_map( 'intval', $this->db->newSelectQueryBuilder()
			->select( 'tqrr_revision' )->from( 'tqa_request_revision' )
			->where( [ 'tqrr_request' => $request ] )->caller( __METHOD__ )->fetchFieldValues() );
	}

	/** @param list<int> $revisions */
	public function restrict( array $revisions, int $now ): void {
		if ( !$revisions ) {
			return;
		}
		$this->db->doAtomicSection( __METHOD__, static function ( IDatabase $db, string $caller ) use (
			$revisions, $now
		) {
			$requests = $db->newSelectQueryBuilder()->select( 'tqrr_request' )->distinct()
				->from( 'tqa_request_revision' )->where( [ 'tqrr_revision' => $revisions ] )
				->caller( $caller )->fetchFieldValues();
			if ( !$requests ) {
				return;
			}
			$time = $db->timestamp( $now );
			$db->newUpdateQueryBuilder()->update( 'tqa_request' )->set( [ 'tqr_restricted' => $time ] )
				->where( [ 'tqr_id' => $requests, 'tqr_restricted' => null ] )->caller( $caller )->execute();
			$members = $db->newSelectQueryBuilder()->select( [ 'tqm_id', 'tqm_item' ] )->from( 'tqa_member' )
				->where( [ 'tqm_request' => $requests ] )->caller( $caller )->fetchResultSet();
			$rows = iterator_to_array( $members );
			$db->newUpdateQueryBuilder()->update( 'tqa_decision' )
				->set( [ 'tqd_reason' => null, 'tqd_reason_purged' => $time ] )
				->where( [ 'tqd_member' => array_column( $rows, 'tqm_id' ), 'tqd_reason_purged' => null ] )
				->caller( $caller )->execute();
			$db->newUpdateQueryBuilder()->update( 'tqa_item' )->set( [ 'tqi_state' => 'restricted' ] )
				->where( [ 'tqi_id' => array_column( $rows, 'tqm_item' ) ] )->caller( $caller )->execute();
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * Persist one complete prefix. A replay or a restriction invalidates the whole write.
	 * @param int $scan
	 * @param Stage $stage
	 * @param array<int,PreparedContext> $items Keyed by local item ID in request order
	 * @param int $now
	 * @param ModelResponse|null $response Only present for synchronous fixtures
	 * @param string|null $correlation Only present for asynchronous screening
	 */
	public function record(
		int $scan, Stage $stage, array $items, int $now, ?ModelResponse $response, ?string $correlation = null
	): bool {
		$db = $this->db;
		$time = $db->timestamp( $now );
		return $db->doAtomicSection( __METHOD__, function ( IDatabase $db, string $caller ) use (
			$scan, $stage, $items, $time, $response, $correlation
		) {
			$due = $db->newSelectQueryBuilder()->select( [ 'tqi_id', 'tqi_due' ] )->from( 'tqa_item' )
				->where( [
					'tqi_scan' => $scan, 'tqi_id' => array_keys( $items ), 'tqi_state' => self::pending( $stage ),
				] )
				->forUpdate()->caller( $caller )->fetchResultSet();
			$due = array_column( iterator_to_array( $due ), 'tqi_due', 'tqi_id' );
			if ( count( $due ) !== count( $items ) ) {
				return false;
			}
			$pending = $correlation ? 'awaiting' : 'grouped';
			$db->newInsertQueryBuilder()->insertInto( 'tqa_request' )->row( [
				'tqr_scan' => $scan, 'tqr_stage' => $stage->value,
				'tqr_model' => $response || $correlation ? 'fixture' : 'dry-run',
				'tqr_correlation' => $correlation,
				'tqr_prompt_version' => ModelRequest::PROMPT_VERSION,
				'tqr_schema_version' => ModelRequest::SCHEMA_VERSION,
				'tqr_created' => $time,
				'tqr_state' => $response ? $response->status->value : $pending,
			] )->caller( $caller )->execute();
			$request = (int)$db->insertId();
			$dependencies = [];
			$omissions = [];
			$number = 0;
			foreach ( $items as $id => $context ) {
				$db->newInsertQueryBuilder()->insertInto( 'tqa_member' )->row( [
					'tqm_item' => $id, 'tqm_request' => $request, 'tqm_number' => ++$number,
					'tqm_ready' => $due[$id], 'tqm_stage' => $stage->value, 'tqm_attempt' => 1,
					'tqm_fingerprint' => $context->input->fingerprint(),
				] )->caller( $caller )->execute();
				$member = (int)$db->insertId();
				foreach ( $context->revisionIds as $revision ) {
					$dependencies[$revision] = [ 'tqrr_request' => $request, 'tqrr_revision' => $revision ];
				}
				$code = $context->omissionCode;
				if ( $code !== null ) {
					$omissions[$code] = ( $omissions[$code] ?? 0 ) + 1;
				}
				$update = [ 'tqi_documentation_rev' => $context->documentationRevisionId, 'tqi_state_reason' => null ];
				if ( $response ) {
					$update = $this->outcome( $stage, $id, $member, $number, $response, $time ) + $update;
				} else {
					$update['tqi_state'] = $pending;
					$update['tqi_state_reason'] = $code;
				}
				$db->newUpdateQueryBuilder()->update( 'tqa_item' )->set( $update )
					->where( [ 'tqi_id' => $id ] )->caller( $caller )->execute();
			}
			$db->newInsertQueryBuilder()->insertInto( 'tqa_request_revision' )->rows( array_values( $dependencies ) )
				->caller( $caller )->execute();
			if ( $omissions ) {
				$json = $db->newSelectQueryBuilder()->select( 'tqs_context_omissions' )->from( 'tqa_scan' )
					->where( [ 'tqs_id' => $scan ] )->caller( $caller )->fetchField();
				$db->newUpdateQueryBuilder()->update( 'tqa_scan' )
					->set( [ 'tqs_context_omissions' => ScanStore::addCounts( $json, $omissions ) ] )
					->where( [ 'tqs_id' => $scan ] )->caller( $caller )->execute();
			}
			return true;
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/** @return list<\stdClass> Immutable screening membership in request-local order. */
	public function awaiting( int $scan, string $correlation ): array {
		$rows = $this->db->newSelectQueryBuilder()->select( '*' )->from( 'tqa_request' )
			->join( 'tqa_member', null, 'tqm_request = tqr_id' )
			->join( 'tqa_item', null, 'tqi_id = tqm_item' )
			->where( [
				'tqr_scan' => $scan, 'tqr_stage' => Stage::SCREENING->value, 'tqr_correlation' => $correlation,
				'tqr_state' => 'awaiting', 'tqr_restricted' => null,
			] )->orderBy( 'tqm_number' )->caller( __METHOD__ )->fetchResultSet();
		return iterator_to_array( $rows, false );
	}

	/**
	 * Claim once and apply the entire response in the same transaction.
	 * @param list<\stdClass> $rows
	 * @param ModelResponse|null $response Null discards a stale batch
	 * @param int $now
	 */
	public function finish( array $rows, ?ModelResponse $response, int $now ): bool {
		return $this->db->doAtomicSection( __METHOD__, function ( IDatabase $db, string $caller ) use (
			$rows, $response, $now
		) {
			$db->newUpdateQueryBuilder()->update( 'tqa_request' )
				->set( [ 'tqr_state' => $response ? $response->status->value : 'stale' ] )
				->where( [ 'tqr_id' => $rows[0]->tqr_id, 'tqr_state' => 'awaiting', 'tqr_restricted' => null ] )
				->caller( $caller )->execute();
			if ( !$db->affectedRows() ) {
				return false;
			}
			$time = $db->timestamp( $now );
			foreach ( $rows as $row ) {
				$id = (int)$row->tqi_id;
				$update = $response ? $this->outcome(
					Stage::SCREENING, $id, (int)$row->tqm_id, (int)$row->tqm_number, $response, $time
				) : [ 'tqi_state' => 'superseded', 'tqi_state_reason' => 'batch-changed' ];
				$db->newUpdateQueryBuilder()->update( 'tqa_item' )->set( $update )
					->where( [ 'tqi_id' => $id, 'tqi_state' => 'awaiting' ] )->caller( $caller )->execute();
				if ( !$db->affectedRows() ) {
					throw new \RuntimeException( 'Screening membership changed' );
				}
			}
			return true;
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	private function outcome(
		Stage $stage, int $id, int $member, int $number, ModelResponse $response, string $time
	): array {
		$db = $this->db;
		$update = [ 'tqi_state_reason' => null ];
		if ( $response->status !== ResponseStatus::VALID ) {
			$update['tqi_state'] = 'failed';
			$update['tqi_state_reason'] = $response->status->value;
		} else {
			$finding = $response->findings[$number];
			$decision = $this->decide( $stage, $id, $finding->verdict, $finding->severity );
			$db->newInsertQueryBuilder()->insertInto( 'tqa_decision' )->row( [
				'tqd_member' => $member, 'tqd_verdict' => $finding->verdict->value,
				'tqd_severity' => $finding->severity->value, 'tqd_reason' => $finding->reason,
				'tqd_validation_codes' => '[]', 'tqd_decided' => $time,
			] )->caller( __METHOD__ )->execute();
			$update['tqi_state'] = $decision->disposition->value;
			if ( $decision->categoryDisagreement ) {
				$update['tqi_state_reason'] = 'category-disagreement';
			}
			if ( $decision->disposition === DecisionDisposition::NEEDS_CONFIRMATION ) {
				$update['tqi_due'] = $time;
			}
		}
		return $update;
	}

	private function decide( Stage $stage, int $id, Verdict $verdict, Severity $severity ): Decision {
		if ( $stage === Stage::SCREENING ) {
			return Decision::afterScreening( $verdict, $severity );
		}
		$first = $this->db->newSelectQueryBuilder()->select( [ 'tqd_verdict', 'tqd_severity' ] )
			->from( 'tqa_member' )->join( 'tqa_decision', null, 'tqd_member = tqm_id' )
			->where( [ 'tqm_item' => $id, 'tqm_stage' => Stage::SCREENING->value, 'tqm_attempt' => 1 ] )
			->caller( __METHOD__ )->fetchRow();
		return Decision::afterConfirmation(
			Verdict::from( $first->tqd_verdict ), Severity::from( $first->tqd_severity ), $verdict, $severity
		);
	}
}
