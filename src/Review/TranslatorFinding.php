<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\TranslationQA\Evaluation\Verdict;

/** The only finding data that may cross into a translator-facing view. */
final readonly class TranslatorFinding {
	public function __construct(
		public Verdict $category,
		public string $explanation,
	) {
	}
}
