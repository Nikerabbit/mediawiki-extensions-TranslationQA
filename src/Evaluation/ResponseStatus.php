<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Evaluation;

enum ResponseStatus: string {
	case VALID = 'valid';
	case MALFORMED = 'malformed';
	case PROVIDER_FAILURE = 'provider-failure';
}
