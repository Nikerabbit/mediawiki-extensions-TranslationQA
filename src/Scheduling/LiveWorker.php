<?php

namespace MediaWiki\Extension\TranslationQA\Scheduling;

use Closure;
use MediaWiki\Extension\TranslationQA\Domain\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use Wikimedia\Rdbms\IDatabase;

/** One screening batch at a time. Recovery and dispatch share the same writer lock. */
final readonly class LiveWorker {
	public function __construct(
		private IDatabase $db,
		private Settings $settings,
		private RevisionDiscovery $reader,
		private ContextBuilder $builder,
		private Closure $exchange,
		private Closure $commit,
	) {
	}

	/**
	 * @param int $now
	 * @param string|null $recover
	 * @param string $expect
	 * @param string $batch
	 * @param list<string> $ids Verified remote IDs for recovery
	 */
	public function tick(
		int $now, ?string $recover = null, string $expect = '', string $batch = '', array $ids = []
	): array {
		$result = [ 'mode' => $this->settings->mode ];
		if ( !$this->settings->usesLiveQueue() ) {
			return $result + [ 'status' => 'disabled' ];
		}
		$lock = 'TranslationQA:' . sha1( $this->db->getDomainID() );
		if ( !$this->db->lock( $lock, __METHOD__, 0 ) ) {
			return $result + [ 'status' => 'busy' ];
		}
		try {
			$scans = new ScanStore( $this->db );
			if ( $recover !== null ) {
				$recovery = ( new BatchRecovery( $this->db, true ) )->run(
					$scans->find( 'live' ), $now, $recover, $expect, $batch, $ids
				);
				( $this->commit )();
				return $result + [
					'status' => $recovery['status'] === 'refused' ? 'failed' : 'ok',
					'recovery' => $recovery,
				];
			}

			$id = $scans->start( $now, 'live' );
			$scheduler = new BatchScheduler( new RequestStore( $this->db ), $this->reader, $this->builder );
			$dispatcher = new BatchDispatcher(
				$this->db, $scheduler, $this->exchange, $this->commit,
				fn () => $scans->advance( $id, $this->reader, $now, $this->settings->settleSeconds, 500 )
			);
			$state = $dispatcher->tick( $id, $now, $this->settings->batchSize, $this->settings );
			( $this->commit )();
			return $result + [
				'status' => in_array( $state, [ 'disabled', 'inspect', 'budget-blocked', 'not-sent' ], true )
					? 'failed' : 'ok',
				'dispatch' => $state,
			];
		} finally {
			$this->db->unlock( $lock, __METHOD__ );
		}
	}
}
