<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Tests\Fixtures\Evaluation;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelRequest;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse;

/** Replays fixture results addressed by the test's opaque request IDs. */
final readonly class FakeModelProvider {
	/** @param array<string,string> $responses Raw synthetic answers keyed by request ID */
	public function __construct( private array $responses ) {
	}

	/**
	 * @param list<ModelRequest> $requests Requests with distinct opaque IDs
	 * @return array<string,ModelResponse> Each request ID mapped to its validated response or failure
	 */
	public function evaluate( array $requests ): array {
		$results = [];
		foreach ( $requests as $request ) {
			$id = $request->requestId;
			if ( isset( $results[$id] ) ) {
				throw new InvalidArgumentException( 'Duplicate model request ID.' );
			}

			$json = $this->responses[$id] ?? null;
			$results[$id] = $json === null
				? ModelResponse::providerFailure()
				: ModelResponse::fromJson( $request, $json );
		}
		return $results;
	}
}
