<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroups;
use MediaWiki\Extension\Translate\MessageGroups\MessageGroup;
use MediaWiki\Extension\Translate\MessageLoading\MessageCollection;
use MediaWiki\Extension\Translate\MessageLoading\MessageDefinitions;
use MediaWiki\Extension\Translate\Services as TranslateServices;
use MediaWiki\Extension\Translate\SystemUsers\FuzzyBot;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse;
use MediaWiki\Extension\TranslationQA\Review\HumanReviewVerdict;
use MediaWiki\Extension\TranslationQA\Review\OutdateService;
use MediaWiki\Extension\TranslationQA\Review\OutdateStatus;
use MediaWiki\Extension\TranslationQA\Review\ReviewQueue;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\User\UserIdentity;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Review\OutdateService
 * @covers \MediaWiki\Extension\TranslationQA\Review\OutdateResult
 * @covers \MediaWiki\Extension\TranslationQA\Review\OutdateStatus
 * @group Database
 */
class OutdateServiceTest extends MediaWikiIntegrationTestCase {
	private const NOW = 1767225600;

	private int $scan;
	private int $item;
	private int $revision;
	private array $contexts = [];

	private function reviewer( ?UserIdentity $user = null ): Authority {
		$authority = $this->createStub( Authority::class );
		$authority->method( 'isAllowed' )->willReturnCallback(
			static fn ( string $right ) => in_array(
				$right, [ ReviewQueue::RIGHT, 'translate-manage' ], true
			)
		);
		$authority->method( 'getUser' )->willReturn( $user ?? $this->getTestUser()->getUser() );
		$authority->method( 'authorizeRead' )->willReturn( true );
		$authority->method( 'authorizeWrite' )->willReturn( true );
		$authority->method( 'definitelyCan' )->willReturn( true );
		return $authority;
	}

	private function seed(): void {
		$this->overrideConfigValues( [
			'TranslationQAMode' => 'live',
			'TranslationQAScreeningModel' => 'test/model',
			'TranslationQAReviewEnabled' => true,
			'TranslateMessageNamespaces' => [ NS_MAIN ],
			'TranslateDocumentationLanguageCode' => 'qqq',
			'TranslateMessageIndex' => 'hash',
		] );
		$group = $this->createStub( MessageGroup::class );
		$group->method( 'getId' )->willReturn( 'synthetic' );
		$group->method( 'getNamespace' )->willReturn( NS_MAIN );
		$group->method( 'getKeys' )->willReturn( [ 'Message' ] );
		$group->method( 'getSourceLanguage' )->willReturn( 'en' );
		$group->method( 'getTranslatableLanguages' )->willReturn( MessageGroup::DEFAULT_LANGUAGES );
		$group->method( 'initCollection' )->willReturnCallback( static fn ( $code ) =>
			MessageCollection::newFromDefinitions( new MessageDefinitions( [ 'Message' => 'Source' ], NS_MAIN ), $code )
		);
		$group->method( 'exists' )->willReturn( true );
		MessageGroups::singleton()->overrideGroupsForTesting( [ 'synthetic' => $group ] );
		TranslateServices::getInstance()->getMessageIndex()->rebuild();

		ConvertibleTimestamp::setFakeTime( self::NOW );
		$source = $this->editPage( 'Message/en', 'Original' )->getNewRevision();
		$this->editPage( 'Message/qqq', 'Synthetic documentation' );
		$translation = $this->editPage( 'Message/fi', 'Synthetic translation' )->getNewRevision();
		$this->revision = $translation->getId();
		TranslateServices::getInstance()->getRevTagStore()->setTransver(
			$translation->getPage(), $translation->getId(), $source->getId()
		);

		$db = $this->getDb();
		$this->scan = ( new ScanStore( $db ) )->start( self::NOW, 'live' );
		$services = $this->getServiceContainer();
		( new ScanStore( $db ) )->advance(
			$this->scan, $services->getService( 'TranslationQA.Discovery' ), self::NOW + 900, 900, 10
		);
		$store = new RequestStore( $db );
		$builder = $services->getService( 'TranslationQA.Context' );
		foreach ( $store->ready( $this->scan, Stage::SCREENING, self::NOW + 900, 10 ) as $row ) {
			$this->item = (int)$row->tqi_id;
			$this->contexts = [ $this->item => $builder->prepare( ScanStore::candidateFromRow( $row ) ) ];
		}
	}

	private function recordFinding(): void {
		$response = ModelResponse::fromDecoded( 1, (object)[
			'results' => [ (object)[
				'id' => 1, 'verdict' => 'syntax', 'severity' => 'high', 'reason' => 'Synthetic reason',
			] ],
		] );
		$store = new RequestStore( $this->getDb() );
		$this->assertTrue( $store->record(
			$this->scan, Stage::SCREENING, $this->contexts, self::NOW + 901, $response
		) );
		$this->assertTrue( $store->record(
			$this->scan, Stage::CONFIRMATION, $this->contexts, self::NOW + 902, $response
		) );
	}

	private function service(): OutdateService {
		return $this->getServiceContainer()->getService( 'TranslationQA.Outdate' );
	}

	protected function tearDown(): void {
		MessageGroups::singleton()->clearProcessCache();
		parent::tearDown();
	}

	public function testMarksExactRevisionWithFuzzyBotAndCompletesAction(): void {
		$this->seed();
		$this->recordFinding();
		$reviewer = $this->reviewer();
		$queue = $this->getServiceContainer()->getService( 'TranslationQA.ReviewQueue' );
		$this->assertTrue( $queue->assess( $reviewer, $this->item, HumanReviewVerdict::CORRECT ) );

		$result = $this->service()->mark( $reviewer, $this->item, $this->revision, self::NOW + 3 );

		$this->assertSame( OutdateStatus::SUCCESS, $result->status );
		$this->assertNotNull( $result->successorRevision );
		$successor = $this->getServiceContainer()->getRevisionLookup()->getRevisionById( $result->successorRevision );
		$this->assertNotNull( $successor );
		$this->assertTrue( $successor->getUser( RevisionRecord::FOR_PUBLIC )->equals( FuzzyBot::getUser() ) );
		$this->assertSame(
			TRANSLATE_FUZZY . 'Synthetic translation',
			$successor->getContent( SlotRecord::MAIN )->getText()
		);
		$this->assertTrue(
			TranslateServices::getInstance()->getRevTagStore()->isRevIdFuzzy(
				$successor->getPageId(), $successor->getId()
			)
		);
		$action = $this->getDb()->newSelectQueryBuilder()->select( [
			'tqa_state', 'tqa_original_revision', 'tqa_successor_revision',
		] )->from( 'tqa_action' )->where( [ 'tqa_item' => $this->item ] )
			->caller( __METHOD__ )->fetchRow();
		$this->assertSame( 'active', $action->tqa_state );
		$this->assertSame( $this->revision, (int)$action->tqa_original_revision );
		$this->assertSame( $result->successorRevision, (int)$action->tqa_successor_revision );
	}

	public function testDoesNotOutdateWithoutActionableAssessment(): void {
		$this->seed();
		$this->recordFinding();
		$reviewer = $this->reviewer();
		$queue = $this->getServiceContainer()->getService( 'TranslationQA.ReviewQueue' );
		$this->assertTrue( $queue->assess( $reviewer, $this->item, HumanReviewVerdict::UNSURE ) );

		$result = $this->service()->mark( $reviewer, $this->item, $this->revision, self::NOW + 3 );

		$this->assertSame( OutdateStatus::UNAVAILABLE, $result->status );
		$this->assertSame(
			0,
			(int)$this->getDb()->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( 'tqa_action' )
				->where( [ 'tqa_item' => $this->item ] )->caller( __METHOD__ )->fetchField()
		);
	}

	public function testCompletesWhenFuzzyTagIsDeferred(): void {
		$this->seed();
		$this->recordFinding();
		$reviewer = $this->reviewer();
		$queue = $this->getServiceContainer()->getService( 'TranslationQA.ReviewQueue' );
		$this->assertTrue( $queue->assess( $reviewer, $this->item, HumanReviewVerdict::CORRECT ) );

		$scope = DeferredUpdates::preventOpportunisticUpdates();
		$result = $this->service()->mark( $reviewer, $this->item, $this->revision, self::NOW + 3 );
		unset( $scope );

		$this->assertSame( OutdateStatus::SUCCESS, $result->status );
		$this->assertNotNull( $result->successorRevision );
		DeferredUpdates::doUpdates();
		$this->assertTrue(
			TranslateServices::getInstance()->getRevTagStore()->isRevIdFuzzy(
				$this->getServiceContainer()->getRevisionLookup()
					->getRevisionById( $result->successorRevision )->getPageId(), $result->successorRevision
			)
		);
	}

	public function testRejectsReplacementBeforeClaim(): void {
		$this->seed();
		$this->recordFinding();
		$reviewer = $this->reviewer();
		$queue = $this->getServiceContainer()->getService( 'TranslationQA.ReviewQueue' );
		$this->assertTrue( $queue->assess( $reviewer, $this->item, HumanReviewVerdict::CORRECT ) );
		$this->editPage( 'Message/fi', 'Concurrent replacement' );

		$result = $this->service()->mark( $reviewer, $this->item, $this->revision, self::NOW + 3 );

		$this->assertSame( OutdateStatus::UNAVAILABLE, $result->status );
		$this->assertSame( 0, (int)$this->getDb()->newSelectQueryBuilder()->select( 'COUNT(*)' )
			->from( 'tqa_action' )->where( [ 'tqa_item' => $this->item ] )
			->caller( __METHOD__ )->fetchField() );
	}
}
