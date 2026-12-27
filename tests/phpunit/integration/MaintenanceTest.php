<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Extension\TranslationQA\Maintenance\Report;
use MediaWiki\Extension\TranslationQA\Maintenance\Worker;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Maintenance\Worker
 * @covers \MediaWiki\Extension\TranslationQA\Maintenance\Report
 * @group Database
 */
class MaintenanceTest extends MediaWikiIntegrationTestCase {
	public function testDryRunCannotStartBeforeIntegration(): void {
		$this->overrideConfigValue( 'TranslationQAMode', 'dry-run' );
		$this->expectOutputString( '{"mode":"dry-run","status":"not-implemented"}' . "\n" );
		$this->assertFalse( ( new Worker() )->execute() );
		$this->newSelectQueryBuilder()->select( 'tqs_id' )->from( 'tqa_scan' )->assertEmptyResult();
	}

	public function testRejectLiveMode(): void {
		$this->overrideConfigValue( 'TranslationQAMode', 'shadow' );
		$this->expectOutputString( '{"status":"invalid-config"}' . "\n" );
		$this->assertFalse( ( new Worker() )->execute() );
	}

	public function testReportUsesDryRunCursor(): void {
		$this->overrideConfigValue( 'TranslationQAMode', 'dry-run' );
		$db = $this->getDb();
		$row = [
			'tqs_started' => $db->timestamp( '20260101000000' ),
			'tqs_watermark' => $db->timestamp( '20260101000000' ),
			'tqs_exclusions' => '{}',
			'tqs_context_omissions' => '{}',
		];
		$db->newInsertQueryBuilder()
			->insertInto( 'tqa_scan' )
			->rows( [
				[ 'tqs_id' => 1, 'tqs_mode' => 'dry-run', 'tqs_scanned' => 10 ] + $row,
				[ 'tqs_id' => 2, 'tqs_mode' => 'shadow', 'tqs_scanned' => 11 ] + $row,
			] )
			->caller( __METHOD__ )
			->execute();

		$this->expectOutputString( '{"mode":"dry-run","status":"ok","runId":1,"scanned":10}' . "\n" );
		$this->assertTrue( ( new Report() )->execute() );
	}
}
