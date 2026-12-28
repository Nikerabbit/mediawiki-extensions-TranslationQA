<?php

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\Translate\WebService\QueryAggregator;
use MediaWiki\Extension\Translate\WebService\TranslationWebService;
use MediaWiki\Permissions\Authority;
use Throwable;

final readonly class BackTranslationService {
	public function __construct( private ReviewQueue $queue, private array $services ) {
	}

	/** @return iterable<TranslationWebService> */
	private function providers(): iterable {
		foreach ( $this->services as $name => $config ) {
			try {
				$service = TranslationWebService::factory( $name, $config );
				if ( $service && $service->getType() === 'mt' ) {
					yield $service;
				}
			} catch ( Throwable ) {
				// A misconfigured service should not disable other providers.
			}
		}
	}

	public function hasConfiguredMachineTranslation(): bool {
		foreach ( $this->providers() as $provider ) {
			return true;
		}
		return false;
	}

	/**
	 * @return list<array{service:string,text:string}>
	 */
	public function translate( Authority $viewer, int $id ): array {
		try {
			$detail = $this->queue->detail( $viewer, $id );
		} catch ( Throwable ) {
			return [];
		}
		if ( $detail === null ) {
			return [];
		}

		$fields = $detail->context->input->fields();
		$language = $fields['language'];
		$translation = $fields['translation'];
		if ( strcasecmp( $language, 'en' ) === 0 || trim( $translation ) === '' ) {
			return [];
		}

		$aggregator = new QueryAggregator();
		$queries = [];
		foreach ( $this->providers() as $service ) {
			try {
				if ( $service->checkTranslationServiceFailure() ||
					!$service->isSupportedLanguagePair( $language, 'en' )
				) {
					continue;
				}
				foreach ( $service->getQueries( $translation, $language, 'en' ) as $query ) {
					$queries[] = [ $service, $aggregator->addQuery( $query ) ];
				}
			} catch ( Throwable ) {
				continue;
			}
		}

		if ( !$queries ) {
			return [];
		}
		try {
			$aggregator->run();
		} catch ( Throwable ) {
			return [];
		}

		$results = [];
		foreach ( $queries as [ $service, $queryId ] ) {
			try {
				$result = $service->getResultData( $aggregator->getResponse( $queryId ) );
				if ( is_string( $result ) && trim( $result ) !== '' ) {
					$results[] = [ 'service' => $service->getName(), 'text' => $result ];
				}
			} catch ( Throwable ) {
				continue;
			}
		}
		return $results;
	}
}
