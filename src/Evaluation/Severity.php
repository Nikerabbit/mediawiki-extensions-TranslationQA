<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Evaluation;

enum Severity: string {
	case NONE = 'none';
	case LOW = 'low';
	case HIGH = 'high';
}
