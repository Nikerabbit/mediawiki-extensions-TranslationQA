<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ExclusionType;
use MediaWiki\Extension\TranslationQA\Domain\ModelInput;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\Extension\TranslationQA\Domain\RevisionDiscovery;
use MediaWiki\Extension\TranslationQA\Domain\ScanPage;
use MediaWiki\Extension\TranslationQA\Domain\ScanWindow;
use MediaWiki\Extension\TranslationQA\Domain\Stage;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelRequest;
use MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse;
use MediaWiki\Extension\TranslationQA\Scheduling\BatchScheduler;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWiki\Extension\TranslationQA\Tests\Fixtures\Evaluation\FakeModelProvider;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Scheduling\BatchScheduler
 * @covers \MediaWiki\Extension\TranslationQA\Storage\RequestStore
 * @group Database
 */
class BatchSchedulerTest extends MediaWikiIntegrationTestCase {
	private const NOW = 1767225900;
	private int $scan;
	private RequestStore $store;
	private array $restricted = [];
	private array $excluded = [];
	private array $text = [];
	private array $docs = [];

	private function queue( int $count ): BatchScheduler {
		$scans = new ScanStore( $this->getDb() );
		$this->store = new RequestStore( $this->getDb() );
		$this->scan = $scans->start( self::NOW - 300 );
		$reader = $this->createStub( RevisionDiscovery::class );
		$reader->method( 'scan' )->willReturnCallback( static function ( ScanWindow $window ) use ( $count ) {
			$rows = [];
			for ( $i = 1; $i <= $count; $i++ ) {
				$rows[] = new Candidate( $i, $i + 20, $i + 10, self::NOW - 300, 'test', 'en', 'fi' );
			}
			return new ScanPage( $window, $rows, [], true );
		} );
		$reader->method( 'nonPublicRevisions' )->willReturnCallback(
			fn ( array $ids ) => array_values( array_intersect( $ids, $this->restricted ) )
		);
		$reader->method( 'recheck' )->willReturnCallback(
			fn ( Candidate $candidate ) => $this->excluded[$candidate->pageId] ?? true
		);
		$builder = $this->createStub( ContextBuilder::class );
		$builder->method( 'prepare' )->willReturnCallback( function ( Candidate $candidate ) {
			$id = $candidate->pageId;
			$text = $this->text[$id] ?? 'Test';
			$input = new ModelInput( 'en', 'fi', $text, $text, $this->docs[$id] ?? "Instruction $id" );
			return new PreparedContext( $candidate, $input, $id + 30, [ $id + 40 ] );
		} );
		$scans->advance( $this->scan, $reader, self::NOW, 300, 10 );
		return new BatchScheduler( $this->store, $reader, $builder );
	}

	private function values( string $table, string $field, string $order = 'tqi_id' ): array {
		return $this->getDb()->newSelectQueryBuilder()->select( $field )->from( $table )
			->orderBy( $order )->caller( __METHOD__ )->fetchFieldValues();
	}

	private function fixture( ModelRequest $request ): ModelResponse {
		$name = $request->itemCount() === 2 ? 'screening' : 'confirmation';
		$json = file_get_contents( dirname( __DIR__ ) . "/fixtures/Evaluation/$name.json" );
		if ( $name === 'confirmation' ) {
			$this->assertStringNotContainsString( 'qa-neighbor', $request->body );
			$json = str_replace( '"syntax"', '"meaning"', $json );
		}
		$provider = new FakeModelProvider( [ $request->requestId => $json ] );
		return $provider->evaluate( [ $request ] )[$request->requestId];
	}

	public function testDryRunPartialQueueAndSizeBoundary(): void {
		$scheduler = $this->queue( 4 );
		$this->text[1] = str_repeat( "\x01", 4096 );
		$this->docs[1] = str_repeat( "\x01", 2048 );
		$this->text[2] = str_repeat( "\x01", 3900 );
		$this->text[3] = $this->text[2];
		$result = $scheduler->group( $this->scan, Stage::SCREENING, self::NOW, 4, 10 );
		$this->assertSame( 1, $result['grouped'] );
		$this->assertSame( 3900, $result['bytes']['source'] );
		$this->assertSame( 3900, $result['bytes']['translation'] );
		$this->assertSame( 13, $result['bytes']['documentation'] );
		$this->assertLessThanOrEqual( ModelRequest::MAX_BYTES, $result['bytes']['body'] );
		$this->assertSame( [ 'excluded', 'grouped', 'ready', 'ready' ], $this->values( 'tqa_item', 'tqi_state' ) );
		$this->assertSame( 0, $scheduler->group( $this->scan, Stage::SCREENING, self::NOW + 86400, 4, 10 )['grouped'] );
		$this->assertSame( 2, $scheduler->group( $this->scan, Stage::SCREENING, self::NOW + 86401, 2, 10 )['grouped'] );
		$this->assertSame( [], $this->values( 'tqa_decision', 'tqd_reason', 'tqd_member' ) );
	}

	public function testIndependentConfirmationAndSelectivePurge(): void {
		$scheduler = $this->queue( 4 );
		$this->assertSame( 4, $scheduler->group(
			$this->scan, Stage::SCREENING, self::NOW, 2, 4, $this->fixture( ... )
		)['grouped'] );
		$this->restricted = [ 41 ];
		$this->assertSame( 1, $scheduler->group(
			$this->scan, Stage::CONFIRMATION, self::NOW + 1, 1, 4, $this->fixture( ... )
		)['grouped'] );
		$this->assertSame( [ 'restricted', 'restricted', 'accepted', 'candidate' ],
			$this->values( 'tqa_item', 'tqi_state' ) );
		$this->assertSame( 'category-disagreement', $this->values( 'tqa_item', 'tqi_state_reason' )[3] );
		$this->assertSame( [
			null, null, '', 'The closing </em> tag is unmatched near <qa-neighbor>.',
			'The closing </em> tag is unmatched.',
		], $this->values( 'tqa_decision', 'tqd_reason', 'tqd_member' ) );
		$this->assertSame( 0, $scheduler->group(
			$this->scan, Stage::CONFIRMATION, self::NOW + 32 * 86400, 1, 4, $this->fixture( ... )
		)['grouped'] );
		$this->assertCount( 5, $this->values( 'tqa_decision', 'tqd_reason', 'tqd_member' ) );
	}

	public function testStaleInputAndTransientFailure(): void {
		$scheduler = $this->queue( 2 );
		$this->excluded[1] = new Exclusion( ExclusionType::UNAVAILABLE, 'read-failed' );
		$this->assertSame( 0, $scheduler->group( $this->scan, Stage::SCREENING, self::NOW, 2, 4 )['grouped'] );
		$this->excluded = [];
		$this->assertSame( 0, $scheduler->group( $this->scan, Stage::SCREENING, self::NOW + 299, 2, 4 )['grouped'] );
		$scheduler->group( $this->scan, Stage::SCREENING, self::NOW + 300, 2, 4, $this->fixture( ... ) );
		$this->assertSame( [ null, null ], $this->values( 'tqa_item', 'tqi_state_reason' ) );
		$this->text[1] = 'Updated';
		$this->assertSame( 0, $scheduler->group(
			$this->scan, Stage::CONFIRMATION, self::NOW + 300, 1, 4, $this->fixture( ... )
		)['grouped'] );
		$this->assertSame( [ 'superseded', 'accepted' ], $this->values( 'tqa_item', 'tqi_state' ) );
	}

	public function testEditDuringReceiptAndMalformedResult(): void {
		$scheduler = $this->queue( 2 );
		$scheduler->group( $this->scan, Stage::SCREENING, self::NOW, 2, 4, function ( ModelRequest $request ) {
			$this->excluded[1] = new Exclusion( ExclusionType::STALE, 'edited' );
			return $this->fixture( $request );
		} );
		$this->assertSame( [ 'superseded', 'ready' ], $this->values( 'tqa_item', 'tqi_state' ) );
		$scheduler->group( $this->scan, Stage::SCREENING, self::NOW, 1, 4,
			static fn ( ModelRequest $request ) => ModelResponse::fromJson( $request, '{}' ) );
		$this->assertSame( [ 'superseded', 'failed' ], $this->values( 'tqa_item', 'tqi_state' ) );
		$this->assertSame( [], $this->values( 'tqa_decision', 'tqd_reason', 'tqd_member' ) );
	}

	public function testOversizedReasonAndRestrictionDuringConfirmation(): void {
		$scheduler = $this->queue( 1 );
		$scheduler->group( $this->scan, Stage::SCREENING, self::NOW, 1, 1, static function ( ModelRequest $request ) {
			$json = json_encode( [ 'results' => [ [
				'id' => 1, 'reason' => str_repeat( 'x', 513 ), 'verdict' => 'syntax', 'severity' => 'high',
			] ] ] );
			return ModelResponse::fromJson( $request, $json );
		} );
		$this->assertSame( [ 'needs-confirmation' ], $this->values( 'tqa_item', 'tqi_state' ) );
		$this->assertSame( [ null ], $this->values( 'tqa_decision', 'tqd_reason', 'tqd_member' ) );
		$scheduler->group( $this->scan, Stage::CONFIRMATION, self::NOW, 1, 1, function ( ModelRequest $request ) {
			$this->restricted = [ 41 ];
			return $this->fixture( $request );
		} );
		$this->assertSame( [ 'restricted' ], $this->values( 'tqa_item', 'tqi_state' ) );
		$this->assertSame( [ 'screening' ], $this->values( 'tqa_request', 'tqr_stage', 'tqr_id' ) );
	}
}
