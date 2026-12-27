<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use InvalidArgumentException;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroups;
use MediaWiki\Extension\Translate\MessageGroups\MessageGroup;
use MediaWiki\Extension\Translate\Services as TranslateServices;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWiki\Extension\TranslationQA\Review\ReviewQueue;
use MediaWiki\Extension\TranslationQA\Special\SpecialTranslationQA;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\MainConfigNames;
use MediaWiki\Permissions\Authority;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWikiIntegrationTestCase;
use RuntimeException;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Review\ReviewQueue
 * @covers \MediaWiki\Extension\TranslationQA\Review\ReviewItem
 * @covers \MediaWiki\Extension\TranslationQA\Special\SpecialTranslationQA
 * @group Database
 */
class ReviewQueueTest extends MediaWikiIntegrationTestCase {
	private const NOW = 1767225600;
	private int $scan;
	private array $contexts = [];
	private array $edits = [];

	private function queue(): ReviewQueue {
		return $this->getServiceContainer()->getService( 'TranslationQA.ReviewQueue' );
	}

	private function viewer( ?int $deny = null ): Authority {
		$authority = $this->createStub( Authority::class );
		$authority->method( 'isAllowed' )->willReturnCallback( static fn ( $right ) => $right === ReviewQueue::RIGHT );
		$authority->method( 'authorizeRead' )->willReturnCallback(
			static fn ( $action, $page ) => $action === 'read' && $page->getId() !== $deny
		);
		return $authority;
	}

	private function enableReviewer(): void {
		$permissions = $this->getServiceContainer()->getMainConfig()->get( MainConfigNames::GroupPermissions );
		$permissions['sysop'][ReviewQueue::RIGHT] = true;
		$this->overrideConfigValue( MainConfigNames::GroupPermissions, $permissions );
	}

	private function specialPage( array $params = [], bool $reviewer = true ): SpecialTranslationQA {
		$context = new RequestContext();
		$context->setRequest( new FauxRequest( $params ) );
		$context->setUser( $this->getTestUser( $reviewer ? [ 'sysop' ] : [] )->getUser() );
		$context->setTitle( SpecialPage::getTitleFor( 'TranslationQA' ) );
		$context->setLanguage( $this->getServiceContainer()->getLanguageFactory()->getLanguage( 'en' ) );
		$page = $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'TranslationQA' );
		$this->assertInstanceOf( SpecialTranslationQA::class, $page );
		$page->setContext( $context );
		return $page;
	}

	private function seed(
		array $languages = [ 'fi', 'sv' ], string $mode = 'fixture', string $groupId = 'test'
	): void {
		$this->overrideConfigValues( [
			'TranslationQAMode' => 'dry-run', 'TranslationQAReviewEnabled' => true,
			'TranslateMessageNamespaces' => [ NS_MAIN ], 'TranslateDocumentationLanguageCode' => 'qqq',
			'TranslateMessageIndex' => 'hash',
		] );
		$this->setTemporaryHook( 'PageSaveComplete', HookContainer::NOOP );
		$group = $this->createStub( MessageGroup::class );
		$group->method( 'getId' )->willReturn( $groupId );
		$group->method( 'getNamespace' )->willReturn( NS_MAIN );
		$group->method( 'getKeys' )->willReturn( [ 'Message' ] );
		$group->method( 'getSourceLanguage' )->willReturn( 'en' );
		$group->method( 'getTranslatableLanguages' )->willReturn( MessageGroup::DEFAULT_LANGUAGES );
		$group->method( 'exists' )->willReturn( true );
		MessageGroups::singleton()->overrideGroupsForTesting( [ $groupId => $group ] );
		TranslateServices::getInstance()->getMessageIndex()->rebuild();

		ConvertibleTimestamp::setFakeTime( self::NOW );
		$source = $this->editPage( 'Message/en', 'Original' )->getNewRevision();
		$this->editPage( 'Message/qqq', 'Synthetic documentation' );
		foreach ( $languages as $code ) {
			$edit = $this->editPage( "Message/$code", "Synthetic $code" )->getNewRevision();
			TranslateServices::getInstance()->getRevTagStore()->setTransver(
				$edit->getPage(), $edit->getId(), $source->getId()
			);
			$this->edits[$code] = $edit;
		}

		$db = $this->getDb();
		$scans = new ScanStore( $db );
		$this->scan = $scans->start( self::NOW, $mode );
		$services = $this->getServiceContainer();
		$scans->advance( $this->scan, $services->getService( 'TranslationQA.Discovery' ), self::NOW + 900, 900, 50 );
		$store = new RequestStore( $db );
		$builder = $services->getService( 'TranslationQA.Context' );
		foreach ( $store->ready( $this->scan, Stage::SCREENING, self::NOW + 900, 50 ) as $row ) {
			$candidate = ScanStore::candidateFromRow( $row );
			$this->contexts[$row->tqi_target_lang] = [ (int)$row->tqi_id => $builder->prepare( $candidate ) ];
		}
		$this->assertSameSize( $languages, $this->contexts );
	}

	protected function tearDown(): void {
		MessageGroups::singleton()->clearProcessCache();
		parent::tearDown();
	}

	private function record( Stage $stage, array $verdicts, string $severity = 'high' ): void {
		$items = [];
		$results = [];
		foreach ( $verdicts as $code => $verdict ) {
			$items += $this->contexts[$code];
			$results[] = (object)[
				'id' => count( $items ), 'verdict' => $verdict, 'severity' => $severity, 'reason' => 'Private reason',
			];
		}
		$response = ModelResponse::fromDecoded( count( $items ), (object)[ 'results' => $results ] );
		$this->assertTrue( ( new RequestStore( $this->getDb() ) )->record(
			$this->scan, $stage, $items, self::NOW + 901, $response
		) );
	}

	public function testDisabledAndDenied(): void {
		$this->assertNull( $this->queue()->page( $this->viewer() ) );
		$this->overrideConfigValue( 'TranslationQAReviewEnabled', true );
		$this->assertNull( $this->queue()->page( $this->viewer() ) );
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$viewer = $this->createStub( Authority::class );
		$viewer->method( 'isAllowed' )->willReturnOnConsecutiveCalls( true, false );
		$viewer->method( 'authorizeRead' )->willReturn( true );
		$this->assertTrue( $this->queue()->canReview( $viewer ) );
		$this->assertNull( $this->queue()->page( $viewer ) );
		$this->assertNull( $this->queue()->page( $this->getTestUser()->getUser() ) );
	}

	public function testDryRunDecisionsAreNeverListed(): void {
		$this->seed( [ 'fi' ], 'dry-run' );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$result = $this->queue()->page( $this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION );
		$this->assertSame( [ 'items' => [], 'next' => null ], $result );
	}

	public function testRestrictedRequestStaysHiddenWithPublicPages(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$this->record( Stage::CONFIRMATION, [ 'fi' => 'syntax' ] );
		$this->getDb()->newUpdateQueryBuilder()->update( 'tqa_request' )
			->set( [ 'tqr_restricted' => $this->getDb()->timestamp( self::NOW ) ] )
			->where( [ 'tqr_stage' => 'screening' ] )->caller( __METHOD__ )->execute();
		$this->assertSame( [], $this->queue()->page( $this->viewer() )['items'] );
	}

	public function testCurrentFindingsAndFilters(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax', 'sv' => 'source' ] );
		$queue = $this->queue();
		$viewer = $this->viewer();
		$this->assertSame( [], $queue->page( $viewer )['items'] );
		$pending = $queue->page( $viewer, DecisionDisposition::NEEDS_CONFIRMATION )['items'];
		$this->assertCount( 1, $pending );
		$this->assertNull( $pending[0]->confirmation );
		$sources = $queue->page( $viewer, DecisionDisposition::SOURCE_ISSUE );
		$this->assertSame( 'sv', $sources['items'][0]->candidate->language );
		$this->record( Stage::CONFIRMATION, [ 'fi' => 'meaning' ] );
		$result = $queue->page( $viewer, language: 'fi', group: 'test' );
		$this->assertNull( $result['next'] );
		$this->assertCount( 1, $result['items'] );
		$item = $result['items'][0];
		$this->assertSame( 'Message/fi', $item->page->getDBkey() );
		$this->assertSame( Verdict::SYNTAX, $item->screening );
		$this->assertSame( Verdict::MEANING, $item->confirmation );
		$this->assertStringNotContainsString( 'Private reason', json_encode( $result ) );
		$this->assertSame( [], $queue->page( $viewer, language: 'sv' )['items'] );
		$this->assertSame( [], $queue->page( $viewer, group: 'wrong' )['items'] );
		$this->assertSame( [], $queue->page( $viewer, before: $item->id )['items'] );
		$this->expectException( InvalidArgumentException::class );
		$queue->page( $viewer, DecisionDisposition::ACCEPTED );
	}

	public function testNeighbourAccessAndSuppressionAcrossStages(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax', 'sv' => 'meaning' ] );
		$this->record( Stage::CONFIRMATION, [ 'fi' => 'syntax' ] );
		$queue = $this->queue();
		$this->assertSame( [], $queue->page( $this->viewer( $this->edits['sv']->getPageId() ) )['items'] );
		$this->assertCount( 1, $queue->page( $this->viewer() )['items'] );
		$this->getDb()->newUpdateQueryBuilder()->update( 'revision' )
			->set( [ 'rev_deleted' => RevisionRecord::DELETED_USER | RevisionRecord::DELETED_RESTRICTED ] )
			->where( [ 'rev_id' => $this->edits['sv']->getId() ] )->caller( __METHOD__ )->execute();
		$this->assertSame( [], $queue->page( $this->viewer() )['items'] );
	}

	/** @dataProvider provideChangedPages */
	public function testFreshness( string $code ): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ], 'low' );
		$read = fn () => $this->queue()->page( $this->viewer(), DecisionDisposition::LOW_ISSUE )['items'];
		$this->assertCount( 1, $read() );
		$this->editPage( "Message/$code", 'Changed' );
		$this->assertSame( [], $read() );
	}

	public static function provideChangedPages(): array {
		return [ [ 'en' ], [ 'fi' ], [ 'qqq' ] ];
	}

	public function testDeletedConfirmationNeighbour(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$this->record( Stage::SCREENING, [ 'sv' => 'meaning' ] );
		$this->record( Stage::CONFIRMATION, [ 'fi' => 'syntax', 'sv' => 'meaning' ] );
		$this->deletePage( 'Message/sv' );
		$this->assertSame( [], $this->queue()->page( $this->viewer() )['items'] );
	}

	public function testPaginationSkipsStaleRowsWithoutLosingCursor(): void {
		$languages = [ 'fi', 'sv', 'de', 'fr', 'es', 'it', 'pt', 'pl', 'nl', 'et', 'lv' ];
		$this->seed( $languages );
		foreach ( $languages as $code ) {
			$this->record( Stage::SCREENING, [ $code => 'syntax' ] );
		}
		$this->editPage( 'Message/lv', 'Updated' );
		$first = $this->queue()->page( $this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION );
		$this->assertCount( 9, $first['items'] );
		$last = $this->queue()->page(
			$this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION, before: $first['next']
		);
		$this->assertCount( 1, $last['items'] );
		$this->assertSame( 'fi', $last['items'][0]->candidate->language );
		$this->assertNull( $last['next'] );
	}

	public function testSpecialPageDisabled(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$this->overrideConfigValue( 'TranslationQAReviewEnabled', false );
		$page = $this->specialPage();
		$this->assertFalse( $page->isListed() );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'review queue is unavailable', $html );
		$this->assertStringNotContainsString( '<table', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'Message/fi', $html );
	}

	public function testSpecialPageDenied(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$page = $this->specialPage( [ 'state' => 'needs-confirmation' ], false );
		$this->assertFalse( $page->isListed() );
		try {
			$page->execute( null );
			$this->fail( 'Expected a permission error' );
		} catch ( PermissionsError ) {
			$page->getOutput()->considerCacheSettingsFinal();
			$this->assertFalse( $page->getOutput()->couldBePublicCached() );
		}
		$html = $page->getOutput()->getHTML();
		$this->assertStringNotContainsString( 'Message/fi', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}

	public function testSpecialPageFiltersAndEscaping(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi', 'sv', 'de', 'fr' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$this->record( Stage::SCREENING, [ 'sv' => 'source' ] );
		$this->record( Stage::SCREENING, [ 'de' => 'omission' ], 'low' );
		$this->record( Stage::SCREENING, [ 'fr' => 'language' ] );
		$this->record( Stage::CONFIRMATION, [ 'fi' => 'meaning' ] );
		$page = $this->specialPage();
		$page->execute( null );
		$this->assertStringContainsString( 'Message/fi', $page->getOutput()->getHTML() );
		$page = $this->specialPage( [ 'language' => 'fi', 'group' => 'test' ] );
		$this->assertTrue( $page->isListed() );
		$page->execute( null );
		$page->getOutput()->considerCacheSettingsFinal();
		$this->assertFalse( $page->getOutput()->couldBePublicCached() );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'synthetic, unverified suggestions', $html );
		$this->assertStringContainsString( 'Message/fi', $html );
		$this->assertStringNotContainsString( 'Message/sv', $html );
		$this->assertStringContainsString( 'Syntax', $html );
		$this->assertStringContainsString( 'Meaning', $html );
		$this->assertStringContainsString( 'Verdicts differ', $html );
		$this->assertStringNotContainsString( 'Private reason', $html );
		$this->assertStringNotContainsString( 'Synthetic fi', $html );

		$page = $this->specialPage( [ 'state' => 'source-issue', 'language' => 'sv' ] );
		$page->execute( null );
		$this->assertStringContainsString( 'Message/sv', $page->getOutput()->getHTML() );
		$this->assertStringContainsString( 'Confirmation has not run', $page->getOutput()->getHTML() );

		foreach ( [ 'low-issue' => 'de', 'needs-confirmation' => 'fr' ] as $state => $code ) {
			$page = $this->specialPage( [ 'state' => $state ] );
			$page->execute( null );
			$this->assertStringContainsString( "Message/$code", $page->getOutput()->getHTML() );
			$this->assertStringContainsString( 'Confirmation has not run', $page->getOutput()->getHTML() );
		}

		$unsafe = '<script>alert("x")</script>';
		$page = $this->specialPage( [ 'group' => $unsafe ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringNotContainsString( $unsafe, $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringNotContainsString( 'Message/fi', $html );
	}

	public function testSpecialPageInvalidFiltersDoNotBroaden(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$this->record( Stage::CONFIRMATION, [ 'fi' => 'syntax' ] );
		foreach ( [
			[ 'state' => 'accepted' ],
			[ 'state' => [ 'candidate' ] ],
			[ 'language' => [ 'fi' ] ],
			[ 'language' => str_repeat( 'x', 21 ) ],
			[ 'group' => [ 'test' ] ],
			[ 'group' => str_repeat( 'x', 513 ) ],
			[ 'before' => [ '1' ] ],
			[ 'before' => '0' ],
			[ 'before' => '-1' ],
			[ 'before' => '99999999999999999999' ],
		] as $params ) {
			$page = $this->specialPage( $params );
			$page->execute( null );
			$html = $page->getOutput()->getHTML();
			$this->assertStringContainsString( 'filters or page link are invalid', $html );
			$this->assertStringNotContainsString( 'Message/fi', $html );
			$this->assertStringNotContainsString( '<table', $html );
		}
	}

	public function testSpecialPageEscapesStoredGroup(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ], 'fixture', 'unsafe<script>' );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$page = $this->specialPage( [ 'state' => 'needs-confirmation' ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'Message/fi', $html );
		$this->assertStringContainsString( 'unsafe&lt;script', $html );
		$this->assertStringNotContainsString( 'unsafe<script>', $html );
	}

	public function testSpecialPageEmptySliceWithOlderResults(): void {
		$this->enableReviewer();
		$languages = [ 'fi', 'sv', 'de', 'fr', 'es', 'it', 'pt', 'pl', 'nl', 'et', 'lv' ];
		$this->seed( $languages );
		foreach ( $languages as $code ) {
			$this->record( Stage::SCREENING, [ $code => 'syntax' ] );
		}
		foreach ( array_slice( $languages, 1 ) as $code ) {
			$this->editPage( "Message/$code", 'Updated' );
		}
		$params = [ 'state' => 'needs-confirmation', 'group' => 'test' ];
		$page = $this->specialPage( $params );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'Older results may still be available', $html );
		$this->assertStringContainsString( 'Older results', $html );
		$this->assertStringContainsString( 'group=test', $html );
		$result = $this->queue()->page(
			$page->getAuthority(), DecisionDisposition::NEEDS_CONFIRMATION, group: 'test'
		);
		$this->assertNotNull( $result );
		$this->assertNotNull( $result['next'] );
		$this->assertStringContainsString( 'before=' . $result['next'], $html );
		$page = $this->specialPage( $params + [ 'before' => (string)$result['next'] ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'Message/fi', $html );
		$this->assertStringContainsString( 'Newest results', $html );
		$this->assertStringNotContainsString( 'Older results</a>', $html );
		$this->assertSame( 1, preg_match( '/href="([^"]*)"[^>]*>Newest results<\/a>/', $html, $match ) );
		$this->assertStringNotContainsString( 'before=', $match[1] );
		$this->assertStringContainsString( 'group=test', $match[1] );
		$this->assertStringNotContainsString( 'name="before"', $html );
	}

	public function testSpecialPageErrorsAreGeneric(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$reader = $this->createStub( RevisionDiscovery::class );
		$reader->method( 'recheck' )->willThrowException( new RuntimeException( 'Private error' ) );
		$this->setService( 'TranslationQA.Discovery', $reader );
		$page = $this->specialPage( [ 'state' => 'needs-confirmation' ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'review queue could not be loaded', $html );
		$this->assertStringNotContainsString( 'Private error', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}
}
