<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

use InvalidArgumentException;

/** The complete allowlist of message data shared with either model. */
final readonly class ModelInput {
	public const TEXT_BYTES = 4096;
	public const DOCUMENTATION_BYTES = 2048;

	public function __construct(
		private string $sourceLanguage,
		private string $language,
		private string $source,
		private string $translation,
		private ?string $documentation = null,
	) {
		foreach ( $this->fields() as $key => $value ) {
			$limit = match ( $key ) {
				'sourceLanguage', 'language' => 20,
				'documentation' => self::DOCUMENTATION_BYTES,
				default => self::TEXT_BYTES,
			};
			if ( $value === '' || strlen( $value ) > $limit || !mb_check_encoding( $value, 'UTF-8' ) ) {
				throw new InvalidArgumentException( "Invalid model input field $key" );
			}
		}
	}

	/** @return array<string,string> */
	public function fields(): array {
		$fields = [
			'sourceLanguage' => $this->sourceLanguage,
			'language' => $this->language,
			'source' => $this->source,
			'translation' => $this->translation,
		];
		if ( $this->documentation !== null && $this->documentation !== '' ) {
			$fields['documentation'] = $this->documentation;
		}
		return $fields;
	}

	public function fingerprint(): string {
		$json = json_encode( $this->fields(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
		return 'v1:' . hash( 'sha256', $json );
	}
}
