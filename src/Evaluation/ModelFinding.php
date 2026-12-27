<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Evaluation;

use InvalidArgumentException;

final readonly class ModelFinding {
	public const MAX_REASON_BYTES = 512;

	/** The untrusted plain-text explanation, or null if it exceeded the byte limit. */
	public ?string $reason;

	public function __construct( public Verdict $verdict, public Severity $severity, string $reason ) {
		self::assertConsistentVerdictAndSeverity( $verdict, $severity );
		if ( $verdict === Verdict::OK ? $reason !== '' : trim( $reason ) === '' ) {
			throw new InvalidArgumentException( 'Invalid model reason.' );
		}
		$this->reason = strlen( $reason ) <= self::MAX_REASON_BYTES ? $reason : null;
	}

	public static function assertConsistentVerdictAndSeverity( Verdict $verdict, Severity $severity ): void {
		if ( ( $verdict === Verdict::OK ) !== ( $severity === Severity::NONE ) ) {
			throw new InvalidArgumentException( 'Inconsistent model finding.' );
		}
	}
}
