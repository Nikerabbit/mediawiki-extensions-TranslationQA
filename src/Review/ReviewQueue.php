<?php

namespace MediaWiki\Extension\TranslationQA\Review;

use InvalidArgumentException;
use MediaWiki\Content\TextContent;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\Translate\SystemUsers\FuzzyBot;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Evaluation\Severity;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWiki\Extension\TranslationQA\Storage\ActionStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\Page\PageStore;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorStore;
use MediaWiki\User\UserFactory;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\RawSQLExpression;
use Wikimedia\Rdbms\SelectQueryBuilder;

/** Keep synthetic findings separate and revalidate evidence before reviews and follow-ups. */
final readonly class ReviewQueue {
	public const RIGHT = 'translationqa-review';
	public const STATES = [
		DecisionDisposition::CANDIDATE,
		DecisionDisposition::NEEDS_CONFIRMATION,
		DecisionDisposition::SOURCE_ISSUE,
		DecisionDisposition::LOW_ISSUE,
	];
	private const PAGE_SIZE = 10;
	private const NAVIGATION_WINDOW = 10;
	private const SUMMARY_COUNT_LIMIT = 1000;
	public bool $live;

	public function __construct(
		private bool $enabled,
		private IConnectionProvider $connections,
		private ActorStore $actors,
		private UserFactory $users,
		private PageStore $pages,
		private RevisionDiscovery $reader,
		private ContextBuilder $context,
		private RevisionLookup $revisions,
		private string $mode,
		private ActionStore $actions,
	) {
		$this->live = $mode !== 'dry-run';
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
		?string $translator = null,
		HumanReviewFilter $assessment = HumanReviewFilter::UNREVIEWED,
		FollowUpFilter $followup = FollowUpFilter::ALL,
	): ?array {
		if ( !$this->canReview( $viewer ) ) {
			return null;
		}
		$this->validateFilters( $state, $language, $group, $translator, $before );

		$db = $this->connections->getPrimaryDatabase();
		$query = $this->filteredItemQuery( $db, $state, $language, $group, $translator, $assessment, $followup )
			->orderBy( 'tqi_id', SelectQueryBuilder::SORT_DESC )->limit( self::PAGE_SIZE + 1 );
		if ( $before !== null ) {
			$query->andWhere( $db->expr( 'tqi_id', '<', $before ) );
		}
		$rows = iterator_to_array( $query->caller( __METHOD__ )->fetchResultSet(), false );
		$next = null;
		if ( count( $rows ) > self::PAGE_SIZE ) {
			array_pop( $rows );
			$next = (int)end( $rows )->tqi_id;
		}
		/** @var list<ReviewItem> $items */
		$items = $this->filteredRows( $db, $viewer, $rows, $followup );
		return [ 'items' => $items, 'next' => $next ];
	}

	/**
	 * Find adjacent currently visible findings in the filtered ID order.
	 *
	 * The before cursor is intentionally not accepted: detail navigation follows
	 * the filtered queue, rather than being limited to the page that opened it.
	 *
	 * @return array{previous:?int,next:?int,limited:bool}|null
	 */
	public function navigation(
		Authority $viewer,
		int $id,
		DecisionDisposition $state = DecisionDisposition::CANDIDATE,
		?string $language = null,
		?string $group = null,
		?string $translator = null,
		HumanReviewFilter $assessment = HumanReviewFilter::UNREVIEWED,
		FollowUpFilter $followup = FollowUpFilter::ALL,
	): ?array {
		if ( !$this->canReview( $viewer ) || $id < 1 ) {
			return null;
		}
		$this->validateFilters( $state, $language, $group, $translator );
		$db = $this->connections->getPrimaryDatabase();
		$newer = $this->navigationRows(
			$db, $state, $language, $group, $translator, $assessment, $followup, $id, true
		);
		$older = $this->navigationRows(
			$db, $state, $language, $group, $translator, $assessment, $followup, $id, false
		);
		$visibleNewer = $this->filteredRows( $db, $viewer, $newer, $followup, true );
		$visibleOlder = $this->filteredRows( $db, $viewer, $older, $followup, true );
		return [
			'previous' => $visibleNewer ? $visibleNewer[0]->id : null,
			'next' => $visibleOlder ? $visibleOlder[0]->id : null,
			'limited' => ( $newer && !$visibleNewer && count( $newer ) === self::NAVIGATION_WINDOW ) ||
				( $older && !$visibleOlder && count( $older ) === self::NAVIGATION_WINDOW ),
		];
	}

	/**
	 * Canonicalize without disclosing whether the account exists.
	 *
	 * @throws InvalidArgumentException
	 */
	public function normalizeTranslator( string $name ): string {
		if ( strlen( $name ) > 255 || preg_match( '//u', $name ) !== 1 ||
			preg_match( '/[\x00-\x1f\x7f]/', $name ) ) {
			throw new InvalidArgumentException( 'Invalid review filter' );
		}
		$user = $this->users->newFromName( $name );
		if ( !$user ) {
			throw new InvalidArgumentException( 'Invalid review filter' );
		}
		return $user->getName();
	}

	private function validateFilters(
		DecisionDisposition $state,
		?string $language,
		?string $group,
		?string $translator,
		?int $before = null
	): void {
		if ( !in_array( $state, self::STATES, true ) || ( $before !== null && $before < 1 ) ||
			( $language !== null && ( $language === '' || strlen( $language ) > Candidate::LANGUAGE_BYTES ) ) ||
			( $group !== null && ( $group === '' || strlen( $group ) > Candidate::GROUP_BYTES ) ) ||
			( $translator !== null && $translator === '' )
		) {
			throw new InvalidArgumentException( 'Invalid review filter' );
		}
	}

	private function filteredItemQuery(
		IReadableDatabase $db,
		DecisionDisposition $state,
		?string $language,
		?string $group,
		?string $translator,
		HumanReviewFilter $assessment,
		FollowUpFilter $followup
	): SelectQueryBuilder {
		$query = $this->itemQuery( $db )->andWhere( [ 'tqi_state' => $state->value ] );
		$this->addAssessmentFilter( $query, $assessment );
		if ( $followup !== FollowUpFilter::ALL ) {
			$effects = $query->newSubquery()->select( '1' )->from( 'tqa_action' )
				->where( [ 'tqa_item = tqi_id', $db->expr( 'tqa_completed', '!=', null ) ] );
			if ( $followup !== FollowUpFilter::NONE ) {
				$effects->andWhere( [ 'tqa_type' => $followup->value ] );
			}
			$operator = $followup === FollowUpFilter::NONE ? 'NOT EXISTS' : 'EXISTS';
			$query->andWhere( new RawSQLExpression( $operator . '(' . $effects->getSQL() . ')' ) );
		}
		if ( $translator !== null ) {
			$query->join( 'revision', null, 'rev_id = tqi_translation_rev' )
				->join( 'actor', null, 'actor_id = rev_actor' )
				->andWhere( [
					'actor_name' => $this->normalizeTranslator( $translator ),
					$db->expr( 'actor_user', '!=', null ),
					'rev_deleted' => 0,
				] );
		}
		if ( $language !== null ) {
			$query->andWhere( [ 'tqi_target_lang' => $language ] );
		}
		if ( $group !== null ) {
			$query->andWhere( [ 'tqi_group' => $group ] );
		}
		return $query;
	}

	private function addAssessmentFilter(
		SelectQueryBuilder $query,
		HumanReviewFilter $assessment
	): void {
		if ( $assessment === HumanReviewFilter::ALL ) {
			return;
		}
		$subquery = $query->newSubquery()->select( '1' )->from( 'tqa_human_review' )
			->where( [ 'tqh_item = tqi_id' ] );
		$verdict = $assessment->verdict();
		if ( $verdict !== null ) {
			$subquery->andWhere( [ 'tqh_verdict' => $verdict->value ] );
		}
		$operator = $assessment === HumanReviewFilter::UNREVIEWED ? 'NOT EXISTS' : 'EXISTS';
		$query->andWhere( new RawSQLExpression( $operator . '(' . $subquery->getSQL() . ')' ) );
	}

	/**
	 * @return list<\stdClass>
	 */
	private function navigationRows(
		IReadableDatabase $db,
		DecisionDisposition $state,
		?string $language,
		?string $group,
		?string $translator,
		HumanReviewFilter $assessment,
		FollowUpFilter $followup,
		int $id,
		bool $newer
	): array {
		$operator = $newer ? '>' : '<';
		$order = $newer ? SelectQueryBuilder::SORT_ASC : SelectQueryBuilder::SORT_DESC;
		return iterator_to_array( $this->filteredItemQuery(
			$db, $state, $language, $group, $translator, $assessment, $followup
		)
			->andWhere( $db->expr( 'tqi_id', $operator, $id ) )
			->orderBy( 'tqi_id', $order )->limit( self::NAVIGATION_WINDOW )
			->caller( __METHOD__ )->fetchResultSet(), false );
	}

	/**
	 * Only explicit history filters may show a validated FuzzyBot successor.
	 * @param IReadableDatabase $db
	 * @param Authority $viewer
	 * @param list<\stdClass> $rows
	 * @return list<ReviewItem>
	 */
	private function filteredRows(
		IReadableDatabase $db, Authority $viewer, array $rows, FollowUpFilter $filter, bool $firstOnly = false
	): array {
		if ( !$rows ) {
			return [];
		}
		if ( $filter !== FollowUpFilter::OUTDATE && $filter !== FollowUpFilter::NOTIFY ) {
			/** @var list<ReviewItem> $visible */
			$visible = $this->visibleItems( $db, $viewer, $rows, firstOnly: $firstOnly );
			return $visible;
		}
		$items = [];
		foreach ( $rows as $row ) {
			$detail = $this->historyDetail( $viewer, (int)$row->tqi_id );
			if ( !$detail && $filter === FollowUpFilter::NOTIFY ) {
				$detail = $this->detail( $viewer, (int)$row->tqi_id );
			}
			if ( $detail ) {
				$items[] = $detail->item;
				if ( $firstOnly ) {
					break;
				}
			}
		}
		return $items;
	}

	/** Read-only detail, never used for assessments, actions or translator access. */
	public function historyDetail( Authority $viewer, int $id ): ?ReviewDetail {
		if ( !$this->canReview( $viewer ) || $id < 1 ) {
			return null;
		}
		$action = $this->actions->history( $id )['outdate'] ?? null;
		return $action && $action->tqa_completed !== null
			? $this->detailForSuccessor( $viewer, $id, (int)$action->tqa_successor_revision )
			: null;
	}

	/** Return only a currently reviewable finding, without revealing why one is unavailable. */
	public function detail( Authority $viewer, int $id ): ?ReviewDetail {
		if ( !$this->canReview( $viewer ) ) {
			return null;
		}
		$db = $this->connections->getPrimaryDatabase();
		$actor = $this->actorId( $viewer, $db );
		return $this->detailForViewer( $viewer, $id, $actor );
	}

	/**
	 * Validate a finding for a viewer without requiring the review right.
	 * The returned detail is for internal projection only.
	 */
	private function detailForViewer( Authority $viewer, int $id, ?int $actor = null ): ?ReviewDetail {
		if ( $id < 1 ) {
			return null;
		}
		$db = $this->connections->getPrimaryDatabase();
		$row = $this->itemQuery( $db )->andWhere( [
			'tqi_id' => $id,
			'tqi_state' => array_map( static fn ( DecisionDisposition $state ) => $state->value, self::STATES ),
		] )->caller( __METHOD__ )->fetchRow();
		if ( !$row ) {
			return null;
		}
		$result = $this->visibleItems( $db, $viewer, [ $row ], true, false, $actor )[0] ?? null;
		return $result instanceof ReviewDetail ? $result : null;
	}

	/**
	 * Validate the explicitly recorded FuzzyBot successor of an outdate action.
	 * The original finding remains the source of the projected explanation.
	 */
	private function detailForSuccessor( Authority $viewer, int $id, int $revisionId ): ?ReviewDetail {
		if ( $id < 1 || $revisionId < 1 ) {
			return null;
		}
		$db = $this->connections->getPrimaryDatabase();
		$row = $this->itemQuery( $db )->andWhere( [
			'tqi_id' => $id,
			'tqi_state' => array_map( static fn ( DecisionDisposition $state ) => $state->value, self::STATES ),
		] )->caller( __METHOD__ )->fetchRow();
		if ( !$row || (int)$row->tqi_translation_rev === $revisionId ) {
			return null;
		}
		$page = $this->pages->getPageById( (int)$row->tqi_page, IDBAccessObject::READ_LATEST );
		if ( !$page ) {
			return null;
		}
		$original = $this->revisions->getRevisionById(
			(int)$row->tqi_translation_rev, IDBAccessObject::READ_LATEST, $page
		);
		$successor = $this->revisions->getRevisionById( $revisionId, IDBAccessObject::READ_LATEST, $page );
		if ( !$original || !$successor || $page->getLatest() !== $revisionId ||
			$original->getPageId() !== (int)$row->tqi_page || $successor->getPageId() !== (int)$row->tqi_page ||
			$original->getVisibility() !== 0 || $successor->getVisibility() !== 0 ||
			$successor->getParentId() !== $original->getId()
		) {
			return null;
		}
		$author = $successor->getUser( RevisionRecord::FOR_PUBLIC );
		$originalContent = $original->getContentOrThrow( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		$successorContent = $successor->getContentOrThrow( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$author || $author->getName() !== FuzzyBot::getName() ||
			!$originalContent instanceof TextContent || !$successorContent instanceof TextContent ||
			MessageHandle::makeFuzzyString( $originalContent->getText() ) !== $successorContent->getText()
		) {
			return null;
		}
		$handle = new MessageHandle( Title::newFromPageIdentity( $page ) );
		if ( $handle->getGroup()?->getId() !== $row->tqi_group ||
			$handle->getGroup()?->getSourceLanguage() !== $row->tqi_source_lang ||
			MessageHandle::hasFuzzyString( $originalContent->getText() )
		) {
			return null;
		}

		// Rebuild current source and documentation, but compare the original input
		// and dependency IDs against every stored stage, including the translation.
		$successorRow = clone $row;
		$successorRow->tqi_translation_rev = $revisionId;
		$successorRow->tqi_edit_timestamp = $successor->getTimestamp();
		$current = $this->context->prepare( ScanStore::candidateFromRow( $successorRow ) );
		if ( !$current instanceof PreparedContext ) {
			return null;
		}
		$fields = $current->input->fields();
		$input = new ModelInput(
			$fields['sourceLanguage'], $fields['language'], $fields['source'],
			$originalContent->getText(), $fields['documentation'] ?? null
		);
		$originalContext = new PreparedContext(
			ScanStore::candidateFromRow( $row ), $input, $current->documentationRevisionId,
			array_values( array_diff( $current->revisionIds, [ $revisionId ] ) )
		);
		$result = $this->visibleItems( $db, $viewer, [ $row ], true, false, null, $originalContext )[0] ?? null;
		return $result instanceof ReviewDetail ? $result : null;
	}

	/** Revalidate the original evidence before any follow-up, including an editor launch. */
	public function actionableDetail( Authority $viewer, int $id ): ?ReviewDetail {
		$detail = $this->detail( $viewer, $id );
		return $detail && $this->allowsActions( $viewer, $detail ) ? $detail : null;
	}

	/** Preflight for a detail already checked by the review queue. */
	public function allowsActions( Authority $viewer, ReviewDetail $detail ): bool {
		return $this->mode === 'live' && $this->canReview( $viewer ) &&
			$viewer->getUser()->isRegistered() && $this->project( $detail ) !== null;
	}

	/** @internal Only call after TranslatorEligibility has verified an active share and viewer. */
	public function safeFinding(
		Authority $viewer, int $id, ?int $successorRevision = null
	): ?TranslatorFinding {
		if ( !$this->enabled || $this->mode !== 'live' ) {
			return null;
		}
		$detail = $successorRevision === null
			? $this->detailForViewer( $viewer, $id )
			: $this->detailForSuccessor( $viewer, $id, $successorRevision );
		return $detail ? $this->project( $detail ) : null;
	}

	private function project( ReviewDetail $detail ): ?TranslatorFinding {
		if ( $detail->screening->verdict === Verdict::SOURCE || $detail->confirmation?->verdict === Verdict::SOURCE ) {
			return null;
		}
		$stage = $detail->confirmation && $detail->confirmation->verdict !== Verdict::OK
			? $detail->confirmation : $detail->screening;
		if ( $stage->verdict === Verdict::OK || $stage->verdict === Verdict::SOURCE ||
			$stage->reason === null || trim( $stage->reason ) === ''
		) {
			return null;
		}
		return new TranslatorFinding( $stage->verdict, $stage->reason );
	}

	private function actorId( Authority $viewer, IReadableDatabase $db ): ?int {
		$user = $viewer->getUser();
		return $user->isRegistered() ? $this->actors->findActorId( $user, $db ) : null;
	}

	/**
	 * Record or revise the assessment belonging to the reviewing authority.
	 *
	 * @return bool False when the finding is unavailable or stale.
	 */
	public function assess(
		Authority $reviewer,
		int $id,
		HumanReviewVerdict $verdict,
		?int $duration = null,
		bool $backtranslated = false,
		?string $expected = null
	): bool {
		if ( $duration !== null && ( $duration < 0 || $duration > 2147483647 ) ) {
			throw new InvalidArgumentException( 'Invalid assessment duration' );
		}
		if ( !$reviewer->getUser()->isRegistered() || !$this->detail( $reviewer, $id ) ) {
			return false;
		}
		$db = $this->connections->getPrimaryDatabase();
		return $db->doAtomicSection( __METHOD__, function ( IDatabase $db, string $caller ) use (
			$id, $reviewer, $verdict, $expected, $duration, $backtranslated
		): bool {
			// Use the same lock order as ActionStore::claim, including for a first assessment.
			$item = $db->newSelectQueryBuilder()->select( 'tqi_id' )->from( 'tqa_item' )
				->where( [ 'tqi_id' => $id ] )->forUpdate()->caller( $caller )->fetchField();
			if ( $item === false ) {
				return false;
			}
			$actor = $this->actors->acquireActorId( $reviewer->getUser(), $db );
			$key = [ 'tqh_item' => $id, 'tqh_actor' => $actor ];
			$previous = $db->newSelectQueryBuilder()->select( 'tqh_verdict' )->from( 'tqa_human_review' )
				->where( $key )->forUpdate()->caller( $caller )->fetchField();
			if ( $expected !== null && $expected !== ( $previous === false ? 'none' : $previous ) ) {
				return false;
			}
			if ( $expected !== null && $previous === $verdict->value ) {
				return true;
			}
			$pending = $db->newSelectQueryBuilder()->select( '1' )->from( 'tqa_action' )
				->where( [ 'tqa_item' => $id, 'tqa_actor' => $actor, 'tqa_state' => 'pending' ] )
				->forUpdate()->caller( $caller )->fetchField();
			if ( $pending !== false ) {
				return false;
			}
			if ( $verdict === HumanReviewVerdict::INCORRECT ) {
				$this->actions->withdraw( $id, $actor, time() );
			}
			$values = [
				'tqh_verdict' => $verdict->value,
				'tqh_timestamp' => $db->timestamp(),
				'tqh_duration' => $duration,
				'tqh_backtranslated' => $backtranslated,
			];
			$db->newInsertQueryBuilder()->insertInto( 'tqa_human_review' )->row( $key + $values )
				->onDuplicateKeyUpdate()->uniqueIndexFields( array_keys( $key ) )
				->set( $values )->caller( $caller )->execute();
			return true;
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/** Keep scan selection shared by the queue and direct lookups. */
	private function itemQuery( IReadableDatabase $db ): SelectQueryBuilder {
		return $db->newSelectQueryBuilder()->select( [
			'tqi_id', 'tqi_page', 'tqi_translation_rev', 'tqi_source_rev', 'tqi_documentation_rev',
			'tqi_edit_timestamp', 'tqi_group', 'tqi_source_lang', 'tqi_target_lang', 'tqi_scan', 'tqi_state',
		] )->from( 'tqa_item' )->join( 'tqa_scan', null, 'tqs_id = tqi_scan' )
			->where( [ 'tqs_mode' => $this->live ? 'live' : 'fixture' ] );
	}

	/**
	 * @param IReadableDatabase $db
	 * @param Authority $viewer
	 * @param list<\stdClass> $rows
	 * @param bool $detail Load stored decision details only for a direct lookup
	 * @param bool $firstOnly Stop rebuilding contexts after finding a navigation target.
	 * @return list<ReviewItem|ReviewDetail>
	 */
	private function visibleItems(
		IReadableDatabase $db, Authority $viewer, array $rows, bool $detail = false, bool $firstOnly = false,
		?int $actor = null, ?PreparedContext $originalContext = null
	): array {
		$query = $db->newSelectQueryBuilder()->select( [
			'tqm_item', 'tqm_stage', 'tqm_fingerprint', 'tqr_stage', 'tqr_id', 'tqr_scan',
			'tqr_state', 'tqr_restricted', 'tqd_verdict', 'tqd_reason_purged',
		] )->from( 'tqa_member' )->join( 'tqa_request', null, 'tqr_id = tqm_request' )
			->leftJoin( 'tqa_decision', null, 'tqd_member = tqm_id' )
			->where( [ 'tqm_item' => array_column( $rows, 'tqi_id' ) ] );
		if ( $detail ) {
			$query->select( [ 'tqr_model', 'tqd_severity', 'tqd_reason' ] );
			if ( $actor !== null ) {
				$query->leftJoin( 'tqa_human_review', null, [
					'tqh_item = tqm_item', 'tqh_actor' => $actor,
				] )->select( [ 'tqh_verdict', 'tqh_timestamp' ] );
			}
		}
		$members = $query->caller( __METHOD__ )->fetchResultSet();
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
			$humanReview = null;
			foreach ( $stages as $member ) {
				$humanReview ??= HumanReviewVerdict::tryFrom( $member->tqh_verdict ?? '' );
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
			if ( !$screening || ( $row->tqi_state === DecisionDisposition::CANDIDATE->value && !$confirmation ) ) {
				continue;
			}
			$candidate = ScanStore::candidateFromRow( $row );
			if ( !$originalContext && $this->reader->recheck( $candidate ) instanceof Exclusion ) {
				continue;
			}
			$current = $originalContext ?? $this->context->prepare( $candidate );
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
			$item = new ReviewItem(
				(int)$row->tqi_id, $dependencies[$stages[0]->tqr_id][$candidate->edit->revisionId],
				$candidate, $screening, $confirmation
			);
			if ( !$detail ) {
				$items[] = $item;
				if ( $firstOnly ) {
					break;
				}
				continue;
			}
			if ( !$this->currentNeighbours( $db, $stages, $dependencies, $item->id ) ) {
				continue;
			}
			$decisions = [];
			foreach ( $stages as $member ) {
				$severity = Severity::tryFrom( $member->tqd_severity ?? '' );
				if ( !$severity || !is_string( $member->tqr_model ) ) {
					continue 2;
				}
				$decisions[$member->tqm_stage] = new ReviewStage(
					$member->tqr_model, $verdicts[$member->tqm_stage], $severity, $member->tqd_reason
				);
			}
			$revision = $this->revisions->getRevisionById( $candidate->edit->revisionId, IDBAccessObject::READ_LATEST );
			if ( !$revision || $revision->getPageId() !== $candidate->pageId || $revision->getVisibility() !== 0 ) {
				continue;
			}
			$items[] = new ReviewDetail(
				$item, $current, $decisions[Stage::SCREENING->value],
				$decisions[Stage::CONFIRMATION->value] ?? null,
				$revision->getUser( RevisionRecord::FOR_PUBLIC ),
				$revision->getParentId() ?: null,
				$humanReview,
				$stages[0]->tqh_timestamp ?? null
			);
		}

		return $items;
	}

	/**
	 * The selected item was checked above. Rebuild the other inputs in both requests.
	 * @param IReadableDatabase $db
	 * @param list<\stdClass> $stages
	 * @param array<int,array<int,PageIdentityValue>> $dependencies
	 * @param int $selected
	 */
	private function currentNeighbours(
		IReadableDatabase $db, array $stages, array $dependencies, int $selected
	): bool {
		$requestIds = array_column( $stages, 'tqr_id' );
		$rows = $db->newSelectQueryBuilder()->select( [
			'tqm_request', 'tqm_stage', 'tqm_fingerprint',
			'tqi_id', 'tqi_page', 'tqi_translation_rev', 'tqi_source_rev', 'tqi_documentation_rev',
			'tqi_edit_timestamp', 'tqi_group', 'tqi_source_lang', 'tqi_target_lang', 'tqi_scan',
			'tqr_scan', 'tqr_stage',
		] )->from( 'tqa_member' )->join( 'tqa_request', null, 'tqr_id = tqm_request' )
			->leftJoin( 'tqa_item', null, 'tqi_id = tqm_item' )
			->where( [ 'tqm_request' => $requestIds ] )->caller( __METHOD__ )->fetchResultSet();
		$seen = [];
		foreach ( $rows as $row ) {
			if ( $row->tqi_id === null || $row->tqi_scan !== $row->tqr_scan ||
				$row->tqm_stage !== $row->tqr_stage || empty( $dependencies[$row->tqm_request] )
			) {
				return false;
			}
			$seen[$row->tqm_request] = true;
			if ( (int)$row->tqi_id === $selected ) {
				continue;
			}
			$candidate = ScanStore::candidateFromRow( $row );
			if ( $this->reader->recheck( $candidate ) instanceof Exclusion ) {
				return false;
			}
			$current = $this->context->prepare( $candidate );
			if ( !$current instanceof PreparedContext ||
				$current->documentationRevisionId !== ( $row->tqi_documentation_rev === null
					? null : (int)$row->tqi_documentation_rev ) ||
				$current->input->fingerprint() !== $row->tqm_fingerprint ||
				array_diff( $current->revisionIds, array_keys( $dependencies[$row->tqm_request] ) )
			) {
				return false;
			}
		}
		return count( $seen ) === count( array_unique( $requestIds ) );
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

	/**
	 * Return bounded operational totals for the configured scan, without reading
	 * decisions, request bodies or per-item freshness state.
	 * @return array{
	 * 	mode:string,
	 * 	status:'no-run'|'ready',
	 * 	counts?:array<string,array{count:int,capped:bool}>,
	 * 	progress?:array<string,array{count:int,capped:bool}>
	 * }|null
	 */
	public function summary(
		Authority $viewer,
		?DecisionDisposition $state = null,
		?string $language = null,
		?string $group = null,
		?string $translator = null,
		FollowUpFilter $followup = FollowUpFilter::ALL
	): ?array {
		if ( !$this->canReview( $viewer ) ) {
			return null;
		}
		$this->validateFilters( $state ?? self::STATES[0], $language, $group, $translator );
		$db = $this->connections->getReplicaDatabase();
		$scanMode = $this->live ? 'live' : 'fixture';
		$scan = $db->newSelectQueryBuilder()->select( 'tqs_id' )->from( 'tqa_scan' )
			->where( [ 'tqs_mode' => $scanMode ] )->caller( __METHOD__ )->fetchField();
		if ( $scan === false ) {
			return [ 'mode' => $this->mode, 'status' => 'no-run' ];
		}
		$scanId = (int)$scan;
		$awaiting = $this->boundedCount( $db, $scanId, [ 'ready', 'awaiting' ] );
		$evaluatedStates = array_column( DecisionDisposition::cases(), 'value' );
		$evaluated = $this->boundedCount( $db, $scanId, $evaluatedStates );
		$counts = [
			'awaiting-screening' => $awaiting,
			'evaluated' => $evaluated,
			'high-awaiting-confirmation' => $this->boundedCount(
				$db, $scanId, [ DecisionDisposition::NEEDS_CONFIRMATION->value ]
			),
			'low-severity' => $this->boundedCount(
				$db, $scanId, [ DecisionDisposition::LOW_ISSUE->value ]
			),
			'source-issues' => $this->boundedCount(
				$db, $scanId, [ DecisionDisposition::SOURCE_ISSUE->value ]
			),
			'confirmed-candidates' => $this->boundedCount(
				$db, $scanId, [ DecisionDisposition::CANDIDATE->value ]
			),
		];
		$result = [ 'mode' => $this->mode, 'status' => 'ready', 'counts' => $counts ];
		if ( $state !== null ) {
			$filters = [ 'assessed' => HumanReviewFilter::REVIEWED, 'unassessed' => HumanReviewFilter::UNREVIEWED ];
			foreach ( $filters as $key => $filter ) {
				$query = $this->filteredItemQuery( $db, $state, $language, $group, $translator, $filter, $followup );
				$result['progress'][$key] = $this->countSample( $db, $query );
			}
		}
		return $result;
	}

	/** Count only a bounded set of indexed item IDs so a large queue stays cheap. */
	private function boundedCount( IReadableDatabase $db, int $scan, array $states ): array {
		$ids = $db->newSelectQueryBuilder()->select( 'tqi_id' )->from( 'tqa_item' )
			->where( [ 'tqi_scan' => $scan, 'tqi_state' => $states ] );
		return $this->countSample( $db, $ids );
	}

	private function countSample( IReadableDatabase $db, SelectQueryBuilder $ids ): array {
		$ids->limit( self::SUMMARY_COUNT_LIMIT + 1 );
		$total = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( $ids, 'sample' )
			->caller( __METHOD__ )->fetchField();
		$capped = $total > self::SUMMARY_COUNT_LIMIT;
		return [
			'count' => min( $total, self::SUMMARY_COUNT_LIMIT ),
			'capped' => $capped,
		];
	}
}
