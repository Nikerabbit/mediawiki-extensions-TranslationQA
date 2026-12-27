<?php

namespace MediaWiki\Extension\TranslationQA\Storage;

use MediaWiki\Extension\TranslationQA\Domain\Stage;
use Wikimedia\Rdbms\IDatabase;

/** Single writer. One outstanding provider batch per scan, with no stored payload. */
final readonly class BatchReceipt {
	public function __construct( private IDatabase $db, private int $scan ) {
	}

	/** @return array{action:string,batch:?string,ids:list<string>} */
	public function resume(): array {
		$db = $this->db;
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'tqr_batch', 'tqr_correlation', 'tqr_state', 'tqr_restricted' ] )
			->from( 'tqa_request' )->where( [
				'tqr_scan' => $this->scan,
				$db->orExpr( [
					$db->andExpr( [ 'tqr_state' => 'awaiting', 'tqr_restricted' => null ] ),
					$db->expr( 'tqr_batch', '!=', null ),
				] ),
			] )->orderBy( 'tqr_id' )->limit( 51 )->caller( __METHOD__ )->fetchResultSet();
		$ids = [];
		$batch = null;
		$pending = false;
		foreach ( $rows as $row ) {
			if ( count( $ids ) >= 50 || ( $ids && $batch !== $row->tqr_batch ) ) {
				return [ 'action' => 'inspect', 'batch' => null, 'ids' => [] ];
			}
			$batch = $row->tqr_batch;
			$ids[] = $row->tqr_correlation;
			$pending = $pending || ( $row->tqr_state === 'awaiting' && $row->tqr_restricted === null );
		}
		$action = match ( true ) {
			!$ids => 'idle',
			$batch === null => 'inspect',
			$pending => 'poll',
			default => 'cleanup',
		};
		return [ 'action' => $action, 'batch' => $batch, 'ids' => $ids ];
	}

	/**
	 * @param string $batch
	 * @param list<string> $ids
	 */
	public function acknowledge( string $batch, array $ids ): bool {
		$current = $this->resume();
		if ( !preg_match( '/^batch[-_][A-Za-z0-9_-]{1,120}$/D', $batch ) ||
			!$ids || $current['action'] !== 'inspect' || $current['ids'] !== $ids
		) {
			return false;
		}
		$this->db->newUpdateQueryBuilder()->update( 'tqa_request' )->set( [ 'tqr_batch' => $batch ] )
			->where( [ 'tqr_scan' => $this->scan, 'tqr_correlation' => $ids, 'tqr_batch' => null ] )
			->caller( __METHOD__ )->execute();
		return true;
	}

	/**
	 * Undo only a complete, unacknowledged reservation known not to have been accepted.
	 * Remove the provisional membership so the next pass can rebuild fresh inputs.
	 * @param list<string> $ids
	 */
	public function releaseUnsent( array $ids ): bool {
		return $this->db->doAtomicSection( __METHOD__, function ( IDatabase $db, string $caller ) use ( $ids ) {
			$current = $this->resume();
			if ( !$ids || $current['action'] !== 'inspect' || $current['ids'] !== $ids ) {
				return false;
			}
			$requests = $db->newSelectQueryBuilder()->select( 'tqr_id' )->from( 'tqa_request' )
				->where( [
					'tqr_scan' => $this->scan, 'tqr_correlation' => $ids, 'tqr_batch' => null,
					'tqr_restricted' => null, 'tqr_state' => 'awaiting', 'tqr_stage' => Stage::SCREENING->value,
				] )->forUpdate()->caller( $caller )->fetchFieldValues();
			if ( count( $requests ) !== count( $ids ) ) {
				return false;
			}
			$rows = $db->newSelectQueryBuilder()->select( [ 'tqm_item', 'tqi_state_reason' ] )
				->from( 'tqa_member' )->join( 'tqa_item', null, 'tqm_item = tqi_id' )
				->where( [ 'tqm_request' => $requests ] )->caller( $caller )->fetchResultSet();
			$items = [];
			$omissions = [];
			foreach ( $rows as $item ) {
				$items[] = $item->tqm_item;
				$code = $item->tqi_state_reason;
				if ( $code !== null ) {
					$omissions[$code] = ( $omissions[$code] ?? 0 ) - 1;
				}
			}
			if ( !$items ) {
				return false;
			}
			ScanStore::adjustOmissions( $db, $this->scan, $omissions );
			$db->newUpdateQueryBuilder()->update( 'tqa_item' )->set( [
				'tqi_state' => 'ready', 'tqi_documentation_rev' => null, 'tqi_state_reason' => null,
			] )->where( [ 'tqi_scan' => $this->scan, 'tqi_id' => $items, 'tqi_state' => 'awaiting' ] )
				->caller( $caller )->execute();
			if ( $db->affectedRows() !== count( $items ) ) {
				throw new \RuntimeException( 'Screening membership changed' );
			}
			$db->newDeleteQueryBuilder()->deleteFrom( 'tqa_request_revision' )
				->where( [ 'tqrr_request' => $requests ] )->caller( $caller )->execute();
			$db->newDeleteQueryBuilder()->deleteFrom( 'tqa_member' )
				->where( [ 'tqm_request' => $requests ] )->caller( $caller )->execute();
			$db->newDeleteQueryBuilder()->deleteFrom( 'tqa_request' )
				->where( [ 'tqr_id' => $requests ] )->caller( $caller )->execute();
			return true;
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	public function deleted( string $batch ): bool {
		$current = $this->resume();
		if ( $current['action'] !== 'cleanup' || $current['batch'] !== $batch ) {
			return false;
		}
		$this->db->newUpdateQueryBuilder()->update( 'tqa_request' )->set( [ 'tqr_batch' => null ] )
			->where( [ 'tqr_scan' => $this->scan, 'tqr_batch' => $batch ] )->caller( __METHOD__ )->execute();
		return true;
	}
}
