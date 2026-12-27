<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Evaluation;

use InvalidArgumentException;
use JsonException;
use stdClass;

final readonly class ModelResponse {
	/**
	 * @param ResponseStatus $status
	 * @param array<int,ModelFinding> $findings Keyed by request-local item ID
	 */
	private function __construct( public ResponseStatus $status, public array $findings = [] ) {
	}

	public static function providerFailure(): self {
		return new self( ResponseStatus::PROVIDER_FAILURE );
	}

	public static function fromJson( ModelRequest $request, string $json ): self {
		try {
			$response = json_decode( $json, depth: 8, flags: JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return new self( ResponseStatus::MALFORMED );
		}

		return self::fromDecoded( $request->itemCount(), $response );
	}

	/** Validate against the stored membership without retaining the original chat body. */
	public static function fromDecoded( int $count, mixed $response ): self {
		if ( $count < 1 || $count > ModelRequest::MAX_ITEMS ||
			!$response instanceof stdClass || count( get_object_vars( $response ) ) !== 1
			|| !is_array( $response->results ?? null ) || count( $response->results ) !== $count
		) {
			return new self( ResponseStatus::MALFORMED );
		}

		$findings = [];
		foreach ( $response->results as $item ) {
			if ( !$item instanceof stdClass || count( get_object_vars( $item ) ) !== 4
				|| !is_int( $item->id ?? null ) || $item->id < 1 || $item->id > $count
				|| isset( $findings[$item->id] ) || !is_string( $item->reason ?? null )
				|| !is_string( $item->verdict ?? null ) || !is_string( $item->severity ?? null )
			) {
				return new self( ResponseStatus::MALFORMED );
			}

			$verdict = Verdict::tryFrom( $item->verdict );
			$severity = Severity::tryFrom( $item->severity );
			if ( $verdict === null || $severity === null ) {
				return new self( ResponseStatus::MALFORMED );
			}

			try {
				$findings[$item->id] = new ModelFinding( $verdict, $severity, $item->reason );
			} catch ( InvalidArgumentException ) {
				return new self( ResponseStatus::MALFORMED );
			}
		}

		ksort( $findings );
		return new self( ResponseStatus::VALID, $findings );
	}

	public function oversizedReasonCount(): int {
		return count( array_filter(
			$this->findings,
			static fn ( ModelFinding $finding ) => $finding->reason === null
		) );
	}
}
