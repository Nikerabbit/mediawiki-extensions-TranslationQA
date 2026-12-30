<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\TranslationQA\Storage\ActionStore;
use MediaWiki\Page\PageStore;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use Wikimedia\Rdbms\IDBAccessObject;

/** Resolve only explicitly shared, still-current findings for an authorized translator. */
final readonly class TranslatorEligibility {
	public function __construct(
		private ActionStore $actions,
		private ReviewQueue $queue,
		private PageStore $pages,
		private RevisionLookup $revisions,
	) {
	}

	public function find( Authority $viewer, int $pageId, int $revisionId ): ?TranslatorFinding {
		if ( $pageId < 1 || $revisionId < 1 ) {
			return null;
		}
		$page = $this->pages->getPageById( $pageId, IDBAccessObject::READ_LATEST );
		if ( !$page || $page->getLatest() !== $revisionId ||
			!$viewer->authorizeRead( 'read', $page ) || !$viewer->definitelyCan( 'edit', $page )
		) {
			return null;
		}
		foreach ( $this->actions->activeForPageRevision( $pageId, $revisionId ) as $action ) {
			$item = (int)$action->tqa_item;
			if ( $action->tqa_type === ReviewActionType::OUTDATE->value ) {
				if ( (int)$action->tqa_successor_revision !== $revisionId ) {
					continue;
				}
				$finding = $this->queue->safeFinding( $viewer, $item, $revisionId );
			} elseif ( $action->tqa_type === ReviewActionType::NOTIFY->value &&
				(int)$action->tqa_original_revision === $revisionId && $viewer->getUser()->isRegistered()
			) {
				$revision = $this->revisions->getRevisionById( $revisionId, IDBAccessObject::READ_LATEST, $page );
				$author = $revision?->getUser( RevisionRecord::FOR_PUBLIC );
				if ( !$author || !$author->equals( $viewer->getUser() ) ) {
					continue;
				}
				$finding = $this->queue->safeFinding( $viewer, $item );
			} else {
				continue;
			}
			if ( $finding ) {
				return $finding;
			}
		}
		return null;
	}
}
