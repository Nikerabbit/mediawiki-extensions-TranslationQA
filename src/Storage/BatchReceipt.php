<?php

namespace MediaWiki\Extension\TranslationQA\Storage;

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
