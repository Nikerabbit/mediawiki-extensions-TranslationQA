<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

use InvalidArgumentException;

final readonly class ScanPage {
	/** @var list<Candidate> */
	public array $candidates;
	public ?Cursor $last;

	/**
	 * @param ScanWindow $window
	 * @param list<Candidate|Cursor> $rows One entry per examined row. Use a cursor for excluded edits.
	 * @param array<string,int> $excluded Counts by exclusion code
	 * @param bool $complete Whether the fixed window is exhausted
	 */
	public function __construct(
		public ScanWindow $window,
		array $rows,
		public array $excluded,
		public bool $complete,
	) {
		if ( count( $rows ) > $window->limit || ( !$rows && !$complete ) ) {
			throw new InvalidArgumentException( 'Invalid scan progress' );
		}
		$last = null;
		$candidates = [];
		foreach ( $rows as $row ) {
			$cursor = $row instanceof Candidate ? $row->edit : $row;
			if ( !$window->contains( $cursor ) || ( $last && !$cursor->follows( $last ) ) ) {
				throw new InvalidArgumentException( 'Row outside scan order' );
			}
			if ( $row instanceof Candidate ) {
				$candidates[] = $row;
			}
			$last = $cursor;
		}
		foreach ( $excluded as $count ) {
			if ( !is_int( $count ) || $count < 0 ) {
				throw new InvalidArgumentException( 'Invalid exclusion count' );
			}
		}
		$this->last = $last;
		$this->candidates = $candidates;
		if ( $this->scanned() !== count( $rows ) ) {
			throw new InvalidArgumentException( 'Exclusions must account for every skipped row' );
		}
	}

	public function scanned(): int {
		return count( $this->candidates ) + array_sum( $this->excluded );
	}
}
