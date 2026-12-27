<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Unit\Domain;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWikiUnitTestCase;

/** @covers \MediaWiki\Extension\TranslationQA\Domain\ModelInput */
class ModelInputTest extends MediaWikiUnitTestCase {
	public function testCanonicalFields(): void {
		$source = " /\\\n ";
		$translation = str_repeat( 'ä', 2048 );
		$input = new ModelInput( 'en', 'fi', $source, $translation, '' );
		$fields = [
			'sourceLanguage' => 'en',
			'language' => 'fi',
			'source' => $source,
			'translation' => $translation,
		];
		$this->assertSame( $fields, $input->fields() );
		$this->assertSame(
			'v1:' . hash( 'sha256', json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ),
			$input->fingerprint()
		);
		$documented = new ModelInput( 'en', 'fi', $source, $translation, '0' );
		$this->assertSame( $fields + [ 'documentation' => '0' ], $documented->fields() );
		$this->assertNotSame( $input->fingerprint(), $documented->fingerprint() );
	}

	public function testTooManyBytes(): void {
		$this->expectException( InvalidArgumentException::class );
		new ModelInput( 'en', 'fi', 'word', str_repeat( 'ä', 2048 ) . 'a' );
	}

	public function testInvalidUtf8(): void {
		$this->expectException( InvalidArgumentException::class );
		new ModelInput( 'en', 'fi', 'word', "bad\xff" );
	}
}
