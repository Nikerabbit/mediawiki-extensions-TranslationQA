<?php

namespace MediaWiki\Extension\TranslationQA\Maintenance;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Scheduling\OfflineWorker;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Maintenance\Maintenance;
use Throwable;
use Wikimedia\Timestamp\ConvertibleTimestamp;

final class Worker extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Run a bounded TranslationQA worker invocation.' );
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
			$services = $this->getServiceContainer();
			$worker = new OfflineWorker(
				$this->getPrimaryDB(), $settings,
				$services->getService( 'TranslationQA.Discovery' ),
				$services->getService( 'TranslationQA.Context' )
			);
			$result = $worker->tick( ConvertibleTimestamp::time() );
			$this->output( json_encode( $result, JSON_THROW_ON_ERROR ) . "\n" );
			return $result['status'] === 'ok';
		} catch ( Throwable ) {
			// Database and parser errors can contain private inputs.
			$this->output( json_encode(
				[ 'mode' => 'dry-run', 'status' => 'failed', 'operation' => 'worker' ], JSON_THROW_ON_ERROR
			) . "\n" );
			return false;
		}
	}
}
