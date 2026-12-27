<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroups;
use MediaWiki\Extension\Translate\MessageGroups\MessageGroup;
use MediaWiki\Extension\Translate\Services as TranslateServices;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Maintenance\Compare;
use MediaWiki\Extension\TranslationQA\Maintenance\Report;
use MediaWiki\Extension\TranslationQA\Maintenance\Worker;
use MediaWiki\HookContainer\HookContainer;
use MediaWikiIntegrationTestCase;
use RuntimeException;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Maintenance\Worker
 * @covers \MediaWiki\Extension\TranslationQA\Maintenance\Report
 * @covers \MediaWiki\Extension\TranslationQA\Maintenance\Compare
 * @group Database
 */
class MaintenanceTest extends MediaWikiIntegrationTestCase {
	private const START = 1767225600;

	private function runCommand( Worker|Report|Compare $command, int $offset = 0, bool $success = true ): array {
		ConvertibleTimestamp::setFakeTime( self::START + $offset );
		ob_start();
		try {
			$this->assertSame( $success, $command->execute() );
		} finally {
			$json = ob_get_clean();
		}
		$this->assertStringNotContainsString( 'Private', $json );
		return json_decode( $json, true, flags: JSON_THROW_ON_ERROR );
	}

	public function testLiveStartsWithoutAStoredScan(): void {
		$this->overrideConfigValues( [
			'TranslationQAMode' => 'live', 'TranslationQAScreeningModel' => 'test/model',
		] );
		$this->assertSame( 'idle', $this->runCommand( new Worker() )['dispatch'] );
		$report = $this->runCommand( new Report() );
		$this->assertSame( 'live', $report['mode'] );
		$this->assertSame( 'ok', $report['status'] );
		$this->assertNull( $report['operational']['currentBatch'] );
	}

	public function testDisabled(): void {
		foreach ( [ new Worker(), new Report(), new Compare() ] as $command ) {
			$this->assertSame( [ 'mode' => 'off', 'status' => 'disabled' ], $this->runCommand( $command ) );
		}
		$this->newSelectQueryBuilder()->select( 'tqs_id' )->from( 'tqa_scan' )->assertEmptyResult();
	}

	public function testDryRunFromTaggedRevisions(): void {
		$this->overrideConfigValues( [
			'TranslationQAMode' => 'dry-run',
			'TranslationQABatchSize' => 2,
			'TranslateMessageNamespaces' => [ NS_MAIN ],
			'TranslateDocumentationLanguageCode' => 'qqq',
			'TranslateMessageIndex' => 'hash',
		] );
		$this->setTemporaryHook( 'PageSaveComplete', HookContainer::NOOP );
		$group = $this->createStub( MessageGroup::class );
		$group->method( 'getId' )->willReturn( 'test' );
		$group->method( 'getNamespace' )->willReturn( NS_MAIN );
		$group->method( 'getKeys' )->willReturn( [ 'Message' ] );
		$group->method( 'getSourceLanguage' )->willReturn( 'en' );
		$group->method( 'getTranslatableLanguages' )->willReturn( MessageGroup::DEFAULT_LANGUAGES );
		$group->method( 'exists' )->willReturn( true );
		MessageGroups::singleton()->overrideGroupsForTesting( [ 'test' => $group ] );
		try {
			TranslateServices::getInstance()->getMessageIndex()->rebuild();
			$this->checkDryRun();
		} finally {
			MessageGroups::singleton()->clearProcessCache();
		}
	}

	private function checkDryRun(): void {
		$this->assertSame( 'no-run', $this->runCommand( new Report() )['status'] );
		$source = $this->editPage( 'Message/en', 'Private source' )->getNewRevision();
		$this->assertStatusOK( $this->editPage( 'Message/qqq', 'Private documentation' ) );
		$run = $this->runCommand( new Worker() );
		$this->assertSame( 0, $run['scanned'] );
		$tags = TranslateServices::getInstance()->getRevTagStore();
		$old = $this->editPage( 'Message/fi', 'Private old translation' )->getNewRevision();
		$tags->setTransver( $old->getPage(), $old->getId(), $source->getId() );
		$this->assertSame( 0, $this->runCommand( new Worker(), 899 )['ready'] );
		$this->assertSame( 1, $this->runCommand( new Worker(), 900 )['ready'] );
		foreach ( [ 'fi', 'sv' ] as $code ) {
			$edit = $this->editPage( "Message/$code", "Private new $code" )->getNewRevision();
			$tags->setTransver( $edit->getPage(), $edit->getId(), $source->getId() );
		}
		$waiting = $this->runCommand( new Worker(), 1799 );
		$this->assertSame( 1, $waiting['superseded'] );
		$this->assertSame( 0, $waiting['grouped'] );
		$grouped = $this->runCommand( new Worker(), 1800 );
		$this->assertSame( 2, $grouped['grouped'] );
		$this->assertSame( 1, $grouped['requests'] );
		$this->assertSame( 2 * strlen( 'Private documentation' ), $grouped['bytes']['documentation'] );
		$this->assertGreaterThanOrEqual( 0, $grouped['discoveryMs'] );
		$this->assertGreaterThanOrEqual( 0, $grouped['groupingMs'] );
		$replay = $this->runCommand( new Worker(), 1801 );
		$this->assertSame( 0, $replay['grouped'] );
		// The first edit is now outside the ten-minute overlap.
		$this->assertSame( 2, $replay['excluded']['already-admitted'] );
		$report = $this->runCommand( new Report(), 1801 );
		$this->assertSame( $run['runId'], $report['runId'] );
		$this->assertSame( 3, $report['admitted'] );
		$this->assertSame( 1, $report['stages']['screening']['requests'] );
		$this->assertSame( [ 'included' => 2, 'missing' => 0 ], $report['documentation'] );
		$this->assertSame( 0, $report['stages']['confirmation']['requests'] );
		$this->assertSame( 2, $report['batchSize'] );
		$this->assertArrayNotHasKey( 'projection', $report );
		$this->assertStatusOK( $this->editPage( 'Template:Hint', 'Keep {{{value}}}' ) );
		$raw = '{{Hint|value=Private|value=$1}}';
		$this->assertStatusOK( $this->editPage( 'Message/qqq', $raw ) );
		$compare = new Compare();
		$compare->setOption( 'limit', '1' );
		$one = $this->runCommand( $compare, 1801 );
		$this->assertSame( 1, $one['selected'] );
		$this->assertSame( [ 'duplicate-args-warning' => 1 ], $one['warnings'] );
		$this->assertSame( strlen( $raw ), $one['bytes']['raw']['max'] );
		$this->assertSame( strlen( 'Keep $1' ), $one['bytes']['expanded']['p95'] );
		$this->assertSame( strlen( 'Keep $1' ), $one['bytes']['cleaned']['p50'] );
		$this->assertSame( [ 'included -> included' => 1 ], $one['transitions'] );
		$this->assertSame( $report, $this->runCommand( new Report(), 1801 ) );
		$this->assertStatusOK( $this->editPage( 'Message/fi', 'Private update' ) );
		$both = $this->runCommand( new Compare(), 1802 );
		$this->assertSame( 2, $both['selected'] );
		$this->assertSame( 1, $both['compared'] );
		$this->assertSame( 1, array_sum( $both['excluded'] ) );
		$this->newSelectQueryBuilder()->select( 'tqd_member' )->from( 'tqa_decision' )->assertEmptyResult();
	}

	public function testScanFailureDoesNotLeakOrLoseProgress(): void {
		$this->overrideConfigValue( 'TranslationQAMode', 'dry-run' );
		$original = $this->getServiceContainer()->getService( 'TranslationQA.Discovery' );
		$reader = $this->createStub( RevisionDiscovery::class );
		$reader->method( 'scan' )->willThrowException( new RuntimeException( 'Private detail' ) );
		$this->setService( 'TranslationQA.Discovery', $reader );
		$start = $this->runCommand( new Worker() );
		$error = $this->runCommand( new Worker(), 900, false );
		$this->assertSame( 'failed', $error['status'] );
		$this->assertSame( 'discovery', $error['operation'] );
		$this->assertSame( 'unexpected', $error['reason'] );
		$this->assertSame( self::START, $this->runCommand( new Report(), 901 )['watermark'] );
		$this->setService( 'TranslationQA.Discovery', $original );
		$retry = $this->runCommand( new Worker(), 1800 );
		$this->assertSame( $start['runId'], $retry['runId'] );
		$this->assertSame( [ self::START, self::START + 1 ], $retry['window'] );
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

		$report = $this->runCommand( new Report() );
		$this->assertSame( 1, $report['runId'] );
		$this->assertSame( 10, $report['scanned'] );
	}
}
