<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\Cursor;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\ScanPage;
use MediaWiki\Extension\TranslationQA\Domain\ScanWindow;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWikiIntegrationTestCase;
use RuntimeException;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Storage\ScanStore
 * @group Database
 */
class ScanStoreTest extends MediaWikiIntegrationTestCase {
	public function testResumeAfterFailureAndReplayLateTag(): void {
		$db = $this->getDb();
		$store = new ScanStore( $db );
		$t = 1767225600;
		$id = $store->start( $t );
		$reader = $this->createMock( RevisionDiscovery::class );
		$first = new Candidate( 1, 21, 11, $t, 'test', 'en', 'fi' );
		$late = new Candidate( 2, 22, 12, $t, 'test', 'en', 'fr' );
		$step = 0;
		$reader->expects( $this->exactly( 4 ) )->method( 'scan' )->willReturnCallback(
			function ( ScanWindow $window ) use ( &$step, $t, $first, $late ) {
				$this->assertSame( $t, $window->start );
				if ( ++$step < 4 ) {
					$this->assertSame( $t + 1, $window->end );
				}
				if ( $step === 1 ) {
					throw new RuntimeException( 'Interrupted' );
				}
				if ( $step === 2 ) {
					$this->assertNull( $window->after );
					return new ScanPage( $window, [ $first, $late->edit ], [ 'missing-source-tag' => 1 ], false );
				}
				if ( $step === 3 ) {
					$this->assertEquals( $late->edit, $window->after );
					return new ScanPage( $window, [ new Cursor( $t, 23 ) ], [ 'missing-source-tag' => 1 ], true );
				}
				$this->assertNull( $window->after );
				return new ScanPage( $window, [ $first, $late ], [], true );
			}
		);
		$this->assertNull( $store->advance( $id, $reader, $t + 299, 300, 2 ) );
		try {
			$store->advance( $id, $reader, $t + 300, 300, 2 );
			$this->fail( 'Expected discovery failure' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Interrupted', $e->getMessage() );
		}
		$store = new ScanStore( $db );
		$this->assertSame( $id, $store->start( $t + 400 ) );
		$store->advance( $id, $reader, $t + 400, 300, 2 );
		$db->newUpdateQueryBuilder()->update( 'tqa_item' )->set( [ 'tqi_state' => 'grouped' ] )
			->where( [ 'tqi_translation_rev' => 21 ] )->caller( __METHOD__ )->execute();
		$store->advance( $id, $reader, $t + 401, 300, 2 );
		$store->advance( $id, $reader, $t + 402, 301, 2 );
		$items = $db->newSelectQueryBuilder()->select( '*' )->from( 'tqa_item' )
			->orderBy( 'tqi_translation_rev' )->caller( __METHOD__ )->fetchResultSet();
		$items = iterator_to_array( $items );
		$this->assertCount( 2, $items );
		$this->assertSame( [ 'grouped', 'ready' ], array_column( $items, 'tqi_state' ) );
		$this->assertSame( [ $db->timestamp( $t + 300 ), $db->timestamp( $t + 301 ) ],
			array_column( $items, 'tqi_due' ) );
		$scan = $db->newSelectQueryBuilder()->select( '*' )->from( 'tqa_scan' )
			->where( [ 'tqs_id' => $id ] )->caller( __METHOD__ )->fetchRow();
		$this->assertSame( 5, (int)$scan->tqs_scanned );
		$this->assertSame( '{"missing-source-tag":2}', $scan->tqs_exclusions );
		$this->assertNull( $scan->tqs_cursor_revision );
	}
}
