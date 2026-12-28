'use strict';

function initAssessment() {
	const detail = document.querySelector( '.mw-translationqa-detail[data-item-id]' );
	const controls = detail && detail.querySelector( '.mw-translationqa-assess' );
	const navigation = detail && detail.querySelector( '.mw-translationqa-detail-navigation' );
	if ( !controls || !navigation ) {
		return;
	}

	const buttons = Array.from( controls.querySelectorAll( '[data-assessment-verdict]' ) );
	const status = controls.querySelector( '.mw-translationqa-assess-status' );
	let elapsed = 0;
	let started = null;
	let available = !!( window.performance && typeof window.performance.now === 'function' &&
		typeof document.visibilityState === 'string' );
	let active = true;
	let submitting = false;

	function now() {
		try {
			const value = window.performance.now();
			if ( Number.isFinite( value ) ) {
				return value;
			}
		} catch ( e ) {
			// Timing is optional.
		}
		available = false;
		return null;
	}

	function stopTimer() {
		if ( started !== null && available ) {
			const end = now();
			if ( end !== null && end >= started ) {
				elapsed += end - started;
			} else {
				available = false;
			}
		}
		started = null;
	}

	function startTimer() {
		if ( available && started === null && active && !submitting &&
			document.visibilityState === 'visible' ) {
			started = now();
		}
	}

	function setSubmitting( value ) {
		submitting = value;
		controls.setAttribute( 'aria-busy', value ? 'true' : 'false' );
		buttons.forEach( ( button ) => {
			button.disabled = value;
		} );
	}

	function failed( button ) {
		setSubmitting( false );
		status.textContent = mw.msg( 'translationqa-assess-unavailable' );
		startTimer();
		button.focus();
	}

	buttons.forEach( ( button ) => {
		button.addEventListener( 'click', () => {
			if ( submitting ) {
				return;
			}
			const target = navigation.querySelector( 'a[rel~="next"]' ) ||
				navigation.querySelector( 'a' );
			if ( !target ) {
				status.textContent = mw.msg( 'translationqa-assess-unavailable' );
				return;
			}
			stopTimer();
			setSubmitting( true );
			status.textContent = '';
			const params = {
				action: 'translationqa-assess',
				item: detail.dataset.itemId,
				verdict: button.dataset.assessmentVerdict,
				backtranslated: detail.dataset.backtranslationRequested === '1' ? '1' : '0',
				formatversion: 2
			};
			if ( available ) {
				params.seconds = Math.min( Math.floor( elapsed / 1000 ), 2147483647 );
			}
			new mw.Api().postWithToken( 'csrf', params ).then( ( data ) => {
				const result = data && data[ 'translationqa-assess' ];
				if ( !result || result.success !== true ) {
					failed( button );
					return;
				}
				window.location.replace( target.href );
			}, () => failed( button ) );
		} );
	} );
	document.addEventListener( 'visibilitychange', () => {
		if ( document.visibilityState === 'visible' ) {
			startTimer();
		} else {
			stopTimer();
		}
	} );
	window.addEventListener( 'pagehide', () => {
		stopTimer();
		active = false;
	} );
	window.addEventListener( 'pageshow', () => {
		active = true;
		startTimer();
	} );
	setSubmitting( false );
	startTimer();
}

$( initAssessment );
