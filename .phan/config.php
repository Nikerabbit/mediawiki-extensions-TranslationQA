<?php

declare( strict_types=1 );

$cfg = require __DIR__ . '/../vendor/mediawiki/mediawiki-phan-config/src/config.php';

$cfg['minimum_target_php_version'] = '8.4';
$cfg['directory_list'][] = '../Translate/src';
$cfg['exclude_analysis_directory_list'][] = '../Translate/src';

if ( is_dir( __DIR__ . '/../../Echo/includes' ) ) {
	$cfg['directory_list'][] = '../Echo/includes';
	$cfg['exclude_analysis_directory_list'][] = '../Echo/includes';
}

return $cfg;
