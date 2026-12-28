'use strict';

function loadBackTranslation( detail, button ) {
	if ( button.disabled ) {
		return;
	}
	detail.dataset.backtranslationRequested = '1';
	button.disabled = true;
	button.textContent = mw.msg( 'translationqa-back-translate-pending' );
	let status = detail.querySelector( '.mw-translationqa-backtranslation-status' );
	if ( !status ) {
		status = document.createElement( 'span' );
		status.className = 'mw-translationqa-backtranslation-status';
		status.setAttribute( 'role', 'status' );
		button.parentNode.insertBefore( status, button.nextSibling );
	}
	status.textContent = '';
	new mw.Api().postWithToken( 'csrf', {
		action: 'translationqa-backtranslate',
		item: detail.dataset.backtranslationId,
		formatversion: 2
	} ).then( ( data ) => {
		const result = data && data[ 'translationqa-backtranslate' ];
		const translations = result && Array.isArray( result.results ) ? result.results : [];
		if ( !translations.length ) {
			status.textContent = mw.msg( 'translationqa-back-translate-unavailable' );
			return;
		}
		const section = document.createElement( 'section' );
		section.className = 'mw-translationqa-backtranslation';
		const heading = document.createElement( 'h3' );
		heading.textContent = mw.msg( 'translationqa-back-translation-heading' );
		section.appendChild( heading );
		let hasTranslation = false;
		for ( const translation of translations ) {
			if ( typeof translation.service !== 'string' || typeof translation.text !== 'string' ) {
				continue;
			}
			hasTranslation = true;
			const provider = document.createElement( 'p' );
			const label = document.createElement( 'b' );
			label.textContent = translation.service;
			provider.appendChild( label );
			provider.appendChild( document.createTextNode( ': ' ) );
			const text = document.createElement( 'span' );
			text.className = 'mw-translationqa-backtranslation-text';
			text.lang = 'en';
			text.dir = 'ltr';
			text.textContent = translation.text;
			provider.appendChild( text );
			section.appendChild( provider );
		}
		if ( hasTranslation ) {
			button.replaceWith( section );
		} else {
			status.textContent = mw.msg( 'translationqa-back-translate-unavailable' );
		}
	} ).catch( () => {
		status.textContent = mw.msg( 'translationqa-back-translate-unavailable' );
	} ).then( () => {
		button.disabled = false;
		button.textContent = mw.msg( 'translationqa-back-translate' );
	} );
}

$( () => {
	const detail = document.querySelector( '.mw-translationqa-detail[data-backtranslation-id]' );
	const button = detail && detail.querySelector( '[data-backtranslation-button]' );
	if ( detail && button ) {
		button.addEventListener( 'click', () => loadBackTranslation( detail, button ) );
	}
} );
