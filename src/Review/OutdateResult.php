<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

final readonly class OutdateResult {
	public function __construct(
		public OutdateStatus $status,
		public ?int $successorRevision = null,
	) {
		if ( $status === OutdateStatus::SUCCESS && $successorRevision === null ) {
			throw new \InvalidArgumentException( 'A successful outdate requires a successor revision' );
		}
		if ( $status !== OutdateStatus::SUCCESS && $successorRevision !== null ) {
			throw new \InvalidArgumentException( 'Only a successful outdate may expose a successor revision' );
		}
	}
}
