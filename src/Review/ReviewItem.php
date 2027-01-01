<?php

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Evaluation\DecisionDisposition;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;
use MediaWiki\Page\PageIdentity;

/** A current finding for this viewer only. Do not cache across requests. */
final readonly class ReviewItem {
	public function __construct(
		public int $id,
		public PageIdentity $page,
		public Candidate $candidate,
		public Verdict $screening,
		public DecisionDisposition $disposition = DecisionDisposition::NEEDS_CONFIRMATION,
	) {
	}
}
