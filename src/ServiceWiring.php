<?php

use MediaWiki\Extension\Translate\ConfigNames as TranslateConfigNames;
use MediaWiki\Extension\Translate\Services as TranslateServices;
use MediaWiki\Extension\TranslationQA\Context\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Discovery\TranslationReader;
use MediaWiki\Extension\TranslationQA\Review\BackTranslationService;
use MediaWiki\Extension\TranslationQA\Review\FollowUpService;
use MediaWiki\Extension\TranslationQA\Review\OutdateService;
use MediaWiki\Extension\TranslationQA\Review\ReviewNotificationService;
use MediaWiki\Extension\TranslationQA\Review\ReviewQueue;
use MediaWiki\Extension\TranslationQA\Review\TranslatorEligibility;
use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\Extension\TranslationQA\Storage\ActionStore;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;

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
		$services->getPageStore(),
		$services->getService( 'TranslationQA.Discovery' ),
		$services->getService( 'TranslationQA.Context' ),
		$services->getRevisionLookup(),
		$services->getMainConfig()->get( 'TranslationQAMode' ),
		$services->getService( 'TranslationQA.ActionStore' ),
	),
	'TranslationQA.ActionStore' => static fn ( MediaWikiServices $services ) =>
		new ActionStore( $services->getConnectionProvider()->getPrimaryDatabase() ),
	'TranslationQA.Outdate' => static fn ( MediaWikiServices $services ) => new OutdateService(
		$services->getService( 'TranslationQA.ReviewQueue' ),
		$services->getService( 'TranslationQA.ActionStore' ),
		$services->getPageStore(),
		$services->getRevisionLookup(),
		$services->getWikiPageFactory(),
		$services->getJobQueueGroup(),
		TranslateServices::getInstance()->getRevTagStore(),
		$services->getReadOnlyMode(),
		$services->getActorStore(),
		$services->getConnectionProvider(),
	),
	'TranslationQA.ReviewNotification' => static fn ( MediaWikiServices $services ) => new ReviewNotificationService(
		$services->getNotificationService(),
		ExtensionRegistry::getInstance()->isLoaded( 'Echo' ),
		$services->getService( 'TranslationQA.ReviewQueue' ),
		$services->getService( 'TranslationQA.ActionStore' ),
		$services->getActorStore(),
		$services->getConnectionProvider(),
	),
	'TranslationQA.FollowUp' => static fn ( MediaWikiServices $services ) => new FollowUpService(
		$services->getService( 'TranslationQA.ReviewQueue' ),
		$services->getService( 'TranslationQA.Outdate' ),
		$services->getService( 'TranslationQA.ReviewNotification' ),
		$services->getService( 'TranslationQA.ActionStore' ),
	),
	'TranslationQA.TranslatorEligibility' => static fn ( MediaWikiServices $services ) =>
		new TranslatorEligibility(
			$services->getService( 'TranslationQA.ActionStore' ),
			$services->getService( 'TranslationQA.ReviewQueue' ),
			$services->getPageStore(),
			$services->getRevisionLookup()
		),
	'TranslationQA.BackTranslation' => static fn ( MediaWikiServices $services ) =>
		new BackTranslationService(
			$services->getService( 'TranslationQA.ReviewQueue' ),
			$services->getMainConfig()->get( TranslateConfigNames::TranslationServices )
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
