<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Evaluation;

use InvalidArgumentException;
use LengthException;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;

final readonly class ModelRequest {
	public const MAX_BYTES = 65536;
	private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
	public const MAX_ITEMS = 10;
	public const SCHEMA_VERSION = 'reason-first-v1';
	public const PROMPT_VERSION = 'reason-first-v1';

	/** @var list<array<string,int|string>> */
	private array $items;
	/** Exact serialized chat body, including instructions and the output schema. */
	public string $body;

	/**
	 * @param string $requestId Opaque request ID used to correlate responses outside the model payload
	 * @param list<ModelInput> $inputs
	 * @param string $reasoning Reasoning effort for this request
	 */
	public function __construct( public string $requestId, array $inputs, string $reasoning = 'none' ) {
		if ( $requestId === '' ) {
			throw new InvalidArgumentException( 'A model request needs a request ID.' );
		}
		if ( !array_is_list( $inputs ) || !$inputs || count( $inputs ) > self::MAX_ITEMS ) {
			throw new InvalidArgumentException( 'A model request needs a list of one to ten inputs.' );
		}

		$items = [];
		foreach ( $inputs as $index => $input ) {
			if ( !$input instanceof ModelInput ) {
				throw new InvalidArgumentException( 'Invalid model input.' );
			}
			$items[] = [ 'id' => $index + 1 ] + $input->fields();
		}
		$this->items = $items;
		$this->body = json_encode( [
			'messages' => [
				[ 'role' => 'system', 'content' => self::systemPrompt() ],
				[ 'role' => 'user', 'content' => json_encode( $items, self::JSON_FLAGS ) ],
			],
			'response_format' => [
				'type' => 'json_schema',
				'json_schema' => [ 'name' => 'translation_qa', 'strict' => true, 'schema' => self::responseSchema() ],
			],
			'max_completion_tokens' => 1024,
			'reasoning' => [ 'effort' => $reasoning ],
		], self::JSON_FLAGS );
		if ( strlen( $this->body ) > self::MAX_BYTES ) {
			throw new LengthException( 'Chat request exceeds the byte limit' );
		}
	}

	/**
	 * Take the oldest contiguous prefix. Leave the first non-fitting item for the next request.
	 * @param string $requestId
	 * @param list<ModelInput> $ready Rechecked items from a single stage
	 * @param int $size
	 * @param string $reasoning
	 * @return self|null Null when the queue should wait for another item
	 * @throws LengthException If the first item alone cannot fit. Skip and count it.
	 */
	public static function nextFull(
		string $requestId,
		array $ready,
		int $size,
		string $reasoning = 'none',
	): ?self {
		if ( $size < 1 || $size > self::MAX_ITEMS ) {
			throw new InvalidArgumentException( 'Invalid batch size' );
		}
		$count = min( $size, count( $ready ) );
		for ( $n = $count; $n > 0; $n-- ) {
			try {
				$request = new self( $requestId, array_slice( $ready, 0, $n ), $reasoning );
			} catch ( LengthException $e ) {
				if ( $n === 1 ) {
					throw $e;
				}
				continue;
			}
			return $n === $size || $n < $count || strlen( $request->body ) === self::MAX_BYTES
				? $request : null;
		}
		return null;
	}

	/** @return list<array<string,int|string>> */
	public function payload(): array {
		return $this->items;
	}

	public function itemCount(): int {
		return count( $this->items );
	}

	public static function systemPrompt(): string {
		static $prompt;
		$prompt ??= file_get_contents( __DIR__ . '/../../data/reason-first.prompt.txt' );
		return $prompt;
	}

	/** @return array<string,mixed> */
	public static function responseSchema(): array {
		static $schema;
		$schema ??= json_decode(
			file_get_contents( __DIR__ . '/../../data/reason-first.schema.json' ),
			true,
			flags: JSON_THROW_ON_ERROR
		);
		if ( !is_array( $schema ) ) {
			throw new InvalidArgumentException( 'Invalid response schema' );
		}
		return $schema;
	}
}
