<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Extension\TranslationQA\Review\ReviewActionType;
use MediaWiki\Extension\TranslationQA\Storage\ActionStore;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Storage\ActionStore
 * @group Database
 */
class ActionStoreTest extends MediaWikiIntegrationTestCase {
	private const NOW = 1767225600;

	public function testClaimsExcludeDuplicateEffectsAcrossReviewers(): void {
		$this->insert( 'tqa_scan', [
			[
				'tqs_id' => 1,
				'tqs_mode' => 'fixture',
				'tqs_started' => $this->getDb()->timestamp( self::NOW ),
				'tqs_watermark' => $this->getDb()->timestamp( self::NOW ),
				'tqs_exclusions' => '{}',
				'tqs_context_omissions' => '{}',
			],
		] );
		$this->insert( 'tqa_item', [
			[
				'tqi_id' => 1,
				'tqi_scan' => 1,
				'tqi_page' => 10,
				'tqi_translation_rev' => 21,
				'tqi_source_rev' => 31,
				'tqi_group' => 'synthetic',
				'tqi_source_lang' => 'en',
				'tqi_target_lang' => 'fi',
				'tqi_edit_timestamp' => $this->getDb()->timestamp( self::NOW ),
				'tqi_state' => 'candidate',
				'tqi_due' => $this->getDb()->timestamp( self::NOW ),
			],
		] );

		$store = new ActionStore( $this->getDb() );
		$type = ReviewActionType::OUTDATE;
		$this->assertFalse( $store->claim( 1, 7, $type, 20, self::NOW ) );
		$this->assertTrue( $store->claim( 1, 7, $type, 21, self::NOW ) );
		$this->assertFalse( $store->claim( 1, 7, $type, 21, self::NOW + 1 ) );
		$this->assertFalse( $store->claim( 1, 8, $type, 21, self::NOW + 1 ) );
		$this->assertSame( [], $store->activeForPageRevision( 10, 21 ) );
		$this->assertFalse( $store->complete( 1, 8, $type, self::NOW, 22 ) );
		$this->assertTrue( $store->fail( 1, 7, $type ) );
		$this->assertTrue( $store->claim( 1, 8, $type, 21, self::NOW + 1 ) );
		$this->assertFalse( $store->complete( 1, 8, $type, self::NOW ) );
		$this->assertTrue( $store->complete( 1, 8, $type, self::NOW + 2, 22 ) );
		$this->assertFalse( $store->complete( 1, 8, $type, self::NOW + 3, 23 ) );
		$this->assertCount( 1, $store->activeForPageRevision( 10, 22 ) );
		$this->assertFalse( $store->withdraw( 1, 7, self::NOW + 3 ) );
		$this->assertTrue( $store->withdraw( 1, 8, self::NOW + 3 ) );
		$this->assertSame( [], $store->activeForPageRevision( 10, 22 ) );
		$this->assertFalse( $store->claim( 1, 7, $type, 21, self::NOW + 4 ) );
	}

	private function insert( string $table, array $rows ): void {
		$this->getDb()->newInsertQueryBuilder()->insertInto( $table )->rows( $rows )
			->caller( __METHOD__ )->execute();
	}
}
