<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

use InvalidArgumentException;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Content\TextContent;
use MediaWiki\Extension\Translate\MessageGroupProcessing\RevTagStore;
use MediaWiki\Extension\Translate\MessageGroups\MessageGroup;
use MediaWiki\Extension\Translate\MessageGroups\WikiPageMessageGroup;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\Translate\PageTranslation\RenderTranslationPageJob;
use MediaWiki\Extension\Translate\SystemUsers\FuzzyBot;
use MediaWiki\Extension\TranslationQA\Storage\ActionStore;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\Page\PageStore;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorStore;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\ReadOnlyMode;

/** Apply Translate's FuzzyBot edit for an explicitly reviewed finding. */
final readonly class OutdateService {
	private const SUMMARY_MESSAGE = 'translationqa-outdate-summary';

	public function __construct(
		private ReviewQueue $queue,
		private ActionStore $actions,
		private PageStore $pages,
		private RevisionLookup $revisions,
		private WikiPageFactory $wikiPages,
		private JobQueueGroup $jobs,
		private RevTagStore $revTags,
		private ReadOnlyMode $readOnlyMode,
		private ActorStore $actors,
		private IConnectionProvider $connections,
	) {
	}

	/** Check eligibility before an API records or changes a human assessment. */
	public function canMark( Authority $reviewer, ReviewDetail $detail ): bool {
		if ( !$reviewer->getUser()->isRegistered() ||
			!$reviewer->isAllowed( ReviewQueue::RIGHT ) || !$reviewer->isAllowed( 'translate-manage' ) ||
			$this->readOnlyMode->isReadOnly() ||
			$this->queue->actionableDetail( $reviewer, $detail->item->id ) === null
		) {
			return false;
		}
		$page = $this->pages->getPageById( $detail->item->candidate->pageId, IDBAccessObject::READ_LATEST );
		return $page !== null && $reviewer->definitelyCan( 'edit', $page );
	}

	public function mark(
		Authority $reviewer,
		int $item,
		int $originalRevision,
		int $now
	): OutdateResult {
		$this->validateIds( $item, $originalRevision, $now );
		$detail = $this->queue->actionableDetail( $reviewer, $item );
		if ( !$detail || !$this->canMark( $reviewer, $detail ) ||
			!in_array( $detail->humanReview, [ HumanReviewVerdict::CORRECT, HumanReviewVerdict::MINOR ], true )
		) {
			return new OutdateResult( OutdateStatus::UNAVAILABLE );
		}

		$candidate = $detail->item->candidate;
		if ( $candidate->edit->revisionId !== $originalRevision ) {
			return new OutdateResult( OutdateStatus::UNAVAILABLE );
		}
		$page = $this->pages->getPageById( $candidate->pageId, IDBAccessObject::READ_LATEST );
		if ( !$page || $page->getLatest() !== $originalRevision ||
			!$reviewer->authorizeRead( 'read', $page ) || !$reviewer->authorizeWrite( 'edit', $page )
		) {
			return new OutdateResult( OutdateStatus::UNAVAILABLE );
		}

		$original = $this->revisions->getRevisionById(
			$originalRevision, IDBAccessObject::READ_LATEST, $page
		);
		if ( !$original || $original->getPageId() !== $candidate->pageId || $original->getVisibility() !== 0 ) {
			return new OutdateResult( OutdateStatus::UNAVAILABLE );
		}
		$content = $original->getContentOrThrow( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof TextContent ) {
			return new OutdateResult( OutdateStatus::UNAVAILABLE );
		}

		$title = Title::newFromPageIdentity( $page );
		$handle = new MessageHandle( $title );
		$group = $handle->isValid() ? $handle->getGroup() : null;
		if ( !$group || $handle->isDoc() || $handle->getCode() !== $candidate->language ||
			$group->getId() !== $candidate->groupId ||
			$group->getSourceLanguage() !== $candidate->sourceLanguage ||
			MessageHandle::hasFuzzyString( $content->getText() ) ||
			$this->revTags->isRevIdFuzzy( $candidate->pageId, $originalRevision )
		) {
			return new OutdateResult( OutdateStatus::UNAVAILABLE );
		}

		$db = $this->connections->getPrimaryDatabase();
		$actor = $this->actors->acquireActorId( $reviewer->getUser(), $db );
		if ( !$this->actions->claim(
			$item, $actor, ReviewActionType::OUTDATE, $originalRevision, $now, $detail->humanReview
		) ) {
			return new OutdateResult( OutdateStatus::CLAIMED );
		}

		$expectedText = MessageHandle::makeFuzzyString( $content->getText() );
		$wikiPage = $this->wikiPages->newFromTitle( $title );
		$updater = $wikiPage->newPageUpdater( FuzzyBot::getUser() );
		$parent = $updater->grabParentRevision();
		if ( !$parent || $parent->getId() !== $originalRevision ) {
			$this->actions->fail( $item, $actor, ReviewActionType::OUTDATE );
			return new OutdateResult( OutdateStatus::FAILED );
		}

		$updater
			->setContent( SlotRecord::MAIN, ContentHandler::makeContent( $expectedText, $title ) )
			->saveRevision(
				CommentStoreComment::newUnsavedComment(
					wfMessage( self::SUMMARY_MESSAGE )->inContentLanguage()->text()
				),
				EDIT_FORCE_BOT | EDIT_UPDATE
			);
		if ( !$updater->getStatus()->isOK() ) {
			$this->actions->fail( $item, $actor, ReviewActionType::OUTDATE );
			return new OutdateResult( OutdateStatus::FAILED );
		}
		$created = $updater->getNewRevision();
		if ( !$created ) {
			return new OutdateResult( OutdateStatus::UNCERTAIN );
		}

		$successor = $this->revisions->getRevisionById(
			$created->getId(), IDBAccessObject::READ_LATEST, $page
		);
		$latest = $this->pages->getPageById( $page->getId(), IDBAccessObject::READ_LATEST );
		if ( !$this->isExpectedSuccessor( $successor, $page->getId(), $originalRevision, $expectedText ) ||
			$latest?->getLatest() !== $created->getId()
		) {
			return new OutdateResult( OutdateStatus::UNCERTAIN );
		}

		// Translate's fuzzy marker is added by deferred PageSaveComplete handlers.
		// Record the verified revision now; never treat an opportunistic marker read as authoritative.
		if ( !$this->actions->complete(
			$item, $actor, ReviewActionType::OUTDATE, $now, $created->getId()
		) ) {
			return new OutdateResult( OutdateStatus::UNCERTAIN );
		}
		$this->queueRenderJob( $group, $handle->getCode() );
		return new OutdateResult( OutdateStatus::SUCCESS, $created->getId() );
	}

	private function isExpectedSuccessor(
		?RevisionRecord $successor,
		int $pageId,
		int $originalRevision,
		string $expectedText
	): bool {
		if ( !$successor || $successor->getPageId() !== $pageId ||
			$successor->getParentId() !== $originalRevision || $successor->getVisibility() !== 0 ||
			!$successor->getUser( RevisionRecord::FOR_PUBLIC )?->equals( FuzzyBot::getUser() )
		) {
			return false;
		}
		$content = $successor->getContentOrThrow( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		return $content instanceof TextContent && $content->getText() === $expectedText;
	}

	private function queueRenderJob( MessageGroup $group, string $language ): void {
		if ( !$group instanceof WikiPageMessageGroup ) {
			return;
		}
		$title = $group->getTitle()->getSubpage( $language );
		if ( !$title || !$title->exists() ) {
			return;
		}
		$job = RenderTranslationPageJob::newJob( $title );
		$job->setSummary( wfMessage( self::SUMMARY_MESSAGE )->inContentLanguage()->text() );
		$this->jobs->lazyPush( [ $job ] );
	}

	private function validateIds( int ...$ids ): void {
		foreach ( $ids as $id ) {
			if ( $id < 1 ) {
				throw new InvalidArgumentException( 'Invalid outdate identifier' );
			}
		}
	}
}
