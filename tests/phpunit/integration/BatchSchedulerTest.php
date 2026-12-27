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
use MediaWiki\Extension\TranslationQA\Scheduling\BatchDispatcher;
use MediaWiki\Extension\TranslationQA\Scheduling\BatchRecovery;
use MediaWiki\Extension\TranslationQA\Scheduling\BatchScheduler;
use MediaWiki\Extension\TranslationQA\Scheduling\GatewayClient;
use MediaWiki\Extension\TranslationQA\Storage\BatchReceipt;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use MediaWiki\Extension\TranslationQA\Storage\ScanStore;
use MediaWiki\Extension\TranslationQA\Tests\Fixtures\Evaluation\FakeModelProvider;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Scheduling\BatchDispatcher
 * @covers \MediaWiki\Extension\TranslationQA\Scheduling\BatchRecovery
 * @covers \MediaWiki\Extension\TranslationQA\Storage\BatchReceipt
 * @covers \MediaWiki\Extension\TranslationQA\Scheduling\BatchScheduler
 * @covers \MediaWiki\Extension\TranslationQA\Storage\RequestStore
 * @group Database
 */
class BatchSchedulerTest extends MediaWikiIntegrationTestCase {
	private const NOW = 1767225900;
	private int $scan;
	private RequestStore $store;
	private RevisionDiscovery $reader;
	private ContextBuilder $builder;
	private array $restricted = [];
	private array $excluded = [];
	private array $text = [];
	private array $docs = [];

	private function queue( int $count, string $mode = 'dry-run' ): BatchScheduler {
		$scans = new ScanStore( $this->getDb() );
		$this->store = new RequestStore( $this->getDb() );
		$this->scan = $scans->start( self::NOW - 300, $mode );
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
		$this->reader = $reader;
		$this->builder = $builder;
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

	private function send( BatchScheduler $scheduler ): string {
		$json = $scheduler->exportScreening( $this->scan, self::NOW, 2, 10 );
		$this->assertNotNull( $json );
		$export = json_decode( $json, true, flags: JSON_THROW_ON_ERROR );
		$this->assertSame( [ 'id', 'body' ], array_keys( $export ) );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/D', $export['id'] );
		$items = json_decode( $export['body']['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR );
		$this->assertSame( [ 1, 2 ], array_column( $items, 'id' ) );
		$this->assertSame( [ 'id', 'sourceLanguage', 'language', 'source', 'translation', 'documentation' ],
			array_keys( $items[0] ) );
		$data = file_get_contents( dirname( __DIR__ ) . '/fixtures/Evaluation/screening.json' );
		return json_encode( [ 'id' => $export['id'], 'response' => json_decode( $data ) ], JSON_THROW_ON_ERROR );
	}

	public function testOnlyDefiniteRefusalsReleaseReservations(): void {
		$scheduler = $this->queue( 4, 'fixture' );
		$answer = (object)[ 'state' => 'budget-blocked' ];
		$attempts = [];
		$send = static function ( array $operation ) use ( &$answer, &$attempts ) {
			if ( $operation['action'] === 'budget' ) {
				return (object)[ 'state' => 'ready' ];
			}
			$attempts[] = array_column( $operation['requests'], 'id' );
			return $answer;
		};
		$dispatcher = new BatchDispatcher( $this->getDb(), $scheduler, $send, static fn () => null );
		$tick = fn () => $dispatcher->tick( $this->scan, self::NOW, 2 );
		$this->assertSame( 'budget-blocked', $tick() );
		$this->assertSame( array_fill( 0, 4, 'ready' ), $this->values( 'tqa_item', 'tqi_state' ) );
		$this->assertSame( [], $this->values( 'tqa_member', 'tqm_id', 'tqm_id' ) );
		$this->assertSame( [], $this->values( 'tqa_request_revision', 'tqrr_request', 'tqrr_request' ) );
		$this->assertSame( [], $this->values( 'tqa_request', 'tqr_id', 'tqr_id' ) );
		$client = new GatewayClient( '/missing-translationqa-fixture/fixture.sock' );
		$answer = $client->exchange( [ 'action' => 'submit' ] );
		$this->assertSame( 'not-sent', $tick() );
		$this->assertSame( [], array_intersect( $attempts[0], $attempts[1] ) );
		$answer = (object)[ 'state' => 'not-sent', 'batch' => 'batch_123' ];
		$this->assertSame( 'inspect', $tick() );
		$receipt = new BatchReceipt( $this->getDb(), $this->scan );
		$this->assertFalse( $receipt->releaseUnsent( $attempts[0] ) );
		$this->assertFalse( $receipt->releaseUnsent( array_reverse( $attempts[2] ) ) );
		$this->assertTrue( $receipt->acknowledge( 'batch_123', $attempts[2] ) );
		$this->assertFalse( $receipt->releaseUnsent( $attempts[2] ) );
		$this->assertSame( 'poll', $receipt->resume()['action'] );
	}

	public function testReconcileOnlyTheInspectedReservation(): void {
		$scheduler = $this->queue( 4, 'fixture' );
		$recovery = new BatchRecovery( $this->getDb() );
		$run = fn ( ...$args ) => $recovery->run( $this->scan, self::NOW, ...$args );
		$this->assertSame( 'idle', $run( 'show' )['status'] );
		$scheduler->reserveScreening( $this->scan, self::NOW, 2, 4 );
		$first = $run( 'show' );
		$this->assertSame( 'inspect', $first['status'] );
		$this->assertSame( 2, $first['requests'] );
		$this->assertSame( 'refused', $run( 'confirmed-unsent' )['status'] );
		$this->assertSame( 'idle', $run( 'confirmed-unsent', $first['token'] )['next'] );
		$reply = $this->send( $scheduler );
		$second = $this->send( $scheduler );
		$ids = [ json_decode( $reply )->id, json_decode( $second )->id ];
		$token = $run( 'show' )['token'];
		$this->assertSame( 'refused', $run( 'confirmed-unsent', $first['token'] )['status'] );
		$this->assertSame( 'refused', $run( 'attach', $token, 'batch_123', array_reverse( $ids ) )['status'] );
		$this->assertSame( 'poll', $run( 'attach', $token, 'batch_123', $ids )['next'] );
		$this->assertSame( 'refused', $run( 'fail-pending', $token )['status'] );
		$this->assertSame( 'valid', $scheduler->importScreening( $this->scan, self::NOW, $reply ) );
		$token = $run( 'show' )['token'];
		$this->assertSame( 'refused', $run( 'confirmed-deleted', $token )['status'] );
		$this->assertSame( 'refused', $run( 'confirmed-unsent', $token )['status'] );
		$this->assertSame( 'cleanup', $run( 'fail-pending', $token )['next'] );
		$this->assertSame( [ 'valid', 'provider-failure' ], $this->values( 'tqa_request', 'tqr_state', 'tqr_id' ) );
		$this->assertCount( 2, $this->values( 'tqa_decision', 'tqd_verdict', 'tqd_member' ) );
		$this->assertSame( 'idle', $run( 'confirmed-deleted', $run( 'show' )['token'] )['next'] );
		$this->assertSame( 'ignored', $scheduler->importScreening( $this->scan, self::NOW, $second ) );
	}

	public function testRecoveryRejectsDryRun(): void {
		$this->queue( 2 );
		$recovery = new BatchRecovery( $this->getDb() );
		$this->assertSame( [ 'status' => 'refused' ], $recovery->run( $this->scan, self::NOW, 'show' ) );
	}

	public function testDispatchLostAcknowledgementStopsSubmission(): void {
		$scheduler = $this->queue( 4, 'fixture' );
		$called = [];
		$send = static function ( array $operation ) use ( &$called ) {
			$called[] = $operation['action'];
			return $operation['action'] === 'budget' ? (object)[ 'state' => 'ready' ] : null;
		};
		$dispatch = new BatchDispatcher( $this->getDb(), $scheduler, $send, static fn () => null );
		$this->assertSame( 'inspect', $dispatch->tick( $this->scan, self::NOW, 2 ) );
		$this->assertSame( 'inspect', $dispatch->tick( $this->scan, self::NOW + 60, 2 ) );
		$this->assertSame( [ 'budget', 'submit' ], $called );
		$this->assertSame( [ 'awaiting', 'awaiting' ], $this->values( 'tqa_request', 'tqr_state', 'tqr_id' ) );
	}

	private function dispatchFixture( int $count, ?\stdClass &$answer, array &$replies ): \Closure {
		$scheduler = $this->queue( $count, 'fixture' );
		$exchange = static function ( array $operation ) use ( &$replies, &$answer ) {
			if ( $operation['action'] === 'submit' ) {
				$path = dirname( __DIR__ ) . '/fixtures/Evaluation/screening.json';
				foreach ( $operation['requests'] as $entry ) {
					$replies[] = (object)[
						'id' => $entry['id'], 'status' => 'response',
						'response' => json_decode( file_get_contents( $path ) ),
					];
				}
				return (object)[ 'state' => 'accepted', 'batch' => 'batch_123' ];
			}
			return $answer;
		};
		return function () use ( $scheduler, $exchange ) {
			$dispatcher = new BatchDispatcher( $this->getDb(), $scheduler, $exchange, static fn () => null );
			return $dispatcher->tick( $this->scan, self::NOW, 2 );
		};
	}

	public function testDispatchRecoversPartialImportBeforeDeletion(): void {
		$answer = null;
		$replies = [];
		$tick = $this->dispatchFixture( 4, $answer, $replies );
		$this->assertSame( 'budget-blocked', $tick() );
		$this->assertSame( [], $this->values( 'tqa_request', 'tqr_state', 'tqr_id' ) );
		$answer = (object)[ 'state' => 'ready' ];
		$this->assertSame( 'accepted', $tick() );
		$this->assertCount( 2, $replies );
		$answer = (object)[ 'state' => 'completed', 'batch' => 'batch_123', 'replies' => array_reverse( $replies ) ];
		$this->assertSame( 'inspect', $tick() );
		$this->assertSame( [], $this->values( 'tqa_decision', 'tqd_verdict', 'tqd_member' ) );
		$answer->replies = $replies;
		$this->excluded[3] = new Exclusion( ExclusionType::UNAVAILABLE, 'read-failed' );
		$this->assertSame( 'retry', $tick() );
		$this->assertCount( 2, $this->values( 'tqa_decision', 'tqd_verdict', 'tqd_member' ) );
		$this->excluded = [];
		$this->assertSame( 'processed', $tick() );
		$this->assertCount( 4, $this->values( 'tqa_decision', 'tqd_verdict', 'tqd_member' ) );
		$answer = null;
		$this->assertSame( 'retry', $tick() );
		$answer = (object)[ 'state' => 'deleted', 'batch' => 'batch_123' ];
		$this->assertSame( 'deleted', $tick() );
		$this->assertSame( 'idle', $tick() );
	}

	/** @dataProvider provideTerminalBatchStates */
	public function testDispatchIsolatesMalformedAndProviderFailures( string $state ): void {
		$answer = (object)[ 'state' => 'ready' ];
		$replies = [];
		$tick = $this->dispatchFixture( 8, $answer, $replies );
		$this->assertSame( 'accepted', $tick() );
		$this->assertCount( 4, $replies );

		$deep = (object)[];
		for ( $i = 0; $i < 12; $i++ ) {
			$deep = (object)[ 'nested' => $deep ];
		}
		$replies[0]->response = $deep;
		$replies[2] = (object)[ 'id' => $replies[2]->id, 'status' => 'provider-failure' ];
		$replies[3] = (object)[ 'id' => $replies[3]->id, 'status' => 'provider-failure', 'extra' => 'ignored' ];
		$answer = (object)[ 'state' => $state, 'batch' => 'batch_123', 'replies' => $replies ];
		foreach ( [
			[ $replies[0], $replies[1], $replies[2] ],
			[ $replies[0], $replies[0], $replies[2], $replies[3] ],
			[ $replies[0], $replies[1], $replies[2], (object)[ 'id' => str_repeat( 'f', 32 ) ] ],
			array_reverse( $replies ),
		] as $untrusted ) {
			$answer->replies = $untrusted;
			$this->assertSame( 'inspect', $tick() );
			$this->assertSame( [ 'awaiting', 'awaiting', 'awaiting', 'awaiting' ],
				$this->values( 'tqa_request', 'tqr_state', 'tqr_id' ) );
			$this->assertSame( [], $this->values( 'tqa_decision', 'tqd_verdict', 'tqd_member' ) );
		}

		$answer->replies = $replies;
		$this->excluded[3] = new Exclusion( ExclusionType::UNAVAILABLE, 'read-failed' );
		$this->assertSame( 'retry', $tick() );
		$this->assertSame( [ 'malformed', 'awaiting', 'awaiting', 'awaiting' ],
			$this->values( 'tqa_request', 'tqr_state', 'tqr_id' ) );
		$this->excluded = [];
		$this->assertSame( 'processed', $tick() );
		$this->assertSame( [ 'malformed', 'valid', 'provider-failure', 'malformed' ],
			$this->values( 'tqa_request', 'tqr_state', 'tqr_id' ) );
		$this->assertSame( [ 'malformed', 'malformed', null, null, 'provider-failure', 'provider-failure',
			'malformed', 'malformed' ], $this->values( 'tqa_item', 'tqi_state_reason' ) );
		$this->assertCount( 2, $this->values( 'tqa_decision', 'tqd_verdict', 'tqd_member' ) );
		$answer = null;
		$this->assertSame( 'retry', $tick() );
		$answer = (object)[ 'state' => 'deleted', 'batch' => 'batch_123' ];
		$this->assertSame( 'deleted', $tick() );
		$this->assertSame( 'idle', $tick() );
	}

	public static function provideTerminalBatchStates(): iterable {
		foreach ( [ 'completed', 'failed', 'expired', 'cancelled' ] as $state ) {
			yield $state => [ $state ];
		}
	}

	/** @dataProvider provideMalformedTransportReplies */
	public function testDispatchConsumesMalformedEnvelopeWithTrustedId( array $fields ): void {
		$answer = (object)[ 'state' => 'ready' ];
		$replies = [];
		$tick = $this->dispatchFixture( 4, $answer, $replies );
		$this->assertSame( 'accepted', $tick() );
		$replies[0] = (object)( [ 'id' => $replies[0]->id ] + $fields );
		$answer = (object)[ 'state' => 'completed', 'batch' => 'batch_123', 'replies' => $replies ];
		$this->assertSame( 'processed', $tick() );
		$this->assertSame( [ 'malformed', 'valid' ], $this->values( 'tqa_request', 'tqr_state', 'tqr_id' ) );
		$this->assertCount( 2, $this->values( 'tqa_decision', 'tqd_verdict', 'tqd_member' ) );
		$answer = (object)[ 'state' => 'deleted', 'batch' => 'batch_123' ];
		$this->assertSame( 'deleted', $tick() );
	}

	public static function provideMalformedTransportReplies(): iterable {
		yield 'explicit malformed' => [ [ 'status' => 'malformed' ] ];
		yield 'missing response' => [ [ 'status' => 'response' ] ];
		yield 'unknown status' => [ [ 'status' => 'unknown' ] ];
		yield 'extra field' => [ [ 'status' => 'provider-failure', 'extra' => true ] ];
		yield 'oversized response' => [ [ 'status' => 'response', 'response' => (object)[
			'value' => str_repeat( 'x', 65400 ),
		] ] ];
	}

	public function testProviderFailureStillRechecksFreshnessAndVisibility(): void {
		$answer = (object)[ 'state' => 'ready' ];
		$replies = [];
		$tick = $this->dispatchFixture( 4, $answer, $replies );
		$this->assertSame( 'accepted', $tick() );
		foreach ( $replies as $i => $reply ) {
			$replies[$i] = (object)[ 'id' => $reply->id, 'status' => 'provider-failure' ];
		}
		$this->docs[1] = 'Changed documentation';
		$this->restricted = [ 43 ];
		$answer = (object)[ 'state' => 'failed', 'batch' => 'batch_123', 'replies' => $replies ];
		$this->assertSame( 'processed', $tick() );
		$this->assertSame( [ 'stale', 'awaiting' ], $this->values( 'tqa_request', 'tqr_state', 'tqr_id' ) );
		$this->assertSame( [ 'superseded', 'superseded', 'restricted', 'restricted' ],
			$this->values( 'tqa_item', 'tqi_state' ) );
		$this->assertSame( [], $this->values( 'tqa_decision', 'tqd_verdict', 'tqd_member' ) );
		$answer = (object)[ 'state' => 'deleted', 'batch' => 'batch_123' ];
		$this->assertSame( 'deleted', $tick() );
	}

	public function testDeferredScreeningAndRestart(): void {
		$reply = $this->send( $this->queue( 2, 'fixture' ) );
		$receipt = new BatchReceipt( $this->getDb(), $this->scan );
		$this->assertSame( 'inspect', $receipt->resume()['action'] );
		$this->assertFalse( $receipt->acknowledge( 'batch_123', [ 'unknown' ] ) );
		$this->assertTrue( $receipt->acknowledge( 'batch_123', [ json_decode( $reply )->id ] ) );
		$receipt = new BatchReceipt( $this->getDb(), $this->scan );
		$this->assertSame( 'poll', $receipt->resume()['action'] );
		$this->assertFalse( $receipt->deleted( 'batch_123' ) );
		$receiver = new BatchScheduler( new RequestStore( $this->getDb() ), $this->reader, $this->builder );
		$this->assertNull( $receiver->exportScreening( $this->scan, self::NOW, 2, 10 ) );
		$this->assertSame( [ 'awaiting', 'awaiting' ], $this->values( 'tqa_item', 'tqi_state' ) );
		foreach ( [ '{', str_repeat( 'x', 65537 ), '{"id":"bad","response":{}}' ] as $invalid ) {
			$this->assertSame( 'invalid-envelope', $receiver->importScreening( $this->scan, self::NOW, $invalid ) );
		}
		$this->assertSame( 'ignored', $receiver->importScreening( $this->scan + 1, self::NOW, $reply ) );
		$this->excluded[1] = new Exclusion( ExclusionType::UNAVAILABLE, 'read-failed' );
		$this->assertSame( 'retry', $receiver->importScreening( $this->scan, self::NOW, $reply ) );
		$this->excluded = [];
		$this->assertSame( 'valid', $receiver->importScreening( $this->scan, self::NOW, $reply ) );
		$this->assertSame( 'ignored', $receiver->importScreening( $this->scan, self::NOW, $reply ) );
		$this->assertSame( 'cleanup', $receipt->resume()['action'] );
		$this->assertTrue( $receipt->deleted( 'batch_123' ) );
		$this->assertSame( 'idle', $receipt->resume()['action'] );
		$this->assertSame( [ 'accepted', 'needs-confirmation' ], $this->values( 'tqa_item', 'tqi_state' ) );
		$this->assertSame( [ 'ok', 'syntax' ], $this->values( 'tqa_decision', 'tqd_verdict', 'tqd_member' ) );
	}

	public function testMalformedAndChangedScreeningBatches(): void {
		$scheduler = $this->queue( 6, 'fixture' );
		$first = $this->send( $scheduler );
		$second = $this->send( $scheduler );
		$third = $this->send( $scheduler );
		$this->docs[3] = 'Changed documentation';
		$this->assertSame( 'stale', $scheduler->importScreening( $this->scan, self::NOW, $second ) );
		$this->restricted = [ 45 ];
		$this->assertSame( 'ignored', $scheduler->importScreening( $this->scan, self::NOW, $third ) );
		$invalid = str_replace( '"id":2', '"id":1', $first );
		$this->assertSame( 'malformed', $scheduler->importScreening( $this->scan, self::NOW, $invalid ) );
		$this->assertSame( 'ignored', $scheduler->importScreening( $this->scan, self::NOW, $first ) );
		$this->assertSame( [], $this->values( 'tqa_decision', 'tqd_reason', 'tqd_member' ) );
		$this->assertSame( [ 'failed', 'failed', 'superseded', 'superseded', 'restricted', 'restricted' ],
			$this->values( 'tqa_item', 'tqi_state' ) );
	}

	public function testDryRunPartialQueueAndSizeBoundary(): void {
		$scheduler = $this->queue( 4 );
		$this->assertNull( $scheduler->exportScreening( $this->scan, self::NOW, 2, 10 ) );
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
