<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Unit\Domain;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWikiUnitTestCase;

/** @covers \MediaWiki\Extension\TranslationQA\Domain\PreparedContext */
class PreparedContextTest extends MediaWikiUnitTestCase {
	public function testDependenciesStayLocal(): void {
		$candidate = new Candidate( 42, 123, 111, 100, 'core', 'en', 'fr' );
		$input = new ModelInput( 'en', 'fr', 'One', 'Un', 'Number' );
		$context = new PreparedContext( $candidate, $input, 555, [ 890, 555 ] );
		$this->assertSame( [ 123, 111, 555, 890 ], $context->revisionIds );
		$this->assertSame( $input, $context->input );
		$this->expectException( InvalidArgumentException::class );
		new PreparedContext( $candidate, $input );
	}

	public function testOmittedDocumentation(): void {
		$candidate = new Candidate( 42, 123, 111, 100, 'core', 'en', 'fr' );
		$input = new ModelInput( 'en', 'fr', 'One', 'Un' );
		$context = new PreparedContext( $candidate, $input, omissionCode: 'oversize' );
		$this->assertSame( [ 123, 111 ], $context->revisionIds );
		$this->assertSame( 'oversize', $context->omissionCode );
	}
}
