<?php

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\TranslationQA\Evaluation\Severity;
use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;

/** A validated stored decision for this viewer only. */
final readonly class ReviewStage {
	public function __construct(
		public string $model,
		public Verdict $verdict,
		public Severity $severity,
		public ?string $reason,
	) {
	}
}
