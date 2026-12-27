<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroups;
use MediaWiki\Extension\Translate\MessageGroupProcessing\RevTagStore;
use MediaWiki\Extension\Translate\MessageGroups\MessageGroup;
use MediaWiki\Extension\Translate\Services as TranslateServices;
use MediaWiki\Extension\TranslationQA\Discovery\TranslationReader;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ExclusionType;
use MediaWiki\Extension\TranslationQA\Domain\ScanWindow;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\MainConfigNames;
use MediaWiki\Revision\RevisionAccessException;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use RuntimeException;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Discovery\TranslationReader
 * @group Database
 */
class TranslationReaderTest extends MediaWikiIntegrationTestCase {
	private const TIME = 1767225600;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			'TranslateMessageNamespaces' => [ NS_MAIN ],
			'TranslateDocumentationLanguageCode' => 'qqq',
			'TranslateDisabledTargetLanguages' => [ '*' => [ 'fr' => 'Test configuration' ] ],
			'TranslateMessageIndex' => 'hash',
			'TranslateFuzzyBotName' => 'Synthetic FuzzyBot',
		] );
		$this->setTemporaryHook( 'PageSaveComplete', HookContainer::NOOP );
		$this->installMessageGroups( [ 'test' => $this->group( 'test', [ 'Message', 'Other' ] ) ] );
	}

	private function group( string $id, array $keys, string $source = 'en' ): MessageGroup {
		$group = $this->createStub( MessageGroup::class );
		$group->method( 'getId' )->willReturn( $id );
		$group->method( 'getNamespace' )->willReturn( NS_MAIN );
		$group->method( 'getKeys' )->willReturn( $keys );
		$group->method( 'getSourceLanguage' )->willReturn( $source );
		$group->method( 'getTranslatableLanguages' )->willReturn( MessageGroup::DEFAULT_LANGUAGES );
		$group->method( 'exists' )->willReturn( true );
		return $group;
	}

	private function installMessageGroups( array $groups ): void {
		MessageGroups::singleton()->overrideGroupsForTesting( $groups );
		TranslateServices::getInstance()->getMessageIndex()->rebuild();
	}

	protected function tearDown(): void {
		MessageGroups::singleton()->clearProcessCache();
		parent::tearDown();
	}

	public function testGroupByteLimitDoesNotBlockLaterTranslations(): void {
		$valid = 'page-' . str_repeat( '字', 169 );
		$oversize = $valid . 'x';
		$this->installMessageGroups( [
			$oversize => $this->group( $oversize, [ 'Message' ] ),
			$valid => $this->group( $valid, [ 'Other' ] ),
		] );
		foreach ( [ 'Message', 'Other' ] as $key ) {
			$source = $this->save( "$key/en", 'Original', self::TIME - 1 );
			$translation = $this->save( "$key/fi", 'Translation' );
			$this->tag( $translation, $source );
		}
		$page = $this->reader()->scan( $this->window() );
		$this->assertTrue( $page->complete );
		$this->assertSame( [ 'invalid-group-id' => 1 ], $page->excluded );
		$this->assertCount( 1, $page->candidates );
		$this->assertSame( $valid, $page->candidates[0]->groupId );
		$this->assertSame( $page->last->revisionId, $page->candidates[0]->edit->revisionId );
	}

	public function testOversizeSourceLanguageIsExcluded(): void {
		$this->installMessageGroups( [ 'test' => $this->group( 'test', [ 'Message' ], str_repeat( 'a', 21 ) ) ] );
		$source = $this->save( 'Message/en', 'Original', self::TIME - 1 );
		$this->tag( $this->save( 'Message/fi', 'Translation' ), $source );
		$this->assertSame( [ 'invalid-language-code' => 1 ], $this->reader()->scan( $this->window() )->excluded );
	}

	public function testBoundedScanWithTiesLateTagAndReplay(): void {
		$source = $this->save( 'Message/en', 'Synthetic source', self::TIME - 1 );
		$first = $this->save( 'Message/fi', 'First translation' );
		$second = $this->save( 'Message/sv', 'Second translation' );
		$this->save( 'Message/nl', 'Outside the window', self::TIME + 1 );
		$this->tag( $first, $source );
		$window = new ScanWindow( self::TIME, self::TIME + 1, 1 );
		$reader = $this->reader();

		$page = $reader->scan( $window );
		$this->assertFalse( $page->complete );
		$this->assertSame( 1, $page->scanned() );
		$this->assertSame( $first->getId(), $page->last->revisionId );
		$this->assertSame( [], $page->excluded );
		$this->assertSame( $source->getId(), $page->candidates[0]->sourceRevisionId );
		$this->assertEquals( $page, $reader->scan( $window ) );

		$next = new ScanWindow( $window->start, $window->end, $window->limit, $page->last );
		$page = $reader->scan( $next );
		$this->assertTrue( $page->complete );
		$this->assertSame( $second->getId(), $page->last->revisionId );
		$this->assertSame( [ 'missing-source-tag' => 1 ], $page->excluded );

		$this->tag( $second, $source );
		$this->assertSame( $second->getId(), $reader->scan( $next )->candidates[0]->edit->revisionId );
		$empty = $reader->scan( new ScanWindow( $window->start, $window->end, 1, $page->last ) );
		$this->assertTrue( $empty->complete );
		$this->assertSame( 0, $empty->scanned() );
		$this->assertNull( $empty->last );
	}

	public function testUntaggedNewerRevisionNeverInheritsTag(): void {
		$source = $this->save( 'Message/en', 'Original', self::TIME - 1 );
		$first = $this->save( 'Message/fi', 'First' );
		$this->tag( $first, $source );
		$window = new ScanWindow( self::TIME, self::TIME + 2, 10 );
		$reader = $this->reader();
		$candidate = $reader->scan( $window )->candidates[0];
		$this->assertTrue( $reader->recheck( $candidate ) );

		$this->save( 'Message/fi', 'Second', self::TIME + 1 );
		$this->assertEquals( new Exclusion( ExclusionType::STALE, 'translation-superseded' ),
			$reader->recheck( $candidate ) );
		$page = $reader->scan( $window );
		$this->assertSame( [], $page->candidates );
		$this->assertSame( [ 'translation-superseded' => 1, 'missing-source-tag' => 1 ], $page->excluded );
	}

	public function testSourceMustMatchMessageAndStillBeCurrent(): void {
		$source = $this->save( 'Message/en', 'Original', self::TIME - 2 );
		$other = $this->save( 'Other/en', 'Different message', self::TIME - 1 );
		$translation = $this->save( 'Message/fi', 'Translation' );
		$this->tag( $translation, $source );
		$reader = $this->reader();
		$window = new ScanWindow( self::TIME, self::TIME + 1, 10 );
		$candidate = $reader->scan( $window )->candidates[0];
		$this->tag( $translation, $other );
		$this->assertSame( 'source-changed', $reader->recheck( $candidate )->reason );
		$this->tag( $translation, $source );
		$this->save( 'Message/en', 'Changed source', self::TIME + 1 );
		$this->assertSame( 'source-changed', $reader->recheck( $candidate )->reason );
	}

	/** @dataProvider provideExclusions */
	public function testEligibility( string $language, string $text, string $reason ): void {
		$source = $this->save( 'Message/en', 'Original', self::TIME - 2 );
		$translation = $this->save( "Message/$language", $text );
		$this->tag( $translation, $source );
		$this->assertSame( [ $reason => 1 ], $this->reader()->scan( $this->window() )->excluded );
	}

	public static function provideExclusions(): array {
		return [
			'source' => [ 'en', 'Changed original', 'source-edit' ],
			'documentation' => [ 'qqq', 'Instructions', 'documentation' ],
			'unsupported' => [ 'zzz-test', 'Example', 'unsupported-language' ],
			'disabled' => [ 'fr', 'Example', 'disabled-language' ],
			'fuzzy text' => [ 'fi', TRANSLATE_FUZZY . 'Example', 'fuzzy' ],
			'blank' => [ 'fi', '   ', 'blank-translation' ],
		];
	}

	public function testBotAndFuzzyTagEligibility(): void {
		$source = $this->save( 'Message/en', 'Original', self::TIME - 1 );
		$bot = $this->getTestUser( [ 'bot' ] )->getUserIdentity();
		$fuzzyBot = $this->getServiceContainer()->getUserFactory()->newFromName( 'Synthetic FuzzyBot' );
		$this->assertStatusOK( $fuzzyBot->addToDatabase() );
		$fuzzy = $this->save( 'Message/fi', 'Fuzzy translation' );
		TranslateServices::getInstance()->getRevTagStore()->replaceTag(
			$fuzzy->getPage(), RevTagStore::FUZZY_TAG, $fuzzy->getId()
		);
		foreach ( [
			$fuzzy,
			$this->save( 'Message/sv', 'Bot translation', performer: $bot ),
			$this->save( 'Message/nl', 'FuzzyBot translation', performer: $fuzzyBot ),
		] as $revision ) {
			$this->tag( $revision, $source );
		}
		$this->assertSame( [ 'fuzzy' => 1, 'bot' => 2 ], $this->reader()->scan( $this->window() )->excluded );
	}

	public function testDummyEditAndHighVolumeHuman(): void {
		$source = $this->save( 'Message/en', 'Original', self::TIME - 3 );
		$initial = $this->save( 'Message/fi', 'Translation', self::TIME - 2 );
		$this->save( 'Message/fi', 'Different', self::TIME - 1 );
		$dummy = $this->save( 'Message/fi', 'Translation' );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'revision' )
			->set( [ 'rev_parent_id' => $initial->getId() ] )
			->where( [ 'rev_id' => $dummy->getId() ] )
			->caller( __METHOD__ )
			->execute();
		$this->tag( $dummy, $source );

		$human = $this->getTestUser()->getUserIdentity();
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'user' )
			->set( [ 'user_editcount' => 500000 ] )
			->where( [ 'user_id' => $human->getId() ] )
			->caller( __METHOD__ )
			->execute();
		$highVolume = $this->save( 'Message/sv', 'High volume translation', performer: $human );
		$this->tag( $highVolume, $source );
		$importedAuthor = UserIdentityValue::newExternal( 'fixture', 'Translator' );
		$upload = $this->save( 'Message/nl', 'Uploaded translation', performer: $importedAuthor );
		$this->tag( $upload, $source );
		$page = $this->reader()->scan( $this->window() );
		$this->assertSame( [ 'unchanged-translation' => 1 ], $page->excluded );
		$this->assertSame( [ $highVolume->getId(), $upload->getId() ],
			array_map( static fn ( $item ) => $item->edit->revisionId, $page->candidates ) );
	}

	public function testHistoricalVisibilityIncludesSuppressionAndDeletion(): void {
		$first = $this->save( 'Message/en', 'First source', self::TIME - 1 );
		$second = $this->save( 'Message/en', 'Second source' );
		$neighbor = $this->save( 'Other/en', 'Neighbor' );
		$reader = $this->reader();
		$dependencies = [ $first->getId(), $second->getId(), $neighbor->getId() ];
		$this->assertSame( [], $reader->nonPublicRevisions( $dependencies ) );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'revision' )
			->set( [ 'rev_deleted' => RevisionRecord::DELETED_USER | RevisionRecord::DELETED_RESTRICTED ] )
			->where( [ 'rev_id' => $first->getId() ] )
			->caller( __METHOD__ )
			->execute();
		$this->deletePage( 'Other/en' );
		$this->assertSame( [ $first->getId(), $neighbor->getId() ], $reader->nonPublicRevisions( $dependencies ) );
	}

	public function testAnonymousReadRestrictionBlocksCurrentAndHistoricalInputs(): void {
		$source = $this->save( 'Message/en', 'Original', self::TIME - 1 );
		$translation = $this->save( 'Message/fi', 'Translation' );
		$this->tag( $translation, $source );
		$reader = $this->reader();
		$candidate = $reader->scan( $this->window() )->candidates[0];
		$this->overrideConfigValue( MainConfigNames::GroupPermissions, [ '*' => [ 'read' => false ] ] );
		$this->assertSame( 'translation-restricted', $reader->recheck( $candidate )->reason );
		$this->assertSame( [ $source->getId(), $translation->getId() ],
			$reader->nonPublicRevisions( [ $source->getId(), $translation->getId() ] ) );
	}

	public function testIndividualReadFailureDoesNotBlockNextRevision(): void {
		$source = $this->save( 'Message/en', 'Original', self::TIME - 1 );
		$first = $this->save( 'Message/fi', 'First' );
		$second = $this->save( 'Message/sv', 'Second' );
		$this->tag( $first, $source );
		$this->tag( $second, $source );
		$real = $this->getServiceContainer()->getRevisionLookup();
		$lookup = $this->createStub( RevisionLookup::class );
		$lookup->method( 'getRevisionById' )->willReturnCallback(
			static function ( $id, ...$args ) use ( $first, $real ) {
				if ( $id === $first->getId() ) {
					throw new RevisionAccessException();
				}
				return $real->getRevisionById( $id, ...$args );
			}
		);
		$services = $this->getServiceContainer();
		$reader = new TranslationReader(
			$services->getConnectionProvider(), $services->getPageStore(), $lookup,
			$services->getUserFactory(), TranslateServices::getInstance()->getConfigHelper()
		);
		$page = $reader->scan( $this->window() );
		$this->assertSame( [ 'read-failed' => 1 ], $page->excluded );
		$this->assertSame( $second->getId(), $page->candidates[0]->edit->revisionId );
		$this->assertTrue( $page->complete );
	}

	public function testUnknownHistoricalVisibilityIsRetryable(): void {
		$lookup = $this->createStub( RevisionLookup::class );
		$lookup->method( 'getRevisionById' )->willThrowException( new RevisionAccessException() );
		$this->setService( 'RevisionLookup', $lookup );
		$this->assertEquals( new Exclusion( ExclusionType::UNAVAILABLE, 'read-failed' ),
			$this->reader()->nonPublicRevisions( [ 1 ] ) );
	}

	public function testScanRefusesExcessiveReplicaLag(): void {
		$replica = $this->createStub( IReadableDatabase::class );
		$replica->method( 'getLag' )->willReturn( 60 );
		$connections = $this->createStub( IConnectionProvider::class );
		$connections->method( 'getReplicaDatabase' )->willReturn( $replica );
		$services = $this->getServiceContainer();
		$reader = new TranslationReader( $connections, $services->getPageStore(), $services->getRevisionLookup(),
			$services->getUserFactory(), TranslateServices::getInstance()->getConfigHelper() );
		$this->expectException( RuntimeException::class );
		$reader->scan( $this->window() );
	}

	private function reader(): TranslationReader {
		return $this->getServiceContainer()->getService( 'TranslationQA.Discovery' );
	}

	private function save(
		string $title,
		string $text,
		int $time = self::TIME,
		?UserIdentity $performer = null,
	): RevisionRecord {
		$status = $this->editPage( $title, $text, performer: $performer );
		$this->assertStatusOK( $status );
		$revision = $status->getNewRevision();
		$this->assertInstanceOf( RevisionRecord::class, $revision );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'revision' )
			->set( [ 'rev_timestamp' => $this->getDb()->timestamp( $time ) ] )
			->where( [ 'rev_id' => $revision->getId() ] )
			->caller( __METHOD__ )
			->execute();
		return $revision;
	}

	private function tag( RevisionRecord $translation, RevisionRecord $source ): void {
		TranslateServices::getInstance()->getRevTagStore()->setTransver(
			$translation->getPage(), $translation->getId(), $source->getId()
		);
	}

	private function window(): ScanWindow {
		return new ScanWindow( self::TIME, self::TIME + 1, 10 );
	}
}
