<?php

namespace MediaWiki\Extension\TranslationQA\Special;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWiki\Extension\TranslationQA\Review\BackTranslationService;
use MediaWiki\Extension\TranslationQA\Review\FollowUpFilter;
use MediaWiki\Extension\TranslationQA\Review\FollowUpService;
use MediaWiki\Extension\TranslationQA\Review\HumanReviewFilter;
use MediaWiki\Extension\TranslationQA\Review\HumanReviewVerdict;
use MediaWiki\Extension\TranslationQA\Review\ReviewDetail;
use MediaWiki\Extension\TranslationQA\Review\ReviewItem;
use MediaWiki\Extension\TranslationQA\Review\ReviewQueue;
use MediaWiki\Extension\TranslationQA\Review\ReviewStage;
use MediaWiki\Extension\TranslationQA\Storage\ActionStore;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\PageIdentity;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Throwable;

final class SpecialTranslationQA extends SpecialPage {
	public function __construct(
		private readonly ReviewQueue $queue,
		private readonly BackTranslationService $backTranslation,
		private readonly FollowUpService $followUp,
		private readonly ActionStore $actions
	) {
		parent::__construct( 'TranslationQA' );
	}

	public function getRestriction(): string {
		return ReviewQueue::RIGHT;
	}

	protected function getGroupName(): string {
		return 'translation';
	}

	public function isListed(): bool {
		return parent::isListed() && $this->queue->canReview( $this->getAuthority() );
	}

	/** @param string|null $subPage */
	public function execute( $subPage ): void {
		$this->setHeaders();
		$out = $this->getOutput();
		$out->disableClientCache();
		$out->setCdnMaxage( 0 );
		$out->setRobotPolicy( 'noindex,nofollow' );
		$this->checkPermissions();
		if ( !$this->queue->canReview( $this->getAuthority() ) ) {
			$out->addHTML( Html::element( 'p', [], $this->msg( 'translationqa-unavailable' )->text() ) );
			return;
		}

		$out->addModuleStyles( 'ext.translationQA.review' );
		$out->addModules( 'ext.translationQA.admin' );
		$itemParam = $this->getRequest()->getValues( 'item' );
		$isDetail = isset( $itemParam['item'] );
		try {
			$filters = $this->readFilters();
			if ( $isDetail ) {
				$id = $this->positiveId( $itemParam['item'] );
				$detail = $filters !== null && $id !== null
					? $this->queue->detail( $this->getAuthority(), $id ) : null;
				$historical = false;
				if ( !$detail && $id && $filters && in_array(
					$filters['followup'], [ FollowUpFilter::OUTDATE, FollowUpFilter::NOTIFY ], true
				) ) {
					$detail = $this->queue->historyDetail( $this->getAuthority(), $id );
					$historical = true;
				}
				if ( $filters === null || $detail === null ) {
					$html = Html::element( 'p', [], $this->msg( 'translationqa-detail-unavailable' )->text() );
				} else {
					$html = $this->renderDetail( $filters, $detail, $historical );
				}
			} elseif ( $filters === null ) {
				$html = Html::element( 'p', [ 'role' => 'alert' ], $this->msg( 'translationqa-invalid' )->text() );
				$html .= $this->newestLink( [] );
			} else {
				$result = $this->queue->page(
					$this->getAuthority(), $filters['state'], $filters['language'],
					$filters['group'], $filters['before'], $filters['translator'],
					$filters['assessment'], $filters['followup'], $filters['verdict']
				);
				$html = $result === null
					? Html::element( 'p', [], $this->msg( 'translationqa-unavailable' )->text() )
					: $this->renderQueue( $filters, $result );
			}
		} catch ( Throwable ) {
			$key = $isDetail ? 'translationqa-detail-unavailable' : 'translationqa-error';
			$html = Html::element( 'p', [], $this->msg( $key )->text() );
		}
		$out->addHTML( $html );
	}

	/**
	 * @return array{
	 * 	state:?DecisionDisposition,language:?string,group:?string,translator:?string,before:?int,
	 * 	assessment:HumanReviewFilter,followup:FollowUpFilter,verdict:?Verdict
	 * }|null
	 */
	private function readFilters(): ?array {
		$params = $this->getRequest()->getValues(
			'state', 'language', 'group', 'translator', 'before', 'assessment', 'followup', 'verdict'
		);
		$default = DecisionDisposition::NEEDS_CONFIRMATION;
		$stateValue = $params['state'] ?? $default->value;
		$verdictValue = $params['verdict'] ?? 'all';
		$language = $params['language'] ?? '';
		$group = $params['group'] ?? '';
		$translator = $params['translator'] ?? '';
		$before = $params['before'] ?? null;
		$followUpValue = $params['followup'] ?? FollowUpFilter::ALL->value;
		$followUp = is_string( $followUpValue ) ? FollowUpFilter::tryFrom( $followUpValue ) : null;
		$assessmentValue = $params['assessment'] ?? HumanReviewFilter::UNREVIEWED->value;
		if ( !is_string( $stateValue ) || !is_string( $language ) || !is_string( $group ) ||
			!is_string( $translator ) ||
			( $before !== null && !is_string( $before ) ) || !is_string( $assessmentValue ) ||
			!is_string( $verdictValue )
		) {
			return null;
		}
		$state = $stateValue === 'all' ? null : DecisionDisposition::tryFrom( $stateValue );
		$verdict = $verdictValue === 'all' ? null : Verdict::tryFrom( $verdictValue );
		$assessment = HumanReviewFilter::tryFrom( $assessmentValue );
		if ( ( $stateValue !== 'all' && !in_array( $state, ReviewQueue::STATES, true ) ) ||
			( $verdictValue !== 'all' && ( $verdict === null || $verdict === Verdict::OK ) ) ||
			$assessment === null || $followUp === null ||
			!$this->validFilter( $language, Candidate::LANGUAGE_BYTES ) ||
			!$this->validFilter( $group, Candidate::GROUP_BYTES ) ||
			!$this->validFilter( $translator, 255 )
		) {
			return null;
		}
		try {
			$translator = $translator === '' ? null : $this->queue->normalizeTranslator( $translator );
		} catch ( InvalidArgumentException ) {
			return null;
		}
		$cursor = null;
		if ( $before !== null ) {
			$cursor = $this->positiveId( $before );
			if ( $cursor === null ) {
				return null;
			}
		}
		return [
			'state' => $state,
			'language' => $language === '' ? null : $language,
			'group' => $group === '' ? null : $group,
			'translator' => $translator,
			'before' => $cursor,
			'assessment' => $assessment,
			'followup' => $followUp,
			'verdict' => $verdict,
		];
	}

	private function notice(): string {
		$notice = $this->queue->live ? 'translationqa-live-notice' : 'translationqa-notice';
		return Html::element( 'p', [], $this->msg( $notice )->text() );
	}

	private function positiveId( mixed $value ): ?int {
		if ( !is_string( $value ) ) {
			return null;
		}
		$id = (int)$value;
		return $id > 0 && (string)$id === $value ? $id : null;
	}

	private function validFilter( string $value, int $maxBytes ): bool {
		return strlen( $value ) <= $maxBytes && preg_match( '//u', $value ) === 1 &&
			!preg_match( '/[\x00-\x1f\x7f]/', $value );
	}

	/**
	 * @param array $filters Validated values from readFilters()
	 * @param array{items:list<ReviewItem>,next:?int} $result
	 */
	private function renderQueue( array $filters, array $result ): string {
		$html = $this->notice();
		$html .= $this->renderSummary();
		$html .= $this->filterForm( $filters );
		if ( $result['items'] ) {
			$html .= Html::rawElement( 'div', [ 'class' => 'mw-translationqa-results cdx-table' ],
				Html::rawElement(
					'div', [ 'class' => 'cdx-table__table-wrapper' ], $this->table( $filters, $result['items'] )
				)
			);
		} else {
			$key = $result['next'] === null ? 'translationqa-empty' : 'translationqa-empty-more';
			$html .= Html::element( 'p', [], $this->msg( $key )->text() );
		}
		$query = $this->filterQuery( $filters );
		if ( $filters['before'] !== null ) {
			$newest = $query;
			unset( $newest['before'] );
			$html .= $this->newestLink( $newest );
		}
		if ( $result['next'] !== null ) {
			$query['before'] = $result['next'];
			$html .= ' ' . Html::element(
				'a', [ 'href' => $this->getPageTitle()->getLocalURL( $query ) ],
				$this->msg( 'translationqa-older' )->text()
			);
		}
		return $html;
	}

	private function renderSummary(): string {
		try {
			$summary = $this->queue->summary( $this->getAuthority() );
		} catch ( Throwable ) {
			return '';
		}
		if ( $summary === null ) {
			return '';
		}
		$mode = $summary['mode'];
		$modeKey = in_array( $mode, [ 'off', 'dry-run', 'collect', 'live' ], true ) ? $mode : 'unknown';
		$html = Html::element( 'h2', [], $this->msg( 'translationqa-summary-heading' )->text() );
		$html .= Html::element(
			'p', [],
			$this->msg( 'translationqa-summary-mode' )->params(
				$this->msg( 'translationqa-summary-mode-' . $modeKey )->text()
			)->text()
		);
		if ( !isset( $summary['counts'] ) ) {
			$html .= Html::element( 'p', [], $this->msg( 'translationqa-summary-no-scan' )->text() );
			return Html::rawElement( 'section', [
				'class' => 'mw-translationqa-summary',
				'aria-label' => $this->msg( 'translationqa-summary-heading' )->text(),
			], $html );
		}
		$counts = $summary['counts'];
		$hasCounts = array_filter( $counts, static fn ( array $count ) => $count['count'] > 0 );
		if ( !$hasCounts ) {
			$html .= Html::element( 'p', [], $this->msg( 'translationqa-summary-empty-scan' )->text() );
		}
		$list = '';
		foreach ( [
			'awaiting-screening',
			'evaluated',
			'high-awaiting-confirmation',
			'low-severity',
			'source-issues',
		] as $name ) {
			$count = $counts[$name];
			$number = $this->getLanguage()->formatNum( $count['count'] );
			$list .= Html::element(
				'li', [], $this->msg( 'translationqa-summary-' . $name )->params( $number )->text()
			);
		}
		$html .= Html::rawElement( 'ul', [], $list );
		$html .= Html::element( 'p', [
			'class' => 'mw-translationqa-summary-note',
		], $this->msg( 'translationqa-summary-independent' )->text() );
		return Html::rawElement( 'section', [
			'class' => 'mw-translationqa-summary',
			'aria-label' => $this->msg( 'translationqa-summary-heading' )->text(),
		], $html );
	}

	/**
	 * @param array $filters Validated values from readFilters()
	 */
	private function filterForm( array $filters ): string {
		$allAttributes = [ 'value' => 'all' ];
		if ( $filters['state'] === null ) {
			$allAttributes['selected'] = 'selected';
		}
		$options = Html::element( 'option', $allAttributes, $this->msg( 'translationqa-state-all' )->text() );
		foreach ( ReviewQueue::STATES as $state ) {
			if ( $state === DecisionDisposition::CANDIDATE && $filters['state'] !== $state ) {
				continue;
			}
			$attributes = [ 'value' => $state->value ];
			if ( $state === $filters['state'] ) {
				$attributes['selected'] = 'selected';
			}
			$options .= Html::element(
				'option', $attributes, $this->msg( 'translationqa-state-' . $state->value )->text()
			);
		}
		$content = Html::hidden( 'title', $this->getPageTitle()->getPrefixedDBkey() );
		$content .= Html::rawElement( 'label', [],
			Html::element( 'span', [], $this->msg( 'translationqa-state' )->text() ) .
			Html::rawElement( 'select', [ 'name' => 'state' ], $options )
		);
		$allAttributes = [ 'value' => 'all' ];
		if ( $filters['verdict'] === null ) {
			$allAttributes['selected'] = 'selected';
		}
		$verdictOptions = Html::element(
			'option', $allAttributes, $this->msg( 'translationqa-verdict-all' )->text()
		);
		foreach ( Verdict::cases() as $verdict ) {
			if ( $verdict === Verdict::OK ) {
				continue;
			}
			$attributes = [ 'value' => $verdict->value ];
			if ( $verdict === $filters['verdict'] ) {
				$attributes['selected'] = 'selected';
			}
			$verdictOptions .= Html::element(
				'option', $attributes, $this->msg( 'translationqa-verdict-' . $verdict->value )->text()
			);
		}
		$content .= Html::rawElement( 'label', [],
			Html::element( 'span', [], $this->msg( 'translationqa-verdict-filter' )->text() ) .
			Html::rawElement( 'select', [ 'name' => 'verdict' ], $verdictOptions )
		);
		$assessmentOptions = '';
		foreach ( HumanReviewFilter::cases() as $assessment ) {
			$attributes = [ 'value' => $assessment->value ];
			if ( $assessment === $filters['assessment'] ) {
				$attributes['selected'] = 'selected';
			}
			$key = $assessment->verdict() === null
				? 'translationqa-assessment-' . $assessment->value
				: 'translationqa-human-' . $assessment->value;
			$assessmentOptions .= Html::element( 'option', $attributes, $this->msg( $key )->text() );
		}
		$content .= Html::rawElement( 'label', [],
			Html::element( 'span', [], $this->msg( 'translationqa-assessment' )->text() ) .
			Html::rawElement( 'select', [ 'name' => 'assessment' ], $assessmentOptions )
		);
		$options = '';
		foreach ( FollowUpFilter::cases() as $filter ) {
			$options .= Html::element( 'option', [
				'value' => $filter->value, 'selected' => $filter === $filters['followup'],
			], $this->msg( 'translationqa-followup-' . $filter->value )->text() );
		}
		$content .= Html::rawElement( 'label', [],
			Html::element( 'span', [], $this->msg( 'translationqa-followup' )->text() ) .
			Html::rawElement( 'select', [ 'name' => 'followup' ], $options )
		);
		$limits = [ 'language' => Candidate::LANGUAGE_BYTES, 'group' => Candidate::GROUP_BYTES, 'translator' => 255 ];
		foreach ( $limits as $name => $limit ) {
			$input = Html::input( $name, $filters[$name] ?? '', 'text', [
				'id' => "mw-translationqa-$name",
				'class' => 'cdx-text-input__input',
				'maxlength' => $limit,
				'dir' => 'auto',
				'autocomplete' => 'off',
			] );
			$content .= Html::rawElement( 'div', [ 'class' => 'mw-translationqa-filter' ],
				Html::element( 'label', [ 'for' => "mw-translationqa-$name" ],
					$this->msg( 'translationqa-' . $name )->text()
				) .
				Html::rawElement( 'div', [ 'class' => 'cdx-text-input' ], $input )
			);
		}
		$content .= Html::element( 'button', [
			'type' => 'submit', 'class' => 'cdx-button cdx-button--weight-primary cdx-button--action-progressive',
		], $this->msg( 'translationqa-filter' )->text() );
		return Html::rawElement(
			'form', [
				'class' => 'mw-translationqa-filters',
				'method' => 'get', 'action' => $this->getPageTitle()->getLocalURL(),
			], $content
		);
	}

	/**
	 * @param array $filters Validated values from readFilters()
	 * @param list<ReviewItem> $items
	 */
	private function table( array $filters, array $items ): string {
		$head = '';
		$columns = [ 'message', 'language', 'group', 'time', 'screening' ];
		if ( $filters['state'] === null ) {
			array_splice( $columns, 1, 0, [ 'disposition' ] );
		}
		foreach ( $columns as $column ) {
			$head .= Html::element(
				'th', [ 'scope' => 'col' ], $this->msg( 'translationqa-column-' . $column )->text()
			);
		}
		$rows = '';
		foreach ( $items as $item ) {
			$title = Title::newFromPageIdentity( $item->page );
			$query = $this->filterQuery( $filters ) + [ 'item' => $item->id ];
			$messageLink = Html::element(
				'a', [ 'href' => $this->getPageTitle()->getLocalURL( $query ) ], $title->getPrefixedText()
			);
			$cells = Html::rawElement( 'td', [], Html::rawElement(
				'bdi', [ 'dir' => 'auto' ], $messageLink
			) );
			$values = [];
			if ( $filters['state'] === null ) {
				$values[] = $this->dispositionLabel( $item );
			}
			$values = [
				...$values,
				$item->candidate->language,
				$item->candidate->groupId,
				$this->getLanguage()->userTimeAndDate(
					wfTimestamp( TS_MW, $item->candidate->edit->timestamp ), $this->getUser()
				),
				$this->msg( 'translationqa-verdict-' . $item->screening->value )->text(),
			];
			foreach ( $values as $value ) {
				$cells .= Html::rawElement( 'td', [], Html::element( 'bdi', [ 'dir' => 'auto' ], $value ) );
			}
			$rows .= Html::rawElement( 'tr', [], $cells );
		}
		return Html::rawElement(
			'table', [ 'class' => 'cdx-table__table' ],
			Html::element( 'caption', [], $this->msg( 'translationqa-table-caption' )->text() ) .
			Html::rawElement( 'thead', [], Html::rawElement( 'tr', [], $head ) ) .
			Html::rawElement( 'tbody', [], $rows )
		);
	}

	private function dispositionLabel( ReviewItem $item ): string {
		return match ( $item->disposition ) {
			DecisionDisposition::CANDIDATE,
			DecisionDisposition::NEEDS_CONFIRMATION => $this->msg( 'translationqa-state-needs-confirmation' )->text(),
			DecisionDisposition::LOW_ISSUE => $this->msg( 'translationqa-state-low-issue' )->text(),
			DecisionDisposition::SOURCE_ISSUE => $this->msg( 'translationqa-verdict-source' )->text(),
			default => '',
		};
	}

	/**
	 * @param array $filters Validated values from readFilters()
	 */
	private function filterQuery( array $filters ): array {
		$query = [
			'state' => $filters['state']?->value ?? 'all',
			'language' => $filters['language'] ?? '',
			'group' => $filters['group'] ?? '',
			'translator' => $filters['translator'] ?? '',
			'assessment' => $filters['assessment']->value,
			'verdict' => $filters['verdict']?->value ?? 'all',
		];
		if ( $filters['followup'] !== FollowUpFilter::ALL ) {
			$query['followup'] = $filters['followup']->value;
		}
		if ( $filters['before'] !== null ) {
			$query['before'] = $filters['before'];
		}
		return $query;
	}

	/**
	 * @param array $filters Validated values from readFilters()
	 */
	private function renderDetail( array $filters, ReviewDetail $detail, bool $historical ): string {
		$item = $detail->item;
		$title = Title::newFromPageIdentity( $item->page );
		$html = $this->queue->live ? '' : $this->notice();
		$html .= Html::rawElement( 'div', [ 'class' => 'mw-translationqa-detail-navigation' ],
			$this->navigation( $filters, $detail )
		);
		$metadata = $this->metadataItem( 'translationqa-detail-author',
			$detail->author?->getName() ?? $this->msg( 'translationqa-author-unavailable' )->text() );
		$metadata .= $this->metadataItem( 'translationqa-detail-time', $this->getLanguage()->userTimeAndDate(
			wfTimestamp( TS_MW, $item->candidate->edit->timestamp ), $this->getUser()
		) );
		$metadata .= $this->metadataItem( 'translationqa-detail-group', $item->candidate->groupId );
		$header =
			Html::rawElement( 'h2', [ 'class' => 'mw-translationqa-finding-title' ],
				Html::element( 'bdi', [ 'dir' => 'auto' ], $title->getPrefixedText() ) ) .
			Html::rawElement( 'div', [ 'class' => 'mw-translationqa-detail-metadata' ], $metadata ) .
			Html::element( 'a', [ 'href' => $title->getLocalURL( [ 'action' => 'edit' ] ) ],
				$this->msg( 'translationqa-link-edit' )->text() );
		$html .= Html::rawElement( 'header', [ 'class' => 'mw-translationqa-detail-header' ], $header );
		$fields = $detail->context->input->fields();
		$html .= $this->stageSection( $detail->screening, $detail->humanReview === null );
		$translation = $this->textSection( 'translationqa-translation', $fields['translation'], $fields['language'] );
		if ( !$historical && strcasecmp( $fields['language'], 'en' ) !== 0 && trim( $fields['translation'] ) !== '' &&
			$this->backTranslation->hasConfiguredMachineTranslation()
		) {
			$translation .= Html::element( 'button', [
				'type' => 'button',
				'class' => 'cdx-button',
				'data-backtranslation-button' => '1',
			], $this->msg( 'translationqa-back-translate' )->text() );
		}
		$source = $this->textSection( 'translationqa-source', $fields['source'], $fields['sourceLanguage'] );
		$html .= Html::rawElement( 'div', [ 'class' => 'mw-translationqa-detail-comparison' ],
			Html::rawElement( 'div', [], $translation ) . Html::rawElement( 'div', [], $source )
		);
		if ( isset( $fields['documentation'] ) ) {
			$html .= $this->documentationSection( $fields['documentation'], $detail->documentationPage );
		}
		if ( $historical ) {
			$html .= Html::element( 'p', [], $this->msg( 'translationqa-followup-history' )->text() );
		} elseif ( $this->getAuthority()->getUser()->isRegistered() ) {
			$html .= $this->assessmentControls( $detail );
		}
		$html .= $this->actionHistory( $item->id );
		if ( $detail->parentId !== null ) {
			$link = Html::element( 'a', [
				'href' => $title->getLocalURL( [
					'oldid' => $detail->parentId, 'diff' => $item->candidate->edit->revisionId,
				] ),
			], $this->msg( 'translationqa-link-diff' )->text() );
			$html .= Html::element( 'h2', [], $this->msg( 'translationqa-history-diff-label' )->text() );
			$html .= Html::rawElement( 'div', [ 'class' => 'mw-translationqa-diff' ], $link );
		}
		$html .= Html::rawElement( 'section', [ 'class' => 'mw-translationqa-detail-history' ],
			Html::element( 'h2', [], $this->msg( 'translationqa-recent-history' )->text() ) .
			Html::element( 'a', [ 'href' => $title->getLocalURL( [ 'action' => 'history' ] ) ],
				$this->msg( 'translationqa-link-history' )->text() )
		);
		$html .= Html::element( 'div', [
			'class' => 'mw-translationqa-history',
			'data-page-id' => $item->page->getId(),
			'data-revision-id' => $item->candidate->edit->revisionId,
			'data-parent-id' => $detail->parentId,
		] );
		return Html::rawElement( 'div', [
			'class' => 'mw-translationqa-detail', 'data-item-id' => $item->id,
		], $html );
	}

	private function assessmentControls( ReviewDetail $detail ): string {
		$previous = $detail->humanReview?->value ?? 'none';
		$choices = [ 'none', ...$this->followUp->choices( $this->getAuthority(), $detail ) ];
		$verdicts = '';
		foreach ( HumanReviewVerdict::cases() as $verdict ) {
			$id = 'mw-translationqa-verdict-' . $verdict->value;
			$verdicts .= Html::rawElement( 'label', [
				'class' => 'mw-translationqa-assess-button',
				'for' => $id,
			], Html::input( 'verdict', $verdict->value, 'radio', [
				'id' => $id,
				'data-assessment-verdict' => $verdict->value,
				'checked' => $detail->humanReview === $verdict,
			] ) .
				Html::element( 'strong', [], $this->msg( 'translationqa-human-' . $verdict->value )->text() ) .
				Html::element( 'span', [], $this->msg( 'translationqa-assess-' . $verdict->value )->text() ) .
				( $detail->humanReview === $verdict
					? Html::element( 'span', [ 'class' => 'mw-translationqa-assess-previous' ],
						$this->msg( 'translationqa-assess-previous' )->text() )
					: '' )
			);
		}
		$followups = '';
		foreach ( $choices as $choice ) {
			$id = 'mw-translationqa-followup-' . $choice;
			$followups .= Html::rawElement( 'label', [
				'class' => 'mw-translationqa-followup-choice',
				'for' => $id,
			], Html::input( 'followup', $choice, 'radio', [
				'id' => $id,
				'data-followup-choice' => $choice,
				'checked' => $choice === 'none',
			] ) .
				Html::element( 'strong', [], $this->msg( 'translationqa-choice-' . $choice )->text() ) .
				Html::element( 'span', [], $this->msg( 'translationqa-followup-' . $choice . '-description' )->text() )
			);
		}
		$editorLink = '';
		if ( in_array( 'edit', $choices, true ) ) {
			$editorLink = Html::element( 'a', [
				'class' => 'mw-translationqa-editor-fallback',
				'target' => '_blank',
				'rel' => 'noopener',
				'hidden' => true,
			], $this->msg( 'translationqa-followup-edit-link' )->text() );
		}
		$content =
			Html::rawElement( 'fieldset', [],
				Html::element( 'legend', [], $this->msg( 'translationqa-assess-heading' )->text() ) .
				Html::element( 'p', [ 'class' => 'mw-translationqa-assess-note' ],
					$this->msg( 'translationqa-assess-note' )->text() ) .
				Html::rawElement( 'div', [ 'class' => 'mw-translationqa-assess-options' ], $verdicts ) .
				( $detail->humanReviewTimestamp !== null
					? Html::element( 'p', [ 'class' => 'mw-translationqa-assess-previous-time' ],
						$this->msg( 'translationqa-assess-previous-time' )->params(
							$this->formatTimestamp( $detail->humanReviewTimestamp )
						)->text() )
					: '' )
			) .
			( count( $choices ) > 1 ? Html::rawElement( 'fieldset', [ 'class' => 'mw-translationqa-followup' ],
				Html::element( 'legend', [], $this->msg( 'translationqa-followup-heading' )->text() ) .
				Html::element( 'p', [ 'class' => 'mw-translationqa-followup-note' ],
					$this->msg( 'translationqa-followup-note' )->text() ) .
				Html::rawElement( 'div', [ 'class' => 'mw-translationqa-followup-options' ], $followups ) .
				$editorLink
			) : '' ) .
			Html::element( 'button', [
				'type' => 'submit',
				'class' => 'cdx-button cdx-button--weight-primary cdx-button--action-progressive',
				'data-assessment-submit' => '1',
				'disabled' => true,
			], $this->msg( 'translationqa-assess-submit' )->text() ) .
			Html::element( 'p', [
				'class' => 'mw-translationqa-assess-status',
				'role' => 'alert',
			] ) .
			Html::rawElement( 'noscript', [],
				Html::element( 'p', [], $this->msg( 'translationqa-assess-requires-js' )->text() )
			);
		return Html::rawElement( 'form', [
			'class' => 'mw-translationqa-assess',
			'data-assessment-expected' => $previous,
		], $content );
	}

	private function actionHistory( int $itemId ): string {
		$history = $this->actions->history( $itemId );
		if ( !$history ) {
			return '';
		}
		$items = '';
		foreach ( [ 'notify', 'outdate' ] as $type ) {
			$row = $history[$type] ?? null;
			if ( !$row ) {
				continue;
			}
			$state = (string)$row->tqa_state;
			$messageKey = match ( $state ) {
				'pending' => 'translationqa-action-history-pending',
				'withdrawn' => 'translationqa-action-history-withdrawn',
				default => 'translationqa-action-history-' . $type,
			};
			$date = $row->tqa_completed !== null ? $this->formatTimestamp( (string)$row->tqa_completed ) : '';
			$items .= Html::rawElement( 'li', [
				'class' => 'mw-translationqa-action-history-item mw-translationqa-action-state-' . $state,
				'data-action-type' => $type,
				'data-action-state' => $state,
				'data-action-completed' => $row->tqa_completed ?? '',
			], $this->msg( $messageKey )->params(
				$this->msg( 'translationqa-followup-' . $type )->text(), $date
			)->escaped() );
		}
		return $items === '' ? '' : Html::rawElement( 'section', [
			'class' => 'mw-translationqa-action-history',
		], Html::element( 'h2', [], $this->msg( 'translationqa-action-history-heading' )->text() ) .
			Html::rawElement( 'ul', [ 'class' => 'mw-translationqa-action-history-list' ], $items ) );
	}

	private function formatTimestamp( string $timestamp ): string {
		return $this->getLanguage()->userTimeAndDate( wfTimestamp( TS_MW, $timestamp ), $this->getUser() );
	}

	private function metadataItem( string $label, string $value ): string {
		return Html::rawElement( 'span', [ 'class' => 'mw-translationqa-detail-metadata-item' ],
			Html::element( 'span', [], $this->msg( $label )->text() . ':' ) . ' ' .
			Html::element( 'bdi', [ 'dir' => 'auto' ], $value )
		);
	}

	private function textSection( ?string $label, string $text, ?string $language = null ): string {
		$attributes = [ 'dir' => 'auto' ];
		$languageLabel = '';
		if ( $language !== null ) {
			$attributes['lang'] = $language;
			$name = MediaWikiServices::getInstance()->getLanguageNameUtils()->getLanguageName(
				$language, $this->getLanguage()->getCode()
			);
			$languageLabel = ' ' . Html::element( 'bdi', [
				'class' => 'mw-translationqa-detail-language', 'dir' => 'auto',
			], $name === '' ? $language :
				$this->msg( 'translationqa-language-name-and-code', $name, $language )->text() );
		}
		return Html::rawElement( 'section', [ 'class' => 'mw-translationqa-detail-text-section' ],
			( $label === null ? '' : Html::rawElement( 'h2', [], $this->msg( $label )->escaped() . $languageLabel ) ) .
			Html::rawElement( 'div', [ 'class' => 'mw-translationqa-text' ],
				Html::element( 'bdi', $attributes, $text ) )
		);
	}

	private function documentationSection( string $documentation, ?PageIdentity $page ): string {
		$heading = Html::element( 'h2', [], $this->msg( 'translationqa-documentation' )->text() );
		if ( $page !== null ) {
			$heading .= Html::element( 'a', [
				'href' => Title::newFromPageIdentity( $page )->getLocalURL( [ 'action' => 'edit' ] ),
			], $this->msg( 'translationqa-documentation-edit' )->text() );
		}
		$content = $this->textSection( null, $documentation );
		if ( mb_strlen( $documentation ) > 320 ) {
			$content = Html::rawElement( 'details', [],
				Html::element( 'summary', [], $this->msg( 'translationqa-documentation-text' )->text() ) . $content
			);
		}
		return Html::rawElement( 'section', [ 'class' => 'mw-translationqa-detail-documentation' ],
			Html::rawElement( 'header', [], $heading ) . $content
		);
	}

	private function stageSection( ReviewStage $stage, bool $unverified ): string {
		$tag = [ 'class' => 'mw-translationqa-detail-tag' ];
		$summary =
			Html::element( 'span', $tag, $this->msg( 'translationqa-verdict-' . $stage->verdict->value )->text() ) .
			Html::rawElement( 'span', $tag, $this->metadataItem(
				'translationqa-severity', $this->msg( 'translationqa-severity-' . $stage->severity->value )->text()
			) ) .
			Html::element( 'span', [],
				$this->msg( $unverified ? 'translationqa-unverified' : 'translationqa-assessment-reviewed' )->text() );
		$reason = $stage->reason !== null && $stage->reason !== ''
			? Html::element( 'p', [ 'lang' => 'en', 'dir' => 'ltr' ], $stage->reason )
			: Html::element( 'p', [], $this->msg( 'translationqa-explanation-unavailable' )->text() );
		return Html::rawElement( 'section', [
			'class' => 'mw-translationqa-detail-decision mw-translationqa-detail-screening',
			'aria-label' => $this->msg( 'translationqa-ai-reason' )->text(),
		], $reason .
			Html::rawElement( 'div', [ 'class' => 'mw-translationqa-detail-decision-summary' ], $summary ) .
			Html::rawElement( 'div', [ 'class' => 'mw-translationqa-detail-model' ],
				$this->metadataItem( 'translationqa-model', $stage->model ) )
		);
	}

	private function newestLink( array $query ): string {
		return Html::element(
			'a', [ 'href' => $this->getPageTitle()->getLocalURL( $query ) ],
			$this->msg( 'translationqa-newest' )->text()
		);
	}

	/**
	 * @param array $filters Validated values from readFilters()
	 */
	private function navigation( array $filters, ReviewDetail $detail ): string {
		$back = Html::element( 'a', [
			'href' => $this->getPageTitle()->getLocalURL( $this->filterQuery( $filters ) ),
		], $this->msg( 'translationqa-back' )->text() );
		$navigation = $this->queue->navigation(
			$this->getAuthority(), $detail->item->id, $filters['state'],
			$filters['language'], $filters['group'], $filters['translator'],
			$filters['assessment'], $filters['followup'], $filters['verdict']
		);
		if ( $navigation === null ) {
			return $back;
		}
		$query = $this->filterQuery( $filters );
		$links = '';
		foreach ( [ 'previous' => 'prev', 'next' => 'next' ] as $direction => $rel ) {
			if ( $navigation[$direction] === null ) {
				continue;
			}
			$links .= Html::element( 'a', [
				'href' => $this->getPageTitle()->getLocalURL( $query + [ 'item' => $navigation[$direction] ] ),
				'rel' => $rel,
			], $this->msg( 'translationqa-navigation-' . $direction )->text() );
		}
		$html = $back . Html::rawElement( 'span', [ 'class' => 'mw-translationqa-detail-adjacent' ], $links );
		if ( $navigation['limited'] ) {
			$html .= Html::element(
				'span', [ 'class' => 'mw-translationqa-detail-navigation-note' ],
				$this->msg( 'translationqa-navigation-limited' )->text()
			);
		}
		return $html;
	}
}
