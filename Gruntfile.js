'use strict';

module.exports = function ( grunt ) {
	grunt.loadNpmTasks( 'grunt-eslint' );
	grunt.loadNpmTasks( 'grunt-banana-checker' );

	grunt.initConfig( {
		eslint: {
			all: [ '**/*.{js,json}', '!{vendor,node_modules}/**' ]
		},
		banana: grunt.file.readJSON( 'extension.json' ).MessagesDirs
	} );

	grunt.registerTask( 'test', [ 'eslint', 'banana' ] );
};
