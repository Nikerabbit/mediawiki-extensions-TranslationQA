<?php

namespace MediaWiki\Extension\TranslationQA\Discovery;

use MediaWiki\Content\TextContent;
use MediaWiki\Extension\Translate\MessageGroupProcessing\RevTagStore;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\Translate\SystemUsers\FuzzyBot;
use MediaWiki\Extension\Translate\Utilities\ConfigHelper;
use MediaWiki\Extension\Translate\Utilities\Utilities;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\Cursor;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ExclusionType;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\ScanPage;
use MediaWiki\Extension\TranslationQA\Domain\ScanWindow;
use MediaWiki\Page\PageStore;
use MediaWiki\Revision\RevisionAccessException;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\UserFactory;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\SelectQueryBuilder;
use Wikimedia\Timestamp\ConvertibleTimestamp;

final class TranslationReader implements RevisionDiscovery {
	private const MAX_REPLICA_LAG = 5;
	private const LATEST = IDBAccessObject::READ_LATEST;

	public function __construct(
		private readonly IConnectionProvider $connections,
		private readonly PageStore $pages,
		private readonly RevisionLookup $revisions,
		private readonly UserFactory $users,
		private readonly ConfigHelper $translateConfig,
	) {
	}

	public function scan( ScanWindow $window, ?int $scanId = null ): ScanPage {
		$db = $this->connections->getReplicaDatabase();
		$lag = $db->getLag();
		if ( $lag === false || $lag > self::MAX_REPLICA_LAG ) {
			throw new ReplicaLag();
		}

		$query = $db->newSelectQueryBuilder()
			->select( [ 'rev_timestamp', 'rev_id', 'rev_page', 'rt_revision' ] )
			->from( 'revision' )
			->useIndex( 'rev_timestamp' )
			->leftJoin( 'revtag', null, [
				'rt_page = rev_page',
				'rt_revision = rev_id',
				'rt_type' => RevTagStore::TRANSVER_PROP,
			] )
			->where( [
				$db->expr( 'rev_timestamp', '>=', $db->timestamp( $window->after?->timestamp ?? $window->start ) ),
				$db->expr( 'rev_timestamp', '<', $db->timestamp( $window->end ) ),
			] )
			->orderBy( [ 'rev_timestamp', 'rev_id' ], SelectQueryBuilder::SORT_ASC )
			// One lookahead row tells the caller whether this window is exhausted.
			->limit( $window->limit + 1 )
			->caller( __METHOD__ );
		if ( $scanId !== null ) {
			// A lagging replica can miss an admission. The unique key remains authoritative.
			$query->select( 'tqi_id' )->leftJoin( 'tqa_item', null, [
				'tqi_scan' => $scanId, 'tqi_translation_rev = rev_id',
			] );
		}
		if ( $window->after ) {
			$timestamp = $db->timestamp( $window->after->timestamp );
			$query->andWhere( $db->orExpr( [
				$db->expr( 'rev_timestamp', '>', $timestamp ),
				$db->andExpr( [
					'rev_timestamp' => $timestamp,
					$db->expr( 'rev_id', '>', $window->after->revisionId ),
				] ),
			] ) );
		}

		$rows = [];
		$excluded = [];
		$complete = true;
		foreach ( $query->fetchResultSet() as $row ) {
			if ( count( $rows ) === $window->limit ) {
				$complete = false;
				break;
			}
			$edit = new Cursor( (int)ConvertibleTimestamp::convert( TS_UNIX, $row->rev_timestamp ), (int)$row->rev_id );
			try {
				$result = match ( true ) {
					isset( $row->tqi_id ) => new Exclusion( ExclusionType::PERMANENT, 'already-admitted' ),
					$row->rt_revision === null => new Exclusion( ExclusionType::PERMANENT, 'missing-source-tag' ),
					default => $this->check( (int)$row->rev_page, $edit ),
				};
			} catch ( RevisionAccessException ) {
				// Revisit this revision during overlap without holding up unrelated edits.
				$result = new Exclusion( ExclusionType::UNAVAILABLE, 'read-failed' );
			}
			if ( $result instanceof Exclusion ) {
				$excluded[$result->reason] = ( $excluded[$result->reason] ?? 0 ) + 1;
				$rows[] = $edit;
			} else {
				$rows[] = $result;
			}
		}
		return new ScanPage( $window, $rows, $excluded, $complete );
	}

	public function recheck( Candidate $candidate ): true|Exclusion {
		try {
			$result = $this->check( $candidate->pageId, $candidate->edit );
			if ( $result instanceof Exclusion ) {
				return $result;
			}
			return $result == $candidate ? true : new Exclusion( ExclusionType::STALE, 'identity-changed' );
		} catch ( RevisionAccessException ) {
			return new Exclusion( ExclusionType::UNAVAILABLE, 'read-failed' );
		}
	}

	public function nonPublicRevisions( array $revisionIds ): array|Exclusion {
		try {
			$anonymous = $this->users->newAnonymous();
			$restricted = [];
			foreach ( array_unique( $revisionIds ) as $id ) {
				$revision = $this->revisions->getRevisionById( $id, self::LATEST );
				$page = $revision ? $this->pages->getPageById( $revision->getPageId(), self::LATEST ) : null;
				if ( !$page || $revision->getVisibility() !== 0 || !$anonymous->authorizeRead( 'read', $page ) ) {
					$restricted[] = $id;
				}
			}
			return $restricted;
		} catch ( RevisionAccessException ) {
			return new Exclusion( ExclusionType::UNAVAILABLE, 'read-failed' );
		}
	}

	private function check( int $pageId, Cursor $edit ): Candidate|Exclusion {
		$page = $this->pages->getPageById( $pageId, self::LATEST );
		if ( !$page ) {
			return new Exclusion( ExclusionType::PERMANENT, 'translation-deleted' );
		}
		if ( $page->getLatest() !== $edit->revisionId ) {
			return new Exclusion( ExclusionType::STALE, 'translation-superseded' );
		}

		$anonymous = $this->users->newAnonymous();
		$translation = $this->revisions->getRevisionById( $edit->revisionId, self::LATEST, $page );
		if ( !$translation || $translation->getPageId() !== $pageId ) {
			return new Exclusion( ExclusionType::UNAVAILABLE, 'translation-unavailable' );
		}
		if ( $translation->getVisibility() !== 0 || !$anonymous->authorizeRead( 'read', $page ) ) {
			return new Exclusion( ExclusionType::PERMANENT, 'translation-restricted' );
		}

		$handle = new MessageHandle( Title::newFromPageIdentity( $page ) );
		if ( !$handle->isMessageNamespace() || !$handle->getGroupIds() ) {
			return new Exclusion( ExclusionType::PERMANENT, 'unknown-message' );
		}
		$group = $handle->getGroup();
		if ( !$group || $group->isMeta() ) {
			return new Exclusion( ExclusionType::PERMANENT, 'no-primary-group' );
		}
		$groupId = $group->getId();
		if ( $groupId === '' || strlen( $groupId ) > Candidate::GROUP_BYTES ) {
			return new Exclusion( ExclusionType::PERMANENT, 'invalid-group-id' );
		}
		$sourceLanguage = $group->getSourceLanguage();
		$language = $handle->getCode();
		if ( $handle->isDoc() ) {
			return new Exclusion( ExclusionType::PERMANENT, 'documentation' );
		}
		if ( $sourceLanguage === '' || strlen( $sourceLanguage ) > Candidate::LANGUAGE_BYTES ||
			strlen( $language ) > Candidate::LANGUAGE_BYTES
		) {
			return new Exclusion( ExclusionType::PERMANENT, 'invalid-language-code' );
		}
		if ( $language === '' || $language === $sourceLanguage ) {
			return new Exclusion( ExclusionType::PERMANENT, 'source-edit' );
		}
		if ( !isset( Utilities::getLanguageNames( 'en' )[$language] ) ) {
			return new Exclusion( ExclusionType::PERMANENT, 'unsupported-language' );
		}
		if ( !$this->translateConfig->getTargetLanguageDisabledStatus( $group, $language )->isGood() ) {
			return new Exclusion( ExclusionType::PERMANENT, 'disabled-language' );
		}

		$author = $translation->getUser( RevisionRecord::FOR_PUBLIC );
		if ( !$author ) {
			return new Exclusion( ExclusionType::UNAVAILABLE, 'author-unavailable' );
		}
		$user = $this->users->newFromUserIdentity( $author );
		if ( $author->getName() === FuzzyBot::getName() || $user->isAllowed( 'bot' ) || $user->isBot() ) {
			return new Exclusion( ExclusionType::PERMANENT, 'bot' );
		}

		$db = $this->connections->getPrimaryDatabase();
		$tags = $db->newSelectQueryBuilder()
			->select( [ 'rt_type', 'rt_value' ] )
			->from( 'revtag' )
			->where( [
				'rt_page' => $pageId,
				'rt_revision' => $edit->revisionId,
				'rt_type' => [ RevTagStore::TRANSVER_PROP, RevTagStore::FUZZY_TAG ],
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$sourceId = false;
		foreach ( $tags as $tag ) {
			if ( $tag->rt_type === RevTagStore::FUZZY_TAG ) {
				return new Exclusion( ExclusionType::PERMANENT, 'fuzzy' );
			}
			$sourceId = filter_var( $tag->rt_value, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
		}
		if ( $sourceId === false ) {
			return new Exclusion( ExclusionType::PERMANENT, 'missing-source-tag' );
		}

		$content = $translation->getContentOrThrow( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof TextContent ) {
			return new Exclusion( ExclusionType::PERMANENT, 'non-text-translation' );
		}
		$text = $content->getText();
		if ( MessageHandle::hasFuzzyString( $text ) ) {
			return new Exclusion( ExclusionType::PERMANENT, 'fuzzy' );
		}
		if ( trim( $text ) === '' ) {
			return new Exclusion( ExclusionType::PERMANENT, 'blank-translation' );
		}
		if ( $translation->getParentId() ) {
			$parent = $this->revisions->getRevisionById( $translation->getParentId(), self::LATEST, $page );
			if ( !$parent || $parent->getPageId() !== $pageId ) {
				return new Exclusion( ExclusionType::PERMANENT, 'missing-parent' );
			}
			if ( $parent->isDeleted( RevisionRecord::DELETED_TEXT ) ) {
				return new Exclusion( ExclusionType::PERMANENT, 'parent-restricted' );
			}
			$previous = $parent->getContentOrThrow( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
			if ( $previous instanceof TextContent && $previous->getText() === $text ) {
				return new Exclusion( ExclusionType::PERMANENT, 'unchanged-translation' );
			}
		}

		$sourcePage = $this->pages->getPageByReference( $handle->getTitleForLanguage( $sourceLanguage ), self::LATEST );
		if ( !$sourcePage || $sourcePage->getLatest() !== $sourceId ) {
			return new Exclusion( ExclusionType::STALE, 'source-changed' );
		}
		$source = $this->revisions->getRevisionById( $sourceId, self::LATEST, $sourcePage );
		if ( !$source || $source->getPageId() !== $sourcePage->getId() ) {
			return new Exclusion( ExclusionType::UNAVAILABLE, 'source-unavailable' );
		}
		if ( $source->getVisibility() !== 0 || !$anonymous->authorizeRead( 'read', $sourcePage ) ) {
			return new Exclusion( ExclusionType::PERMANENT, 'source-restricted' );
		}
		$sourceContent = $source->getContentOrThrow( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$sourceContent instanceof TextContent || trim( $sourceContent->getText() ) === '' ) {
			return new Exclusion( ExclusionType::PERMANENT, 'invalid-source-text' );
		}

		return new Candidate(
			$pageId, $edit->revisionId, $sourceId, $edit->timestamp, $groupId, $sourceLanguage, $language
		);
	}
}
