<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\ScanPage;
use MediaWiki\Extension\TranslationQA\Domain\ScanWindow;
use MediaWiki\Extension\TranslationQA\Scheduling\OfflineWorker;
use MediaWiki\Extension\TranslationQA\Storage\ScanReport;
use MediaWikiIntegrationTestCase;
use Wikimedia\Rdbms\IDatabase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Scheduling\BatchScheduler
 * @covers \MediaWiki\Extension\TranslationQA\Scheduling\OfflineWorker
 * @covers \MediaWiki\Extension\TranslationQA\Storage\RequestStore
 * @covers \MediaWiki\Extension\TranslationQA\Storage\ScanReport
 * @covers \MediaWiki\Extension\TranslationQA\Storage\ScanStore
 * @group Database
 */
class OfflineWorkerTest extends MediaWikiIntegrationTestCase {
	private const START = 1767225600;

	public function testOffAndBusyNeverStart(): void {
		$db = $this->createMock( IDatabase::class );
		$db->method( 'getDomainID' )->willReturn( 'translationqa_test' );
		$db->expects( $this->once() )->method( 'lock' )->with( $this->anything(), $this->anything(), 0 )
			->willReturn( false );
		$db->expects( $this->never() )->method( 'newSelectQueryBuilder' );
		$db->expects( $this->never() )->method( 'unlock' );
		$reader = $this->createMock( RevisionDiscovery::class );
		$reader->expects( $this->never() )->method( 'scan' );
		foreach ( [ 'off' => 'disabled', 'dry-run' => 'busy' ] as $mode => $status ) {
			$this->overrideConfigValue( 'TranslationQAMode', $mode );
			$settings = $this->getServiceContainer()->getService( 'TranslationQA.Settings' );
			$worker = new OfflineWorker( $db, $settings, $reader, $this->createStub( ContextBuilder::class ) );
			$this->assertSame( $status, $worker->tick( self::START )['status'] );
		}
	}

	public function testDryRunReport(): void {
		$this->overrideConfigValues( [ 'TranslationQAMode' => 'dry-run', 'TranslationQABatchSize' => 2 ] );
		$settings = $this->getServiceContainer()->getService( 'TranslationQA.Settings' );
		$db = $this->getDb();
		$report = new ScanReport( $db );
		$this->assertSame( 'no-run', $report->read( self::START, 2 )['status'] );
		$reader = $this->createStub( RevisionDiscovery::class );
		$reader->method( 'scan' )->willReturnCallback( static function ( ScanWindow $window ) {
			$rows = [];
			foreach ( [ 1, 2, 3 ] as $i ) {
				$rows[] = new Candidate( $i, $i + 10, $i + 20, self::START, 'private-group', 'en', 'fi' );
			}
			return new ScanPage( $window, $rows, [], true );
		} );
		$reader->method( 'recheck' )->willReturn( true );
		$builder = $this->createStub( ContextBuilder::class );
		$builder->method( 'prepare' )->willReturnCallback( static fn ( Candidate $candidate ) =>
			new PreparedContext( $candidate, new ModelInput( 'en', 'fi', 'private-source', 'private-target' ),
				null, [], 'template-unsafe' )
		);
		$worker = new OfflineWorker( $db, $settings, $reader, $builder );
		$start = $worker->tick( self::START );
		$this->assertSame( 0, $start['scanned'] );
		$result = $worker->tick( self::START + 900 );
		$this->assertSame( $start['runId'], $result['runId'] );
		$this->assertSame( 2, $result['grouped'] );
		$this->assertSame( 3, $result['scanned'] );
		$this->assertSame( 1, $result['pending'] );
		$this->assertSame( 1, $result['ready'] );
		$this->assertSame( 0, $result['superseded'] );
		$summary = $report->read( self::START + 960, 2 );
		$this->assertSame( 3, $summary['admitted'] );
		$this->assertSame( 2, $summary['contextOmissions']->{'template-unsafe'} );
		$this->assertSame( [ 'included' => 0, 'missing' => 0 ], $summary['documentation'] );
		$this->assertSame( [
			'requests' => 1, 'items' => 2, 'meanFill' => 2.0, 'pending' => 1, 'oldestReadySeconds' => 60,
		], $summary['stages']['screening'] );
		$this->assertArrayNotHasKey( 'groups', $summary );
		$this->assertStringNotContainsString( 'private-', json_encode( [ $result, $summary ] ) );
		$groups = $report->read( self::START + 960, 2, true )['groups'];
		$this->assertCount( 1, $groups );
		$this->assertSame( 'private-group', $groups[0]['group'] );
		$this->assertSame( 2, $groups[0]['items'] );
		$this->assertSame( 0, $groups[0]['missing'] );
		$this->assertSame( 2, $groups[0]['omissions']->{'template-unsafe'} );
	}

}
