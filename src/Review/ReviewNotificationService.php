<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWiki\Extension\TranslationQA\Storage\ActionStore;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Notification\NotificationService;
use MediaWiki\Notification\RecipientSet;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorStore;
use MediaWiki\User\UserIdentity;
use Wikimedia\Rdbms\IConnectionProvider;

/** Enqueue a minimal Echo notification for the original public translation author. */
final readonly class ReviewNotificationService {
	public const NOTIFICATION_TYPE = 'translationqa-review-author';

	public function __construct(
		private NotificationService $notifications,
		private bool $echoAvailable,
		private ReviewQueue $queue,
		private ActionStore $actions,
		private ActorStore $actors,
		private IConnectionProvider $connections,
	) {
	}

	public function isAvailable(): bool {
		return $this->echoAvailable &&
			!$this->isReadOnly() && $this->isRegisteredType();
	}

	/**
	 * @param ReviewDetail $detail A freshly validated current finding.
	 * @param UserIdentity $actor The reviewer who initiated the notification.
	 */
	public function canNotify( ReviewDetail $detail, UserIdentity $actor ): bool {
		if ( !$this->isAvailable() ) {
			return false;
		}
		$author = $detail->author;
		if ( !$actor->isRegistered() || !$author || !$author->isRegistered() ) {
			return false;
		}
		if ( $detail->screening->verdict === Verdict::OK ||
			$detail->screening->verdict === Verdict::SOURCE || !$detail->screening->reason
		) {
			return false;
		}
		$title = Title::newFromPageIdentity( $detail->item->page );
		$handle = new MessageHandle( $title );
		return $handle->isValid() &&
			$handle->getGroup()?->getId() === $detail->item->candidate->groupId &&
			$handle->getCode() === $detail->item->candidate->language;
	}

	/**
	 * Claim notification once, then dispatch only after the claim transaction commits.
	 * ACCEPTED means scheduled or dispatched. Delivery depends on Echo preferences.
	 */
	public function notify( Authority $viewer, ReviewDetail $detail ): NotificationStatus {
		if ( !$this->isAvailable() ) {
			return NotificationStatus::UNAVAILABLE;
		}
		$current = $this->queue->actionableDetail( $viewer, $detail->item->id );
		if ( !$current || !$current->humanReview || !in_array( $current->humanReview, [
			HumanReviewVerdict::CORRECT,
			HumanReviewVerdict::MINOR,
			HumanReviewVerdict::UNSURE,
		], true ) ) {
			return NotificationStatus::SKIPPED;
		}
		$actor = $viewer->getUser();
		$author = $current->author;
		if ( !$author || !$this->canNotify( $current, $actor ) ) {
			return NotificationStatus::SKIPPED;
		}
		$db = $this->connections->getPrimaryDatabase();
		$actorId = $this->actors->acquireActorId( $actor, $db );
		$handle = new MessageHandle( Title::newFromPageIdentity( $current->item->page ) );
		$notification = new ReviewNotification(
			$current->item->page,
			[
				'item' => $current->item->id,
				'revision' => $current->item->candidate->edit->revisionId,
				'group' => $current->item->candidate->groupId,
				'language' => $current->item->candidate->language,
				'message' => $handle->getInternalKey(),
				'category' => $current->screening->verdict->value,
			]
		);
		if ( !$this->actions->claim(
			$current->item->id,
			$actorId,
			ReviewActionType::NOTIFY,
			$current->item->candidate->edit->revisionId,
			time(),
			$current->humanReview
		) ) {
			return NotificationStatus::CLAIMED;
		}

		$item = $current->item->id;
		$status = NotificationStatus::ACCEPTED;
		$db->onTransactionCommitOrIdle( function () use ( $notification, $item, $author, $actorId, &$status ): void {
			try {
				$this->notifications->notify( $notification, new RecipientSet( [ $author ] ) );
				$completed = $this->actions->complete(
					$item, $actorId, ReviewActionType::NOTIFY, time()
				);
				if ( !$completed ) {
					$status = NotificationStatus::PENDING;
					LoggerFactory::getInstance( 'TranslationQA' )->warning(
						'Could not record notification completion for item {item}', [ 'item' => $item ]
					);
				}
			} catch ( \Throwable $e ) {
				// The service may have dispatched before throwing; leave pending for reconciliation.
				$status = NotificationStatus::PENDING;
				LoggerFactory::getInstance( 'TranslationQA' )->error(
					'Notification processing failed for item {item} ({errorClass})',
					[ 'item' => $item, 'errorClass' => get_class( $e ) ]
				);
			}
		}, __METHOD__ );
		return $status;
	}

	private function isRegisteredType(): bool {
		global $wgEchoNotifications;
		return isset( $wgEchoNotifications[self::NOTIFICATION_TYPE] );
	}

	private function isReadOnly(): bool {
		return \MediaWiki\MediaWikiServices::getInstance()->getReadOnlyMode()->isReadOnly();
	}
}
