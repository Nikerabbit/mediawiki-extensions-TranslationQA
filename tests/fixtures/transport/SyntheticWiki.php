<?php
namespace MediaWiki\Extension\TranslationQA\Tests\Fixtures\Transport;

use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\ScanPage;
use MediaWiki\Extension\TranslationQA\Domain\ScanWindow;

final class SyntheticWiki implements RevisionDiscovery, ContextBuilder {
	public function scan( ScanWindow $window, ?int $scanId = null ): ScanPage {
		$rows = [];
		for ( $i = 1; $i <= 2; $i++ ) {
			$rows[] = new Candidate( $i, $i + 20, $i + 10, time() - 200, 'synthetic', 'en', 'fi' );
		}
		return new ScanPage( $window, $rows, [], true );
	}

	public function recheck( Candidate $candidate ): true|Exclusion {
		return true;
	}

	public function nonPublicRevisions( array $revisionIds ): array|Exclusion {
		return [];
	}

	public function prepare( Candidate $candidate ): PreparedContext|Exclusion {
		$id = $candidate->pageId;
		return new PreparedContext(
			$candidate,
			new ModelInput( 'en', 'fi', "Synthetic source $id", "Synthetic translation $id" )
		);
	}
}
