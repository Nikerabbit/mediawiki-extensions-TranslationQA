'use strict';

function initAssessment( detail, navigate ) {
	const form = detail && detail.querySelector( '.mw-translationqa-assess' );
	if ( !form ) {
		return;
	}
	const navigation = detail.querySelector( '.mw-translationqa-detail-navigation' );
	const verdicts = Array.from( form.querySelectorAll( '[data-assessment-verdict]' ) );
	const followups = Array.from( form.querySelectorAll( '[data-followup-choice]' ) );
	const submit = form.querySelector( '[data-assessment-submit]' );
	const status = form.querySelector( '.mw-translationqa-assess-status' );
	const editorLink = form.querySelector( '.mw-translationqa-editor-fallback' );
	let elapsed = 0;
	let started = null;
	let available = !!( window.performance && typeof window.performance.now === 'function' &&
		typeof document.visibilityState === 'string' );
	let active = true;
	let submitting = false;
	let blocked = false;
	let editorWindow = null;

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
		if ( available && started === null && active && !submitting && !blocked &&
			document.visibilityState === 'visible' ) {
			started = now();
		}
	}

	function selected( selector ) {
		return form.querySelector( selector + ':checked' );
	}

	function updateControls() {
		const verdict = selected( '[data-assessment-verdict]' );
		const value = verdict && verdict.value;
		const disabled = submitting || blocked;
		form.setAttribute( 'aria-busy', submitting ? 'true' : 'false' );
		verdicts.forEach( ( input ) => {
			input.disabled = disabled;
			input.closest( 'label' ).classList.toggle( 'is-selected', input.checked );
		} );
		followups.forEach( ( choice ) => {
			const allowed = choice.value === 'none' || ( value !== 'incorrect' &&
				( value !== 'unsure' || choice.value === 'notify' ) );
			choice.disabled = disabled || !value || !allowed;
			choice.closest( 'label' ).hidden = !allowed;
		} );
		const action = selected( '[data-followup-choice]' );
		submit.disabled = disabled || !value;
		const labels = {
			none: 'translationqa-assess-submit',
			edit: 'translationqa-assess-edit',
			notify: 'translationqa-assess-notify',
			outdate: 'translationqa-assess-outdate'
		};
		submit.textContent = mw.msg( labels[ action ? action.value : 'none' ] );
	}

	function failBeforeSave( uncertain ) {
		if ( editorWindow && !editorWindow.closed ) {
			editorWindow.close();
		}
		editorWindow = null;
		submitting = false;
		blocked = uncertain;
		updateControls();
		status.textContent = mw.msg( uncertain ? 'translationqa-assess-unknown' : 'translationqa-assess-unavailable' );
		startTimer();
	}

	function reserveEditorTab() {
		if ( typeof window.open !== 'function' ) {
			return null;
		}
		try {
			return window.open( '', '_blank' );
		} catch ( e ) {
			return null;
		}
	}

	function markSavedVerdict( value ) {
		if ( form.dataset.assessmentExpected !== value ) {
			form.dataset.assessmentExpected = value;
			Array.from( form.querySelectorAll(
				'.mw-translationqa-assess-previous, .mw-translationqa-assess-previous-time'
			) )
				.forEach( ( element ) => element.remove() );
			const previous = document.createElement( 'span' );
			previous.className = 'mw-translationqa-assess-previous';
			previous.textContent = mw.msg( 'translationqa-assess-previous' );
			selected( '[data-assessment-verdict]' ).closest( 'label' ).appendChild( previous );
		}
	}

	function advance() {
		const target = navigation && ( navigation.querySelector( 'a[rel~="next"]' ) ||
			navigation.querySelector( 'a' ) );
		if ( target ) {
			navigate( target.href );
			return true;
		}
		return false;
	}

	function saveResult( result, verdict ) {
		if ( !result || result.assessmentSaved !== true ) {
			failBeforeSave( true );
			return;
		}
		markSavedVerdict( verdict );
		submitting = false;
		status.classList.toggle( 'is-success', result.success === true );
		if ( result.success === true ) {
			if ( result.status === 'open' ) {
				if ( editorWindow && !editorWindow.closed ) {
					editorWindow.location.replace( result.editorUrl );
					editorWindow = null;
				} else {
					editorLink.href = result.editorUrl;
					editorLink.hidden = false;
					status.textContent = mw.msg( 'translationqa-assess-status-open' );
					updateControls();
					editorLink.focus();
					return;
				}
			}
			if ( !advance() ) {
				status.textContent = mw.msg( 'translationqa-assess-saved' );
			}
			blocked = true;
		} else {
			blocked = ![ 'failed', 'skipped', 'unavailable' ].includes( result.status );
			const messages = {
				pending: 'translationqa-assess-status-pending',
				uncertain: 'translationqa-assess-status-uncertain',
				claimed: 'translationqa-assess-status-claimed',
				failed: 'translationqa-assess-status-failed',
				skipped: 'translationqa-assess-status-skipped',
				unavailable: 'translationqa-assess-status-unavailable'
			};
			const message = messages[ result.status ] || messages.uncertain;
			status.textContent = mw.msg( 'translationqa-assess-saved' ) + ' ' + mw.msg( message );
		}
		updateControls();
		startTimer();
	}

	function submitAssessment( event ) {
		event.preventDefault();
		if ( submitting || blocked ) {
			return;
		}
		const verdict = selected( '[data-assessment-verdict]' );
		const action = ( selected( '[data-followup-choice]' ) || { value: 'none' } ).value;
		if ( !verdict ) {
			status.textContent = mw.msg( 'translationqa-assess-unavailable' );
			return;
		}
		stopTimer();
		if ( action === 'edit' ) {
			editorWindow = reserveEditorTab();
			if ( editorWindow ) {
				editorWindow.opener = null;
			}
		}
		submitting = true;
		updateControls();
		status.classList.remove( 'is-success' );
		status.textContent = '';
		const params = {
			action: 'translationqa-assess',
			item: detail.dataset.itemId,
			verdict: verdict.value,
			followup: action,
			expected: form.dataset.assessmentExpected || 'none',
			backtranslated: detail.dataset.backtranslationRequested === '1' ? '1' : '0',
			formatversion: 2
		};
		if ( available ) {
			params.seconds = Math.min( Math.floor( elapsed / 1000 ), 2147483647 );
		}
		new mw.Api().postWithToken( 'csrf', params ).then( ( data ) => {
			saveResult( data && data[ 'translationqa-assess' ], verdict.value );
		}, ( code ) => failBeforeSave( code === 'http' ) );
	}

	followups.forEach( ( input ) => input.addEventListener( 'change', updateControls ) );
	verdicts.forEach( ( input ) => {
		input.addEventListener( 'change', () => {
			const none = form.querySelector( '[data-followup-choice="none"]' );
			if ( none ) {
				none.checked = true;
			}
			status.classList.remove( 'is-success' );
			status.textContent = '';
			if ( editorLink ) {
				editorLink.hidden = true;
			}
			updateControls();
		} );
	} );
	form.addEventListener( 'submit', submitAssessment );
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
	updateControls();
	startTimer();
}

$( () => initAssessment(
	document.querySelector( '.mw-translationqa-detail[data-item-id]' ),
	( href ) => window.location.replace( href )
) );

module.exports = initAssessment;
