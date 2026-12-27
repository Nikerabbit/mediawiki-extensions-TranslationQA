<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Tests\Unit\Evaluation;

use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Evaluation\Decision;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelRequest;
use MediaWiki\Extension\TranslationQA\Evaluation\ResponseStatus;
use MediaWiki\Extension\TranslationQA\Tests\Fixtures\Evaluation\FakeModelProvider;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Evaluation\Decision
 * @covers \MediaWiki\Extension\TranslationQA\Evaluation\ModelRequest
 * @covers \MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse
 * @covers \MediaWiki\Extension\TranslationQA\Evaluation\ModelFinding
 */
class FakeModelProviderTest extends MediaWikiUnitTestCase {

	public function testIndependentSecondStageUsesOriginalInput(): void {
		$fixtures = dirname( __DIR__, 2 ) . '/fixtures/Evaluation';
		$provider = new FakeModelProvider( [
			'fixture-screening' => file_get_contents( "$fixtures/screening.json" ),
			'fixture-confirmation' => file_get_contents( "$fixtures/confirmation.json" ),
		] );
		$highInput = new ModelInput( 'en', 'fi', '<em>Ready</em>', 'Valmis</em>' );
		$okInput = new ModelInput( 'en', 'fi', 'Cancel <qa-neighbor>', 'Peruuta <qa-neighbor>' );
		$screeningRequest = new ModelRequest( 'fixture-screening', [ $okInput, $highInput ] );

		$screening = $provider->evaluate( [ $screeningRequest ] )['fixture-screening'];
		$this->assertSame( ResponseStatus::VALID, $screening->status );
		$okFinding = $screening->findings[1];
		$highFinding = $screening->findings[2];
		$this->assertSame(
			DecisionDisposition::ACCEPTED,
			Decision::afterScreening( $okFinding->verdict, $okFinding->severity )->disposition
		);
		$this->assertSame(
			DecisionDisposition::NEEDS_CONFIRMATION,
			Decision::afterScreening( $highFinding->verdict, $highFinding->severity )->disposition
		);
		$this->assertStringContainsString( '<qa-neighbor>', $highFinding->reason );

		$confirmationRequest = new ModelRequest( 'fixture-confirmation', [ $highInput ] );
		$this->assertSame( [ [ 'id' => 1 ] + $screeningRequest->payload()[1] ], $confirmationRequest->payload() );
		$confirmation = $provider->evaluate( [ $confirmationRequest ] )['fixture-confirmation'];
		$this->assertSame( ResponseStatus::VALID, $confirmation->status );
		$confirmedFinding = $confirmation->findings[1];
		$decision = Decision::afterConfirmation(
			$highFinding->verdict, $highFinding->severity, $confirmedFinding->verdict, $confirmedFinding->severity
		);
		$this->assertSame( DecisionDisposition::CANDIDATE, $decision->disposition );
		$this->assertFalse( $decision->categoryDisagreement );
	}

	public function testOneFailureDoesNotDiscardOtherResponses(): void {
		$provider = new FakeModelProvider( [
			'fixture-malformed' => '{"results":[',
			'fixture-valid' => '{"results":[{"id":1,"reason":"","verdict":"ok","severity":"none"}]}',
		] );
		$input = new ModelInput( 'en', 'fi', 'Text', 'Teksti' );
		$responses = $provider->evaluate( [
			new ModelRequest( 'fixture-valid', [ $input ] ),
			new ModelRequest( 'fixture-malformed', [ $input ] ),
			new ModelRequest( 'fixture-failed', [ $input ] ),
		] );

		$this->assertSame( ResponseStatus::VALID, $responses['fixture-valid']->status );
		$this->assertSame( ResponseStatus::MALFORMED, $responses['fixture-malformed']->status );
		$this->assertSame( ResponseStatus::PROVIDER_FAILURE, $responses['fixture-failed']->status );
		$this->assertSame( [], $responses['fixture-malformed']->findings );
		$this->assertSame( [], $responses['fixture-failed']->findings );
	}
}
