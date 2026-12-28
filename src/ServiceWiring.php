<?php

use MediaWiki\Extension\Translate\Services as TranslateServices;
use MediaWiki\Extension\TranslationQA\Context\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Discovery\TranslationReader;
use MediaWiki\Extension\TranslationQA\Review\ReviewQueue;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\MediaWikiServices;

return [
	'TranslationQA.Settings' => static fn ( MediaWikiServices $services ) =>
		new Settings( $services->getMainConfig() ),
	'TranslationQA.Discovery' => static fn ( MediaWikiServices $services ) => new TranslationReader(
		$services->getConnectionProvider(),
		$services->getPageStore(),
		$services->getRevisionLookup(),
		$services->getUserFactory(),
		TranslateServices::getInstance()->getConfigHelper(),
	),
	'TranslationQA.ReviewQueue' => static fn ( MediaWikiServices $services ) => new ReviewQueue(
		$services->getMainConfig()->get( 'TranslationQAReviewEnabled' ) === true,
		$services->getConnectionProvider(),
		$services->getActorStore(),
		$services->getUserFactory(),
		$services->getService( 'TranslationQA.Discovery' ),
		$services->getService( 'TranslationQA.Context' ),
		$services->getRevisionLookup(),
		$services->getMainConfig()->get( 'TranslationQAMode' ),
	),
	'TranslationQA.Context' => static function ( MediaWikiServices $services ): ContextBuilder {
		$config = $services->getMainConfig();
		return new ContextBuilder(
			$services->getPageStore(),
			$services->getRevisionLookup(),
			$services->getUserFactory(),
			$services->getParserFactory(),
			$config->get( 'TranslateDocumentationLanguageCode' ),
		);
	},
];
