/*!
 * Tests for the TranslationQA translator notice.
 *
 * @license GPL-2.0-or-later
 */

/* global QUnit, mw, $ */
'use strict';

( function () {
	QUnit.module( 'ext.translationQA.translatorNotice', QUnit.newMwEnvironment( {
		beforeEach: function () {
			this.deferreds = [];
			const deferreds = this.deferreds;
			this.get = this.sandbox.stub( mw.Api.prototype, 'get' ).callsFake( () => {
				const deferred = {};
				const promise = {
					then( resolve ) {
						deferred.resolve = resolve;
					}
				};
				deferreds.push( deferred );
				return promise;
			} );
		}
	} ) );

	function makeEditor( revision ) {
		const $trigger = $( '<div>' ).addClass( 'tux-message open' ).appendTo( '#qunit-fixture' );
		const editor = Object.create( mw.translate.editor );
		editor.message = {
			title: 'MediaWiki:Synthetic/fi',
			properties: revision === null ? {} : { revision }
		};
		editor.$editTrigger = $trigger;
		editor.$editor = $( '<div>' )
			.addClass( 'tux-message-editor' )
			.append(
				$( '<div>' ).addClass( 'tux-notice' ),
				$( '<button>' ).addClass( 'tux-more-notices hide' ),
				$( '<textarea>' ).addClass( 'tux-textarea-translation' )
			)
			.appendTo( $trigger );
		editor.showMoreNotices = function () {
			this.$editor.find( '.tux-notice-message' ).removeClass( 'hide' );
		};
		$trigger.data( 'translateeditor', editor );
		return editor;
	}

	function show( editor ) {
		mw.hook( 'mw.translate.editor.afterEditorShown' ).fire( editor.$editor );
	}

	function noticeText( editor ) {
		return editor.$editor.find( '.mw-translationqa-finding' ).text();
	}

	QUnit.test( 'does not request without a valid displayed revision', function ( assert ) {
		const editor = makeEditor( null );
		show( editor );
		assert.notOk( this.get.called, 'No lookup is made without revision identity' );
		assert.strictEqual( noticeText( editor ), '', 'No notice is displayed' );
	} );

	QUnit.test( 'ignores absent, unauthorized, and malformed findings', function ( assert ) {
		const responses = [
			{ 'translationqa-translator-finding': { finding: null } },
			{ 'translationqa-translator-finding': { finding: { category: 'meaning' } } },
			{ 'translationqa-translator-finding': { finding: { category: 'unknown', explanation: 'hidden' } } }
		];
		responses.forEach( ( response, index ) => {
			const editor = makeEditor( 10 + index );
			show( editor );
			this.deferreds[ index ].resolve( response );
			assert.strictEqual( noticeText( editor ), '', 'Invalid lookup result stays hidden' );
		} );
		assert.strictEqual( this.get.callCount, 3, 'Each synthetic editor gets one lookup' );
	} );

	QUnit.test( 'does not repeat a lookup and ignores an out-of-order response', function ( assert ) {
		const editor = makeEditor( 10 );
		show( editor );
		show( editor );
		assert.strictEqual( this.get.callCount, 1, 'Repeated open events do not duplicate the request' );

		editor.message.properties.revision = 11;
		show( editor );
		assert.strictEqual( this.get.callCount, 2, 'A changed revision starts a new lookup' );

		this.deferreds[ 1 ].resolve( {
			'translationqa-translator-finding': {
				finding: { category: 'meaning', explanation: 'Current synthetic explanation' }
			}
		} );
		this.deferreds[ 0 ].resolve( {
			'translationqa-translator-finding': {
				finding: { category: 'syntax', explanation: 'Stale synthetic explanation' }
			}
		} );
		assert.true( noticeText( editor ).includes( 'Current synthetic explanation' ),
			'The current response is shown' );
		assert.notOk( noticeText( editor ).includes( 'Stale synthetic explanation' ),
			'The stale response is ignored' );
	} );

	QUnit.test( 'keeps validation notices first and visible', function ( assert ) {
		const editor = makeEditor( 25 );
		const $validation = editor.addNotice( 'Blocking validation error', 'error' );
		show( editor );
		this.deferreds[ 0 ].resolve( {
			'translationqa-translator-finding': {
				finding: { category: 'meaning', explanation: 'Synthetic explanation' }
			}
		} );

		const $notices = editor.$editor.find( '.tux-notice-message' );
		assert.strictEqual( $notices.first()[ 0 ], $validation[ 0 ], 'Validation notice remains first' );
		assert.notOk( $validation.hasClass( 'hide' ), 'Validation notice remains visible' );
		assert.strictEqual( editor.$editor.find( '.mw-translationqa-finding [dir="auto"]' ).length, 1,
			'Explanation has automatic text direction' );
		assert.true( editor.$editor.find( '.tux-more-notices' ).hasClass( 'hide' ),
			'AI notice leaves Translate controls unchanged' );
	} );

	QUnit.test( 'removes the more notices control when the finding is cleared', function ( assert ) {
		const editor = makeEditor( 26 );
		show( editor );
		this.deferreds[ 0 ].resolve( {
			'translationqa-translator-finding': {
				finding: { category: 'meaning', explanation: 'Synthetic explanation' }
			}
		} );
		mw.hook( 'mw.translate.editor.afterSubmit' ).fire( editor.$editor );
		assert.true( editor.$editor.find( '.tux-more-notices' ).hasClass( 'hide' ),
			'More notices control is hidden when no notices remain' );
	} );

	QUnit.test( 'clears a pending response after the editor closes', function ( assert ) {
		const done = assert.async();
		const editor = makeEditor( 10 );
		show( editor );
		const deferred = this.deferreds[ 0 ];
		editor.$editTrigger.removeClass( 'open' );
		setTimeout( () => {
			deferred.resolve( {
				'translationqa-translator-finding': {
					finding: { category: 'meaning', explanation: 'Closed synthetic explanation' }
				}
			} );
			assert.strictEqual( noticeText( editor ), '', 'A closed editor does not receive a late notice' );
			done();
		}, 0 );
	} );
}() );
