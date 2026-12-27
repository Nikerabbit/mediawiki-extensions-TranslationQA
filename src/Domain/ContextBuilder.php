<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

interface ContextBuilder {
	/** Return a skip or retry reason in place of input when safe preparation fails. */
	public function prepare( Candidate $candidate ): PreparedContext|Exclusion;
}
