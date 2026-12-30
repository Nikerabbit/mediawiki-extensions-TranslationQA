<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\TranslationQA\Storage\ActionStore;
use MediaWiki\Permissions\Authority;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Throwable;

/** One explicit follow-up per submission. A failed operation never rewrites an existing review. */
final readonly class FollowUpService {
	public function __construct(
		private ReviewQueue $queue,
		private OutdateService $outdate,
		private ReviewNotificationService $notification,
		private ActionStore $actions,
	) {
	}

	/** @return list<string> Available choices before applying the selected human verdict. */
	public function choices( Authority $viewer, ReviewDetail $detail ): array {
		if ( !$this->queue->allowsActions( $viewer, $detail ) ) {
			return [];
		}
		$options = [];
		$history = $this->actions->history( $detail->item->id );
		foreach ( $history as $row ) {
			if ( $row->tqa_state === 'pending' ) {
				return [];
			}
		}
		if ( $viewer->definitelyCan( 'edit', $detail->item->page ) ) {
			$options[] = 'edit';
		}
		if ( !isset( $history['outdate'] ) && $this->outdate->canMark( $viewer, $detail ) ) {
			$options[] = 'outdate';
		}
		if ( !isset( $history['notify'] ) && $this->notification->canNotify( $detail, $viewer->getUser() ) ) {
			$options[] = 'notify';
		}
		return $options;
	}

	/** @return array|null Null when validation or assessment failed before any action. */
	public function submit(
		Authority $viewer, int $item, HumanReviewVerdict $verdict, string $expected,
		?int $seconds, bool $backtranslated, string $action
	): ?array {
		$detail = $this->queue->actionableDetail( $viewer, $item );
		if ( !$detail || $verdict === HumanReviewVerdict::INCORRECT ||
			( $verdict === HumanReviewVerdict::UNSURE && $action !== 'notify' ) ||
			!in_array( $action, $this->choices( $viewer, $detail ), true )
		) {
			return null;
		}
		$editorUrl = null;
		if ( $action === 'edit' ) {
			$handle = new MessageHandle( Title::newFromPageIdentity( $detail->item->page ) );
			if ( !$handle->isValid() || $handle->getGroup()?->getId() !== $detail->item->candidate->groupId ) {
				return null;
			}
			$editorUrl = SpecialPage::getTitleFor( 'Translate' )->getLocalURL( [
				'group' => $detail->item->candidate->groupId,
				'language' => $detail->item->candidate->language,
				'showMessage' => $handle->getInternalKey(),
			] );
		}
		if ( !$this->queue->assess( $viewer, $item, $verdict, $seconds, $backtranslated, $expected ) ) {
			return null;
		}
		$result = [ 'assessmentSaved' => true, 'followup' => $action ];
		if ( $editorUrl !== null ) {
			return $result + [ 'success' => true, 'status' => 'open', 'editorUrl' => $editorUrl ];
		}
		$revision = $detail->item->candidate->edit->revisionId;
		try {
			$status = $action === 'notify'
				? $this->notification->notify( $viewer, $detail )->value
				: $this->outdate->mark( $viewer, $item, $revision, time() )->status->value;
		} catch ( Throwable ) {
			// A dispatched operation may already have taken effect. Never retry automatically.
			$status = 'uncertain';
		}
		return $result + [
			'success' => in_array( $status, [ 'success', 'accepted' ], true ),
			'status' => $status,
		];
	}
}
