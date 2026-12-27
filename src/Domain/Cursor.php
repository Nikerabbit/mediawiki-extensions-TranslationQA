<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

use InvalidArgumentException;

/** Stable scan position. Times in this namespace are UTC Unix seconds. */
final readonly class Cursor {
	public function __construct( public int $timestamp, public int $revisionId ) {
		if ( $timestamp < 0 || $revisionId < 1 ) {
			throw new InvalidArgumentException( 'Invalid revision position' );
		}
	}

	public function follows( self $other ): bool {
		return $this->timestamp > $other->timestamp ||
			( $this->timestamp === $other->timestamp && $this->revisionId > $other->revisionId );
	}
}
