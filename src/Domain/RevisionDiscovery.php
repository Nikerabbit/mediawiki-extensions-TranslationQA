<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

interface RevisionDiscovery {
	/** Read exact source tags. Failures must not advance the caller's cursor. */
	public function scan( ScanWindow $window ): ScanPage;

	/** Check the latest edit even if it has no source tag. */
	public function recheck( Candidate $candidate ): true|Exclusion;

	/**
	 * Check the original dependencies of the whole request, including neighboring items.
	 * @param list<int> $revisionIds
	 * @return list<int>|Exclusion Nonpublic IDs, or a retryable failure if visibility is unknown
	 */
	public function nonPublicRevisions( array $revisionIds ): array|Exclusion;
}
