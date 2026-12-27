<?php

namespace MediaWiki\Extension\TranslationQA\Context;

/** Aggregate only sizes and diagnostic keys, never parser arguments or content. */
final class DocumentationMetrics {
	private array $sizes = [ 'raw' => [], 'expanded' => [], 'cleaned' => [] ];
	private array $warnings = [];

	public function measure( string $stage, int $bytes ): void {
		$this->sizes[$stage][] = $bytes;
	}

	public function warn( string $key ): void {
		$this->warnings[$key] = ( $this->warnings[$key] ?? 0 ) + 1;
	}

	public function report(): array {
		$bytes = [];
		foreach ( $this->sizes as $stage => $values ) {
			sort( $values );
			$n = count( $values );
			$bytes[$stage] = [
				'count' => $n,
				'p50' => $values[(int)ceil( $n * 0.5 ) - 1] ?? null,
				'p95' => $values[(int)ceil( $n * 0.95 ) - 1] ?? null,
				'max' => $values[$n - 1] ?? null,
			];
		}
		return [
			'bytes' => $bytes, 'warnings' => $this->warnings,
		];
	}
}
