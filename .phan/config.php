<?php

$cfg = require __DIR__ . '/../vendor/mediawiki/mediawiki-phan-config/src/config.php';

$IP = getenv( 'MW_INSTALL_PATH' ) !== false
	? str_replace( '\\', '/', getenv( 'MW_INSTALL_PATH' ) )
	: '../..';

// Dependency extensions are made known to Phan but are not analysed themselves. Without them every
// call into Semantic MediaWiki or Lingo would surface as an undeclared class instead of being
// checked against the actual API.
$dependencyExtensions = [
	$IP . '/extensions/SemanticMediaWiki',
	$IP . '/extensions/Lingo',
	// MediaWiki's test base classes used by the integration tests
	$IP . '/tests/phpunit',
];

$cfg['directory_list'] = array_merge(
	$cfg['directory_list'],
	[ 'src', 'maintenance', 'tests' ],
	$dependencyExtensions
);

$cfg['exclude_analysis_directory_list'] = array_merge(
	$cfg['exclude_analysis_directory_list'],
	[ 'vendor/' ],
	$dependencyExtensions
);

return $cfg;
