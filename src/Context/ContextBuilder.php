<?php

namespace MediaWiki\Extension\TranslationQA\Context;

use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Translate\MessageGroupProcessing\RevTagStore;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\ContextBuilder as ContextBuilderContract;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ExclusionType;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\Page\PageRecord;
use MediaWiki\Page\PageStore;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionAccessException;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\UserFactory;
use Wikimedia\Rdbms\DBError;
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
		private readonly RevTagStore $revisionTags,
		private readonly string|false $documentationLanguage,
	) {
	}

	public function prepare( Candidate $candidate ): PreparedContext|Exclusion {
		try {
			return $this->build( $candidate, $this->users->newAnonymous() );
		} catch ( DBError | RevisionAccessException ) {
			return new Exclusion( ExclusionType::UNAVAILABLE, 'read-failed' );
		}
	}

	private function build( Candidate $candidate, Authority $anonymous ): PreparedContext|Exclusion {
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
				[ $raw, $revisionId ] = $this->readDocumentation( $anonymous, $docPage, 'documentation' );
				$parser = $this->parsers->create();
				$parser->startExternalParse(
					$docPage, ParserOptions::newFromAnon(), Parser::OT_PREPROCESS, true, $revisionId
				);
				$expander = new DocumentationExpander(
					$parser->getPreprocessor(),
					fn ( Title $title ) => $this->readDependency( $anonymous, $title, 'template' ),
					fn ( Title $title ) => $this->readDependency( $anonymous, $title, 'reference' ),
					$candidate->language,
					self::EXPANDED_BYTES,
				);
				$cleaned = DocumentationExpander::clean( $expander->expand( $raw ) );
				if ( $cleaned === '' ) {
					throw new DocumentationOmitted( 'documentation-empty' );
				}
				if ( strlen( $cleaned ) > ModelInput::DOCUMENTATION_BYTES ) {
					throw new DocumentationOmitted( 'documentation-clean-oversize' );
				}
				$doc = $cleaned;
				$docId = $revisionId;
				$dependencies = $expander->revisionIds();
			}
		} catch ( DocumentationOmitted $e ) {
			$omission = $e->getMessage();
		}
		$input = new ModelInput(
			$candidate->sourceLanguage, $candidate->language, $texts['source'], $texts['translation'], $doc
		);
		return new PreparedContext( $candidate, $input, $docId, $dependencies, $omission );
	}

	private function currentRevision( PageRecord $page ): ?RevisionRecord {
		$revision = $this->revisions->getRevisionById( $page->getLatest(), self::LATEST, $page );
		return $revision && $revision->getPageId() === $page->getId() ? $revision : null;
	}

	private function isPublic( Authority $anonymous, PageRecord $page, RevisionRecord $revision ): bool {
		return $revision->getVisibility() === 0 && $anonymous->authorizeRead( 'read', $page );
	}

	/** @return array{string,int}|null A missing page cannot contribute text. */
	private function readDependency( Authority $anonymous, Title $title, string $kind ): ?array {
		$page = $this->pages->getPageByReference( $title, self::LATEST );
		if ( $page && $kind === 'reference' &&
			$this->revisionTags->isRevIdFuzzy( $page->getId(), $page->getLatest() )
		) {
			return null;
		}
		return $page ? $this->readDocumentation( $anonymous, $page, $kind ) : null;
	}

	/** @return array{string,int} */
	private function readDocumentation( Authority $anonymous, PageRecord $page, string $kind ): array {
		$revision = $this->currentRevision( $page );
		if ( !$revision || !$this->isPublic( $anonymous, $page, $revision ) || $page->isRedirect() ) {
			throw new DocumentationOmitted( "$kind-unsafe" );
		}
		$content = $revision->getContentOrThrow( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof TextContent || ( $kind !== 'reference' && !$content instanceof WikitextContent ) ) {
			throw new DocumentationOmitted( "$kind-unsupported" );
		}
		$text = $content->getText();
		$limit = $kind === 'reference' ? ModelInput::TEXT_BYTES : self::RAW_BYTES;
		if ( strlen( $text ) > $limit ) {
			throw new DocumentationOmitted( "$kind-raw-oversize" );
		}
		if ( !mb_check_encoding( $text, 'UTF-8' ) ) {
			throw new DocumentationOmitted( "$kind-invalid-text" );
		}
		return [ $text, $page->getLatest() ];
	}

	private function validText( string $text ): bool {
		return trim( $text ) !== '' && mb_check_encoding( $text, 'UTF-8' );
	}
}
