<?php

namespace MediaWiki\Extension\TranslationQA\Scheduling;

use MediaWiki\Extension\TranslationQA\Evaluation\ModelResponse;
use MediaWiki\Extension\TranslationQA\Storage\BatchReceipt;
use MediaWiki\Extension\TranslationQA\Storage\RequestStore;
use Wikimedia\Rdbms\IDatabase;

/** Operator reconciliation under the dispatcher's writer lock. Never contacts the gateway. */
final readonly class BatchRecovery {
	public function __construct( private IDatabase $db, private bool $live = false ) {
	}

	/**
	 * @param int $scan
	 * @param int $now
	 * @param string $action
	 * @param string $expect Snapshot token from a previous inspection
	 * @param string $batch Verified provider batch ID for attachment
	 * @param list<string> $ids Verified remote request IDs in submission order
	 */
	public function run(
		int $scan, int $now, string $action, string $expect = '', string $batch = '', array $ids = []
	): array {
		$store = new RequestStore( $this->db );
		$refused = [ 'status' => 'refused' ];
		if ( !$store->isScan( $scan, $this->live ? 'live' : 'fixture' ) ) {
			return $refused;
		}
		$receipt = new BatchReceipt( $this->db, $scan );
		$current = $receipt->resume();
		$token = hash( 'sha256', json_encode( [ $scan, $current ], JSON_THROW_ON_ERROR ) );
		if ( $action === 'show' ) {
			return [
				'status' => $current['action'], 'requests' => count( $current['ids'] ),
				'token' => $current['ids'] ? $token : null,
			];
		}
		if ( !$current['ids'] || $expect !== $token ||
			( $action !== 'attach' && ( $batch !== '' || $ids ) )
		) {
			return $refused;
		}
		$ok = match ( $action ) {
			'attach' => $receipt->acknowledge( $batch, $ids ),
			'confirmed-unsent' => $receipt->releaseUnsent( $current['ids'] ),
			'confirmed-deleted' => $current['batch'] !== null && $receipt->deleted( $current['batch'] ),
			'fail-pending' => in_array( $current['action'], [ 'inspect', 'poll' ], true ) &&
				$this->failPending( $store, $scan, $current['ids'], $now ),
			default => false,
		};
		return $ok ? [ 'status' => 'resolved', 'next' => $receipt->resume()['action'] ] : $refused;
	}

	/**
	 * @param RequestStore $store
	 * @param int $scan
	 * @param list<string> $ids
	 * @param int $now
	 */
	private function failPending( RequestStore $store, int $scan, array $ids, int $now ): bool {
		// Already imported and restricted members are never returned by awaiting().
		foreach ( $ids as $id ) {
			$rows = $store->awaiting( $scan, $id );
			if ( $rows && !$store->finish( $rows, ModelResponse::providerFailure(), $now ) ) {
				return false;
			}
		}
		return true;
	}
}
