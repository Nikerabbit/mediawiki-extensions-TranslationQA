<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use InvalidArgumentException;
use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroups;
use MediaWiki\Extension\Translate\MessageGroups\MessageGroup;
use MediaWiki\Extension\Translate\Services as TranslateServices;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWiki\Extension\TranslationQA\Review\ReviewQueue;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionRecord;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Review\ReviewQueue
 * @covers \MediaWiki\Extension\TranslationQA\Review\ReviewItem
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

	private function seed( array $languages = [ 'fi', 'sv' ], string $mode = 'fixture' ): void {
		$this->overrideConfigValues( [
			'TranslationQAMode' => 'dry-run', 'TranslationQAReviewEnabled' => true,
			'TranslateMessageNamespaces' => [ NS_MAIN ], 'TranslateDocumentationLanguageCode' => 'qqq',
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
}
