<?php

namespace MediaWiki\Extension\TranslationQA\Maintenance;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Maintenance\Maintenance;

final class Worker extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Run a bounded TranslationQA worker invocation.' );
		$this->requireExtension( 'TranslationQA' );
	}

	public function getDbType(): int {
		return self::DB_NONE;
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

		$this->output( json_encode(
			[ 'mode' => 'dry-run', 'status' => 'not-implemented' ], JSON_THROW_ON_ERROR
		) . "\n" );
		return false;
	}
}
