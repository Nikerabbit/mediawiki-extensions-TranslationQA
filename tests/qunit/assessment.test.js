/* global mw, QUnit, document, window */
'use strict';

( function () {
	const init = mw.loader.require( 'ext.translationQA.admin' );

	QUnit.module( 'TranslationQA assessment', QUnit.newMwEnvironment( {
		beforeEach: function () {
			const detail = document.createElement( 'div' );
			detail.dataset.itemId = '42';
			const form = document.createElement( 'form' );
			form.className = 'mw-translationqa-assess';
			form.dataset.assessmentExpected = 'minor';
			const inputs = {};
			function addRadio( name, value, key, checked ) {
				const label = document.createElement( 'label' );
				const input = document.createElement( 'input' );
				input.type = 'radio';
				input.name = name;
				input.dataset[ key ] = value;
				input.value = value;
				input.checked = checked;
				inputs[ value ] = input;
				label.appendChild( input );
				form.appendChild( label );
			}
			for ( const verdict of [ 'correct', 'minor', 'incorrect', 'unsure' ] ) {
				addRadio( 'verdict', verdict, 'assessmentVerdict', verdict === 'minor' );
			}
			for ( const action of [ 'none', 'edit', 'notify', 'outdate' ] ) {
				addRadio( 'followup', action, 'followupChoice', action === 'none' );
			}
			const submit = document.createElement( 'button' );
			submit.dataset.assessmentSubmit = '1';
			const status = document.createElement( 'p' );
			status.className = 'mw-translationqa-assess-status';
			const fallback = document.createElement( 'a' );
			fallback.className = 'mw-translationqa-editor-fallback';
			fallback.hidden = true;
			form.append( submit, status, fallback );
			const navigation = document.createElement( 'div' );
			navigation.className = 'mw-translationqa-detail-navigation';
			const next = document.createElement( 'a' );
			next.rel = 'next';
			next.href = '#next';
			navigation.appendChild( next );
			detail.append( form, navigation );
			document.getElementById( 'qunit-fixture' ).appendChild( detail );
			this.navigate = this.sandbox.spy();
			this.post = this.sandbox.stub( mw.Api.prototype, 'postWithToken' ).callsFake( () => ( {
				then: ( done, fail ) => {
					this.resolve = ( result ) => done( { 'translationqa-assess': result } );
					this.reject = fail;
				}
			} ) );
			this.inputs = inputs;
			this.submit = submit;
			this.fallback = fallback;
			init( detail, this.navigate );
		}
	} ) );

	QUnit.test( 'changing verdict resets actions without advancing', function ( assert ) {
		this.inputs.outdate.click();
		this.inputs.unsure.click();
		assert.true( this.inputs.none.checked );
		assert.true( this.inputs.outdate.disabled );
		assert.false( this.inputs.notify.disabled );
		this.inputs.incorrect.click();
		assert.true( this.inputs.notify.disabled );
		assert.false( this.post.called );
	} );

	QUnit.test( 'assessment alone advances once and uses the original verdict', function ( assert ) {
		this.inputs.correct.click();
		this.submit.click();
		this.submit.click();
		assert.strictEqual( this.post.callCount, 1 );
		assert.strictEqual( this.post.firstCall.args[ 1 ].expected, 'minor' );
		this.resolve( { assessmentSaved: true, success: true } );
		assert.strictEqual( this.navigate.callCount, 1 );
	} );

	QUnit.test( 'preserves selection on failure and blocks replay when pending', function ( assert ) {
		this.inputs.correct.click();
		this.inputs.notify.click();
		this.submit.click();
		this.reject( 'translationqa-assess-unavailable' );
		assert.true( this.inputs.notify.checked );
		this.submit.click();
		this.resolve( { assessmentSaved: true, success: false, status: 'failed' } );
		this.submit.click();
		assert.strictEqual( this.post.lastCall.args[ 1 ].expected, 'correct' );
		this.resolve( { assessmentSaved: true, success: false, status: 'pending' } );
		assert.true( this.submit.disabled );
		assert.false( this.navigate.called );
	} );

	QUnit.test( 'opens the exact editor in a reserved tab before advancing', function ( assert ) {
		const tab = { location: { replace: this.sandbox.spy() } };
		this.sandbox.stub( window, 'open' ).returns( tab );
		this.inputs.edit.click();
		this.submit.click();
		assert.false( tab.location.replace.called );
		this.resolve( { assessmentSaved: true, success: true, status: 'open', editorUrl: '/editor' } );
		assert.true( tab.location.replace.calledWith( '/editor' ) );
		assert.true( this.navigate.calledOnce );
	} );

	QUnit.test( 'lost response blocks replay without advancing', function ( assert ) {
		this.inputs.outdate.click();
		this.submit.click();
		this.reject( 'http' );
		this.submit.click();
		assert.strictEqual( this.post.callCount, 1 );
		assert.false( this.navigate.called );
	} );

	QUnit.test( 'blocked popup offers the saved editor link', function ( assert ) {
		this.sandbox.stub( window, 'open' ).returns( null );
		this.inputs.edit.click();
		this.submit.click();
		assert.true( this.fallback.hidden );
		this.resolve( { assessmentSaved: true, success: true, status: 'open', editorUrl: '/editor' } );
		assert.false( this.fallback.hidden );
		assert.strictEqual( this.fallback.pathname, '/editor' );
		assert.false( this.navigate.called );
	} );
}() );
