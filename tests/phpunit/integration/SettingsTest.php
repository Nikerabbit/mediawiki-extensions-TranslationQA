<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWikiIntegrationTestCase;

/** @covers \MediaWiki\Extension\TranslationQA\Settings */
class SettingsTest extends MediaWikiIntegrationTestCase {
	public function testServiceWiring(): void {
		$services = $this->getServiceContainer();
		$settings = $services->getService( 'TranslationQA.Settings' );
		$this->assertInstanceOf( Settings::class, $settings );
		$this->assertSame( 'off', $settings->mode );
		$this->assertSame( 900, $settings->settleSeconds );
	}

	/** @dataProvider provideInvalidLiveModel */
	public function testInvalidLiveModel( string $model ): void {
		$this->overrideConfigValues( [
			'TranslationQAMode' => 'live', 'TranslationQAScreeningModel' => $model,
		] );
		$this->expectException( InvalidArgumentException::class );
		$this->getServiceContainer()->getService( 'TranslationQA.Settings' );
	}

	public static function provideInvalidLiveModel(): array {
		return [
			[ '' ], [ 'unknown' ], [ 'test/' . str_repeat( 'x', 124 ) ],
		];
	}

	public function testCustomBatchSize(): void {
		$this->overrideConfigValue( 'TranslationQABatchSize', 3 );
		$this->assertSame( 3, $this->getServiceContainer()->getService( 'TranslationQA.Settings' )->batchSize );
	}

	public static function provideInvalidOptions(): array {
		return [
			[ 'Mode', 'shadow' ],
			[ 'SettleSeconds', -1 ],
			[ 'BatchSize', '5' ],
			[ 'BatchSize', 11 ],
			[ 'BatchSize', 0 ],
		];
	}

	/** @dataProvider provideInvalidOptions */
	public function testInvalidSettings( string $name, mixed $value ): void {
		$this->overrideConfigValue( 'TranslationQA' . $name, $value );
		$this->expectException( InvalidArgumentException::class );
		$this->getServiceContainer()->getService( 'TranslationQA.Settings' );
	}
}
