<?php

namespace MediaWiki\Extension\TranslationQA\Special;

use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Review\ReviewItem;
use MediaWiki\Extension\TranslationQA\Review\ReviewQueue;
use MediaWiki\Html\Html;
use MediaWiki\SpecialPage\SpecialPage;
use Throwable;

final class SpecialTranslationQA extends SpecialPage {
	public function __construct( private readonly ReviewQueue $queue ) {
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
		try {
			$filters = $this->readFilters();
			if ( $filters === null ) {
				$html = Html::element( 'p', [ 'role' => 'alert' ], $this->msg( 'translationqa-invalid' )->text() );
				$html .= $this->newestLink( [] );
			} else {
				$result = $this->queue->page(
					$this->getAuthority(), $filters['state'], $filters['language'],
					$filters['group'], $filters['before']
				);
				$html = $result === null
					? Html::element( 'p', [], $this->msg( 'translationqa-unavailable' )->text() )
					: $this->renderQueue( $filters, $result );
			}
		} catch ( Throwable ) {
			$html = Html::element( 'p', [], $this->msg( 'translationqa-error' )->text() );
		}
		$out->addHTML( $html );
	}

	/**
	 * @return array{state:DecisionDisposition,language:?string,group:?string,before:?int}|null
	 */
	private function readFilters(): ?array {
		$params = $this->getRequest()->getValues( 'state', 'language', 'group', 'before' );
		$stateValue = $params['state'] ?? DecisionDisposition::CANDIDATE->value;
		$language = $params['language'] ?? '';
		$group = $params['group'] ?? '';
		$before = $params['before'] ?? null;
		if ( !is_string( $stateValue ) || !is_string( $language ) || !is_string( $group ) ||
			( $before !== null && !is_string( $before ) )
		) {
			return null;
		}
		$state = DecisionDisposition::tryFrom( $stateValue );
		if ( !$state || !in_array( $state, ReviewQueue::STATES, true ) ||
			!$this->validFilter( $language, Candidate::LANGUAGE_BYTES ) ||
			!$this->validFilter( $group, Candidate::GROUP_BYTES )
		) {
			return null;
		}
		$cursor = null;
		if ( $before !== null ) {
			$cursor = (int)$before;
			if ( $cursor < 1 || (string)$cursor !== $before ) {
				return null;
			}
		}
		return [
			'state' => $state,
			'language' => $language === '' ? null : $language,
			'group' => $group === '' ? null : $group,
			'before' => $cursor,
		];
	}

	private function validFilter( string $value, int $maxBytes ): bool {
		return strlen( $value ) <= $maxBytes && preg_match( '//u', $value ) === 1 &&
			!preg_match( '/[\x00-\x1f\x7f]/', $value );
	}

	/**
	 * @param array{state:DecisionDisposition,language:?string,group:?string,before:?int} $filters
	 * @param array{items:list<ReviewItem>,next:?int} $result
	 */
	private function renderQueue( array $filters, array $result ): string {
		$html = Html::element( 'p', [], $this->msg( 'translationqa-notice' )->text() );
		$html .= $this->filterForm( $filters );
		if ( $result['items'] ) {
			$html .= Html::rawElement(
				'div', [ 'class' => 'mw-translationqa-results' ], $this->table( $result['items'] )
			);
		} else {
			$key = $result['next'] === null ? 'translationqa-empty' : 'translationqa-empty-more';
			$html .= Html::element( 'p', [], $this->msg( $key )->text() );
		}
		$query = [
			'state' => $filters['state']->value,
			'language' => $filters['language'] ?? '',
			'group' => $filters['group'] ?? '',
		];
		if ( $filters['before'] !== null ) {
			$html .= $this->newestLink( $query );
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

	/** @param array{state:DecisionDisposition,language:?string,group:?string,before:?int} $filters */
	private function filterForm( array $filters ): string {
		$options = '';
		foreach ( ReviewQueue::STATES as $state ) {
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
		foreach ( [ 'language' => Candidate::LANGUAGE_BYTES, 'group' => Candidate::GROUP_BYTES ] as $name => $limit ) {
			$input = Html::input( $name, $filters[$name] ?? '', 'text', [
				'class' => 'cdx-text-input__input', 'maxlength' => $limit, 'dir' => 'auto',
			] );
			$content .= Html::rawElement( 'label', [],
				Html::element( 'span', [], $this->msg( 'translationqa-' . $name )->text() ) .
				Html::rawElement( 'span', [ 'class' => 'cdx-text-input' ], $input )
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

	/** @param list<ReviewItem> $items */
	private function table( array $items ): string {
		$head = '';
		foreach ( [ 'page', 'language', 'group', 'time', 'screening', 'confirmation' ] as $column ) {
			$head .= Html::element(
				'th', [ 'scope' => 'col' ], $this->msg( 'translationqa-column-' . $column )->text()
			);
		}
		$rows = '';
		foreach ( $items as $item ) {
			$cells = Html::rawElement( 'td', [], Html::rawElement(
				'bdi', [ 'dir' => 'auto' ], $this->getLinkRenderer()->makeKnownLink( $item->page )
			) );
			$values = [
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
			$confirmation = $item->confirmation === null
				? $this->msg( 'translationqa-not-confirmed' )->text()
				: $this->msg( 'translationqa-verdict-' . $item->confirmation->value )->text();
			$confirmationHtml = Html::element( 'bdi', [ 'dir' => 'auto' ], $confirmation );
			if ( $item->confirmation !== null && $item->confirmation !== $item->screening ) {
				$confirmationHtml .= ' ' . Html::element(
					'strong', [], $this->msg( 'translationqa-disagreement' )->text()
				);
			}
			$cells .= Html::rawElement( 'td', [], $confirmationHtml );
			$rows .= Html::rawElement( 'tr', [], $cells );
		}
		return Html::rawElement(
			'table', [ 'class' => 'wikitable' ],
			Html::element( 'caption', [], $this->msg( 'translationqa-table-caption' )->text() ) .
			Html::rawElement( 'thead', [], Html::rawElement( 'tr', [], $head ) ) .
			Html::rawElement( 'tbody', [], $rows )
		);
	}

	private function newestLink( array $query ): string {
		return Html::element(
			'a', [ 'href' => $this->getPageTitle()->getLocalURL( $query ) ],
			$this->msg( 'translationqa-newest' )->text()
		);
	}
}
