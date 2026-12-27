<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Evaluation;

enum DecisionDisposition: string {
	case ACCEPTED = 'accepted';
	case LOW_ISSUE = 'low-issue';
	case SOURCE_ISSUE = 'source-issue';
	case NEEDS_CONFIRMATION = 'needs-confirmation';
	case CANDIDATE = 'candidate';
}
