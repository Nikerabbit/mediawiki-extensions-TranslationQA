<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

use InvalidArgumentException;

/** Local provenance stays outside the model input. */
final readonly class PreparedContext {
	/** @var list<int> Every revision contributing to the request, for later visibility checks. */
	public array $revisionIds;

	/**
	 * @param Candidate $candidate
	 * @param ModelInput $input
	 * @param int|null $documentationRevisionId
	 * @param list<int> $references Transcluded templates and localized messages
	 * @param string|null $omissionCode Why documentation was omitted
	 */
	public function __construct(
		Candidate $candidate,
		public ModelInput $input,
		public ?int $documentationRevisionId = null,
		array $references = [],
		public ?string $omissionCode = null,
	) {
		$fields = $input->fields();
		if ( $fields['sourceLanguage'] !== $candidate->sourceLanguage ||
			$fields['language'] !== $candidate->language
		) {
			throw new InvalidArgumentException( 'Unexpected context languages' );
		}
		$ids = [ $candidate->edit->revisionId, $candidate->sourceRevisionId ];
		if ( isset( $fields['documentation'] ) ) {
			if ( $documentationRevisionId === null || $documentationRevisionId < 1 || $omissionCode !== null ) {
				throw new InvalidArgumentException( 'Missing documentation provenance' );
			}
			$ids[] = $documentationRevisionId;
		} elseif ( $documentationRevisionId !== null || $references ) {
			throw new InvalidArgumentException( 'Unexpected documentation dependencies' );
		}
		foreach ( $references as $id ) {
			if ( !is_int( $id ) || $id < 1 ) {
				throw new InvalidArgumentException( 'Invalid dependency' );
			}
			$ids[] = $id;
		}
		$this->revisionIds = array_values( array_unique( $ids ) );
	}
}
