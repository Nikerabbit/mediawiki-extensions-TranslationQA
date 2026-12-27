<?php

namespace MediaWiki\Extension\TranslationQA\Maintenance;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Extension\TranslationQA\Storage\ScanReport;
use MediaWiki\Maintenance\Maintenance;
use Throwable;
use Wikimedia\Timestamp\ConvertibleTimestamp;

final class Report extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Report aggregate TranslationQA scan data.' );
		$this->addOption( 'groups', 'Include documentation coverage by message group' );
		$this->addOption( 'fixture', 'Report aggregate synthetic fixture scan data' );
		$this->requireExtension( 'TranslationQA' );
	}

	public function execute(): bool {
		try {
			/** @var Settings $settings */
			$settings = $this->getServiceContainer()->getService( 'TranslationQA.Settings' );
		} catch ( InvalidArgumentException ) {
			$this->output( json_encode( [ 'status' => 'invalid-config' ], JSON_THROW_ON_ERROR ) . "\n" );
			return false;
		}

		if ( $settings->mode === 'off' ) {
			$this->output( json_encode( [ 'mode' => 'off', 'status' => 'disabled' ], JSON_THROW_ON_ERROR ) . "\n" );
			return true;
		}

		$fixture = $this->hasOption( 'fixture' );
		if ( $fixture && getenv( 'TQA_SYNTHETIC' ) !== '1' ) {
			$this->output( json_encode( [ 'mode' => 'fixture', 'status' => 'disabled' ], JSON_THROW_ON_ERROR ) . "\n" );
			return false;
		}

		try {
			$report = new ScanReport( $this->getReplicaDB() );
			$result = $report->read(
				ConvertibleTimestamp::time(), $settings->batchSize, $this->hasOption( 'groups' ), $fixture,
				$settings->mode
			);
			$this->output( json_encode( $result, JSON_THROW_ON_ERROR ) . "\n" );
			return true;
		} catch ( Throwable ) {
			// Database and parser errors can contain private inputs.
			$mode = $fixture ? 'fixture' : $settings->mode;
			$this->output( json_encode(
				[ 'mode' => $mode, 'status' => 'failed', 'operation' => 'report' ],
				JSON_THROW_ON_ERROR
			) . "\n" );
			return false;
		}
	}
}
