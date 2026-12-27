<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

use InvalidArgumentException;

/** A bounded page within [start, end), exclusive of the previous cursor. */
final readonly class ScanWindow {
	public function __construct(
		public int $start,
		public int $end,
		public int $limit,
		public ?Cursor $after = null,
	) {
		if ( $start < 0 || $end <= $start || $limit < 1 ||
			( $after && ( $after->timestamp < $start || $after->timestamp >= $end ) )
		) {
			throw new InvalidArgumentException( 'Invalid scan bounds' );
		}
	}

	/** Freeze the exclusive end when opening a window. Resume with that same end. */
	public static function settled( int $start, int $now, int $settleSeconds, int $limit ): ?self {
		if ( $settleSeconds < 1 ) {
			throw new InvalidArgumentException( 'Invalid settling period' );
		}
		$end = $now - $settleSeconds + 1;
		return $end > $start ? new self( $start, $end, $limit ) : null;
	}

	public function contains( Cursor $row ): bool {
		return $row->timestamp >= $this->start && $row->timestamp < $this->end &&
			( !$this->after || $row->follows( $this->after ) );
	}
}
