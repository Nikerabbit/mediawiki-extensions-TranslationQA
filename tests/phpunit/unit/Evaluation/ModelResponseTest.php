<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Tests\Unit\Evaluation;

use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelRequest;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse;
use MediaWiki\Extension\TranslationQA\Evaluation\ResponseStatus;
use MediaWiki\Extension\TranslationQA\Evaluation\Severity;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse
 * @covers \MediaWiki\Extension\TranslationQA\Evaluation\ModelFinding
 */
class ModelResponseTest extends MediaWikiUnitTestCase {

	public function testMatchesByIdAndPreservesLiteralMarkupAndEmptyOkReason(): void {
		$response = ModelResponse::fromJson( $this->request( 2 ), <<<'JSON'
			{"results":[
				{"severity":"none","verdict":"ok","id":2,"reason":""},
				{"id":1,"reason":"The closing </em> tag is unmatched.","verdict":"syntax","severity":"high"}
			]}
			JSON );

		$this->assertSame( ResponseStatus::VALID, $response->status );
		$this->assertSame( [ 1, 2 ], array_keys( $response->findings ) );
		$this->assertSame( Verdict::SYNTAX, $response->findings[1]->verdict );
		$this->assertSame( Severity::HIGH, $response->findings[1]->severity );
		$this->assertSame( 'The closing </em> tag is unmatched.', $response->findings[1]->reason );
		$this->assertSame( '', $response->findings[2]->reason );
		$this->assertSame( 0, $response->oversizedReasonCount() );
	}

	public function testDropsAnOversizedReasonWithoutChangingDisposition(): void {
		$atLimit = str_repeat( 'é', 256 );
		$response = ModelResponse::fromJson( $this->request( 2 ), json_encode( [
			'results' => [
				[ 'id' => 1, 'reason' => $atLimit, 'verdict' => 'syntax', 'severity' => 'high' ],
				[ 'id' => 2, 'reason' => $atLimit . 'x', 'verdict' => 'source', 'severity' => 'low' ],
			],
		], JSON_THROW_ON_ERROR ) );

		$this->assertSame( ResponseStatus::VALID, $response->status );
		$this->assertSame( $atLimit, $response->findings[1]->reason );
		$this->assertNull( $response->findings[2]->reason );
		$this->assertSame( Verdict::SOURCE, $response->findings[2]->verdict );
		$this->assertSame( Severity::LOW, $response->findings[2]->severity );
		$this->assertSame( 1, $response->oversizedReasonCount() );
	}

	/** @dataProvider provideMalformedResponses */
	public function testRejectsMalformedRequestsWithoutPartialFindings( string $json ): void {
		$response = ModelResponse::fromJson( $this->request( 2 ), $json );
		$this->assertSame( ResponseStatus::MALFORMED, $response->status );
		$this->assertSame( [], $response->findings );
	}

	public static function provideMalformedResponses(): iterable {
		yield 'truncated JSON' => [ '{"results":[' ];
		yield 'wrong root type' => [ '[]' ];
		yield 'extra root property' => [ '{"results":[],"extra":null}' ];
		yield 'object instead of list' => [ '{"results":{"0":{},"1":{}}}' ];
		yield 'array instead of result object' => [ '{"results":[[],[]]}' ];
		yield 'invalid UTF-8' => [ '{"results":[{"reason":"' . "\xff" . '"}]}' ];

		$valid = [
			'id' => 1,
			'reason' => 'The closing tag is unmatched.',
			'verdict' => 'syntax',
			'severity' => 'high',
		];
		$invalidSeconds = [
			'repeated ID' => [ 'id' => 1 ],
			'unknown ID' => [ 'id' => 3 ],
			'string ID' => [ 'id' => '2' ],
			'non-integer ID' => [ 'id' => 2.5 ],
			'non-string reason' => [ 'reason' => null ],
			'unknown verdict' => [ 'verdict' => 'error' ],
			'non-string verdict' => [ 'verdict' => true ],
			'unknown severity' => [ 'severity' => 'medium' ],
			'non-string severity' => [ 'severity' => 2 ],
			'OK with severity' => [ 'verdict' => 'ok', 'severity' => 'high', 'reason' => '' ],
			'OK with explanation' => [ 'verdict' => 'ok', 'severity' => 'none' ],
			'issue with empty explanation' => [ 'reason' => '' ],
			'issue with blank explanation' => [ 'reason' => " \t\n" ],
			'issue without severity' => [ 'severity' => 'none' ],
			'extra property' => [ 'extra' => null ],
		];
		foreach ( $invalidSeconds as $label => $invalidFields ) {
			$second = $invalidFields + [ 'id' => 2 ] + $valid;
			yield $label => [ json_encode( [ 'results' => [ $valid, $second ] ], JSON_THROW_ON_ERROR ) ];
		}

		$second = [ 'id' => 2 ] + $valid;
		unset( $second['severity'] );
		yield 'missing field' => [ json_encode( [ 'results' => [ $valid, $second ] ], JSON_THROW_ON_ERROR ) ];
		yield 'missing ID' => [ json_encode( [ 'results' => [ $valid ] ], JSON_THROW_ON_ERROR ) ];
	}

	private function request( int $count ): ModelRequest {
		$input = new ModelInput( 'en', 'fi', 'Text', 'Teksti' );
		return new ModelRequest( 'fixture-response', array_fill( 0, $count, $input ) );
	}
}
