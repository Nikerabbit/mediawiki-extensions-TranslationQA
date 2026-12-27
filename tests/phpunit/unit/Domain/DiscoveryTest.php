<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Unit\Domain;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\Cursor;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ExclusionType;
use MediaWiki\Extension\TranslationQA\Domain\ScanPage;
use MediaWiki\Extension\TranslationQA\Domain\ScanWindow;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Domain\Candidate
 * @covers \MediaWiki\Extension\TranslationQA\Domain\Cursor
 * @covers \MediaWiki\Extension\TranslationQA\Domain\Exclusion
 * @covers \MediaWiki\Extension\TranslationQA\Domain\ScanPage
 * @covers \MediaWiki\Extension\TranslationQA\Domain\ScanWindow
 */
class DiscoveryTest extends MediaWikiUnitTestCase {
	public function testExcludedLastRowAtSameSecond(): void {
		$window = new ScanWindow( 100, 120, 2, new Cursor( 100, 1 ) );
		$edit = new Candidate( 42, 2, 1, 100, 'core', 'en', 'fr' );
		$last = new Cursor( 100, 3 );
		$page = new ScanPage( $window, [ $edit, $last ], [ 'bot' => 1 ], false );
		$this->assertSame( 2, $page->scanned() );
		$this->assertSame( $last, $page->last );
		$this->assertFalse( $window->contains( $window->after ) );
		$this->assertFalse( $window->contains( new Cursor( 120, 4 ) ) );
	}

	public function testCannotResumeWithoutProgress(): void {
		$this->expectException( InvalidArgumentException::class );
		new ScanPage( new ScanWindow( 1, 3, 10 ), [], [], false );
	}

	public function testSettlingBeforeDiscovery(): void {
		$this->assertNull( ScanWindow::settled( 240, 539, 300, 10 ) );
		$window = ScanWindow::settled( 240, 540, 300, 10 );
		$this->assertTrue( $window->contains( new Cursor( 240, 1 ) ) );
		$this->assertFalse( $window->contains( new Cursor( 241, 2 ) ) );
		$edit = new Candidate( 1, 2, 1, 240, 'core', 'en', 'fr' );
		$this->assertSame( $edit->edit, ( new ScanPage( $window, [ $edit ], [], true ) )->last );
	}

	public function testMissingExclusion(): void {
		$this->expectException( InvalidArgumentException::class );
		new ScanPage( new ScanWindow( 1, 3, 10 ), [ new Cursor( 2, 1 ) ], [], true );
	}

	public function testExclusionRequiresCode(): void {
		$this->expectException( InvalidArgumentException::class );
		new Exclusion( ExclusionType::UNAVAILABLE, '' );
	}
}
