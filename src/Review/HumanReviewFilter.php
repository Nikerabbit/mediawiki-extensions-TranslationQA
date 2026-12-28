<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

enum HumanReviewFilter: string {
	case UNREVIEWED = 'unreviewed';
	case REVIEWED = 'reviewed';
	case CORRECT = 'correct';
	case MINOR = 'minor';
	case INCORRECT = 'incorrect';
	case UNSURE = 'unsure';
	case ALL = 'all';

	public function verdict(): ?HumanReviewVerdict {
		return match ( $this ) {
			self::CORRECT => HumanReviewVerdict::CORRECT,
			self::MINOR => HumanReviewVerdict::MINOR,
			self::INCORRECT => HumanReviewVerdict::INCORRECT,
			self::UNSURE => HumanReviewVerdict::UNSURE,
			default => null,
		};
	}
}
