<?php

namespace MediaWiki\Extension\TranslationQA\Maintenance;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Maintenance\Maintenance;
use Wikimedia\Rdbms\DBError;

final class Report extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Report aggregate TranslationQA scan data.' );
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

		try {
			$scan = $this->getReplicaDB()->newSelectQueryBuilder()
				->select( [ 'tqs_id', 'tqs_scanned' ] )
				->from( 'tqa_scan' )
				->where( [ 'tqs_mode' => 'dry-run' ] )
				->caller( __METHOD__ )
				->fetchRow();
		} catch ( DBError ) {
			$this->output( json_encode(
				[ 'mode' => 'dry-run', 'status' => 'database-error' ], JSON_THROW_ON_ERROR
			) . "\n" );
			return false;
		}

		if ( $scan === false ) {
			$this->output( json_encode( [ 'mode' => 'dry-run', 'status' => 'no-run' ], JSON_THROW_ON_ERROR ) . "\n" );
			return true;
		}

		$this->output( json_encode( [
			'mode' => 'dry-run',
			'status' => 'ok',
			'runId' => (int)$scan->tqs_id,
			'scanned' => (int)$scan->tqs_scanned,
		], JSON_THROW_ON_ERROR ) . "\n" );
		return true;
	}
}
