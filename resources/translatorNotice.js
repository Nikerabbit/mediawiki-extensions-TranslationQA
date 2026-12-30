'use strict';

( function () {
	const noticeClass = 'mw-translationqa-finding';
	const stateKey = 'translationQA';
	const categoryMessages = {
		meaning: 'translationqa-translator-category-meaning',
		omission: 'translationqa-translator-category-omission',
		syntax: 'translationqa-translator-category-syntax',
		untranslated: 'translationqa-translator-category-untranslated',
		language: 'translationqa-translator-category-language',
		nonsense: 'translationqa-translator-category-nonsense',
		other: 'translationqa-translator-category-other'
	};
	let activeEditor = null;

	function removeNotice( editor ) {
		editor.$editor.find( '.' + noticeClass ).remove();
	}

	function invalidate( editor, state ) {
		state.generation++;
		state.open = false;
		state.identity = null;
		state.requestStarted = false;
		removeNotice( editor );
	}

	function getState( editor ) {
		if ( editor[ stateKey ] ) {
			return editor[ stateKey ];
		}

		const state = {
			generation: 0,
			identity: null,
			open: false,
			requestStarted: false
		};
		editor[ stateKey ] = state;
		if ( typeof MutationObserver === 'function' && editor.$editTrigger[ 0 ] ) {
			state.observer = new MutationObserver( () => {
				if ( !editor.$editTrigger[ 0 ].classList.contains( 'open' ) ) {
					invalidate( editor, state );
				}
			} );
			state.observer.observe( editor.$editTrigger[ 0 ], {
				attributes: true,
				attributeFilter: [ 'class' ]
			} );
		}
		return state;
	}

	function getIdentity( editor ) {
		const title = editor.message && editor.message.title;
		const revision = editor.message && editor.message.properties &&
			Number( editor.message.properties.revision );
		if ( typeof title !== 'string' || !title || !Number.isSafeInteger( revision ) || revision < 1 ) {
			return null;
		}
		return {
			title: title,
			revision: revision,
			key: title + ':' + revision
		};
	}

	function addFindingNotice( editor, finding ) {
		const categoryMessage = categoryMessages[ finding.category ];
		if ( !categoryMessage || typeof finding.explanation !== 'string' ||
			!finding.explanation.trim() ) {
			return;
		}

		removeNotice( editor );
		// Keep Translate's own validation messages and expansion controls independent.
		$( '<div>' ).addClass( noticeClass ).attr( 'role', 'status' ).append(
			$( '<strong>' ).text( mw.msg( 'translationqa-translator-ai-label' ) ),
			$( '<span>' ).attr( 'dir', 'auto' )
				.text( mw.msg( 'translationqa-translator-issue', mw.msg( categoryMessage ), finding.explanation ) )
		).insertAfter( editor.$editor.find( '.tux-notice' ).first() );
	}

	function loadFinding( editor ) {
		const state = getState( editor );
		const identity = getIdentity( editor );
		state.open = true;
		if ( !identity ) {
			invalidate( editor, state );
			state.open = true;
			return;
		}
		if ( state.requestStarted && state.identity && state.identity.key === identity.key ) {
			return;
		}

		if ( activeEditor && activeEditor !== editor && activeEditor[ stateKey ] ) {
			invalidate( activeEditor, activeEditor[ stateKey ] );
		}
		activeEditor = editor;
		removeNotice( editor );
		state.identity = identity;
		state.requestStarted = true;
		const generation = ++state.generation;

		new mw.Api().get( {
			action: 'translationqa-translator-finding',
			title: identity.title,
			revision: identity.revision,
			formatversion: 2
		} ).then( ( data ) => {
			if ( !state.open || state.generation !== generation ||
				!state.identity || state.identity.key !== identity.key ||
				!editor.$editTrigger[ 0 ].classList.contains( 'open' ) ||
				( getIdentity( editor ) || {} ).key !== identity.key ) {
				return;
			}
			const finding = data && data[ 'translationqa-translator-finding' ] &&
				data[ 'translationqa-translator-finding' ].finding;
			if ( finding ) {
				addFindingNotice( editor, finding );
			}
		}, () => {
			// A failed lookup must leave the normal editor usable.
		} );
	}

	mw.hook( 'mw.translate.editor.afterEditorShown' ).add( ( $editor ) => {
		const editor = $editor.closest( '.tux-message' ).data( 'translateeditor' );
		if ( editor ) {
			loadFinding( editor );
		}
	} );

	mw.hook( 'mw.translate.editor.afterSubmit' ).add( ( $editor ) => {
		const editor = $editor.closest( '.tux-message' ).data( 'translateeditor' );
		if ( editor && editor[ stateKey ] ) {
			invalidate( editor, editor[ stateKey ] );
		}
	} );
}() );
