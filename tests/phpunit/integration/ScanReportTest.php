<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Extension\TranslationQA\Maintenance\Report;
use MediaWiki\Extension\TranslationQA\Storage\ScanReport;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Storage\ScanReport
 * @covers \MediaWiki\Extension\TranslationQA\Maintenance\Report
 * @group Database
 */
class ScanReportTest extends MediaWikiIntegrationTestCase {
	private const NOW = 1767225900;
	private int $sequence = 0;

	public function testEmptyAndIsolatedScans(): void {
		$db = $this->getDb();
		$report = new ScanReport( $db );
		$this->assertSame( [ 'mode' => 'fixture', 'status' => 'no-run' ],
			$report->read( self::NOW, 2, false, true ) );
		$scans = new ScanStore( $db );
		$dry = $scans->start( self::NOW );
		$fixture = $scans->start( self::NOW, 'fixture' );
		$this->item( $dry, 'ready', self::NOW - 500 );
		$this->request( $dry, 'screening', 'awaiting', [ null ], true, false, 'batch_private' );
		$result = $report->read( self::NOW, 2, true, true );
		$this->assertSame( 'fixture', $result['mode'] );
		$this->assertArrayNotHasKey( 'groups', $result );
		$this->assertArrayNotHasKey( 'runId', $result );
		$this->assertNull( $result['operational']['currentBatch'] );
		foreach ( $result['operational']['stages'] as $stage ) {
			$this->assertSame( 0, $stage['pending'] );
			$this->assertSame( 0, $stage['due'] );
			$this->assertSame( 0, $stage['deferred'] );
			$this->assertNull( $stage['oldestDueSeconds'] );
			$this->assertNull( $stage['oldestOutstandingSeconds'] );
			$this->assertNull( $stage['meanItemsPerRequest'] );
			$this->assertSame( 0, $stage['requests'] );
			$this->assertSame( 0, array_sum( $stage['requestOutcomes'] ) );
			$this->assertSame(
				[ 'samples' => 0, 'mean' => null, 'max' => null, 'limit' => 500 ],
				$stage['localObservedElapsedSeconds']
			);
		}
		$this->item( $fixture, 'ready', self::NOW + 10 );
		$stage = $report->read( self::NOW, 2, false, true )['operational']['stages']['screening'];
		$this->assertSame( 1, $stage['pending'] );
		$this->assertSame( 0, $stage['due'] );
		$this->assertSame( 1, $stage['deferred'] );
		$this->assertNull( $stage['oldestDueSeconds'] );
		$dryReport = $report->read( self::NOW, 2 );
		$this->assertSame( $dry, $dryReport['runId'] );
		$this->assertSame( 1, $dryReport['operational']['stages']['screening']['due'] );
	}

	public function testMixedOutcomesAndElapsedTime(): void {
		$db = $this->getDb();
		$scan = ( new ScanStore( $db ) )->start( self::NOW, 'fixture' );
		$this->item( $scan, 'ready', self::NOW - 100 );
		$this->item( $scan, 'ready', self::NOW + 100 );
		$this->item( $scan, 'needs-confirmation', self::NOW );
		$this->item( $scan, 'needs-confirmation', self::NOW + 100 );
		$this->request( $scan, 'screening', 'valid', [ 10, 30 ], true );
		$this->request( $scan, 'screening', 'valid', [ 90 ], true );
		$this->request( $scan, 'screening', 'valid', [ 50 ], false );
		$this->request( $scan, 'screening', 'provider-failure', [ null, null ], true );
		$this->request( $scan, 'screening', 'malformed', [ null ], true );
		$this->request( $scan, 'screening', 'stale', [ null ], true );
		$this->request( $scan, 'screening', 'awaiting', [ null ], true, false, 'batch_private', 80 );
		$this->request( $scan, 'screening', 'awaiting', [ null ], true, true, 'batch_private', 300 );
		$this->request( $scan, 'screening', 'valid', [ 100 ], true, true );
		$this->request( $scan, 'screening', 'awaiting', [ null ], true, false, 'batch_private', 40 );
		$this->request( $scan, 'screening', 'grouped', [ null ], false );
		$this->request( $scan, 'screening', 'valid', [ 5, null ], true );
		$this->request( $scan, 'screening', 'valid', [ -1 ], true );
		$this->request( $scan, 'confirmation', 'valid', [ 20 ], true );

		$report = new ScanReport( $db );
		$result = $report->read( self::NOW, 2, false, true );
		$operational = $result['operational'];
		$this->assertSame( [ 'requests' => 3, 'capacity' => 50 ], $operational['currentBatch'] );
		$screening = $operational['stages']['screening'];
		$this->assertSame( 2, $screening['pending'] );
		$this->assertSame( 1, $screening['due'] );
		$this->assertSame( 1, $screening['deferred'] );
		$this->assertSame( 100, $screening['oldestDueSeconds'] );
		$this->assertSame( 13, $screening['requests'] );
		$this->assertSame( [
			'grouped' => 1, 'valid' => 5, 'provider-failure' => 1, 'malformed' => 1,
			'stale' => 1, 'awaiting' => 2, 'restricted' => 2, 'other' => 0,
		], $screening['requestOutcomes'] );
		$this->assertSame( 80, $screening['oldestOutstandingSeconds'] );
		$this->assertSame( 16, $screening['requestItems'] );
		$this->assertSame( 1.231, $screening['meanItemsPerRequest'] );
		$this->assertSame( 3, $screening['currentBatchRequests'] );
		$this->assertSame(
			[ 'samples' => 2, 'mean' => 60.0, 'max' => 90, 'limit' => 500 ],
			$screening['localObservedElapsedSeconds']
		);
		$confirmation = $operational['stages']['confirmation'];
		$this->assertSame( 2, $confirmation['pending'] );
		$this->assertSame( 1, $confirmation['due'] );
		$this->assertSame( 1, $confirmation['deferred'] );
		$this->assertSame( 0, $confirmation['oldestDueSeconds'] );
		$this->assertSame( 0, $confirmation['currentBatchRequests'] );
		$this->assertSame(
			[ 'samples' => 1, 'mean' => 20.0, 'max' => 20, 'limit' => 500 ],
			$confirmation['localObservedElapsedSeconds']
		);
		$json = json_encode( $result, JSON_THROW_ON_ERROR );
		foreach ( [ 'private', 'secret', 'correlation', 'revision', 'reason', 'payload' ] as $word ) {
			$this->assertStringNotContainsString( $word, $json );
		}

		$db->newUpdateQueryBuilder()->update( 'tqa_request' )->set( [ 'tqr_batch' => 'batch_other' ] )
			->where( [ 'tqr_scan' => $scan, 'tqr_stage' => 'confirmation' ] )
			->caller( __METHOD__ )->execute();
		$ambiguous = $report->read( self::NOW, 2, false, true )['operational'];
		$this->assertNull( $ambiguous['currentBatch'] );
		$this->assertNull( $ambiguous['stages']['screening']['currentBatchRequests'] );
		$db->newUpdateQueryBuilder()->update( 'tqa_request' )->set( [ 'tqr_batch' => null ] )
			->where( [ 'tqr_scan' => $scan ] )->caller( __METHOD__ )->execute();
		$after = $report->read( self::NOW, 2, false, true )['operational'];
		$this->assertNull( $after['currentBatch'] );
		$this->assertNull( $after['stages']['screening']['currentBatchRequests'] );
		$this->assertSame( $screening['localObservedElapsedSeconds'],
			$after['stages']['screening']['localObservedElapsedSeconds'] );
	}

	public function testEmptyRequestsAndUnknownOutcomes(): void {
		$scan = ( new ScanStore( $this->getDb() ) )->start( self::NOW, 'fixture' );
		$this->request( $scan, 'screening', 'grouped', [], false );
		$this->request( $scan, 'screening', 'private-state', [ null, null ], true );
		$stage = ( new ScanReport( $this->getDb() ) )->read( self::NOW, 2, false, true )
			['operational']['stages']['screening'];
		$this->assertSame( 2, $stage['requests'] );
		$this->assertSame( 1, $stage['requestOutcomes']['grouped'] );
		$this->assertSame( 1, $stage['requestOutcomes']['other'] );
		$this->assertSame( 2, $stage['requestItems'] );
		$this->assertSame( 1.0, $stage['meanItemsPerRequest'] );
		$this->assertStringNotContainsString( 'private-state', json_encode( $stage, JSON_THROW_ON_ERROR ) );
	}

	public function testLatencySampleIsBoundedAndRecent(): void {
		$scan = ( new ScanStore( $this->getDb() ) )->start( self::NOW, 'fixture' );
		for ( $i = 0; $i < 501; $i++ ) {
			$this->request( $scan, 'screening', 'valid', [ $i === 0 ? 500 : 10 ], true );
		}
		$latency = ( new ScanReport( $this->getDb() ) )->read( self::NOW, 2, false, true )
			['operational']['stages']['screening']['localObservedElapsedSeconds'];
		$this->assertSame( [ 'samples' => 500, 'mean' => 10.0, 'max' => 10, 'limit' => 500 ], $latency );
	}

	public function testFixtureCommandHonorsConfigurationAndOptIn(): void {
		$previous = getenv( 'TQA_SYNTHETIC' );
		try {
			putenv( 'TQA_SYNTHETIC=1' );
			$command = new Report();
			$command->setOption( 'fixture', true );
			$this->assertSame( [ 'mode' => 'off', 'status' => 'disabled' ], $this->runReport( $command ) );
		} finally {
			putenv( $previous === false ? 'TQA_SYNTHETIC' : 'TQA_SYNTHETIC=' . $previous );
		}
	}

	public function testFixtureCommandRequiresSyntheticGate(): void {
		$this->overrideConfigValue( 'TranslationQAMode', 'dry-run' );
		$previous = getenv( 'TQA_SYNTHETIC' );
		try {
			putenv( 'TQA_SYNTHETIC=0' );
			$command = new Report();
			$command->setOption( 'fixture', true );
			$this->assertSame( [ 'mode' => 'fixture', 'status' => 'disabled' ],
				$this->runReport( $command, false ) );
			putenv( 'TQA_SYNTHETIC=1' );
			( new ScanStore( $this->getDb() ) )->start( self::NOW, 'fixture' );
			$command = new Report();
			$command->setOption( 'fixture', true );
			$command->setOption( 'groups', true );
			$result = $this->runReport( $command );
			$this->assertSame( 'fixture', $result['mode'] );
			$this->assertSame( 'ok', $result['status'] );
			$this->assertArrayNotHasKey( 'groups', $result );
			$this->assertSame( [ 'mode' => 'dry-run', 'status' => 'no-run' ], $this->runReport( new Report() ) );
		} finally {
			putenv( $previous === false ? 'TQA_SYNTHETIC' : 'TQA_SYNTHETIC=' . $previous );
		}
	}

	public function testFixtureCommandRejectsInvalidConfiguration(): void {
		$this->overrideConfigValue( 'TranslationQAMode', 'invalid' );
		$command = new Report();
		$command->setOption( 'fixture', true );
		$this->assertSame( [ 'status' => 'invalid-config' ], $this->runReport( $command, false ) );
	}

	private function runReport( Report $command, bool $success = true ): array {
		ConvertibleTimestamp::setFakeTime( self::NOW );
		ob_start();
		try {
			$this->assertSame( $success, $command->execute() );
		} finally {
			$json = ob_get_clean();
		}
		return json_decode( $json, true, flags: JSON_THROW_ON_ERROR );
	}

	private function item( int $scan, string $state, int $due ): int {
		$db = $this->getDb();
		$id = ++$this->sequence;
		$db->newInsertQueryBuilder()->insertInto( 'tqa_item' )->row( [
			'tqi_scan' => $scan, 'tqi_page' => $id, 'tqi_translation_rev' => $id,
			'tqi_source_rev' => $id + 10000, 'tqi_group' => 'private-group',
			'tqi_source_lang' => 'en', 'tqi_target_lang' => 'fi',
			'tqi_edit_timestamp' => $db->timestamp( self::NOW - 1000 ),
			'tqi_state' => $state, 'tqi_state_reason' => 'secret-reason', 'tqi_due' => $db->timestamp( $due ),
		] )->caller( __METHOD__ )->execute();
		return (int)$db->insertId();
	}

	/**
	 * @param int $scan
	 * @param string $stage
	 * @param string $state
	 * @param list<int|null> $decisions Elapsed seconds for each member, or null for no decision.
	 * @param bool $correlated
	 * @param bool $restricted
	 * @param string|null $batch
	 * @param int $age
	 */
	private function request(
		int $scan, string $stage, string $state, array $decisions, bool $correlated,
		bool $restricted = false, ?string $batch = null, int $age = 120
	): void {
		$db = $this->getDb();
		$created = self::NOW - $age;
		$db->newInsertQueryBuilder()->insertInto( 'tqa_request' )->row( [
			'tqr_scan' => $scan, 'tqr_stage' => $stage, 'tqr_model' => 'secret-model',
			'tqr_prompt_version' => 'p1', 'tqr_schema_version' => 's1', 'tqr_state' => $state,
			'tqr_created' => $db->timestamp( $created ),
			'tqr_correlation' => $correlated ? str_pad( dechex( $this->sequence + 1 ), 32, '0', STR_PAD_LEFT ) : null,
			'tqr_restricted' => $restricted ? $db->timestamp( self::NOW - 10 ) : null, 'tqr_batch' => $batch,
		] )->caller( __METHOD__ )->execute();
		$request = (int)$db->insertId();
		foreach ( $decisions as $index => $elapsed ) {
			$item = $this->item( $scan, 'done', self::NOW );
			$db->newInsertQueryBuilder()->insertInto( 'tqa_member' )->row( [
				'tqm_request' => $request, 'tqm_item' => $item, 'tqm_number' => $index + 1,
				'tqm_stage' => $stage, 'tqm_attempt' => 1, 'tqm_ready' => $db->timestamp( $created ),
			] )->caller( __METHOD__ )->execute();
			$member = (int)$db->insertId();
			if ( $elapsed !== null ) {
				$db->newInsertQueryBuilder()->insertInto( 'tqa_decision' )->row( [
					'tqd_member' => $member, 'tqd_verdict' => 'ok', 'tqd_severity' => 'none',
					'tqd_reason' => 'secret-explanation', 'tqd_validation_codes' => '[]',
					'tqd_decided' => $db->timestamp( $created + $elapsed ),
				] )->caller( __METHOD__ )->execute();
			}
		}
	}
}
