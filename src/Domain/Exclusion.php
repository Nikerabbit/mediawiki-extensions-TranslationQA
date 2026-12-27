<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

use InvalidArgumentException;

final readonly class Exclusion {
	public function __construct( public ExclusionType $type, public string $reason ) {
		if ( !preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $reason ) ) {
			throw new InvalidArgumentException( 'Invalid exclusion code' );
		}
	}
}
