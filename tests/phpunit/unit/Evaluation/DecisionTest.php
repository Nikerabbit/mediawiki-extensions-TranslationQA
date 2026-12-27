<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Tests\Unit\Evaluation;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Evaluation\Decision;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelFinding;
use MediaWiki\Extension\TranslationQA\Evaluation\Severity;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Evaluation\Decision
 * @uses \MediaWiki\Extension\TranslationQA\Evaluation\ModelFinding
 */
class DecisionTest extends MediaWikiUnitTestCase {

	/** @dataProvider provideScreeningOutcomes */
	public function testScreeningDisposition(
		Verdict $verdict,
		Severity $severity,
		DecisionDisposition $expected
	): void {
		$decision = Decision::afterScreening( $verdict, $severity );
		$this->assertSame( $expected, $decision->disposition );
		$this->assertFalse( $decision->categoryDisagreement );
	}

	public static function provideScreeningOutcomes(): iterable {
		yield 'OK' => [ Verdict::OK, Severity::NONE, DecisionDisposition::ACCEPTED ];
		yield 'minor translation issue' => [ Verdict::MEANING, Severity::LOW, DecisionDisposition::LOW_ISSUE ];
		yield 'minor source issue' => [ Verdict::SOURCE, Severity::LOW, DecisionDisposition::SOURCE_ISSUE ];
		yield 'high source issue' => [ Verdict::SOURCE, Severity::HIGH, DecisionDisposition::SOURCE_ISSUE ];
		yield 'high translation issue' => [ Verdict::SYNTAX, Severity::HIGH, DecisionDisposition::NEEDS_CONFIRMATION ];
	}

	/** @dataProvider provideConfirmationOutcomes */
	public function testConfirmationDisposition(
		Verdict $verdict,
		Severity $severity,
		DecisionDisposition $expected,
		bool $disagreement = false
	): void {
		$decision = Decision::afterConfirmation( Verdict::SYNTAX, Severity::HIGH, $verdict, $severity );
		$this->assertSame( $expected, $decision->disposition );
		$this->assertSame( $disagreement, $decision->categoryDisagreement );
	}

	public static function provideConfirmationOutcomes(): iterable {
		yield 'OK' => [ Verdict::OK, Severity::NONE, DecisionDisposition::ACCEPTED ];
		yield 'minor translation issue' => [ Verdict::MEANING, Severity::LOW, DecisionDisposition::LOW_ISSUE ];
		yield 'minor source issue' => [ Verdict::SOURCE, Severity::LOW, DecisionDisposition::SOURCE_ISSUE ];
		yield 'high source issue' => [ Verdict::SOURCE, Severity::HIGH, DecisionDisposition::SOURCE_ISSUE ];
		yield 'both high with agreement' => [ Verdict::SYNTAX, Severity::HIGH, DecisionDisposition::CANDIDATE ];
		yield 'both high with disagreement' => [
			Verdict::MEANING, Severity::HIGH, DecisionDisposition::CANDIDATE, true,
		];
	}

	public function testCannotConfirmWithoutAHighScreeningTranslationIssue(): void {
		$this->expectException( InvalidArgumentException::class );
		Decision::afterConfirmation( Verdict::SOURCE, Severity::HIGH, Verdict::SYNTAX, Severity::HIGH );
	}

	public function testRejectsScreeningWithInconsistentVerdictAndSeverity(): void {
		$this->expectException( InvalidArgumentException::class );
		Decision::afterScreening( Verdict::SYNTAX, Severity::NONE );
	}

	public function testRejectsConfirmationWithInconsistentVerdictAndSeverity(): void {
		$this->expectException( InvalidArgumentException::class );
		Decision::afterConfirmation( Verdict::SYNTAX, Severity::HIGH, Verdict::OK, Severity::LOW );
	}

	public function testConfirmsPersistedScreeningWithoutAnOversizedReason(): void {
		$screening = new ModelFinding( Verdict::SYNTAX, Severity::HIGH, str_repeat( 'é', 256 ) . 'x' );
		$stored = [
			'verdict' => $screening->verdict->value,
			'severity' => $screening->severity->value,
			'reason' => $screening->reason,
		];
		$this->assertNull( $stored['reason'] );

		$verdict = Verdict::from( $stored['verdict'] );
		$severity = Severity::from( $stored['severity'] );
		$this->assertSame(
			DecisionDisposition::NEEDS_CONFIRMATION,
			Decision::afterScreening( $verdict, $severity )->disposition
		);
		$decision = Decision::afterConfirmation( $verdict, $severity, Verdict::SYNTAX, Severity::HIGH );
		$this->assertSame( DecisionDisposition::CANDIDATE, $decision->disposition );
		$this->assertFalse( $decision->categoryDisagreement );
	}
}
