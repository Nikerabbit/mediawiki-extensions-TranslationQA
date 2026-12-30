<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Evaluation;

final readonly class Decision {
	private function __construct(
		public DecisionDisposition $disposition
	) {
	}

	public static function afterScreening( Verdict $verdict, Severity $severity ): self {
		ModelFinding::assertConsistentVerdictAndSeverity( $verdict, $severity );

		return new self( match ( $verdict ) {
			Verdict::OK => DecisionDisposition::ACCEPTED,
			Verdict::SOURCE => DecisionDisposition::SOURCE_ISSUE,
			default => $severity === Severity::HIGH
				? DecisionDisposition::NEEDS_CONFIRMATION : DecisionDisposition::LOW_ISSUE,
		} );
	}
}
