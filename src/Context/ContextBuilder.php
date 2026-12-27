<?php

namespace MediaWiki\Extension\TranslationQA\Context;

use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\ContextBuilder as ContextBuilderContract;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ExclusionType;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\Page\PageRecord;
use MediaWiki\Page\PageStore;
use MediaWiki\Parser\ParserFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionAccessException;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\UserFactory;
use Wikimedia\Rdbms\IDBAccessObject;

final class ContextBuilder implements ContextBuilderContract {
	private const LATEST = IDBAccessObject::READ_LATEST;
	private const RAW_BYTES = 16384;
	private const EXPANDED_BYTES = 65536;

	public function __construct(
		private readonly PageStore $pages,
		private readonly RevisionLookup $revisions,
		private readonly UserFactory $users,
		private readonly ParserFactory $parsers,
		private readonly string|false $documentationLanguage,
	) {
	}

	public function prepare(
		Candidate $candidate, ?DocumentationMetrics $metrics = null
	): PreparedContext|Exclusion {
		try {
			return $this->build( $candidate, $this->users->newAnonymous(), $metrics );
		} catch ( RevisionAccessException ) {
			return new Exclusion( ExclusionType::UNAVAILABLE, 'read-failed' );
		}
	}

	private function build(
		Candidate $candidate, Authority $anonymous, ?DocumentationMetrics $metrics
	): PreparedContext|Exclusion {
		$translationPage = $this->pages->getPageById( $candidate->pageId, self::LATEST );
		if ( !$translationPage || $translationPage->getLatest() !== $candidate->edit->revisionId ) {
			return new Exclusion( ExclusionType::STALE, 'translation-changed' );
		}
		$handle = new MessageHandle( Title::newFromPageIdentity( $translationPage ) );
		if ( $handle->getCode() !== $candidate->language ) {
			return new Exclusion( ExclusionType::STALE, 'identity-changed' );
		}
		$sourcePage = $this->pages->getPageByReference(
			$handle->getTitleForLanguage( $candidate->sourceLanguage ), self::LATEST
		);
		if ( !$sourcePage || $sourcePage->getLatest() !== $candidate->sourceRevisionId ) {
			return new Exclusion( ExclusionType::STALE, 'source-changed' );
		}

		$texts = [];
		foreach ( [ 'source' => $sourcePage, 'translation' => $translationPage ] as $field => $page ) {
			$revision = $this->currentRevision( $page );
			if ( !$revision ) {
				return new Exclusion( ExclusionType::UNAVAILABLE, "$field-unavailable" );
			}
			if ( !$this->isPublic( $anonymous, $page, $revision ) ) {
				return new Exclusion( ExclusionType::PERMANENT, "$field-restricted" );
			}
			$content = $revision->getContentOrThrow( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
			if ( !$content instanceof TextContent || !$this->validText( $content->getText() ) ) {
				return new Exclusion( ExclusionType::PERMANENT, "invalid-$field-text" );
			}
			$texts[$field] = $content->getText();
			if ( strlen( $texts[$field] ) > ModelInput::TEXT_BYTES ) {
				return new Exclusion( ExclusionType::PERMANENT, "$field-oversize" );
			}
		}

		$doc = null;
		$docId = null;
		$dependencies = [];
		$omission = null;
		try {
			$docPage = $this->documentationLanguage ? $this->pages->getPageByReference(
				$handle->getTitleForLanguage( $this->documentationLanguage ), self::LATEST
			) : null;
			if ( $docPage ) {
				[ $doc, $dependencies ] = $this->expandDocumentation(
					$docPage, $docPage->getLatest(), $metrics
				);
				$docId = $docPage->getLatest();
			}
		} catch ( DocumentationOmitted $e ) {
			$omission = $e->getMessage();
		}
		$input = new ModelInput(
			$candidate->sourceLanguage, $candidate->language, $texts['source'], $texts['translation'], $doc
		);
		return new PreparedContext( $candidate, $input, $docId, $dependencies, $omission );
	}

	/**
	 * Expand a specific public documentation revision with current templates.
	 * @return array{string,list<int>} Clean text and contributing dependency IDs
	 * @throws DocumentationOmitted
	 */
	public function expandDocumentation(
		PageRecord $page, int $revisionId, ?DocumentationMetrics $metrics = null
	): array {
		$anonymous = $this->users->newAnonymous();
		$raw = $this->readDocumentation( $page, $revisionId, $anonymous, $metrics );
		$expander = new DocumentationExpander( $this->parsers->create(), self::EXPANDED_BYTES, $anonymous );
		$cleaned = DocumentationExpander::clean( $expander->expand( $raw, $page, $revisionId, $metrics ) );
		$metrics?->measure( 'cleaned', strlen( $cleaned ) );
		if ( $cleaned === '' ) {
			throw new DocumentationOmitted( 'documentation-empty' );
		}
		if ( strlen( $cleaned ) > ModelInput::DOCUMENTATION_BYTES ) {
			throw new DocumentationOmitted( 'documentation-clean-oversize' );
		}
		return [ $cleaned, $expander->revisionIds() ];
	}

	private function currentRevision( PageRecord $page ): ?RevisionRecord {
		$revision = $this->revisions->getRevisionById( $page->getLatest(), self::LATEST, $page );
		return $revision && $revision->getPageId() === $page->getId() ? $revision : null;
	}

	private function isPublic( Authority $anonymous, PageRecord $page, RevisionRecord $revision ): bool {
		return $revision->getVisibility() === 0 && $anonymous->authorizeRead( 'read', $page );
	}

	private function readDocumentation(
		PageRecord $page, int $revisionId, Authority $anonymous, ?DocumentationMetrics $metrics
	): string {
		$revision = $this->revisions->getRevisionById( $revisionId, self::LATEST, $page );
		if ( !$revision || $revision->getPageId() !== $page->getId() ||
			!$this->isPublic( $anonymous, $page, $revision )
		) {
			throw new DocumentationOmitted( 'documentation-unsafe' );
		}
		$content = $revision->getContentOrThrow( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof WikitextContent ) {
			throw new DocumentationOmitted( 'documentation-unsupported' );
		}
		if ( $content->isRedirect() ) {
			throw new DocumentationOmitted( 'documentation-unsafe' );
		}
		$text = $content->getText();
		$metrics?->measure( 'raw', strlen( $text ) );
		if ( strlen( $text ) > self::RAW_BYTES ) {
			throw new DocumentationOmitted( 'documentation-raw-oversize' );
		}
		if ( !mb_check_encoding( $text, 'UTF-8' ) ) {
			throw new DocumentationOmitted( 'documentation-invalid-text' );
		}
		return $text;
	}

	private function validText( string $text ): bool {
		return trim( $text ) !== '' && mb_check_encoding( $text, 'UTF-8' );
	}
}
