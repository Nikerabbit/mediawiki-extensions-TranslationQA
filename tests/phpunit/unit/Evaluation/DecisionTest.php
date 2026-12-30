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
	}

	public static function provideScreeningOutcomes(): iterable {
		yield 'OK' => [ Verdict::OK, Severity::NONE, DecisionDisposition::ACCEPTED ];
		yield 'minor translation issue' => [ Verdict::MEANING, Severity::LOW, DecisionDisposition::LOW_ISSUE ];
		yield 'minor source issue' => [ Verdict::SOURCE, Severity::LOW, DecisionDisposition::SOURCE_ISSUE ];
		yield 'high source issue' => [ Verdict::SOURCE, Severity::HIGH, DecisionDisposition::SOURCE_ISSUE ];
		yield 'high translation issue' => [ Verdict::SYNTAX, Severity::HIGH, DecisionDisposition::NEEDS_CONFIRMATION ];
	}

	public function testRejectsScreeningWithInconsistentVerdictAndSeverity(): void {
		$this->expectException( InvalidArgumentException::class );
		Decision::afterScreening( Verdict::SYNTAX, Severity::NONE );
	}

	public function testPersistsScreeningWithoutAnOversizedReason(): void {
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
	}
}
