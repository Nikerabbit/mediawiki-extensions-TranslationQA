<?php

namespace MediaWiki\Extension\TranslationQA\Review;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\Permissions\Authority;
use MediaWiki\User\UserFactory;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/** Read-only. Only the fixture scan has decisions during the offline milestone. */
final readonly class ReviewQueue {
	public const RIGHT = 'translationqa-review';
	public const STATES = [
		DecisionDisposition::CANDIDATE,
		DecisionDisposition::NEEDS_CONFIRMATION,
		DecisionDisposition::SOURCE_ISSUE,
		DecisionDisposition::LOW_ISSUE,
	];
	private const PAGE_SIZE = 10;

	public function __construct(
		private bool $enabled,
		private IConnectionProvider $connections,
		private UserFactory $users,
		private RevisionDiscovery $reader,
		private ContextBuilder $context,
	) {
	}

	public function canReview( Authority $viewer ): bool {
		return $this->enabled && $viewer->isAllowed( self::RIGHT );
	}

	/**
	 * Scan a bounded slice even if every result is stale. The cursor is an exclusive
	 * local item ID, never a revision ID. Null result means review is unavailable.
	 * @return array{items:list<ReviewItem>,next:?int}|null
	 */
	public function page(
		Authority $viewer,
		DecisionDisposition $state = DecisionDisposition::CANDIDATE,
		?string $language = null,
		?string $group = null,
		?int $before = null,
	): ?array {
		if ( !$this->canReview( $viewer ) ) {
			return null;
		}
		if ( !in_array( $state, self::STATES, true ) || ( $before !== null && $before < 1 ) ||
			( $language !== null && ( $language === '' || strlen( $language ) > Candidate::LANGUAGE_BYTES ) ) ||
			( $group !== null && ( $group === '' || strlen( $group ) > Candidate::GROUP_BYTES ) )
		) {
			throw new InvalidArgumentException( 'Invalid review filter' );
		}

		$db = $this->connections->getPrimaryDatabase();
		$query = $db->newSelectQueryBuilder()->select( [
			'tqi_id', 'tqi_page', 'tqi_translation_rev', 'tqi_source_rev', 'tqi_documentation_rev',
			'tqi_edit_timestamp', 'tqi_group', 'tqi_source_lang', 'tqi_target_lang', 'tqi_scan',
		] )->from( 'tqa_item' )->join( 'tqa_scan', null, 'tqs_id = tqi_scan' )
			->where( [ 'tqs_mode' => 'fixture', 'tqi_state' => $state->value ] )
			->orderBy( 'tqi_id', SelectQueryBuilder::SORT_DESC )->limit( self::PAGE_SIZE + 1 );
		if ( $language !== null ) {
			$query->andWhere( [ 'tqi_target_lang' => $language ] );
		}
		if ( $group !== null ) {
			$query->andWhere( [ 'tqi_group' => $group ] );
		}
		if ( $before !== null ) {
			$query->andWhere( $db->expr( 'tqi_id', '<', $before ) );
		}
		$rows = iterator_to_array( $query->caller( __METHOD__ )->fetchResultSet(), false );
		$next = null;
		if ( count( $rows ) > self::PAGE_SIZE ) {
			array_pop( $rows );
			$next = (int)end( $rows )->tqi_id;
		}
		$items = $rows ? $this->visibleItems( $db, $viewer, $state, $rows ) : [];
		return [ 'items' => $items, 'next' => $next ];
	}

	/**
	 * @param IReadableDatabase $db
	 * @param Authority $viewer
	 * @param DecisionDisposition $state
	 * @param list<\stdClass> $rows
	 * @return list<ReviewItem>
	 */
	private function visibleItems(
		IReadableDatabase $db, Authority $viewer, DecisionDisposition $state, array $rows
	): array {
		$members = $db->newSelectQueryBuilder()->select( [
			'tqm_item', 'tqm_stage', 'tqm_fingerprint', 'tqr_stage', 'tqr_id', 'tqr_scan',
			'tqr_state', 'tqr_restricted', 'tqd_verdict', 'tqd_reason_purged',
		] )->from( 'tqa_member' )->join( 'tqa_request', null, 'tqr_id = tqm_request' )
			->leftJoin( 'tqa_decision', null, 'tqd_member = tqm_id' )
			->where( [ 'tqm_item' => array_column( $rows, 'tqi_id' ) ] )
			->caller( __METHOD__ )->fetchResultSet();
		$byItem = [];
		$requests = [];
		foreach ( $members as $member ) {
			$byItem[$member->tqm_item][] = $member;
			$requests[$member->tqr_id] = true;
		}
		if ( !$requests ) {
			return [];
		}
		$dependencies = $this->visibleDependencies( $db, $viewer, array_keys( $requests ) );
		$items = [];
		foreach ( $rows as $row ) {
			$stages = $byItem[$row->tqi_id] ?? [];
			$verdicts = [];
			foreach ( $stages as $member ) {
				$verdict = Verdict::tryFrom( $member->tqd_verdict ?? '' );
				if ( !$verdict || $member->tqr_state !== 'valid' || $member->tqr_restricted !== null ||
					$member->tqd_reason_purged !== null || $member->tqr_scan !== $row->tqi_scan ||
					$member->tqm_stage !== $member->tqr_stage || isset( $verdicts[$member->tqm_stage] ) ||
					empty( $dependencies[$member->tqr_id] )
				) {
					continue 2;
				}
				$verdicts[$member->tqm_stage] = $verdict;
			}
			$screening = $verdicts[Stage::SCREENING->value] ?? null;
			$confirmation = $verdicts[Stage::CONFIRMATION->value] ?? null;
			if ( !$screening || ( $state === DecisionDisposition::CANDIDATE && !$confirmation ) ) {
				continue;
			}
			$candidate = ScanStore::candidateFromRow( $row );
			if ( $this->reader->recheck( $candidate ) instanceof Exclusion ) {
				continue;
			}
			$current = $this->context->prepare( $candidate );
			if ( !$current instanceof PreparedContext ||
				$current->documentationRevisionId !== ( $row->tqi_documentation_rev === null
					? null : (int)$row->tqi_documentation_rev )
			) {
				continue;
			}
			foreach ( $stages as $member ) {
				$pages = $dependencies[$member->tqr_id];
				if ( $current->input->fingerprint() !== $member->tqm_fingerprint ||
					array_diff( $current->revisionIds, array_keys( $pages ) )
				) {
					continue 2;
				}
			}
			$items[] = new ReviewItem(
				(int)$row->tqi_id, $dependencies[$stages[0]->tqr_id][$candidate->edit->revisionId],
				$candidate, $screening, $confirmation
			);
		}
		return $items;
	}

	/**
	 * Missing or hidden neighbours invalidate the whole request for this viewer.
	 * @param IReadableDatabase $db
	 * @param Authority $viewer
	 * @param list<int> $requests
	 * @return array<int,array<int,PageIdentityValue>>
	 */
	private function visibleDependencies( IReadableDatabase $db, Authority $viewer, array $requests ): array {
		$rows = $db->newSelectQueryBuilder()->select( [
			'tqrr_request', 'tqrr_revision', 'rev_deleted', 'page_id', 'page_namespace', 'page_title',
		] )->from( 'tqa_request_revision' )->leftJoin( 'revision', null, 'rev_id = tqrr_revision' )
			->leftJoin( 'page', null, 'page_id = rev_page' )->where( [ 'tqrr_request' => $requests ] )
			->caller( __METHOD__ )->fetchResultSet();
		$anonymous = $this->users->newAnonymous();
		$blocked = [];
		$pages = [];
		foreach ( $rows as $row ) {
			$id = (int)$row->tqrr_request;
			if ( !$row->page_id || (int)$row->rev_deleted !== 0 ) {
				$blocked[$id] = true;
				continue;
			}
			$page = PageIdentityValue::localIdentity( (int)$row->page_id, (int)$row->page_namespace, $row->page_title );
			if ( !$anonymous->authorizeRead( 'read', $page ) || !$viewer->authorizeRead( 'read', $page ) ) {
				$blocked[$id] = true;
				continue;
			}
			$pages[$id][(int)$row->tqrr_revision] = $page;
		}
		return array_diff_key( $pages, $blocked );
	}
}
