<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWiki\Extension\TranslationQA\Storage\ActionStore;
use MediaWiki\Notification\NotificationService;
use MediaWiki\Notification\RecipientSet;
use MediaWiki\Notification\Types\WikiNotification;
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
		if ( !$actor->isRegistered() || !$author || !$author->isRegistered() || $author->equals( $actor ) ) {
			return false;
		}
		$stage = $detail->confirmation && $detail->confirmation->verdict !== Verdict::OK
			? $detail->confirmation : $detail->screening;
		if ( $stage->verdict === Verdict::OK || $stage->verdict === Verdict::SOURCE || !$stage->reason ) {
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
	 * A deferred dispatch is reported as PENDING; ACCEPTED means Echo's service
	 * accepted the request, not that user preferences allowed delivery.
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
		$stage = $current->confirmation && $current->confirmation->verdict !== Verdict::OK
			? $current->confirmation : $current->screening;
		$notification = new WikiNotification(
			self::NOTIFICATION_TYPE,
			$current->item->page,
			$actor,
			[
				'item' => $current->item->id,
				'revision' => $current->item->candidate->edit->revisionId,
				'group' => $current->item->candidate->groupId,
				'language' => $current->item->candidate->language,
				'message' => $handle->getInternalKey(),
				'category' => $stage->verdict->value,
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
		$status = NotificationStatus::PENDING;
		$db->onTransactionCommitOrIdle( function () use ( $notification, $item, $author, $actorId, &$status ): void {
			try {
				$this->notifications->notify( $notification, new RecipientSet( [ $author ] ) );
				$completed = $this->actions->complete(
					$item, $actorId, ReviewActionType::NOTIFY, time()
				);
				$status = $completed ? NotificationStatus::ACCEPTED : NotificationStatus::PENDING;
			} catch ( \Throwable ) {
				// The service may have dispatched before throwing; leave pending for reconciliation.
				$status = NotificationStatus::PENDING;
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
