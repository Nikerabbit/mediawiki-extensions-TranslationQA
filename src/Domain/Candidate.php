<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

use InvalidArgumentException;

/** Local identity only. Never serialize this into a model request. */
final readonly class Candidate {
	public const GROUP_BYTES = 512;
	public const LANGUAGE_BYTES = 20;

	public Cursor $edit;

	public function __construct(
		public int $pageId,
		int $translationRevisionId,
		public int $sourceRevisionId,
		int $timestamp,
		public string $groupId,
		public string $sourceLanguage,
		public string $language,
	) {
		$this->edit = new Cursor( $timestamp, $translationRevisionId );
		if ( $pageId < 1 || $sourceRevisionId < 1 || $groupId === '' || strlen( $groupId ) > self::GROUP_BYTES ||
			$sourceLanguage === '' || $language === '' || $language === $sourceLanguage ||
			strlen( $language ) > self::LANGUAGE_BYTES || strlen( $sourceLanguage ) > self::LANGUAGE_BYTES
		) {
			throw new InvalidArgumentException( 'Invalid translation identity' );
		}
	}
}
