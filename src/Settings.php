<?php

namespace MediaWiki\Extension\TranslationQA;

use InvalidArgumentException;
use MediaWiki\Config\Config;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelRequest;

/** Validate only when the CLI service is requested, away from page saves. */
final readonly class Settings {
	public string $mode;
	public int $settleSeconds;
	public int $batchSize;
	public string $screeningModel;

	public function __construct( Config $config ) {
		$mode = $config->get( 'TranslationQAMode' );
		if ( !in_array( $mode, [ 'off', 'dry-run', 'collect', 'live' ], true ) ) {
			throw new InvalidArgumentException( 'Unsupported TranslationQA mode' );
		}
		$this->mode = $mode;
		$model = $config->get( 'TranslationQAScreeningModel' );
		if ( !is_string( $model ) || strlen( $model ) > 128 ||
			( $this->usesLiveQueue() && !preg_match( '~^[a-zA-Z0-9._-]+/[a-zA-Z0-9._:-]+$~D', $model ) )
		) {
			throw new InvalidArgumentException( 'Invalid screening model' );
		}
		$this->screeningModel = $model;
		$this->settleSeconds = self::positive( $config, 'SettleSeconds' );
		$this->batchSize = self::positive( $config, 'BatchSize' );
		if ( $this->batchSize > ModelRequest::MAX_ITEMS ) {
			throw new InvalidArgumentException( 'Batch size exceeds model request capacity' );
		}
	}

	public function usesLiveQueue(): bool {
		return $this->mode === 'collect' || $this->mode === 'live';
	}

	private static function positive( Config $config, string $key ): int {
		$value = $config->get( 'TranslationQA' . $key );
		if ( !is_int( $value ) || $value < 1 ) {
			throw new InvalidArgumentException( "Expected a positive integer for $key" );
		}
		return $value;
	}
}
