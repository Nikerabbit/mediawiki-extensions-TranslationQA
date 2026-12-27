<?php

namespace MediaWiki\Extension\TranslationQA\Storage;

use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\Cursor;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\ScanPage;
use MediaWiki\Extension\TranslationQA\Domain\ScanWindow;
use RuntimeException;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/** Single writer. Keep the open window durable even if discovery fails before its first page. */
final readonly class ScanStore {
	private const OVERLAP = 600;

	public function __construct( private IDatabase $db ) {
	}

	public function start( int $now, string $mode = 'dry-run' ): int {
		if ( !in_array( $mode, [ 'dry-run', 'fixture', 'live' ], true ) ) {
			throw new RuntimeException( 'Unknown scan mode' );
		}
		$id = $this->find( $mode );
		if ( !$id ) {
			$this->db->newInsertQueryBuilder()->insertInto( 'tqa_scan' )->row( [
				'tqs_mode' => $mode,
				'tqs_started' => $this->db->timestamp( $now ),
				'tqs_watermark' => $this->db->timestamp( $now ),
				'tqs_exclusions' => '{}',
				'tqs_context_omissions' => '{}',
			] )->caller( __METHOD__ )->execute();
			return (int)$this->db->insertId();
		}
		return $id;
	}

	public function find( string $mode ): int {
		return (int)$this->db->newSelectQueryBuilder()
			->select( 'tqs_id' )->from( 'tqa_scan' )->where( [ 'tqs_mode' => $mode ] )
			->caller( __METHOD__ )->fetchField();
	}

	public function advance(
		int $id, RevisionDiscovery $reader, int $now, int $settle, int $limit
	): ?ScanPage {
		$db = $this->db;
		$row = $db->newSelectQueryBuilder()->select( '*' )->from( 'tqa_scan' )
			->where( [ 'tqs_id' => $id ] )->caller( __METHOD__ )->fetchRow();
		if ( !$row ) {
			throw new RuntimeException( 'Unknown scan' );
		}
		if ( $row->tqs_window_end === null ) {
			$watermark = self::unix( $row->tqs_watermark );
			$start = max( self::unix( $row->tqs_started ), $watermark - self::OVERLAP );
			$window = ScanWindow::settled( $start, $now, $settle, $limit );
			if ( !$window || $window->end <= $watermark ) {
				return null;
			}
			$this->update( $id, [
				'tqs_window_start' => $db->timestamp( $start ),
				'tqs_window_end' => $db->timestamp( $window->end ),
			] );
		} else {
			$window = new ScanWindow(
				self::unix( $row->tqs_window_start ), self::unix( $row->tqs_window_end ), $limit,
				$row->tqs_cursor_revision === null ? null : new Cursor(
					self::unix( $row->tqs_cursor_timestamp ), (int)$row->tqs_cursor_revision
				)
			);
		}

		$page = $reader->scan( $window, $id );
		$db->doAtomicSection( __METHOD__, function ( IDatabase $db, string $caller ) use ( $id, $page, $row, $settle ) {
			$items = [];
			foreach ( $page->candidates as $candidate ) {
				$items[] = [
					'tqi_scan' => $id,
					'tqi_page' => $candidate->pageId,
					'tqi_translation_rev' => $candidate->edit->revisionId,
					'tqi_source_rev' => $candidate->sourceRevisionId,
					'tqi_group' => $candidate->groupId,
					'tqi_source_lang' => $candidate->sourceLanguage,
					'tqi_target_lang' => $candidate->language,
					'tqi_edit_timestamp' => $db->timestamp( $candidate->edit->timestamp ),
					'tqi_due' => $db->timestamp( $candidate->edit->timestamp + $settle ),
					'tqi_state' => 'ready',
				];
			}
			if ( $items ) {
				// Replaying the overlap must never reset a deadline or reopen a completed item.
				$db->newInsertQueryBuilder()->insertInto( 'tqa_item' )->rows( $items )
					->ignore()->caller( $caller )->execute();
			}
			$progress = [
				'tqs_scanned' => (int)$row->tqs_scanned + $page->scanned(),
				'tqs_exclusions' => self::addCounts( $row->tqs_exclusions, $page->excluded ),
			];
			if ( $page->complete ) {
				$progress += [
					'tqs_watermark' => $db->timestamp( $page->window->end ),
					'tqs_window_start' => null, 'tqs_window_end' => null,
					'tqs_cursor_timestamp' => null, 'tqs_cursor_revision' => null,
				];
			} else {
				$progress['tqs_cursor_timestamp'] = $db->timestamp( $page->last->timestamp );
				$progress['tqs_cursor_revision'] = $page->last->revisionId;
			}
			$this->update( $id, $progress );
		}, IDatabase::ATOMIC_CANCELABLE );
		return $page;
	}

	private function update( int $id, array $fields ): void {
		$this->db->newUpdateQueryBuilder()->update( 'tqa_scan' )->set( $fields )
			->where( [ 'tqs_id' => $id ] )->caller( __METHOD__ )->execute();
	}

	public static function candidateFromRow( \stdClass $row ): Candidate {
		return new Candidate(
			(int)$row->tqi_page, (int)$row->tqi_translation_rev, (int)$row->tqi_source_rev,
			self::unix( $row->tqi_edit_timestamp ), $row->tqi_group, $row->tqi_source_lang, $row->tqi_target_lang
		);
	}

	public static function unix( string $timestamp ): int {
		return (int)ConvertibleTimestamp::convert( TS_UNIX, $timestamp );
	}

	public static function adjustOmissions( IDatabase $db, int $scan, array $omissions ): void {
		if ( $omissions ) {
			$json = $db->newSelectQueryBuilder()->select( 'tqs_context_omissions' )->from( 'tqa_scan' )
				->where( [ 'tqs_id' => $scan ] )->caller( __METHOD__ )->fetchField();
			$db->newUpdateQueryBuilder()->update( 'tqa_scan' )
				->set( [ 'tqs_context_omissions' => self::addCounts( $json, $omissions ) ] )
				->where( [ 'tqs_id' => $scan ] )->caller( __METHOD__ )->execute();
		}
	}

	public static function addCounts( string $json, array $increments ): string {
		$counts = json_decode( $json, true, flags: JSON_THROW_ON_ERROR );
		foreach ( $increments as $key => $count ) {
			$counts[$key] = ( $counts[$key] ?? 0 ) + $count;
			if ( $counts[$key] === 0 ) {
				unset( $counts[$key] );
			}
		}
		return json_encode( (object)$counts, JSON_THROW_ON_ERROR );
	}
}
