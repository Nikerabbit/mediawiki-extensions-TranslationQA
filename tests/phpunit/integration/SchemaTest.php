<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\TranslationQA\SchemaHooks
 * @group Database
 */
class SchemaTest extends MediaWikiIntegrationTestCase {

	private const START = '20260101000000';
	private const PURGED = '20260202000000';

	public function testSchemaCreatesAllTables(): void {
		foreach ( [
			'tqa_scan',
			'tqa_item',
			'tqa_request',
			'tqa_member',
			'tqa_decision',
			'tqa_request_revision',
			'tqa_human_review',
			'tqa_action',
		] as $table ) {
			$this->assertTrue( $this->getDb()->tableExists( $table ), $table );
		}
	}

	public function testLongGroupIdRoundTrip(): void {
		$this->insertScan();
		$group = 'page-' . str_repeat( '字', 169 );
		$this->insert( 'tqa_item', [ [ 'tqi_group' => $group ] + $this->itemRow( 1, 21 ) ] );
		$stored = $this->getDb()->newSelectQueryBuilder()->select( 'tqi_group' )->from( 'tqa_item' )
			->where( [ 'tqi_id' => 1 ] )->caller( __METHOD__ )->fetchField();
		$this->assertSame( $group, $stored );
	}

	public function testUniqueKeys(): void {
		$this->insertScan();
		$this->assertDuplicateRejected( 'tqa_scan', [ 'tqs_id' => 2 ] + $this->scanRow() );

		$item = $this->itemRow( 1, 21 );
		$this->insert( 'tqa_item', [ $item, $this->itemRow( 2, 22 ) ] );
		$this->assertDuplicateRejected( 'tqa_item', [ 'tqi_id' => 3 ] + $item );

		$this->insert( 'tqa_request', [
			$this->requestRow( 1, 'screening' ),
			$this->requestRow( 2, 'screening' ),
		] );
		$member = $this->memberRow( 1, 1, 1, 1, 'screening' );
		$this->insert( 'tqa_member', [ $member ] );
		$this->assertDuplicateRejected( 'tqa_member', [ 'tqm_id' => 2, 'tqm_item' => 2 ] + $member );
		$this->assertDuplicateRejected( 'tqa_member', [ 'tqm_id' => 2, 'tqm_request' => 2 ] + $member );

		$decision = $this->decisionRow( 1, 'ok', 'none', '' );
		$this->insert( 'tqa_decision', [ $decision ] );
		$this->assertDuplicateRejected( 'tqa_decision', [ 'tqd_reason' => null ] + $decision );

		$humanReview = [
			'tqh_item' => 1,
			'tqh_actor' => 1,
			'tqh_verdict' => 'correct',
			'tqh_timestamp' => $this->getDb()->timestamp( self::START ),
			'tqh_duration' => 0,
			'tqh_backtranslated' => 0,
		];
		$this->insert( 'tqa_human_review', [ $humanReview ] );
		$this->assertDuplicateRejected( 'tqa_human_review', $humanReview );

		$action = [
			'tqa_item' => 1,
			'tqa_actor' => 1,
			'tqa_type' => 'outdate',
			'tqa_original_revision' => 21,
			'tqa_successor_revision' => null,
			'tqa_state' => 'active',
			'tqa_created' => $this->getDb()->timestamp( self::START ),
			'tqa_withdrawn' => null,
		];
		$this->insert( 'tqa_action', [ $action ] );
		$this->assertDuplicateRejected( 'tqa_action', $action );

		$dependency = [ 'tqrr_request' => 1, 'tqrr_revision' => 21 ];
		$this->insert( 'tqa_request_revision', [ $dependency ] );
		$this->assertDuplicateRejected( 'tqa_request_revision', $dependency );
	}

	public function testRequestCorrelationIsNullableAndUnique(): void {
		$this->insertScan();
		$correlation = '0123456789abcdef0123456789abcdef';
		$this->insert( 'tqa_request', [
			[ 'tqr_correlation' => null ] + $this->requestRow( 1, 'screening' ),
			[ 'tqr_correlation' => null ] + $this->requestRow( 2, 'screening' ),
			[ 'tqr_correlation' => $correlation ] + $this->requestRow( 3, 'screening' ),
			[ 'tqr_correlation' => strrev( $correlation ) ] + $this->requestRow( 4, 'screening' ),
		] );
		$this->assertDuplicateRejected(
			'tqa_request', [ 'tqr_correlation' => $correlation ] + $this->requestRow( 5, 'confirmation' )
		);

		$correlations = $this->getDb()->newSelectQueryBuilder()
			->select( 'tqr_correlation' )
			->from( 'tqa_request' )
			->orderBy( 'tqr_id' )
			->caller( __METHOD__ )
			->fetchFieldValues();
		$this->assertSame( [ null, null, $correlation, strrev( $correlation ) ], $correlations );
	}

	public function testDecisionHistoryAndSelectivePurge(): void {
		$this->insertScan();
		$this->insert( 'tqa_item', [
			$this->itemRow( 1, 21, 95 ),
			$this->itemRow( 2, 22 ),
			$this->itemRow( 3, 23 ),
		] );
		$this->insert( 'tqa_request', [
			$this->requestRow( 1, 'screening' ),
			$this->requestRow( 2, 'confirmation', 'model-b' ),
			$this->requestRow( 3, 'screening' ),
		] );
		$this->insert( 'tqa_member', [
			$this->memberRow( 1, 1, 1, 1, 'screening' ),
			$this->memberRow( 2, 1, 2, 2, 'screening' ),
			$this->memberRow( 3, 2, 1, 2, 'confirmation' ),
			$this->memberRow( 4, 3, 1, 3, 'screening' ),
		] );
		// Revision 96 was transcluded into item 1's documentation.
		$this->insert( 'tqa_request_revision', [
			[ 'tqrr_request' => 1, 'tqrr_revision' => 96 ],
			[ 'tqrr_request' => 1, 'tqrr_revision' => 22 ],
			[ 'tqrr_request' => 2, 'tqrr_revision' => 22 ],
			[ 'tqrr_request' => 3, 'tqrr_revision' => 23 ],
		] );
		$literalReason = 'The closing </em> tag follows “têst”.';
		$neighborReason = 'The explanation cites a fragment from the neighboring item.';
		$confirmationReason = 'The closing tag is in the wrong place.';
		$this->insert( 'tqa_decision', [
			$this->decisionRow( 1, 'syntax', 'low', $literalReason ),
			$this->decisionRow( 2, 'syntax', 'high', $neighborReason ),
			$this->decisionRow( 3, 'syntax', 'high', $confirmationReason ),
			$this->decisionRow( 4, 'ok', 'none', '' ),
		] );

		$history = $this->readHistory();
		$this->assertSame(
			[ $literalReason, $neighborReason, $confirmationReason, '' ],
			array_column( $history, 'tqd_reason' )
		);
		$this->assertSame(
			[ 'screening', 'screening', 'confirmation', 'screening' ],
			array_column( $history, 'tqm_stage' )
		);
		$this->assertSame( [ 'model-a', 'model-a', 'model-b', 'model-a' ], array_column( $history, 'tqr_model' ) );
		$this->assertSame( [ 1, 2, 2, 3 ], array_map( 'intval', array_column( $history, 'tqm_item' ) ) );
		$this->assertSame( [ null, null, null, null ], array_column( $history, 'tqd_reason_purged' ) );

		$db = $this->getDb();
		$requestIds = $db->newSelectQueryBuilder()
			->select( 'tqrr_request' )
			->from( 'tqa_request_revision' )
			->where( [ 'tqrr_revision' => 96 ] )
			->caller( __METHOD__ )
			->fetchFieldValues();
		$this->assertSame( [ 1 ], array_map( 'intval', $requestIds ) );
		$memberIds = $db->newSelectQueryBuilder()
			->select( 'tqm_id' )
			->from( 'tqa_member' )
			->where( [ 'tqm_request' => $requestIds ] )
			->caller( __METHOD__ )
			->fetchFieldValues();
		$purged = $db->timestamp( self::PURGED );
		$db->newUpdateQueryBuilder()
			->update( 'tqa_request' )
			->set( [ 'tqr_restricted' => $purged ] )
			->where( [ 'tqr_id' => $requestIds ] )
			->caller( __METHOD__ )
			->execute();
		$db->newUpdateQueryBuilder()
			->update( 'tqa_decision' )
			->set( [ 'tqd_reason' => null, 'tqd_reason_purged' => $purged ] )
			->where( [ 'tqd_member' => $memberIds ] )
			->caller( __METHOD__ )
			->execute();

		foreach ( [ 0, 1 ] as $index ) {
			// Update the expectation for both members of the affected request.
			$history[$index]['tqd_reason'] = null;
			$history[$index]['tqd_reason_purged'] = self::PURGED;
			$history[$index]['tqr_restricted'] = self::PURGED;
		}
		$this->assertSame( $history, $this->readHistory() );
	}

	private function insertScan(): void {
		$this->insert( 'tqa_scan', [ [ 'tqs_id' => 1 ] + $this->scanRow() ] );
	}

	private function scanRow(): array {
		$start = $this->getDb()->timestamp( self::START );
		return [
			'tqs_mode' => 'dry-run',
			'tqs_started' => $start,
			'tqs_watermark' => $start,
			'tqs_exclusions' => '{}',
			'tqs_context_omissions' => '{}',
		];
	}

	private function itemRow( int $id, int $translationRevision, ?int $documentationRevision = null ): array {
		$start = $this->getDb()->timestamp( self::START );
		return [
			'tqi_id' => $id,
			'tqi_scan' => 1,
			'tqi_page' => $id,
			'tqi_translation_rev' => $translationRevision,
			'tqi_source_rev' => $translationRevision + 100,
			'tqi_documentation_rev' => $documentationRevision,
			'tqi_group' => 'example',
			'tqi_source_lang' => 'en',
			'tqi_target_lang' => 'fi',
			'tqi_edit_timestamp' => $start,
			'tqi_state' => 'ready',
			'tqi_due' => $start,
		];
	}

	private function requestRow( int $id, string $stage, string $model = 'model-a' ): array {
		return [
			'tqr_id' => $id,
			'tqr_scan' => 1,
			'tqr_stage' => $stage,
			'tqr_model' => $model,
			'tqr_prompt_version' => 'p1',
			'tqr_schema_version' => 's1',
			'tqr_state' => 'grouped',
			'tqr_created' => $this->getDb()->timestamp( self::START ),
		];
	}

	private function memberRow( int $id, int $request, int $number, int $item, string $stage ): array {
		return [
			'tqm_id' => $id,
			'tqm_request' => $request,
			'tqm_number' => $number,
			'tqm_item' => $item,
			'tqm_stage' => $stage,
			'tqm_attempt' => 1,
			'tqm_ready' => $this->getDb()->timestamp( self::START ),
		];
	}

	private function decisionRow( int $member, string $verdict, string $severity, string $reason ): array {
		return [
			'tqd_member' => $member,
			'tqd_verdict' => $verdict,
			'tqd_severity' => $severity,
			'tqd_reason' => $reason,
			'tqd_validation_codes' => '[]',
			'tqd_decided' => $this->getDb()->timestamp( self::START ),
		];
	}

	private function readHistory(): array {
		$rows = $this->getDb()->newSelectQueryBuilder()
			->select( [
				'tqm_item',
				'tqm_stage',
				'tqr_model',
				'tqr_prompt_version',
				'tqr_schema_version',
				'tqd_verdict',
				'tqd_severity',
				'tqd_reason',
				'tqd_reason_purged',
				'tqd_validation_codes',
				'tqd_decided',
				'tqr_restricted',
			] )
			->from( 'tqa_decision' )
			->join( 'tqa_member', null, 'tqm_id = tqd_member' )
			->join( 'tqa_request', null, 'tqr_id = tqm_request' )
			->orderBy( 'tqd_member' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$history = [];
		foreach ( $rows as $result ) {
			$row = (array)$result;
			foreach ( [ 'tqd_reason_purged', 'tqr_restricted' ] as $field ) {
				if ( $row[$field] !== null ) {
					$row[$field] = ConvertibleTimestamp::convert( TS_MW, $row[$field] );
				}
			}
			$history[] = $row;
		}
		return $history;
	}

	private function insert( string $table, array $rows ): void {
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( $table )
			->rows( $rows )
			->caller( __METHOD__ )
			->execute();
	}

	private function assertDuplicateRejected( string $table, array $row ): void {
		$db = $this->getDb();
		$db->newInsertQueryBuilder()
			->insertInto( $table )
			->row( $row )
			->ignore()
			->caller( __METHOD__ )
			->execute();
		$this->assertSame( 0, $db->affectedRows(), $table );
	}
}
