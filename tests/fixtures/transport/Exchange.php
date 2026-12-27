<?php
namespace MediaWiki\Extension\TranslationQA\Tests\Fixtures\Transport;

use MediaWiki\Extension\TranslationQA\Scheduling\BatchScheduler;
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
		$this->requireExtension( 'TranslationQA' );
	}

	public function execute(): bool {
		if ( getenv( 'TQA_SYNTHETIC' ) !== '1' ) {
			return false;
		}
		$export = $this->hasOption( 'export' );
		$import = $this->hasOption( 'import' );
		if ( $export === $import ) {
			return false;
		}

		require_once __DIR__ . '/SyntheticWiki.php';
		$wiki = new SyntheticWiki();
		$db = $this->getPrimaryDB();
		$now = time();
		$scans = new ScanStore( $db );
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

		$status = $scheduler->importScreening( $scan, $now, stream_get_contents( STDIN, 65537 ) ?: '' );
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
