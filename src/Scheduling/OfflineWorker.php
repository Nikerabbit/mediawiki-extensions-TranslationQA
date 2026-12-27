<?php

namespace MediaWiki\Extension\TranslationQA\Scheduling;

use MediaWiki\Extension\TranslationQA\Discovery\ReplicaLag;
use MediaWiki\Extension\TranslationQA\Domain\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanReport;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use Throwable;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\IDatabase;

/** One bounded page and one bounded pass over the ready queue per invocation. */
final readonly class OfflineWorker {
	private const LIMIT = 500;

	public function __construct(
		private IDatabase $db,
		private Settings $settings,
		private RevisionDiscovery $reader,
		private ContextBuilder $builder,
	) {
	}

	public function tick( int $now ): array {
		if ( $this->settings->mode !== 'dry-run' ) {
			return [ 'mode' => 'off', 'status' => 'disabled' ];
		}
		$lock = 'TranslationQA:' . sha1( $this->db->getDomainID() );
		if ( !$this->db->lock( $lock, __METHOD__, 0 ) ) {
			return [ 'mode' => 'dry-run', 'status' => 'busy' ];
		}
		$start = hrtime( true );
		$operation = 'discovery';
		try {
			$scans = new ScanStore( $this->db );
			$id = $scans->start( $now );
			$page = $scans->advance( $id, $this->reader, $now, $this->settings->settleSeconds, self::LIMIT );
			$discovered = hrtime( true );
			$operation = 'grouping';
			$scheduler = new BatchScheduler( new RequestStore( $this->db ), $this->reader, $this->builder );
			$totals = $scheduler->group( $id, Stage::SCREENING, $now, $this->settings->batchSize, self::LIMIT );
			$grouped = hrtime( true );
			$operation = 'report';
			return [
				'mode' => 'dry-run', 'status' => 'ok', 'runId' => $id,
				'window' => $page ? [ $page->window->start, $page->window->end ] : null,
				'cursor' => $page?->last,
				'complete' => $page?->complete,
				'scanned' => $page?->scanned() ?? 0,
				'excluded' => (object)( $page?->excluded ?? [] ),
				'discoveryMs' => round( ( $discovered - $start ) / 1e6, 2 ),
				'groupingMs' => round( ( $grouped - $discovered ) / 1e6, 2 ),
			] + $totals + ( new ScanReport( $this->db ) )->queueCounts( $id, $now );
		} catch ( Throwable $error ) {
			return [
				'mode' => 'dry-run', 'status' => 'failed', 'operation' => $operation,
				'reason' => match ( true ) {
					$error instanceof ReplicaLag => 'replica-lag',
					$error instanceof DBError => 'database',
					default => 'unexpected',
				},
			];
		} finally {
			$this->db->unlock( $lock, __METHOD__ );
		}
	}
}
