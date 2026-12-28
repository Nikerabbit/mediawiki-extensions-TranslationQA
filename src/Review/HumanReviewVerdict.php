<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

enum HumanReviewVerdict: string {
	case CORRECT = 'correct';
	case MINOR = 'minor';
	case INCORRECT = 'incorrect';
	case UNSURE = 'unsure';
}
