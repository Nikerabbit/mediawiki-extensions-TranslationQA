<?php

namespace MediaWiki\Extension\TranslationQA\Maintenance;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Scheduling\GatewayClient;
use MediaWiki\Extension\TranslationQA\Scheduling\LiveWorker;
use MediaWiki\Extension\TranslationQA\Scheduling\OfflineWorker;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Maintenance\Maintenance;
use Throwable;
use Wikimedia\Timestamp\ConvertibleTimestamp;

final class Worker extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Run a bounded TranslationQA worker invocation.' );
		$this->addOption( 'recover', 'show, attach, confirmed-unsent, fail-pending or confirmed-deleted', false, true );
		$this->addOption( 'expect', 'Token from --recover show', false, true );
		$this->addOption( 'batch', 'Verified provider batch ID for attach', false, true );
		$this->addOption( 'ids', 'Comma-separated remote IDs in original order for attach', false, true );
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
			$reader = $services->getService( 'TranslationQA.Discovery' );
			$context = $services->getService( 'TranslationQA.Context' );
			$now = ConvertibleTimestamp::time();
			$recover = $this->hasOption( 'recover' );
			if ( !$recover && (
				$this->hasOption( 'expect' ) || $this->hasOption( 'batch' ) || $this->hasOption( 'ids' )
			) ) {
				return false;
			}
			if ( $settings->mode === 'live' ) {
				$worker = new LiveWorker(
					$this->getPrimaryDB(), $settings, $reader, $context,
					( new GatewayClient() )->exchange( ... ), fn () => $this->commitTransactionRound( self::class )
				);
				$result = $worker->tick(
					$now, $this->getOption( 'recover' ), $this->getOption( 'expect', '' ),
					$this->getOption( 'batch', '' ),
					$this->hasOption( 'ids' ) ? explode( ',', $this->getOption( 'ids' ) ) : []
				);
			} elseif ( $recover ) {
				return false;
			} else {
				$result = ( new OfflineWorker( $this->getPrimaryDB(), $settings, $reader, $context ) )->tick( $now );
			}
			$this->output( json_encode( $result, JSON_THROW_ON_ERROR ) . "\n" );
			return $result['status'] === 'ok';
		} catch ( Throwable ) {
			// Database and parser errors can contain private inputs.
			$this->output( json_encode(
				[ 'mode' => $settings->mode, 'status' => 'failed', 'operation' => 'worker' ],
				JSON_THROW_ON_ERROR
			) . "\n" );
			return false;
		}
	}
}
