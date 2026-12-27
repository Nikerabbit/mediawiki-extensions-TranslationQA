<?php

use MediaWiki\Extension\TranslationQA\Settings;
use MediaWiki\MediaWikiServices;

return [
	'TranslationQA.Settings' => static fn ( MediaWikiServices $services ) =>
		new Settings( $services->getMainConfig() ),
];
