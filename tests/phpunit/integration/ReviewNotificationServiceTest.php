<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\Extension\TranslationQA\Evaluation\Severity;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWiki\Extension\TranslationQA\Review\EchoNotificationHookHandler;
use MediaWiki\Extension\TranslationQA\Review\NotificationStatus;
use MediaWiki\Extension\TranslationQA\Review\ReviewDetail;
use MediaWiki\Extension\TranslationQA\Review\ReviewItem;
use MediaWiki\Extension\TranslationQA\Review\ReviewNotificationService;
use MediaWiki\Extension\TranslationQA\Review\ReviewStage;
use MediaWiki\Notification\NotificationService;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Review\ReviewNotificationService
 * @covers \MediaWiki\Extension\TranslationQA\Review\EchoNotificationHookHandler
 * @group Database
 */
class ReviewNotificationServiceTest extends MediaWikiIntegrationTestCase {
	public function testUnavailableEchoDoesNotDispatch(): void {
		$notifications = $this->createMock( NotificationService::class );
		$notifications->expects( $this->never() )->method( 'notify' );
		$service = $this->service( $notifications, false );

		$this->assertSame(
			NotificationStatus::UNAVAILABLE,
			$service->notify( $this->getTestUser()->getUser(), $this->detail( $this->user( 1, 'Author' ) ) )
		);
	}

	public function testSkipsSelfAndUnavailableAuthors(): void {
		$notifications = $this->createMock( NotificationService::class );
		$notifications->expects( $this->never() )->method( 'notify' );
		$service = $this->service( $notifications, true );
		$author = $this->user( 1, 'Author' );

		$this->assertFalse( $service->canNotify( $this->detail( $author ), $author ) );
		$this->assertFalse( $service->canNotify( $this->detail( null ), $this->user( 2, 'Reviewer' ) ) );
		$this->assertSame( NotificationStatus::SKIPPED, $service->notify(
			$this->getTestUser()->getUser(), $this->detail( $author )
		) );
		$this->assertSame( NotificationStatus::SKIPPED, $service->notify(
			$this->getTestUser()->getUser(), $this->detail( null )
		) );
	}

	public function testSkipsStaleOrNonTranslateLinks(): void {
		$notifications = $this->createMock( NotificationService::class );
		$notifications->expects( $this->never() )->method( 'notify' );
		$service = $this->service( $notifications, true );

		$this->assertSame(
			NotificationStatus::SKIPPED,
			$service->notify(
				$this->getTestUser()->getUser(),
				$this->detail( $this->user( 1, 'Author' ), PageIdentityValue::localIdentity( 1, NS_MAIN, 'Synthetic' ) )
			)
		);
	}

	public function testRegistersAnIndependentBundlePerFindingRevision(): void {
		$notifications = [];
		$categories = [];
		$icons = [];
		EchoNotificationHookHandler::onBeforeCreateEchoEvent( $notifications, $categories, $icons );

		$this->assertArrayHasKey( ReviewNotificationService::NOTIFICATION_TYPE, $notifications );
		$this->assertSame(
			'translationqa-review', $notifications[ReviewNotificationService::NOTIFICATION_TYPE]['category']
		);
		$this->assertSame( 'translationqa-notification-category', $categories['translationqa-review']['tooltip'] );
		$this->assertArrayHasKey( 'translationqa-review', $icons );

		$event = new class {
			public function getType(): string {
				return ReviewNotificationService::NOTIFICATION_TYPE;
			}

			public function getExtraParam( string $key ): mixed {
				return [ 'item' => 7, 'revision' => 11 ][ $key ] ?? null;
			}
		};
		$bundle = '';
		EchoNotificationHookHandler::onEchoGetBundleRules( $event, $bundle );
		$this->assertSame( '7:11', $bundle );
	}

	private function detail( ?UserIdentity $author, ?PageIdentityValue $page = null ): ReviewDetail {
		$page ??= PageIdentityValue::localIdentity( 1, NS_MAIN, 'Synthetic/fi' );
		$candidate = new Candidate( $page->getId(), 11, 12, 1767225600, 'synthetic', 'en', 'fi' );
		$item = new ReviewItem( 7, $page, $candidate, Verdict::SYNTAX, null );
		$context = new PreparedContext( $candidate, new ModelInput( 'en', 'fi', 'Source', 'Translation' ) );
		$stage = new ReviewStage( 'synthetic/model', Verdict::SYNTAX, Severity::HIGH, 'Synthetic reason' );
		return new ReviewDetail( $item, $context, $stage, null, $author, null, null );
	}

	private function user( int $id, string $name ): UserIdentity {
		return UserIdentityValue::newRegistered( $id, $name );
	}

	private function service( NotificationService $notifications, bool $available ): ReviewNotificationService {
		if ( $available ) {
			$this->setMwGlobals( 'wgEchoNotifications', [ ReviewNotificationService::NOTIFICATION_TYPE => [] ] );
		}
		$services = $this->getServiceContainer();
		return new ReviewNotificationService(
			$notifications,
			$available,
			$services->getService( 'TranslationQA.ReviewQueue' ),
			$services->getService( 'TranslationQA.ActionStore' ),
			$services->getActorStore(),
			$services->getConnectionProvider()
		);
	}
}
