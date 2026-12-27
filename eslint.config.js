'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );

module.exports = defineConfig( [
	globalIgnores( [ 'vendor/' ] ),
	{ ignores: [ 'resources/**/*.js' ], extends: [ wikimedia( 'server' ) ] },
	{
		files: [ 'resources/**/*.js' ],
		extends: [ wikimedia( 'client', 'jquery', 'mediawiki' ) ]
	}
] );
