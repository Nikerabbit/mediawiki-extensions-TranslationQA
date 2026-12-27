<?php

declare( strict_types=1 );

$cfg = require __DIR__ . '/../vendor/mediawiki/mediawiki-phan-config/src/config.php';

$cfg['minimum_target_php_version'] = '8.4';
$cfg['directory_list'][] = '../Translate/src';
$cfg['exclude_analysis_directory_list'][] = '../Translate/src';

return $cfg;
