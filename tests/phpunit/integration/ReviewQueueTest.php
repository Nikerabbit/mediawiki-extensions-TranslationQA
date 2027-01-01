<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use InvalidArgumentException;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiQueryTokens;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroups;
use MediaWiki\Extension\Translate\MessageGroups\MessageGroup;
use MediaWiki\Extension\Translate\Services as TranslateServices;
use MediaWiki\Extension\Translate\SystemUsers\FuzzyBot;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWiki\Extension\TranslationQA\Review\FollowUpFilter;
use MediaWiki\Extension\TranslationQA\Review\HumanReviewFilter;
use MediaWiki\Extension\TranslationQA\Review\HumanReviewVerdict;
use MediaWiki\Extension\TranslationQA\Review\ReviewActionType;
use MediaWiki\Extension\TranslationQA\Review\ReviewNotificationService;
use MediaWiki\Extension\TranslationQA\Review\ReviewQueue;
use MediaWiki\Extension\TranslationQA\Scheduling\LiveWorker;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Extension\TranslationQA\Special\SpecialTranslationQA;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanReport;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\Html\Html;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Notification\AgentAware;
use MediaWiki\Notification\NotificationService;
use MediaWiki\Notification\TitleAware;
use MediaWiki\Permissions\Authority;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use MediaWikiIntegrationTestCase;
use RuntimeException;
use Wikimedia\Http\MultiHttpClient;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Review\ReviewQueue
 * @covers \MediaWiki\Extension\TranslationQA\Review\ReviewItem
 * @covers \MediaWiki\Extension\TranslationQA\Review\ReviewDetail
 * @covers \MediaWiki\Extension\TranslationQA\Review\ReviewStage
 * @covers \MediaWiki\Extension\TranslationQA\Special\SpecialTranslationQA
 * @covers \MediaWiki\Extension\TranslationQA\Api\ApiAssess
 * @group Database
 */
class ReviewQueueTest extends MediaWikiIntegrationTestCase {
	private const NOW = 1767225600;
	private const MANY_LANGUAGES = [
		'fi', 'sv', 'de', 'fr', 'es', 'it', 'pt', 'pl', 'nl', 'et', 'lv', 'ro', 'uk',
		'cs', 'da', 'el', 'hu', 'ja', 'ko', 'ar', 'he', 'id', 'ms', 'no', 'ru', 'tr', 'zh',
		'fa', 'vi',
	];
	private int $scan;
	private array $contexts = [];
	private array $edits = [];

	private function queue(): ReviewQueue {
		return $this->getServiceContainer()->getService( 'TranslationQA.ReviewQueue' );
	}

	private function viewer( ?int $deny = null, ?UserIdentity $user = null ): Authority {
		$authority = $this->createStub( Authority::class );
		$authority->method( 'isAllowed' )->willReturnCallback( static fn ( $right ) => $right === ReviewQueue::RIGHT );
		$authority->method( 'getUser' )->willReturn( $user ?? $this->getTestUser()->getUser() );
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
		array $languages = [ 'fi', 'sv' ], string $mode = 'fixture', string $groupId = 'test', array $options = []
	): void {
		$this->overrideConfigValues( [
			'TranslationQAMode' => $mode === 'live' ? 'live' : 'dry-run',
			'TranslationQAScreeningModel' => 'test/model',
			'TranslationQAReviewEnabled' => true, 'TranslationQABatchSize' => 2,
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
		$source = $this->editPage( 'Message/en', $options['source'] ?? 'Original' )->getNewRevision();
		$documentation = array_key_exists( 'documentation', $options )
			? $options['documentation'] : 'Synthetic documentation';
		if ( $documentation !== null ) {
			$this->editPage( 'Message/qqq', $documentation );
		}
		foreach ( $languages as $code ) {
			if ( $options['parent'] ?? false ) {
				$this->editPage( "Message/$code", 'Earlier synthetic translation' );
			}
			$edit = $this->editPage(
				"Message/$code", $options['translations'][$code] ?? "Synthetic $code",
				performer: $options['authors'][$code] ?? null
			)->getNewRevision();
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

	private function record(
		Stage $stage, array $verdicts, string $severity = 'high', string $reason = 'Private reason'
	): void {
		$items = [];
		$results = [];
		foreach ( $verdicts as $code => $verdict ) {
			$items += $this->contexts[$code];
			$results[] = (object)[
				'id' => count( $items ), 'verdict' => $verdict, 'severity' => $severity, 'reason' => $reason,
			];
		}
		$response = ModelResponse::fromDecoded( count( $items ), (object)[ 'results' => $results ] );
		$this->assertTrue( ( new RequestStore( $this->getDb() ) )->record(
			$this->scan, $stage, $items, self::NOW + 901, $response
		) );
	}

	private function translatorNotice( User $user, int $revision ): ?array {
		$module = 'translationqa-translator-finding';
		$context = new RequestContext();
		$context->setUser( $user );
		$context->setRequest( new FauxRequest( [
			'action' => $module, 'title' => 'Message/fi', 'revision' => (string)$revision,
		] ) );
		$api = new ApiMain( $context, true, true );
		$api->execute();
		$this->assertSame( 'private', $api->getCacheMode() );
		return $api->getResult()->getResultData()[$module]['finding'] ?? null;
	}

	public function testHistoricalReviewAndAuthorOnlyNotification(): void {
		$author = $this->getTestUser()->getUser();
		$this->seed( [ 'fi' ], 'live', options: [ 'authors' => [ 'fi' => $author ] ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$rev = $this->edits['fi'];
		$reviewer = $this->viewer();
		$this->assertTrue( $this->queue()->assess( $reviewer, $id, HumanReviewVerdict::UNSURE, 42, true ) );
		$read = fn () => $this->getDb()->newSelectQueryBuilder()->select( '*' )->from( 'tqa_human_review' )
			->where( [ 'tqh_item' => $id ] )->caller( __METHOD__ )->fetchRow();
		$before = $read();
		$actions = $this->getServiceContainer()->getService( 'TranslationQA.ActionStore' );
		$service = $this->getServiceContainer()->getService( 'TranslationQA.TranslatorEligibility' );
		$find = static fn ( $user ) => $service->find( $user, $rev->getPageId(), $rev->getId() );
		$this->assertNull( $find( $author ) );
		$type = ReviewActionType::NOTIFY;
		$this->assertTrue( $actions->claim( $id, 7, $type, $rev->getId(), self::NOW ) );
		$this->assertNull( $find( $author ) );
		$this->assertTrue( $actions->complete( $id, 7, $type, self::NOW + 2 ) );
		$this->assertSame( 'Private reason', $find( $author )?->explanation );
		$this->assertSame(
			[ 'category' => 'syntax', 'explanation' => 'Private reason' ],
			$this->translatorNotice( $author, $rev->getId() )
		);
		$this->assertNull( $this->translatorNotice( $this->getTestSysop()->getUser(), $rev->getId() ) );
		$this->assertNull( $find( $this->getTestSysop()->getUser() ) );
		$this->assertFalse( $actions->claim( $id, 8, $type, $rev->getId(), self::NOW + 3 ) );
		$this->assertEquals( $before, $read() );
		$this->editPage( 'Message/en', 'Changed source' );
		$this->assertNull( $find( $author ) );
	}

	public static function provideEvidenceChanges(): array {
		return [
			[ 'later edit' ], [ 'neighbour' ], [ 'fingerprint' ], [ 'restricted' ],
			[ 'purged' ], [ 'documentation' ], [ 'suppressed' ], [ 'withdrawn' ],
		];
	}

	/** @dataProvider provideEvidenceChanges */
	public function testOnlyExactRecordedFuzzySuccessorSharesFinding( string $change ): void {
		$this->seed( [ 'fi', 'sv' ], 'live' );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax', 'sv' => 'meaning' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$rev = $this->edits['fi'];
		$actions = $this->getServiceContainer()->getService( 'TranslationQA.ActionStore' );
		$service = $this->getServiceContainer()->getService( 'TranslationQA.TranslatorEligibility' );
		$user = $this->getTestSysop()->getUser();
		$type = ReviewActionType::OUTDATE;
		$this->assertTrue( $actions->claim( $id, 7, $type, $rev->getId(), self::NOW ) );
		$this->assertNull( $service->find( $user, $rev->getPageId(), $rev->getId() ) );
		$next = $this->editPage(
			'Message/fi', TRANSLATE_FUZZY . 'Synthetic fi', performer: FuzzyBot::getUser()
		)->getNewRevision()->getId();
		$find = static fn () => $service->find( $user, $rev->getPageId(), $next );
		$this->assertNull( $find() );
		$this->assertTrue( $actions->complete( $id, 7, $type, self::NOW + 2, $next ) );
		$this->assertSame( Verdict::SYNTAX, $find()?->category );
		$this->assertNull( $this->queue()->detail( $this->viewer(), $id ) );
		$this->assertNotNull( $this->queue()->historyDetail( $this->viewer(), $id ) );
		$this->assertCount( 1, $this->queue()->page(
			$this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION,
			assessment: HumanReviewFilter::ALL, followup: FollowUpFilter::OUTDATE
		)['items'] );
		$db = $this->getDb();
		match ( $change ) {
			'later edit' => $this->editPage( 'Message/fi', 'New translation' ),
			'neighbour' => $this->editPage( 'Message/sv', 'New translation' ),
			'documentation' => $this->editPage( 'Message/qqq', 'New docs' ),
			'fingerprint' => $db->newUpdateQueryBuilder()->update( 'tqa_member' )
				->set( [ 'tqm_fingerprint' => 'v1:changed' ] )->where( [ 'tqm_item' => $id ] )
				->caller( __METHOD__ )->execute(),
			'restricted' => $db->newUpdateQueryBuilder()->update( 'tqa_request' )
				->set( [ 'tqr_restricted' => $db->timestamp( self::NOW ) ] )->where( [ 'tqr_scan' => $this->scan ] )
				->caller( __METHOD__ )->execute(),
			'purged' => $db->newUpdateQueryBuilder()->update( 'tqa_decision' )
				->set( [ 'tqd_reason' => null, 'tqd_reason_purged' => $db->timestamp( self::NOW ) ] )
				->where( [ 'tqd_verdict' => 'syntax' ] )->caller( __METHOD__ )->execute(),
			'suppressed' => $db->newUpdateQueryBuilder()->update( 'revision' )
				->set( [ 'rev_deleted' => 15 ] )->where( [ 'rev_id' => $rev->getId() ] )
				->caller( __METHOD__ )->execute(),
			'withdrawn' => $actions->withdraw( $id, 7, self::NOW + 3 ),
		};
		if ( in_array( $change, [ 'neighbour', 'restricted' ], true ) ) {
			$this->assertSame( Verdict::SYNTAX, $find()?->category );
		} else {
			$this->assertNull( $find() );
		}
	}

	public function testEditorFollowUpReusesAssessmentAndRejectsStaleTabs(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ], 'live' );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$user = $this->getTestSysop()->getUser();
		$this->assertTrue( $this->queue()->assess( $user, $id, HumanReviewVerdict::CORRECT, 19, true ) );
		$read = fn () => $this->getDb()->newSelectQueryBuilder()->select( '*' )->from( 'tqa_human_review' )
			->where( [ 'tqh_item' => $id ] )->caller( __METHOD__ )->fetchRow();
		$before = $read();
		$this->assertSame( $before->tqh_timestamp, $this->queue()->detail( $user, $id )->humanReviewTimestamp );
		$params = [ 'item' => (string)$id, 'verdict' => 'correct', 'followup' => 'edit' ];
		$this->assertAssessmentFailure( $this->assessmentApi( $params, $user ) );
		$this->assertAssessmentFailure( $this->assessmentApi( $params + [ 'expected' => 'none' ], $user ) );
		$api = $this->assessmentApi( $params + [ 'expected' => 'correct' ], $user );
		$api->execute();
		$result = $api->getResult()->getResultData()['translationqa-assess'];
		$this->assertTrue( $result['assessmentSaved'] );
		$this->assertSame( 'open', $result['status'] );
		$this->assertStringContainsString( 'showMessage=Message', $result['editorUrl'] );
		$this->assertStringContainsString( 'language=fi', $result['editorUrl'] );
		$this->assertEquals( $before, $read() );
		$actions = $this->getServiceContainer()->getService( 'TranslationQA.ActionStore' );
		$this->assertSame( [], $actions->history( $id ) );
	}

	public function testPendingAndWithdrawnFollowUpHistory(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ], 'live' );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$viewer = $this->viewer();
		$queue = $this->queue();
		$this->assertTrue( $queue->assess( $viewer, $id, HumanReviewVerdict::UNSURE ) );
		$services = $this->getServiceContainer();
		$actor = $services->getActorStore()->findActorId( $viewer->getUser(), $this->getDb() );
		$actions = $services->getService( 'TranslationQA.ActionStore' );
		$type = ReviewActionType::NOTIFY;
		$revision = $this->edits['fi']->getId();
		$this->assertFalse( $actions->claim( $id, $actor, $type, $revision, self::NOW, HumanReviewVerdict::MINOR ) );
		$this->assertTrue( $actions->claim( $id, $actor, $type, $revision, self::NOW, HumanReviewVerdict::UNSURE ) );
		$this->assertFalse( $queue->assess( $viewer, $id, HumanReviewVerdict::INCORRECT ) );
		$this->assertFalse( $actions->withdraw( $id, $actor, self::NOW ) );
		$state = DecisionDisposition::NEEDS_CONFIRMATION;
		$items = static fn ( $filter ) => $queue->page(
			$viewer, $state, assessment: HumanReviewFilter::REVIEWED, followup: $filter
		)['items'];
		$this->assertCount( 1, $items( FollowUpFilter::NONE ) );
		$this->assertTrue( $actions->complete( $id, $actor, $type, self::NOW + 1 ) );
		$this->assertCount( 0, $items( FollowUpFilter::NONE ) );
		$this->assertCount( 1, $items( FollowUpFilter::NOTIFY ) );
		$this->assertTrue( $queue->assess( $viewer, $id, HumanReviewVerdict::INCORRECT ) );
		$this->assertSame( 'withdrawn', $actions->history( $id )['notify']->tqa_state );
		$this->assertCount( 1, $items( FollowUpFilter::NOTIFY ) );
		$this->assertSame( [], $actions->activeForItem( $id ) );
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'Follow-up history', $html );
		$this->assertStringContainsString( 'Notification requested', $html );
		$this->assertStringContainsString( 'withdrawn', $html );
		$this->assertStringNotContainsString( 'tqa_actor', $html );
	}

	public function testNotificationUsesOriginalAuthorAndMinimalPayloadOnce(): void {
		$this->setMwGlobals( 'wgEchoNotifications', [ ReviewNotificationService::NOTIFICATION_TYPE => [] ] );
		$author = $this->getTestUser()->getUser();
		$this->seed( [ 'fi' ], 'live', options: [ 'authors' => [ 'fi' => $author ] ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$viewer = $this->viewer( user: $this->getTestSysop()->getUser() );
		$this->assertTrue( $this->queue()->assess( $viewer, $id, HumanReviewVerdict::UNSURE ) );
		$services = $this->getServiceContainer();
		$actions = $services->getService( 'TranslationQA.ActionStore' );
		$notifications = $this->createMock( NotificationService::class );
		$sent = [];
		$notifications->expects( $this->once() )->method( 'notify' )->willReturnCallback(
			function ( $notification, $recipients ) use ( &$sent ) {
				$this->assertNotInstanceOf( AgentAware::class, $notification );
				$this->assertInstanceOf( TitleAware::class, $notification );
				$this->assertSame( $this->edits['fi']->getPageId(), $notification->getTitle()->getId() );
				$sent = [ $notification->getProperties(), $recipients->getRecipients() ];
			}
		);
		$service = new ReviewNotificationService(
			$notifications, true, $this->queue(), $actions,
			$services->getActorStore(), $services->getConnectionProvider()
		);
		$detail = $this->queue()->detail( $viewer, $id );
		$this->assertSame( 'accepted', $service->notify( $viewer, $detail )->value );
		$this->assertSame( 'claimed', $service->notify( $viewer, $detail )->value );
		$this->assertSame( [ 'item', 'revision', 'group', 'language', 'message', 'category' ], array_keys( $sent[0] ) );
		$this->assertSame( $this->edits['fi']->getId(), $sent[0]['revision'] );
		$actor = $services->getActorStore()->findActorId( $viewer->getUser(), $this->getDb() );
		$this->assertSame( $actor, (int)$actions->activeForItem( $id )[0]->tqa_actor );
		$this->assertCount( 1, $sent[1] );
		$this->assertTrue( $author->equals( $sent[1][0] ) );
	}

	public function testOptionalEchoAssessmentApiForOwnTranslation(): void {
		$this->enableReviewer();
		$author = $this->getTestUser( [ 'sysop' ] )->getUser();
		$this->seed( [ 'fi' ], 'live', options: [ 'authors' => [ 'fi' => $author ] ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'meaning' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$reviewer = $author;
		$params = [ 'item' => (string)$id, 'verdict' => 'unsure', 'expected' => 'none', 'followup' => 'notify' ];
		$api = $this->assessmentApi( $params, $reviewer );
		$actions = $this->getServiceContainer()->getService( 'TranslationQA.ActionStore' );
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'data-followup-choice="edit"', $html );
		$this->assertStringNotContainsString( 'data-followup-choice="outdate"', $html );
		if ( !\MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded( 'Echo' ) ) {
			$this->assertStringNotContainsString( 'data-followup-choice="notify"', $html );
			$this->assertAssessmentFailure( $api );
			$this->assertNull( $this->queue()->detail( $reviewer, $id )->humanReview );
			$this->assertSame( [], $actions->history( $id ) );
			return;
		}
		$this->assertStringContainsString( 'data-followup-choice="notify"', $html );
		$this->assertStringContainsString( 'Only the original translator', $html );
		$db = $this->getDb();
		$db->startAtomic( __METHOD__ );
		try {
			$api->execute();
			$result = $api->getResult()->getResultData()['translationqa-assess'];
			$this->assertSame( 'accepted', $result['status'] );
			$this->assertTrue( $result['success'] );
			$this->assertSame( 'pending', $actions->history( $id )['notify']->tqa_state );
		} finally {
			$db->endAtomic( __METHOD__ );
		}
		$this->assertSame( 'active', $actions->history( $id )['notify']->tqa_state );
		$params['expected'] = 'unsure';
		$this->assertAssessmentFailure( $this->assessmentApi( $params, $reviewer ) );
	}

	public function testSourceFindingsAreNeverActionable(): void {
		$this->seed( [ 'fi' ], 'live' );
		$this->record( Stage::SCREENING, [ 'fi' => 'source' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->assertNotNull( $this->queue()->detail( $this->viewer(), $id ) );
		$this->assertNull( $this->queue()->actionableDetail( $this->viewer(), $id ) );
	}

	public static function provideOutdateDocumentation(): array {
		return [
			'with documentation' => [ 'Synthetic documentation' ],
			'without documentation' => [ null ],
		];
	}

	/** @dataProvider provideOutdateDocumentation */
	public function testOutdateApiAndReadOnlyHistory( ?string $documentation ): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ], 'live', options: [ 'documentation' => $documentation ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$user = $this->getTestSysop()->getUser();
		$params = [ 'item' => (string)$id, 'verdict' => 'correct', 'expected' => 'none', 'followup' => 'outdate' ];
		$this->assertAssessmentFailure( $this->assessmentApi( $params, $user ) );
		$this->assertNull( $this->queue()->detail( $user, $id )->humanReview );
		$authority = $this->createStub( Authority::class );
		$authority->method( 'isAllowed' )->willReturn( true );
		$authority->method( 'getUser' )->willReturn( $user );
		$authority->method( 'authorizeRead' )->willReturn( true );
		$authority->method( 'authorizeWrite' )->willReturn( true );
		$authority->method( 'definitelyCan' )->willReturn( true );
		$api = $this->assessmentApi( $params, $user, authority: $authority );
		$api->execute();
		$this->assertSame( 'success', $api->getResult()->getResultData()['translationqa-assess']['status'] );
		$this->assertNull( $this->queue()->detail( $user, $id ) );
		$action = $this->getServiceContainer()->getService( 'TranslationQA.ActionStore' )->history( $id );
		$this->assertSame(
			[ 'category' => 'syntax', 'explanation' => 'Private reason' ],
			$this->translatorNotice( $user, (int)$action['outdate']->tqa_successor_revision )
		);
		$page = $this->specialPage( [
			'item' => (string)$id, 'assessment' => 'reviewed', 'followup' => 'outdate',
		] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'This finding is read-only.', $html );
		$this->assertStringNotContainsString( 'data-assessment-verdict', $html );
		$this->assertStringContainsString( 'followup=outdate', $html );
	}

	public function testFixtureCannotTriggerFollowUp(): void {
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->assertNull( $this->queue()->actionableDetail( $this->viewer(), $id ) );
	}

	public function testDisabledAndDenied(): void {
		$this->assertNull( $this->queue()->page( $this->viewer() ) );
		$this->assertNull( $this->queue()->summary( $this->viewer() ) );
		$this->assertNull( $this->queue()->detail( $this->viewer(), 1 ) );
		$this->overrideConfigValue( 'TranslationQAReviewEnabled', true );
		$this->assertTrue( $this->queue()->live );
		$this->assertTrue( $this->queue()->canReview( $this->viewer() ) );
		$this->assertNull( $this->queue()->detail( $this->viewer(), 1 ) );
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$viewer = $this->createStub( Authority::class );
		$viewer->method( 'isAllowed' )->willReturnOnConsecutiveCalls( true, false );
		$viewer->method( 'authorizeRead' )->willReturn( true );
		$this->assertTrue( $this->queue()->canReview( $viewer ) );
		$this->assertNull( $this->queue()->page( $viewer ) );
		$this->assertNull( $this->queue()->page( $this->getTestUser()->getUser() ) );
		$viewer = $this->createStub( Authority::class );
		$viewer->method( 'isAllowed' )->willReturnOnConsecutiveCalls( true, false );
		$this->assertTrue( $this->queue()->canReview( $viewer ) );
		$this->assertNull( $this->queue()->detail( $viewer, array_key_first( $this->contexts['fi'] ) ) );
	}

	public function testSummaryDistinguishesMissingAndEmptyScans(): void {
		$this->overrideConfigValues( [
			'TranslationQAMode' => 'dry-run',
			'TranslationQAReviewEnabled' => true,
		] );
		$summary = $this->queue()->summary( $this->viewer() );
		$this->assertSame( [ 'mode' => 'dry-run', 'status' => 'no-run' ], $summary );

		$this->scan = ( new ScanStore( $this->getDb() ) )->start( self::NOW, 'fixture' );
		$summary = $this->queue()->summary( $this->viewer() );
		$this->assertSame( 'ready', $summary['status'] );
		$this->assertSame( 'dry-run', $summary['mode'] );
		foreach ( $summary['counts'] as $count ) {
			$this->assertSame( [ 'count' => 0, 'capped' => false ], $count );
		}
	}

	public function testSummaryCountsPersistedItemsOnceByState(): void {
		$this->seed( [ 'fi', 'sv', 'fr', 'de', 'es', 'it' ] );
		$this->record( Stage::SCREENING, [ 'it' => 'ok' ], 'none', '' );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$this->record( Stage::SCREENING, [ 'sv' => 'source' ] );
		$this->record( Stage::SCREENING, [ 'fr' => 'syntax' ], severity: 'low' );
		$this->record( Stage::SCREENING, [ 'de' => 'syntax' ] );

		$counts = $this->queue()->summary( $this->viewer() )['counts'];
		$this->assertSame( 1, $counts['awaiting-screening']['count'] );
		$this->assertSame( 5, $counts['evaluated']['count'] );
		$this->assertSame( 2, $counts['high-awaiting-confirmation']['count'] );
		$this->assertSame( 1, $counts['low-severity']['count'] );
		$this->assertSame( 1, $counts['source-issues']['count'] );
		$this->assertArrayNotHasKey( 'confirmed-candidates', $counts );
	}

	public function testSummaryUsesConfiguredScanMode(): void {
		$this->overrideConfigValues( [
			'TranslationQAMode' => 'live',
			'TranslationQAReviewEnabled' => true,
		] );
		( new ScanStore( $this->getDb() ) )->start( self::NOW, 'fixture' );

		$summary = $this->queue()->summary( $this->viewer() );
		$this->assertSame( [ 'mode' => 'live', 'status' => 'no-run' ], $summary );
	}

	public function testSummaryCountsBeyondPreviousLimit(): void {
		$this->seed( [ 'fi' ] );
		$initial = $this->queue()->summary( $this->viewer() )['counts']['awaiting-screening']['count'];
		$time = $this->getDb()->timestamp( self::NOW );
		$rows = [];
		for ( $index = 0; $index < 1001; $index++ ) {
			$rows[] = [
				'tqi_scan' => $this->scan,
				'tqi_page' => 1000 + $index,
				'tqi_translation_rev' => 1000 + $index,
				'tqi_source_rev' => 2000 + $index,
				'tqi_group' => 'test',
				'tqi_source_lang' => 'en',
				'tqi_target_lang' => 'fi',
				'tqi_edit_timestamp' => $time,
				'tqi_state' => 'ready',
				'tqi_due' => $time,
			];
		}
		$this->getDb()->newInsertQueryBuilder()->insertInto( 'tqa_item' )->rows( $rows )
			->caller( __METHOD__ )->execute();

		$count = $this->queue()->summary( $this->viewer() )['counts']['awaiting-screening'];
		$this->assertSame( $initial + 1001, $count['count'] );
		$this->assertFalse( $count['capped'] );
	}

	public function testDryRunDecisionsAreNeverListed(): void {
		$this->seed( [ 'fi' ], 'dry-run' );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$result = $this->queue()->page( $this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION );
		$this->assertSame( [ 'items' => [], 'next' => null ], $result );
		$this->assertNull( $this->queue()->detail( $this->viewer(), array_key_first( $this->contexts['fi'] ) ) );
	}

	public function testLegacyRestrictionDoesNotHideSelectedFinding(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$this->getDb()->newUpdateQueryBuilder()->update( 'tqa_request' )
			->set( [ 'tqr_restricted' => $this->getDb()->timestamp( self::NOW ) ] )
			->where( [ 'tqr_stage' => 'screening' ] )->caller( __METHOD__ )->execute();
		$this->assertCount( 1, $this->queue()->page( $this->viewer() )['items'] );
		$this->assertNotNull( $this->queue()->detail( $this->viewer(), array_key_first( $this->contexts['fi'] ) ) );
	}

	public function testCurrentFindingsAndFilters(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax', 'sv' => 'source' ] );
		$queue = $this->queue();
		$viewer = $this->viewer();
		$this->assertCount( 1, $queue->page( $viewer )['items'] );
		$pending = $queue->page( $viewer, DecisionDisposition::NEEDS_CONFIRMATION )['items'];
		$this->assertCount( 1, $pending );
		$sources = $queue->page( $viewer, DecisionDisposition::SOURCE_ISSUE );
		$this->assertSame( 'sv', $sources['items'][0]->candidate->language );
		$result = $queue->page( $viewer, language: 'fi', group: 'test' );
		$this->assertNull( $result['next'] );
		$this->assertCount( 1, $result['items'] );
		$item = $result['items'][0];
		$this->assertSame( 'Message/fi', $item->page->getDBkey() );
		$this->assertSame( Verdict::SYNTAX, $item->screening );
		$this->assertStringNotContainsString( 'Private reason', json_encode( $result ) );
		$author = $this->edits['fi']->getUser( RevisionRecord::FOR_PUBLIC )->getName();
		$this->assertCount( 1, $queue->page(
			$viewer, language: 'fi', group: 'test', translator: str_replace( ' ', '_', $author )
		)['items'] );
		$this->assertSame( [], $queue->page( $viewer, language: 'sv' )['items'] );
		$this->assertSame( [], $queue->page( $viewer, group: 'wrong' )['items'] );
		$this->assertSame( [], $queue->page( $viewer, before: $item->id )['items'] );
		$this->expectException( InvalidArgumentException::class );
		$queue->page( $viewer, DecisionDisposition::ACCEPTED );
	}

	public function testAllFindingsShowsValidatedDispositionAndCombinedVerdictFilters(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi', 'sv', 'de', 'fr' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$this->record( Stage::SCREENING, [ 'sv' => 'meaning' ], 'low' );
		$this->record( Stage::SCREENING, [ 'de' => 'source' ] );
		$this->record( Stage::SCREENING, [ 'fr' => 'ok' ], 'none', '' );
		$viewer = $this->viewer();
		$queue = $this->queue();

		$all = $queue->page( $viewer, null, assessment: HumanReviewFilter::ALL );
		$this->assertCount( 3, $all['items'] );
		$dispositions = [];
		foreach ( $all['items'] as $item ) {
			$dispositions[$item->candidate->language] = $item->disposition;
		}
		$this->assertSame( DecisionDisposition::NEEDS_CONFIRMATION, $dispositions['fi'] );
		$this->assertSame( DecisionDisposition::LOW_ISSUE, $dispositions['sv'] );
		$this->assertSame( DecisionDisposition::SOURCE_ISSUE, $dispositions['de'] );
		$this->assertCount( 1, $queue->page(
			$viewer, null, language: 'sv', group: 'test',
			assessment: HumanReviewFilter::ALL, verdict: Verdict::MEANING
		)['items'] );

		$id = array_key_first( $this->contexts['fi'] );
		$this->getDb()->newUpdateQueryBuilder()->update( 'tqa_item' )
			->set( [ 'tqi_state' => DecisionDisposition::CANDIDATE->value ] )
			->where( [ 'tqi_id' => $id ] )->caller( __METHOD__ )->execute();
		$page = $this->specialPage( [
			'state' => 'all', 'assessment' => 'all', 'verdict' => 'all',
		] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringNotContainsString( '<h2>Current findings</h2>', $html );
		$this->assertStringContainsString( '<caption>Current findings</caption>', $html );
		$this->assertStringContainsString( 'Finding type', $html );
		foreach ( [ 'High severity', 'Low severity', 'Source issue' ] as $type ) {
			$this->assertStringContainsString( '<td><bdi dir="auto">' . $type . '</bdi></td>', $html );
		}
	}

	public function testVerdictFilterPrecedesPagingAndNavigationPreservesFilters(): void {
		$this->enableReviewer();
		$languages = array_slice( self::MANY_LANGUAGES, 0, 27 );
		$this->seed( $languages );
		$itemIds = array_map( array_key_first( ... ), $this->contexts );
		asort( $itemIds, SORT_NUMERIC );
		// Put the only meaning finding just beyond the first unfiltered page.
		[ $oldestLanguage, $meaningLanguage ] = array_keys( $itemIds );
		foreach ( $languages as $code ) {
			$this->record( Stage::SCREENING, [ $code => $code === $meaningLanguage ? 'meaning' : 'syntax' ] );
		}
		$viewer = $this->viewer();
		$queue = $this->queue();
		$meaning = $queue->page(
			$viewer, null, assessment: HumanReviewFilter::ALL, verdict: Verdict::MEANING
		);
		$this->assertCount( 1, $meaning['items'] );
		$this->assertSame( $meaningLanguage, $meaning['items'][0]->candidate->language );
		$this->assertNull( $meaning['next'] );

		$syntax = $queue->page(
			$viewer, null, group: 'test', assessment: HumanReviewFilter::ALL, verdict: Verdict::SYNTAX
		);
		$this->assertCount( 25, $syntax['items'] );
		$this->assertNotNull( $syntax['next'] );
		$current = $syntax['items'][24];
		$navigation = $queue->navigation(
			$viewer, $current->id, null, group: 'test',
			assessment: HumanReviewFilter::ALL, verdict: Verdict::SYNTAX
		);
		$this->assertSame( $syntax['items'][23]->id, $navigation['previous'] );
		$this->assertSame( $itemIds[$oldestLanguage], $navigation['next'] );

		$filters = [ 'state' => 'all', 'verdict' => 'syntax', 'assessment' => 'all', 'group' => 'test' ];
		$page = $this->specialPage( $filters );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertSame( 1, preg_match( '/href="([^"]*)"[^>]*>Older results<\/a>/', $html, $match ) );
		$this->assertStringContainsString( 'verdict=syntax', $match[1] );
		$this->assertStringContainsString( 'before=' . $syntax['next'], $match[1] );

		$page = $this->specialPage( $filters + [
			'before' => (string)$syntax['next'], 'item' => (string)$current->id,
		] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'state=all', $html );
		$this->assertStringContainsString( 'verdict=syntax', $html );
		$this->assertStringContainsString( 'assessment=all', $html );
		$this->assertStringContainsString( 'group=test', $html );
		$this->assertStringContainsString( 'before=' . $syntax['next'], $html );
		$this->assertStringContainsString( 'rel="prev"', $html );
		$this->assertStringContainsString( 'rel="next"', $html );
	}

	public function testLegacyCandidateUsesScreeningEvidence(): void {
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->getDb()->newUpdateQueryBuilder()->update( 'tqa_item' )
			->set( [ 'tqi_state' => DecisionDisposition::CANDIDATE->value ] )
			->where( [ 'tqi_id' => $id ] )->caller( __METHOD__ )->execute();

		$this->assertSame( [ $id ], array_column( $this->queue()->page( $this->viewer() )['items'], 'id' ) );
		$this->assertNotNull( $this->queue()->detail( $this->viewer(), $id ) );
	}

	public function testHumanAssessmentDefaultFiltersAndReassessment(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax', 'sv' => 'syntax' ] );
		$queue = $this->queue();
		$viewer = $this->viewer();
		$fi = array_key_first( $this->contexts['fi'] );
		$sv = array_key_first( $this->contexts['sv'] );

		$this->assertCount( 2, $queue->page( $viewer )['items'] );
		$this->assertTrue( $queue->assess( $viewer, $fi, HumanReviewVerdict::CORRECT, 0, true ) );
		$this->assertSame( HumanReviewVerdict::CORRECT, $queue->detail( $viewer, $fi )->humanReview );
		$review = $this->getDb()->newSelectQueryBuilder()->select(
			[ 'tqh_duration', 'tqh_backtranslated', 'tqh_verdict' ]
		)->from( 'tqa_human_review' )->where( [
			'tqh_item' => $fi,
			'tqh_actor' => $this->getServiceContainer()->getActorStore()->findActorId(
				$viewer->getUser(), $this->getDb()
			),
		] )->caller( __METHOD__ )->fetchRow();
		$this->assertSame( 0, (int)$review->tqh_duration );
		$this->assertSame( 1, (int)$review->tqh_backtranslated );
		$this->assertSame( HumanReviewVerdict::CORRECT->value, $review->tqh_verdict );
		$this->assertCount( 1, $queue->page( $viewer )['items'] );
		$this->assertCount( 1, $queue->page( $viewer, assessment: HumanReviewFilter::REVIEWED )['items'] );
		$this->assertCount( 1, $queue->page( $viewer, assessment: HumanReviewFilter::CORRECT )['items'] );
		$this->assertSame(
			[],
			$queue->page( $viewer, assessment: HumanReviewFilter::UNSURE )['items']
		);

		$other = $this->getMutableTestUser( [], 'TranslationQA Other Reviewer' )->getUser();
		$otherViewer = $this->viewer( user: $other );
		$this->assertTrue( $queue->assess( $otherViewer, $fi, HumanReviewVerdict::UNSURE ) );
		$this->assertTrue( $queue->assess( $viewer, $fi, HumanReviewVerdict::MINOR ) );
		$this->assertSame(
			[],
			$queue->page( $viewer, assessment: HumanReviewFilter::CORRECT )['items']
		);
		$this->assertCount( 1, $queue->page( $viewer, assessment: HumanReviewFilter::MINOR )['items'] );
		$this->assertCount( 1, $queue->page( $viewer, assessment: HumanReviewFilter::UNSURE )['items'] );
		$this->assertSame( $sv, $queue->page( $viewer )['items'][0]->id );
	}

	public function testHumanAssessmentRejectsStaleAndUnauthorizedFindings(): void {
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$denied = $this->createStub( Authority::class );
		$denied->method( 'isAllowed' )->willReturn( false );
		$this->assertFalse( $this->queue()->assess( $denied, $id, HumanReviewVerdict::INCORRECT ) );

		$this->editPage( 'Message/fi', 'Stale synthetic translation' );
		$this->assertFalse( $this->queue()->assess( $this->viewer(), $id, HumanReviewVerdict::INCORRECT ) );
		$this->assertSame( 0, (int)$this->getDb()->newSelectQueryBuilder()->select( 'COUNT(*)' )
			->from( 'tqa_human_review' )->where( [ 'tqh_item' => $id ] )
			->caller( __METHOD__ )->fetchField() );
	}

	public function testHumanAssessmentValidatesDuration(): void {
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->expectException( InvalidArgumentException::class );
		$this->queue()->assess( $this->viewer(), $id, HumanReviewVerdict::CORRECT, -1 );
	}

	public function testHumanAssessmentPagingAndNavigationUseFilteredRows(): void {
		$languages = array_slice( self::MANY_LANGUAGES, 0, 26 );
		$this->seed( $languages );
		foreach ( $languages as $code ) {
			$this->record( Stage::SCREENING, [ $code => 'syntax' ] );
		}
		$queue = $this->queue();
		$viewer = $this->viewer();
		$all = $queue->page( $viewer, assessment: HumanReviewFilter::ALL );
		$this->assertCount( 25, $all['items'] );
		$this->assertNotNull( $all['next'] );
		$last = $queue->page(
			$viewer, before: $all['next'], assessment: HumanReviewFilter::ALL
		);
		$this->assertCount( 1, $last['items'] );

		$current = $all['items'][0];
		$this->assertTrue( $queue->assess( $viewer, $current->id, HumanReviewVerdict::CORRECT ) );
		$unreviewed = $queue->page( $viewer );
		$this->assertCount( 25, $unreviewed['items'] );
		$this->assertNull( $unreviewed['next'] );
		$this->assertCount(
			1,
			$queue->page( $viewer, assessment: HumanReviewFilter::CORRECT )['items']
		);
		$this->assertNotNull(
			$queue->navigation( $viewer, $current->id, assessment: HumanReviewFilter::ALL )['next']
		);
	}

	public function testTranslatorFilterUsesExactAuthorsBeforePaging(): void {
		$languages = [ 'fi', 'sv', 'de', 'fr', 'es', 'it', 'pt', 'pl', 'nl', 'et', 'lv' ];
		$first = $this->getMutableTestUser( [], 'TranslationQA First Author' )->getUser();
		$second = $this->getMutableTestUser( [], 'TranslationQA Second Author' )->getUser();
		$authors = array_fill_keys( $languages, $second );
		$authors['fi'] = $first;
		$this->seed( $languages, options: [ 'authors' => $authors ] );
		$verdicts = array_fill_keys( $languages, 'syntax' );
		foreach ( array_chunk( $verdicts, 10, true ) as $batch ) {
			$this->record( Stage::SCREENING, $batch );
		}
		$this->assertSame( [], $this->queue()->page(
			$this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION, translator: 'Unknown TranslationQA User'
		)['items'] );

		$firstName = $first->getName();
		$result = $this->queue()->page(
			$this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION, translator: str_replace( ' ', '_', $firstName )
		);
		$this->assertCount( 1, $result['items'] );
		$this->assertSame( 'fi', $result['items'][0]->candidate->language );
		$this->assertNull( $result['next'] );
		$this->assertSame( [], $this->queue()->page(
			$this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION, language: 'sv', translator: $firstName
		)['items'] );
		$this->assertCount( 10, $this->queue()->page(
			$this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION, translator: $second->getName()
		)['items'] );

		$this->getDb()->newUpdateQueryBuilder()->update( 'revision' )
			->set( [ 'rev_deleted' => RevisionRecord::DELETED_USER | RevisionRecord::DELETED_RESTRICTED ] )
			->where( [ 'rev_id' => $this->edits['fi']->getId() ] )->caller( __METHOD__ )->execute();
		$this->assertSame( [], $this->queue()->page(
			$this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION, translator: $firstName
		)['items'] );
	}

	public function testAccessAndSuppressionOnlyAffectSelectedFinding(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax', 'sv' => 'meaning' ] );
		$queue = $this->queue();
		$this->assertCount( 1, $queue->page( $this->viewer( $this->edits['sv']->getPageId() ) )['items'] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->assertNotNull( $queue->detail( $this->viewer( $this->edits['sv']->getPageId() ), $id ) );
		$this->assertCount( 2, $queue->page( $this->viewer() )['items'] );
		$this->assertNotNull( $queue->detail( $this->viewer(), $id ) );
		$this->getDb()->newUpdateQueryBuilder()->update( 'revision' )
			->set( [ 'rev_deleted' => RevisionRecord::DELETED_USER | RevisionRecord::DELETED_RESTRICTED ] )
			->where( [ 'rev_id' => $this->edits['sv']->getId() ] )->caller( __METHOD__ )->execute();
		$this->assertCount( 1, $queue->page( $this->viewer() )['items'] );
		$this->assertNotNull( $queue->detail( $this->viewer(), $id ) );
	}

	/** @dataProvider provideChangedPages */
	public function testFreshness( string $code ): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ], 'low' );
		$read = fn () => $this->queue()->page( $this->viewer(), DecisionDisposition::LOW_ISSUE )['items'];
		$this->assertCount( 1, $read() );
		$id = array_key_first( $this->contexts['fi'] );
		$this->assertNotNull( $this->queue()->detail( $this->viewer(), $id ) );
		$this->editPage( "Message/$code", 'Changed' );
		$this->assertSame( [], $read() );
		$this->assertNull( $this->queue()->detail( $this->viewer(), $id ) );
	}

	public static function provideChangedPages(): array {
		return [ [ 'en' ], [ 'fi' ], [ 'qqq' ] ];
	}

	public function testDeletedUnrelatedFindingDoesNotHideSelectedFinding(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax', 'sv' => 'meaning' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->assertNotNull( $this->queue()->detail( $this->viewer(), $id ) );
		$this->assertNotNull( $this->queue()->detail( $this->viewer( $this->edits['sv']->getPageId() ), $id ) );
		$this->deletePage( 'Message/sv' );
		$this->assertCount( 1, $this->queue()->page( $this->viewer() )['items'] );
		$this->assertNotNull( $this->queue()->detail( $this->viewer(), $id ) );
	}

	public function testPaginationSkipsStaleRowsWithoutLosingCursor(): void {
		$languages = array_slice( self::MANY_LANGUAGES, 0, 26 );
		$this->seed( $languages );
		foreach ( $languages as $code ) {
			$this->record( Stage::SCREENING, [ $code => 'syntax' ] );
		}
		$this->editPage( 'Message/lv', 'Updated' );
		$first = $this->queue()->page( $this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION );
		$this->assertCount( 24, $first['items'] );
		$this->assertNotNull( $first['next'] );
		$last = $this->queue()->page(
			$this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION, before: $first['next']
		);
		$this->assertCount( 1, $last['items'] );
		$this->assertSame( 'fi', $last['items'][0]->candidate->language );
		$this->assertNull( $last['next'] );
	}

	public function testFindingNavigationUsesFilteredIDOrderAcrossPages(): void {
		$this->enableReviewer();
		$languages = self::MANY_LANGUAGES;
		$this->seed( $languages );
		foreach ( $languages as $code ) {
			$this->record( Stage::SCREENING, [ $code => 'syntax' ] );
		}
		$viewer = $this->viewer();
		$author = $this->edits['fi']->getUser( RevisionRecord::FOR_PUBLIC )->getName();
		$filters = [
			'state' => DecisionDisposition::NEEDS_CONFIRMATION,
			'group' => 'test',
			'translator' => $author,
		];
		$first = $this->queue()->page(
			$viewer, $filters['state'], group: $filters['group'], translator: $filters['translator']
		);
		$this->assertCount( 25, $first['items'] );
		$second = $this->queue()->page(
			$viewer, $filters['state'], before: $first['next'], group: 'test'
		);
		$this->assertCount( 4, $second['items'] );
		$current = $first['items'][24];
		$navigation = $this->queue()->navigation(
			$viewer, $current->id, DecisionDisposition::NEEDS_CONFIRMATION,
			group: 'test', translator: str_replace( ' ', '_', $author )
		);
		$this->assertSame( $first['items'][23]->id, $navigation['previous'] );
		$this->assertSame( $second['items'][0]->id, $navigation['next'] );

		$page = $this->specialPage( [
			'state' => 'needs-confirmation', 'group' => 'test',
			'translator' => str_replace( ' ', '_', $author ), 'before' => (string)$first['next'],
			'item' => (string)$current->id,
		] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'rel="prev"', $html );
		$this->assertStringContainsString( 'rel="next"', $html );
		$this->assertSame( 1, preg_match( '/href="([^"]*)"[^>]*rel="prev"/', $html, $match ) );
		$this->assertStringContainsString( 'before=', $match[1] );
		$this->assertStringContainsString( 'group=test', $match[1] );
		$this->assertStringContainsString( 'translator=', $match[1] );
		$this->assertSame( 1, preg_match( '/href="([^"]*)"[^>]*>Back to results<\/a>/', $html, $match ) );
		$this->assertStringContainsString( 'before=' . $first['next'], $match[1] );
	}

	public function testFindingNavigationSkipsStaleAndHiddenRowsAndDeniesReviewers(): void {
		$languages = self::MANY_LANGUAGES;
		$this->seed( $languages );
		foreach ( $languages as $code ) {
			$this->record( Stage::SCREENING, [ $code => 'syntax' ] );
		}
		$first = $this->queue()->page( $this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION );
		$current = $first['items'][24];
		$second = $this->queue()->page(
			$this->viewer(), DecisionDisposition::NEEDS_CONFIRMATION, before: $first['next']
		);
		$this->editPage( 'Message/' . $second['items'][0]->candidate->language, 'Stale' );
		$navigation = $this->queue()->navigation(
			$this->viewer( $second['items'][1]->page->getId() ), $current->id,
			DecisionDisposition::NEEDS_CONFIRMATION
		);
		$this->assertSame( $second['items'][2]->id, $navigation['next'] );
		$this->assertNull( $this->queue()->navigation(
			$this->getTestUser()->getUser(), $current->id, DecisionDisposition::NEEDS_CONFIRMATION
		) );
	}

	/** @covers \MediaWiki\Extension\TranslationQA\Scheduling\LiveWorker */
	public function testLiveScreeningAndDrain(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi', 'sv' ], 'live' );
		$services = $this->getServiceContainer();
		$db = $this->getDb();
		$calls = [];
		$exchange = function ( array $op ) use ( &$calls ): object {
			$calls[] = $op['action'];
			if ( in_array( $op['action'], [ 'budget', 'submit' ], true ) ) {
				$this->assertSame( 'test/model', $op['expectedModel'] );
			}
			if ( $op['action'] === 'submit' ) {
				$this->assertCount( 1, $op['requests'] );
			}
			return (object)match ( $op['action'] ) {
				'budget' => [ 'state' => 'ready' ],
				'submit' => [ 'state' => 'accepted', 'batch' => 'batch_test' ],
				'poll' => [
					'state' => 'completed', 'batch' => 'batch_test',
					'replies' => [ (object)[
						'id' => $op['ids'][0], 'status' => 'response',
						'response' => json_decode(
							file_get_contents( __DIR__ . '/../fixtures/Evaluation/screening.json' )
						),
					] ],
				],
				'cleanup' => [ 'state' => 'deleted', 'batch' => 'batch_test' ],
			};
		};
		$worker = static fn ( Settings $settings ) => new LiveWorker(
			$db, $settings, $services->getService( 'TranslationQA.Discovery' ),
			$services->getService( 'TranslationQA.Context' ), $exchange, static fn () => null
		);
		$off = $worker( new Settings( new \MediaWiki\Config\HashConfig( [
			'TranslationQAMode' => 'off', 'TranslationQAScreeningModel' => '',
			'TranslationQASettleSeconds' => 900, 'TranslationQABatchSize' => 2,
		] ) ) );
		$this->assertSame( 'disabled', $off->tick( self::NOW )['status'] );
		$this->assertSame( [], $calls );
		$active = $worker( $services->getService( 'TranslationQA.Settings' ) );
		$config = new \MediaWiki\Config\HashConfig( [
			'TranslationQAMode' => 'collect', 'TranslationQAScreeningModel' => 'test/model',
			'TranslationQASettleSeconds' => 900, 'TranslationQABatchSize' => 2,
		] );
		$recoveryWorker = $worker( new Settings( $config ) );
		$now = self::NOW + 901;
		$this->assertSame( 'ready', $recoveryWorker->tick( $now )['dispatch'] );
		$this->assertSame( [], $calls );
		$this->assertSame( 'accepted', $active->tick( $now )['dispatch'] );
		$this->assertSame( 'poll', $recoveryWorker->tick( $now, 'show' )['recovery']['status'] );
		$this->assertSame( 'processed', $recoveryWorker->tick( $now )['dispatch'] );
		$this->assertSame( 'deleted', $recoveryWorker->tick( $now )['dispatch'] );
		$this->assertSame( 'idle', $recoveryWorker->tick( $now )['dispatch'] );
		$this->assertSame( [ 'budget', 'submit', 'poll', 'cleanup' ], $calls );
		$report = ( new ScanReport( $db ) )->read( $now, 2, mode: 'collect' );
		$this->assertSame( 2, $report['operational']['stages']['screening']['requestItems'] );
		$this->newSelectQueryBuilder()->select( 'tqr_model' )->from( 'tqa_request' )->assertFieldValue( 'test/model' );
		$page = $this->specialPage();
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'unverified AI suggestions', $html );
		$this->assertStringContainsString( 'Processing summary', $html );
		$this->assertStringContainsString( 'configured processing mode: live', strtolower( $html ) );
		$this->assertStringContainsString( 'Message/sv', $html );
		$this->assertStringNotContainsString( 'Message/fi', $html );
		$id = array_key_first( $this->contexts['sv'] );
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringNotContainsString( 'unverified AI suggestions', $html );
		$this->assertStringNotContainsString( 'Processing summary', $html );
		$this->assertStringContainsString( 'test/model', $html );
		$this->assertStringContainsString( 'Synthetic sv', $html );
		$this->assertStringContainsString( 'The closing &lt;/em', $html );
		$this->assertStringNotContainsString( '<qa-neighbor>', $html );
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
		$page = $this->specialPage();
		$page->execute( null );
		$this->assertStringContainsString( 'Message/fi', $page->getOutput()->getHTML() );
		$author = $this->edits['fi']->getUser( RevisionRecord::FOR_PUBLIC )->getName();
		$page = $this->specialPage( [
			'language' => 'fi', 'group' => 'test', 'translator' => str_replace( ' ', '_', $author ),
		] );
		$this->assertTrue( $page->isListed() );
		$page->execute( null );
		$page->getOutput()->considerCacheSettingsFinal();
		$this->assertFalse( $page->getOutput()->couldBePublicCached() );
		$html = $page->getOutput()->getHTML();
		$this->assertContains( 'ext.translationQA.admin', $page->getOutput()->getModules() );
		foreach ( [ 'language', 'group', 'translator' ] as $name ) {
			$this->assertStringContainsString( 'for="mw-translationqa-' . $name . '"', $html );
			$this->assertStringContainsString( 'id="mw-translationqa-' . $name . '"', $html );
		}
		$this->assertStringContainsString( 'synthetic, unverified suggestions', $html );
		$this->assertStringContainsString( 'Message/fi', $html );
		$this->assertStringContainsString( $author, $html );
		$this->assertStringNotContainsString( 'Message/sv', $html );
		$this->assertStringContainsString( 'Syntax', $html );
		$this->assertStringNotContainsString( 'Private reason', $html );
		$this->assertStringNotContainsString( 'Synthetic fi', $html );

		$page = $this->specialPage( [ 'state' => 'source-issue', 'language' => 'sv' ] );
		$page->execute( null );
		$this->assertStringContainsString( 'Message/sv', $page->getOutput()->getHTML() );

		foreach ( [ 'low-issue' => 'de', 'needs-confirmation' => 'fr' ] as $state => $code ) {
			$page = $this->specialPage( [ 'state' => $state ] );
			$page->execute( null );
			$this->assertStringContainsString( "Message/$code", $page->getOutput()->getHTML() );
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
		foreach ( [
			[ 'state' => 'accepted' ],
			[ 'state' => [ 'candidate' ] ],
			[ 'verdict' => 'ok' ],
			[ 'verdict' => 'unknown' ],
			[ 'verdict' => [ 'syntax' ] ],
			[ 'language' => [ 'fi' ] ],
			[ 'language' => str_repeat( 'x', 21 ) ],
			[ 'group' => [ 'test' ] ],
			[ 'group' => str_repeat( 'x', 513 ) ],
			[ 'translator' => [ 'Test user' ] ],
			[ 'translator' => str_repeat( 'x', 256 ) ],
			[ 'translator' => 'Invalid#Name' ],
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

	public function testSpecialPageHumanAssessmentFilterAndProgress(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi', 'sv' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax', 'sv' => 'syntax' ] );
		$fi = array_key_first( $this->contexts['fi'] );
		$this->assertTrue( $this->queue()->assess(
			$this->viewer(), $fi, HumanReviewVerdict::CORRECT
		) );

		$page = $this->specialPage();
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'Message/sv', $html );
		$this->assertStringNotContainsString( 'Message/fi', $html );
		$this->assertStringNotContainsString( 'unassessed in this filtered list', $html );
		$this->assertStringContainsString( '2 high-severity findings', $html );
		$this->assertStringContainsString( '2 screened translations', $html );
		$this->assertStringContainsString( 'value="unreviewed" selected', $html );
		$this->assertStringContainsString( 'assessment=unreviewed', $html );
		$this->assertStringContainsString( '<option value="correct">High priority</option>', $html );
		$this->assertStringContainsString( '<option value="minor">Low priority</option>', $html );

		$page = $this->specialPage( [ 'assessment' => 'reviewed' ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'Message/fi', $html );
		$this->assertStringNotContainsString( 'Message/sv', $html );
		$this->assertStringContainsString( 'value="reviewed" selected', $html );
		$this->assertStringContainsString( 'assessment=reviewed', $html );

		foreach ( [ 'unknown', [ 'reviewed' ] ] as $assessment ) {
			$page = $this->specialPage( [ 'assessment' => $assessment ] );
			$page->execute( null );
			$html = $page->getOutput()->getHTML();
			$this->assertStringContainsString( 'filters or page link are invalid', $html );
			$this->assertStringNotContainsString( 'Message/fi', $html );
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
		$languages = array_slice( self::MANY_LANGUAGES, 0, 26 );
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

	public function testBackTranslation(): void {
		$this->enableReviewer();
		$config = [ 'host' => 'https://example.invalid' ];
		$this->overrideConfigValue( 'TranslateTranslationServices', [
			'First' => [ 'type' => 'cxserver' ] + $config,
			'Second' => [ 'type' => 'mint' ] + $config,
			'Broken' => [ 'type' => 'mint' ],
		] );
		$http = $this->createMock( HttpRequestFactory::class );
		$http->method( 'get' )->willReturn( '{"Apertium":{"fi":["en"]},"MinT":{"fi":["en"]}}' );
		$client = $this->createMock( MultiHttpClient::class );
		$http->method( 'createMultiClient' )->willReturn( $client );
		$this->setService( 'HttpRequestFactory', $http );
		$this->seed( [ 'fi', 'sv' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'meaning', 'sv' => 'meaning' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$requests = [];
		$client->expects( $this->exactly( 2 ) )->method( 'runMulti' )
			->willReturnCallback( static function ( $queries ) use ( &$requests ) {
				$requests[] = $queries;
				$ok = [ 'response' => [
					'code' => 200, 'reason' => 'OK', 'body' => '{"contents":"English"}', 'error' => '',
				] ];
				return [ count( $requests ) === 1 ? $ok : [ 'response' => [
					'code' => 503, 'reason' => 'Unavailable', 'body' => '', 'error' => '',
				] ], $ok ];
			} );
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$this->assertStringContainsString( 'Back-translate to English', $page->getOutput()->getHTML() );
		$module = ( new ApiMain() )->getModuleManager()->getModule( 'translationqa-backtranslate' );
		$this->assertTrue( $module->mustBePosted() );
		$this->assertSame( 'csrf', $module->needsToken() );
		$service = $this->getServiceContainer()->getService( 'TranslationQA.BackTranslation' );
		$this->assertSame( [], $service->translate( $this->getTestUser()->getUser(), $id ) );
		$this->assertSame( [], $service->translate( $this->viewer(), array_key_first( $this->contexts['sv'] ) ) );
		$this->assertSame( [], $requests );
		$second = [ 'service' => 'Second', 'text' => 'English' ];
		$this->assertSame( [ [ 'service' => 'First', 'text' => 'English' ], $second ],
			$service->translate( $this->viewer(), $id ) );
		$this->assertSame( [ $second ], $service->translate( $this->viewer(), $id ) );
		$this->assertCount( 2, $requests[0] );
		foreach ( $requests[0] as $request ) {
			$this->assertStringContainsString( '/fi/en/', $request['url'] );
			parse_str( $request['body'], $body );
			$this->assertSame( [ 'html' => 'Synthetic fi' ], $body );
		}
		$this->editPage( 'Message/fi', 'Changed' );
		$this->assertSame( [], $service->translate( $this->viewer(), $id ) );
	}

	private function assessmentApi(
		array $params, User $user, bool $post = true, ?string $token = null,
		?Authority $authority = null
	): ApiMain {
		$request = new FauxRequest( [], $post, [] );
		$request->setRequestURL( '/api.php' );
		$request->getSession()->setUser( $user );
		$token ??= ApiQueryTokens::getToken( $user, $request->getSession(), '' )->toString();
		$params += [ 'action' => 'translationqa-assess', 'token' => $token ];
		$request->setParams( $post ? [] : $params, $post ? $params : [] );
		$context = new RequestContext();
		$context->setRequest( $request );
		$context->setUser( $user );
		if ( $authority !== null ) {
			$context->setAuthority( $authority );
		}
		return new ApiMain( $context, true, true );
	}

	private function assertAssessmentFailure( ApiMain $api, ?string $key = null ): void {
		try {
			$api->execute();
			$this->fail( 'Expected assessment request to fail' );
		} catch ( ApiUsageException $e ) {
			if ( $key !== null ) {
				$this->assertSame( $key, $e->getStatusValue()->getMessages( 'error' )[0]->getKey() );
			}
		}
	}

	public function testAssessmentApiSavesAndReassessesOwnVerdict(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$reviewer = $this->getTestUser( [ 'sysop' ] )->getUser();
		$params = [ 'item' => (string)$id, 'verdict' => 'correct', 'seconds' => '42', 'backtranslated' => '1' ];
		$api = $this->assessmentApi( $params + [ 'reviewer' => 'Someone else' ], $reviewer );
		$api->execute();
		$this->assertTrue( $api->getResult()->getResultData()['translationqa-assess']['success'] );
		$this->assertSame( 'private', $api->getCacheMode() );
		$this->assertSame( HumanReviewVerdict::CORRECT, $this->queue()->detail( $reviewer, $id )->humanReview );
		$row = $this->getDb()->newSelectQueryBuilder()->select( '*' )->from( 'tqa_human_review' )
			->where( [ 'tqh_item' => $id ] )->caller( __METHOD__ )->fetchRow();
		$this->assertSame( $this->getServiceContainer()->getActorStore()->findActorId(
			$reviewer, $this->getDb()
		), (int)$row->tqh_actor );
		$this->assertSame( 42, (int)$row->tqh_duration );
		$this->assertSame( 1, (int)$row->tqh_backtranslated );

		$api = $this->assessmentApi( [ 'item' => (string)$id, 'verdict' => 'minor' ], $reviewer );
		$api->execute();
		$this->assertSame( HumanReviewVerdict::MINOR, $this->queue()->detail( $reviewer, $id )->humanReview );
		$row = $this->getDb()->newSelectQueryBuilder()->select( '*' )->from( 'tqa_human_review' )
			->where( [ 'tqh_item' => $id ] )->caller( __METHOD__ )->fetchRow();
		$this->assertNull( $row->tqh_duration );
		$this->assertSame( 0, (int)$row->tqh_backtranslated );
		$this->assertSame( 1, (int)$this->getDb()->newSelectQueryBuilder()->select( 'COUNT(*)' )
			->from( 'tqa_human_review' )->where( [ 'tqh_item' => $id ] )
			->caller( __METHOD__ )->fetchField() );

		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'Your assessment of the reported issue', $html );
		$this->assertStringContainsString( '<strong>High priority</strong>', $html );
		$this->assertStringContainsString( '<strong>Low priority</strong>', $html );
		$this->assertStringContainsString( 'estimated visible review time', $html );
		$this->assertStringContainsString( 'Your previous choice', $html );
		$this->assertSame( 4, substr_count( $html, 'data-assessment-verdict=' ) );
		$this->assertSame( 1, substr_count( $html, 'data-assessment-verdict="minor"' ) );
		$this->assertMatchesRegularExpression(
			'/data-assessment-verdict="minor"[^>]*checked/', $html
		);
		$this->assertStringNotContainsString( 'data-followup-choice=', $html );
		$this->assertStringContainsString( 'Save assessment', $html );
		$this->assertContains( 'ext.translationQA.admin', $page->getOutput()->getModules() );

		$other = $this->getMutableTestUser( [ 'sysop' ], 'TranslationQA API Reviewer' )->getUser();
		$this->assertNull( $this->queue()->detail( $other, $id )->humanReview );
		$this->assessmentApi( [
			'item' => (string)$id, 'verdict' => 'incorrect', 'seconds' => '0', 'backtranslated' => '0',
		], $other )->execute();
		$this->assertSame( HumanReviewVerdict::INCORRECT, $this->queue()->detail( $other, $id )->humanReview );
		$this->assertSame( HumanReviewVerdict::MINOR, $this->queue()->detail( $reviewer, $id )->humanReview );
		$otherRow = $this->getDb()->newSelectQueryBuilder()->select( [ 'tqh_duration', 'tqh_backtranslated' ] )
			->from( 'tqa_human_review' )->where( [
				'tqh_item' => $id,
				'tqh_actor' => $this->getServiceContainer()->getActorStore()->findActorId( $other, $this->getDb() ),
			] )->caller( __METHOD__ )->fetchRow();
		$this->assertSame( 0, (int)$otherRow->tqh_duration );
		$this->assertSame( 0, (int)$otherRow->tqh_backtranslated );
	}

	public function testAssessmentApiRejectsInvalidRequestsAndInaccessibleFindings(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$reviewer = $this->getTestUser( [ 'sysop' ] )->getUser();
		$params = [ 'item' => (string)$id, 'verdict' => 'unsure' ];
		$module = ( new ApiMain() )->getModuleManager()->getModule( 'translationqa-assess' );
		$this->assertTrue( $module->isWriteMode() );
		$this->assertTrue( $module->mustBePosted() );
		$this->assertSame( 'csrf', $module->needsToken() );
		$this->assertAssessmentFailure( $this->assessmentApi( $params, $reviewer, token: 'bad-token' ),
			'apierror-badtoken' );
		$this->assertAssessmentFailure( $this->assessmentApi( $params, $reviewer, token: '' ) );
		$this->assertAssessmentFailure( $this->assessmentApi( $params, $reviewer, post: false ),
			'apierror-mustbeposted' );
		$this->assertAssessmentFailure( $this->assessmentApi( [ 'verdict' => 'unsure' ], $reviewer ) );
		$this->assertAssessmentFailure( $this->assessmentApi( [ 'item' => (string)$id ], $reviewer ) );
		foreach ( [
			[ 'item' => '0' ], [ 'item' => '-1' ], [ 'item' => '1.5' ],
			[ 'item' => '999999999999999999999999999999999' ],
			[ 'verdict' => 'other' ], [ 'seconds' => '-1' ], [ 'seconds' => '1.5' ],
			[ 'seconds' => '2147483648' ], [ 'backtranslated' => 'maybe' ],
		] as $invalid ) {
			$this->assertAssessmentFailure( $this->assessmentApi( $invalid + $params, $reviewer ) );
		}
		$denied = $this->getTestUser()->getUser();
		$this->assertAssessmentFailure( $this->assessmentApi( $params, $denied ),
			'translationqa-assess-unavailable' );
		$anonymous = $this->getServiceContainer()->getUserFactory()->newAnonymous();
		$anonymousAuthority = $this->viewer( user: $anonymous );
		$this->assertTrue( $this->queue()->canReview( $anonymousAuthority ) );
		$this->assertAssessmentFailure( $this->assessmentApi( $params, $anonymous, authority: $anonymousAuthority ),
			'translationqa-assess-unavailable' );
		$this->assertAssessmentFailure( $this->assessmentApi(
			[ 'item' => (string)( $id + 100000 ) ] + $params, $reviewer
		), 'translationqa-assess-unavailable' );
		$this->editPage( 'Message/fi', 'Changed synthetic translation' );
		$this->assertAssessmentFailure( $this->assessmentApi( $params, $reviewer ),
			'translationqa-assess-unavailable' );
		$this->assertSame( 0, (int)$this->getDb()->newSelectQueryBuilder()->select( 'COUNT(*)' )
			->from( 'tqa_human_review' )->where( [ 'tqh_item' => $id ] )
			->caller( __METHOD__ )->fetchField() );
	}

	public function testBackTranslationWhenOneProviderRejectsMarkup(): void {
		$this->overrideConfigValue( 'TranslateTranslationServices', [
			'Rejects markup' => [ 'type' => 'mint', 'host' => 'https://example.invalid' ],
			'Custom label' => [
				'type' => 'google', 'key' => 'synthetic',
				'pairs' => 'https://example.invalid/pairs', 'url' => 'https://example.invalid/translate',
			],
		] );
		$http = $this->createMock( HttpRequestFactory::class );
		$http->method( 'get' )->willReturnCallback( static fn ( $url ) => str_contains( $url, '/pairs' )
			? '{"data":{"languages":[{"language":"fi"},{"language":"en"}]}}'
			: '{"MinT":{"fi":["en"]}}'
		);
		$client = $this->createMock( MultiHttpClient::class );
		$http->method( 'createMultiClient' )->willReturn( $client );
		$this->setService( 'HttpRequestFactory', $http );
		$this->seed( [ 'fi' ], options: [ 'translations' => [ 'fi' => '[[Testi]]' ] ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'meaning' ] );
		$requests = [];
		$client->expects( $this->once() )->method( 'runMulti' )
			->willReturnCallback( static function ( $queries ) use ( &$requests ) {
				$requests = $queries;
				return [ [ 'response' => [
					'code' => 200, 'reason' => 'OK', 'error' => '',
					'body' => '{"data":{"translations":[{"translatedText":"[[Test]]"}]}}',
				] ] ];
			} );
		$service = $this->getServiceContainer()->getService( 'TranslationQA.BackTranslation' );
		$this->assertSame(
			[ [ 'service' => 'Custom label', 'text' => '[[Test]]' ] ],
			$service->translate( $this->viewer(), array_key_first( $this->contexts['fi'] ) )
		);
		$this->assertCount( 1, $requests );
		parse_str( $requests[0]['body'], $body );
		$this->assertSame( 'fi', $body['source'] );
		$this->assertSame( 'en', $body['target'] );
		$this->assertSame( '[[Testi]]', $body['q'] );
	}

	public function testDetailPrioritizesReasonAndPreservesNavigation(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ], options: [ 'parent' => true ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ], reason: 'Screening reason' );
		$id = array_key_first( $this->contexts['fi'] );
		$author = $this->edits['fi']->getUser( RevisionRecord::FOR_PUBLIC )->getName();
		$filters = [ 'state' => 'needs-confirmation', 'language' => 'fi', 'group' => 'test',
			'translator' => str_replace( ' ', '_', $author ), 'before' => (string)( $id + 1 ),
		];
		$page = $this->specialPage( $filters );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertSame(
			1,
			preg_match(
				'/<bdi dir="auto"><a href="([^"]*)"[^>]*>Message\/fi<\/a><\/bdi>/',
				$html,
				$match
			)
		);
		$this->assertStringContainsString( 'item=' . $id, $match[1] );
		$this->assertStringContainsString( 'before=' . ( $id + 1 ), $match[1] );
		$this->assertStringContainsString( 'language=fi', $match[1] );
		$this->assertStringContainsString( 'group=test', $match[1] );
		$this->assertStringContainsString( 'translator=', $match[1] );
		$this->assertStringNotContainsString( 'View finding', $html );
		$this->assertStringNotContainsString( 'Screening reason', $html );

		$page = $this->specialPage( $filters + [ 'item' => (string)$id ] );
		$page->execute( null );
		$page->getOutput()->considerCacheSettingsFinal();
		$this->assertFalse( $page->getOutput()->couldBePublicCached() );
		$html = $page->getOutput()->getHTML();
		foreach ( [
			'Message/fi', 'Original', 'Synthetic fi', 'Synthetic documentation', 'Screening reason',
			'Not yet human-reviewed', 'fixture', 'Syntax', 'High', 'AI reason',
			'Recent history', 'Back to results',
			'state=needs-confirmation', 'language=fi', 'group=test', 'before=' . ( $id + 1 ),
			'translator=', $author,
			'action=edit', 'action=history', 'oldid=' . $this->edits['fi']->getParentId(),
			'diff=' . $this->edits['fi']->getId(),
			$this->edits['fi']->getUser( RevisionRecord::FOR_PUBLIC )->getName(),
		] as $expected ) {
			$this->assertStringContainsString( $expected, $html );
		}
		$this->assertContains( 'ext.translationQA.admin', $page->getOutput()->getModules() );
		$this->assertStringContainsString( 'data-revision-id="' . $this->edits['fi']->getId() . '"', $html );
		$this->assertStringContainsString( 'data-parent-id="' . $this->edits['fi']->getParentId() . '"', $html );
		$this->assertStringContainsString( '<h2>AI reason</h2>', $html );
		$this->assertStringContainsString( '<h2>Documentation provided to the model</h2>', $html );
		$this->assertStringContainsString( Html::element( 'a', [
			'href' => Title::newFromText( 'Message/qqq' )->getLocalURL( [ 'action' => 'edit' ] ),
		], 'Edit documentation' ), $html );
		$this->assertStringNotContainsString( '<h2>Confirmation</h2>', $html );
		$this->assertStringContainsString( 'lang="fi"', $html );
		$this->assertStringContainsString( 'dir="auto"', $html );
		$this->assertLessThan( strpos( $html, 'Severity' ), strpos( $html, 'Screening reason' ) );
		$this->assertLessThan( strpos( $html, 'Synthetic fi' ), strpos( $html, 'Screening reason' ) );
		$this->assertLessThan( strpos( $html, 'Original' ), strpos( $html, 'Synthetic fi' ) );
		$this->assertLessThan(
			strpos( $html, 'Compare with previous revision' ), strpos( $html, 'Synthetic documentation' )
		);
		$this->assertLessThan( strpos( $html, 'Recent history' ), strpos( $html, 'Compare with previous revision' ) );
		$this->assertSame( 1, preg_match( '/href="([^"]*)"[^>]*>Back to results<\/a>/', $html, $match ) );
		$this->assertStringNotContainsString( 'item=', $match[1] );
	}

	public function testDetailEscapesInputAndHandlesMissingDocumentationAndReason(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ], groupId: 'unsafe<script>', options: [
			'source' => "Source <script>\n  second line",
			'translations' => [ 'fi' => 'Translation <img src=x>' ],
			'documentation' => null,
		] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ], reason: str_repeat( 'x', 513 ) );
		$id = array_key_first( $this->contexts['fi'] );
		$this->getDb()->newUpdateQueryBuilder()->update( 'tqa_request' )
			->set( [ 'tqr_model' => '<model>' ] )->where( [ 'tqr_scan' => $this->scan ] )
			->caller( __METHOD__ )->execute();
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$text = html_entity_decode( strip_tags( $html ) );
		foreach ( [
			"Source <script>\n  second line", 'Translation <img src=x>',
			'unsafe<script>', '<model>', 'Explanation unavailable', 'Not yet human-reviewed',
		] as $expected ) {
			$this->assertStringContainsString( $expected, $text );
		}
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img src=x>', $html );
		$this->assertStringNotContainsString( 'Documentation provided to the model', $html );
		$this->assertStringNotContainsString( 'Edit documentation', $html );
		$this->assertStringNotContainsString( 'Compare with previous revision', $html );

		$this->getDb()->newUpdateQueryBuilder()->update( 'tqa_decision' )
			->set( [ 'tqd_reason' => '<script>reason</script>' ] )
			->where( [ 'tqd_verdict' => 'syntax' ] )->caller( __METHOD__ )->execute();
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( '<script>reason</script>', html_entity_decode( strip_tags( $html ) ) );
		$this->assertStringNotContainsString( '<script>reason</script>', $html );
	}

	public function testDetailRejectsInvalidAndUnavailableIdsWithoutListing(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		foreach ( [
			[ 'item' => '' ], [ 'item' => [ (string)$id ] ], [ 'item' => '0' ],
			[ 'item' => '-1' ], [ 'item' => '+1' ], [ 'item' => '01' ], [ 'item' => '1.0' ],
			[ 'item' => '999999999999999999999999999999999' ],
			[ 'item' => (string)( $id + 100000 ) ],
			[ 'item' => (string)$id, 'state' => [ 'candidate' ] ],
			[ 'item' => (string)$id, 'before' => '-1' ],
		] as $params ) {
			$page = $this->specialPage( $params );
			$page->execute( null );
			$html = $page->getOutput()->getHTML();
			$this->assertStringContainsString( 'This finding is unavailable.', $html );
			$this->assertStringNotContainsString( '<table', $html );
			$this->assertStringNotContainsString( '<form', $html );
			$this->assertStringNotContainsString( 'Message/fi', $html );
		}
	}

	public function testDirectDetailChecksPermissionAndSettings(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->assertNull( $this->queue()->detail( $this->getTestUser()->getUser(), $id ) );
		$page = $this->specialPage( [ 'item' => (string)$id ], false );
		try {
			$page->execute( null );
			$this->fail( 'Expected a permission error' );
		} catch ( PermissionsError ) {
			$page->getOutput()->considerCacheSettingsFinal();
			$this->assertFalse( $page->getOutput()->couldBePublicCached() );
		}
		$this->assertStringNotContainsString( 'Synthetic fi', $page->getOutput()->getHTML() );

		$this->overrideConfigValue( 'TranslationQAReviewEnabled', false );
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$this->assertStringContainsString( 'unavailable', $page->getOutput()->getHTML() );
		$this->assertStringNotContainsString( 'Synthetic fi', $page->getOutput()->getHTML() );
		$this->assertStringNotContainsString( '<table', $page->getOutput()->getHTML() );
	}

	public function testDetailIgnoresChangedUnrelatedFinding(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax', 'sv' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->assertNotNull( $this->queue()->detail( $this->viewer(), $id ) );
		$this->editPage( 'Message/sv', 'Updated neighbour' );
		$this->assertNotNull( $this->queue()->detail( $this->viewer(), $id ) );
	}

	public function testDetailIgnoresChangedUnrelatedFingerprint(): void {
		$this->seed();
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax', 'sv' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->assertNotNull( $this->queue()->detail( $this->viewer(), $id ) );
		$this->getDb()->newUpdateQueryBuilder()->update( 'tqa_member' )
			->set( [ 'tqm_fingerprint' => 'v1:changed' ] )
			->where( [
				'tqm_item' => array_key_first( $this->contexts['sv'] ),
				'tqm_stage' => 'screening',
			] )->caller( __METHOD__ )->execute();
		$this->assertNotNull( $this->queue()->detail( $this->viewer(), $id ) );
	}

	public function testDetailUsesExpandedDocumentationAndChecksItsDependencies(): void {
		$this->enableReviewer();
		$instruction = trim( str_repeat( 'Synthetic instruction. ', 16 ) );
		$template = $this->editPage( 'Template:Review fixture', $instruction )->getNewRevision();
		$this->seed( [ 'fi' ], options: [ 'documentation' => 'Before {{Review fixture}} after' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$detail = $this->queue()->detail( $this->viewer(), $id );
		$this->assertNotNull( $detail );
		$this->assertSame( "Before $instruction after", $detail->context->input->fields()['documentation'] );
		$this->assertContains( $template->getId(), $detail->context->revisionIds );
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( "Before $instruction after", $html );
		$this->assertStringContainsString(
			'>Edit documentation</a></header><details><summary>Documentation text</summary>', $html
		);
		$this->assertStringNotContainsString( '{{Review fixture}}', $html );
		$this->assertNull( $this->queue()->detail( $this->viewer( $template->getPageId() ), $id ) );
	}

	public function testDetailRejectsPurgedDecision(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->getDb()->newUpdateQueryBuilder()->update( 'tqa_decision' )
			->set( [ 'tqd_reason' => null, 'tqd_reason_purged' => $this->getDb()->timestamp( self::NOW ) ] )
			->where( [ 'tqd_verdict' => 'syntax' ] )->caller( __METHOD__ )->execute();
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$this->assertStringContainsString( 'This finding is unavailable.', $page->getOutput()->getHTML() );
		$this->assertStringNotContainsString( 'Synthetic fi', $page->getOutput()->getHTML() );
	}

	public function testDetailErrorsAreGeneric(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$reader = $this->createStub( RevisionDiscovery::class );
		$reader->method( 'recheck' )->willThrowException( new RuntimeException( 'Private error' ) );
		$this->setService( 'TranslationQA.Discovery', $reader );
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'This finding is unavailable.', $html );
		$this->assertStringNotContainsString( 'Private error', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}

	public function testStaleDetailIsUnavailableWithoutListing(): void {
		$this->enableReviewer();
		$this->seed( [ 'fi' ] );
		$this->record( Stage::SCREENING, [ 'fi' => 'syntax' ] );
		$id = array_key_first( $this->contexts['fi'] );
		$this->editPage( 'Message/en', 'Changed source' );
		$page = $this->specialPage( [ 'item' => (string)$id ] );
		$page->execute( null );
		$html = $page->getOutput()->getHTML();
		$this->assertStringContainsString( 'This finding is unavailable.', $html );
		$this->assertStringNotContainsString( 'Message/fi', $html );
		$this->assertStringNotContainsString( '<table', $html );
		$this->assertStringNotContainsString( 'Private reason', $html );
	}
}
