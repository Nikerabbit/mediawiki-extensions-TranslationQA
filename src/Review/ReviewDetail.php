<?php

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;

/** Do not cache the validated input or decisions across requests or viewers. */
final readonly class ReviewDetail {
	public function __construct(
		public ReviewItem $item,
		public PreparedContext $context,
		public ReviewStage $screening,
		public ?ReviewStage $confirmation,
		public ?string $author,
		public ?int $parentId,
		public ?HumanReviewVerdict $humanReview,
	) {
	}
}
