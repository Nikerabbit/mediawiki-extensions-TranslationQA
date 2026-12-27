<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Evaluation;

use InvalidArgumentException;

final readonly class Decision {
	private function __construct(
		public DecisionDisposition $disposition,
		public bool $categoryDisagreement = false
	) {
	}

	public static function afterScreening( Verdict $verdict, Severity $severity ): self {
		return new self( self::disposition( $verdict, $severity, DecisionDisposition::NEEDS_CONFIRMATION ) );
	}

	/** The two findings must refer to the same locally verified input. */
	public static function afterConfirmation(
		Verdict $screeningVerdict,
		Severity $screeningSeverity,
		Verdict $confirmationVerdict,
		Severity $confirmationSeverity
	): self {
		$screening = self::afterScreening( $screeningVerdict, $screeningSeverity );
		if ( $screening->disposition !== DecisionDisposition::NEEDS_CONFIRMATION ) {
			throw new InvalidArgumentException( 'Screening must find a high-severity issue.' );
		}

		$disposition = self::disposition( $confirmationVerdict, $confirmationSeverity, DecisionDisposition::CANDIDATE );
		return new self(
			$disposition,
			$disposition === DecisionDisposition::CANDIDATE && $screeningVerdict !== $confirmationVerdict
		);
	}

	private static function disposition(
		Verdict $verdict,
		Severity $severity,
		DecisionDisposition $forHighTranslation
	): DecisionDisposition {
		ModelFinding::assertConsistentVerdictAndSeverity( $verdict, $severity );

		return match ( $verdict ) {
			Verdict::OK => DecisionDisposition::ACCEPTED,
			Verdict::SOURCE => DecisionDisposition::SOURCE_ISSUE,
			default => $severity === Severity::HIGH ? $forHighTranslation : DecisionDisposition::LOW_ISSUE,
		};
	}
}
