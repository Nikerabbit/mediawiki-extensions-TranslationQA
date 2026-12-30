<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Storage;

use InvalidArgumentException;
use MediaWiki\Extension\TranslationQA\Review\HumanReviewVerdict;
use MediaWiki\Extension\TranslationQA\Review\ReviewActionType;
use Wikimedia\Rdbms\IDatabase;

/** Durable, idempotent reviewer follow-up claims, independent of assessments. */
final readonly class ActionStore {
	private const ACTIVE = 'active';
	private const WITHDRAWN = 'withdrawn';

	public function __construct( private IDatabase $db ) {
	}

	/** Only the caller receiving true may initiate the external effect. */
	public function claim(
		int $item, int $actor, ReviewActionType $type, int $originalRevision, int $now,
		?HumanReviewVerdict $expected = null
	): bool {
		$this->validateIds( $item, $actor, $originalRevision );
		return $this->db->doAtomicSection( __METHOD__, static function ( IDatabase $db, string $caller ) use (
			$item, $actor, $type, $originalRevision, $now, $expected
		): bool {
			// Serialize reviewers on the existing item, even before the first claim exists.
			$revision = $db->newSelectQueryBuilder()->select( 'tqi_translation_rev' )
				->from( 'tqa_item' )->where( [ 'tqi_id' => $item ] )
				->forUpdate()->caller( $caller )->fetchField();
			if ( (int)$revision !== $originalRevision ) {
				return false;
			}
			// A reassessment may have won the item lock since the service preflight.
			if ( $expected !== null ) {
				$current = $db->newSelectQueryBuilder()->select( 'tqh_verdict' )->from( 'tqa_human_review' )
					->where( [ 'tqh_item' => $item, 'tqh_actor' => $actor ] )
					->forUpdate()->caller( $caller )->fetchField();
				if ( $current !== $expected->value ) {
					return false;
				}
			}
			$pending = $db->newSelectQueryBuilder()->select( '1' )->from( 'tqa_action' )
				->where( [ 'tqa_item' => $item, 'tqa_state' => 'pending' ] )
				->forUpdate()->caller( $caller )->fetchField();
			if ( $pending !== false ) {
				return false;
			}
			$key = [ 'tqa_item' => $item, 'tqa_type' => $type->value ];
			$state = $db->newSelectQueryBuilder()->select( 'tqa_state' )->from( 'tqa_action' )
				->where( $key )->forUpdate()->caller( $caller )->fetchField();
			$values = [
				'tqa_actor' => $actor,
				'tqa_original_revision' => $originalRevision,
				'tqa_created' => $db->timestamp( $now ),
				'tqa_state' => 'pending',
			];
			if ( $state === 'failed' ) {
				$db->newUpdateQueryBuilder()->update( 'tqa_action' )->set( $values )
					->where( $key )->caller( $caller )->execute();
			} elseif ( $state === false ) {
				$db->newInsertQueryBuilder()->insertInto( 'tqa_action' )->row( $key + $values )
					->caller( $caller )->execute();
			} else {
				return false;
			}
			return true;
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/** Complete once, only after verifying the marker edit or enqueueing the notification. */
	public function complete(
		int $item, int $actor, ReviewActionType $type, int $now, ?int $successorRevision = null
	): bool {
		if ( ( $type === ReviewActionType::OUTDATE ) !== ( $successorRevision !== null ) ) {
			return false;
		}
		if ( $successorRevision !== null ) {
			$this->validateIds( $successorRevision );
		}
		return $this->finish( $item, $actor, $type, [
			'tqa_state' => self::ACTIVE,
			'tqa_completed' => $this->db->timestamp( $now ),
			'tqa_successor_revision' => $successorRevision,
		] );
	}

	/** Only release a known failure. Uncertain outcomes must remain pending. */
	public function fail( int $item, int $actor, ReviewActionType $type ): bool {
		return $this->finish( $item, $actor, $type, [ 'tqa_state' => 'failed' ] );
	}

	private function finish( int $item, int $actor, ReviewActionType $type, array $values ): bool {
		$this->validateIds( $item, $actor );
		$this->db->newUpdateQueryBuilder()->update( 'tqa_action' )->set( $values )->where( [
			'tqa_item' => $item, 'tqa_actor' => $actor, 'tqa_type' => $type->value, 'tqa_state' => 'pending',
		] )->caller( __METHOD__ )->execute();
		return $this->db->affectedRows() === 1;
	}

	/** Withdraw completed shares only. In-flight effects cannot be recalled. */
	public function withdraw( int $item, int $actor, int $now ): bool {
		$this->validateIds( $item, $actor );
		$this->db->newUpdateQueryBuilder()->update( 'tqa_action' )->set( [
			'tqa_state' => self::WITHDRAWN,
			'tqa_withdrawn' => $this->db->timestamp( $now ),
		] )->where( [
			'tqa_item' => $item, 'tqa_actor' => $actor, 'tqa_state' => self::ACTIVE,
		] )->caller( __METHOD__ )->execute();
		return $this->db->affectedRows() > 0;
	}

	/**
	 * @return list<\stdClass>
	 */
	public function activeForPageRevision( int $page, int $revision ): array {
		$this->validateIds( $page, $revision );
		$db = $this->db;
		$rows = $db->newSelectQueryBuilder()->select( [
			'tqa_item', 'tqa_actor', 'tqa_type', 'tqa_original_revision', 'tqa_successor_revision',
			'tqa_created', 'tqa_completed',
		] )->from( 'tqa_action' )->join( 'tqa_item', null, 'tqi_id = tqa_item' )
			->where( [
				'tqi_page' => $page,
				'tqa_state' => self::ACTIVE,
				$db->orExpr( [
					'tqa_original_revision' => $revision,
					'tqa_successor_revision' => $revision,
				] ),
			] )->orderBy( [ 'tqa_created', 'tqa_completed', 'tqa_item' ] )->caller( __METHOD__ )->fetchResultSet();
		return iterator_to_array( $rows, false );
	}

	/** @return array<string,\stdClass> Non-retryable states for an authorized detail view, keyed by type. */
	public function history( int $item ): array {
		$rows = $this->db->newSelectQueryBuilder()->select( [
			'tqa_type', 'tqa_state', 'tqa_completed', 'tqa_successor_revision',
		] )->from( 'tqa_action' )->where( [
			'tqa_item' => $item, 'tqa_state' => [ 'pending', self::ACTIVE, self::WITHDRAWN ],
		] )->caller( __METHOD__ )->fetchResultSet();
		$result = [];
		foreach ( $rows as $row ) {
			$result[$row->tqa_type] = $row;
		}
		return $result;
	}

	/** @return list<\stdClass> */
	public function activeForItem( int $item, ?ReviewActionType $type = null ): array {
		$this->validateIds( $item );
		$where = [ 'tqa_item' => $item, 'tqa_state' => self::ACTIVE ];
		if ( $type !== null ) {
			$where['tqa_type'] = $type->value;
		}
		return iterator_to_array(
			$this->db->newSelectQueryBuilder()->select( [
				'tqa_item', 'tqa_actor', 'tqa_type', 'tqa_original_revision', 'tqa_successor_revision',
				'tqa_created', 'tqa_completed',
			] )->from( 'tqa_action' )->where( $where )->orderBy( 'tqa_created' )
				->caller( __METHOD__ )->fetchResultSet(),
			false
		);
	}

	private function validateIds( int ...$ids ): void {
		foreach ( $ids as $id ) {
			if ( $id < 1 ) {
				throw new InvalidArgumentException( 'Invalid action identifier' );
			}
		}
	}
}
