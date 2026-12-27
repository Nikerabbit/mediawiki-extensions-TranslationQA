<?php
namespace MediaWiki\Extension\TranslationQA\Tests\Fixtures\Transport;

use MediaWiki\Extension\TranslationQA\Scheduling\BatchDispatcher;
use MediaWiki\Extension\TranslationQA\Scheduling\BatchRecovery;
use MediaWiki\Extension\TranslationQA\Scheduling\BatchScheduler;
use MediaWiki\Extension\TranslationQA\Scheduling\GatewayClient;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWiki\Maintenance\Maintenance;

/** Disposable, synthetic-only exchange harness for the transport contract. */
class Exchange extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Exchange a synthetic TranslationQA transport envelope.' );
		$this->addOption( 'export', 'Export one synthetic screening envelope.' );
		$this->addOption( 'import', 'Import one synthetic screening response from stdin.' );
		$this->addOption( 'simulate', 'Run one dispatcher tick against a test Unix socket.', false, true );
		$this->addOption( 'recover', 'show, attach, confirmed-unsent, fail-pending or confirmed-deleted', false, true );
		$this->addOption( 'expect', 'Token from --recover show', false, true );
		$this->addOption( 'batch', 'Verified provider batch ID for attach', false, true );
		$this->addOption( 'ids', 'Comma-separated remote IDs in original order for attach', false, true );
		$this->requireExtension( 'TranslationQA' );
	}

	public function execute(): bool {
		if ( getenv( 'TQA_SYNTHETIC' ) !== '1' ) {
			return false;
		}
		$export = $this->hasOption( 'export' );
		$import = $this->hasOption( 'import' );
		$simulate = $this->hasOption( 'simulate' );
		$recover = $this->hasOption( 'recover' );
		if ( (int)$export + (int)$import + (int)$simulate + (int)$recover !== 1 ) {
			return false;
		}

		require_once __DIR__ . '/SyntheticWiki.php';
		$wiki = new SyntheticWiki( $simulate ? 4 : 2 );
		$db = $this->getPrimaryDB();
		$now = time();
		$scans = new ScanStore( $db );
		$lock = 'TranslationQA:fixture:' . sha1( $db->getDomainID() );
		if ( $recover ) {
			if ( !$db->lock( $lock, __METHOD__, 0 ) ) {
				return false;
			}
			try {
				$scan = $db->newSelectQueryBuilder()->select( 'tqs_id' )->from( 'tqa_scan' )
					->where( [ 'tqs_mode' => 'fixture' ] )->caller( __METHOD__ )->fetchField();
				$result = ( new BatchRecovery( $db ) )->run(
					(int)$scan, $now, $this->getOption( 'recover' ), $this->getOption( 'expect', '' ),
					$this->getOption( 'batch', '' ),
					$this->hasOption( 'ids' ) ? explode( ',', $this->getOption( 'ids' ) ) : []
				);
				$this->commitTransactionRound( __METHOD__ );
				$this->output( json_encode( $result, JSON_THROW_ON_ERROR ) . "\n" );
				return $result['status'] !== 'refused';
			} finally {
				$db->unlock( $lock, __METHOD__ );
			}
		}
		$scan = $scans->start( $now - 300, 'fixture' );
		$scheduler = new BatchScheduler( new RequestStore( $db ), $wiki, $wiki );

		if ( $export ) {
			$scans->advance( $scan, $wiki, $now, 1, 10 );
			$json = $scheduler->exportScreening( $scan, $now, 2, 10 );
			if ( $json === null ) {
				return true;
			}
			$this->commitTransactionRound( __METHOD__ );
			$this->output( $json . "\n" );
			return true;
		}

		if ( $simulate ) {
			if ( !$db->lock( $lock, __METHOD__, 0 ) ) {
				return false;
			}
			try {
				$scans->advance( $scan, $wiki, $now, 1, 10 );
				$client = new GatewayClient( $this->getOption( 'simulate' ) );
				$dispatcher = new BatchDispatcher(
					$db, $scheduler, $client->exchange( ... ), fn () => $this->commitTransactionRound( __METHOD__ )
				);
				$status = $dispatcher->tick( $scan, $now, 2 );
				$this->commitTransactionRound( __METHOD__ );
			} finally {
				$db->unlock( $lock, __METHOD__ );
			}
		} else {
			$status = $scheduler->importScreening( $scan, $now, stream_get_contents( STDIN, 65537 ) ?: '' );
		}
		$this->commitTransactionRound( __METHOD__ );
		$decisions = $db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( 'tqa_decision' )
			->join( 'tqa_member', null, 'tqd_member = tqm_id' )
			->join( 'tqa_item', null, 'tqm_item = tqi_id' )
			->where( [ 'tqi_scan' => $scan ] )->caller( __METHOD__ )->fetchField();
		$this->output( json_encode(
			[ 'status' => $status, 'decisions' => (int)$decisions ], JSON_THROW_ON_ERROR
		) . "\n" );
		return true;
	}
}

$maintClass = Exchange::class;
require_once RUN_MAINTENANCE_IF_MAIN;
