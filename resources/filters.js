'use strict';

const { createMwApp, h, ref } = require( 'vue' );
const { getLookupLanguageSelector } = require( 'mediawiki.languageselector.lookup' );
const { MwUserLookup } = require( '../mwComponents.js' );
const { CdxLookup } = require( '../codex.js' );

function mount( input, app ) {
	const container = document.createElement( 'div' );
	app.config.idPrefix = input.id;
	app.mount( container );
	input.parentNode.replaceWith( container );
}

function groupLookup( input ) {
	const api = new mw.Api();
	const items = ref( [] );
	const searchText = ref( input.value );
	const selected = ref( null );
	const search = mw.util.debounce( () => {
		const query = searchText.value.trim();
		if ( !query || query === selected.value ) {
			return;
		}
		api.get( {
			action: 'translationentitysearch',
			entitytype: 'groups',
			query,
			formatversion: 2
		} ).then( ( data ) => data.translationentitysearch.groups, () => [] ).then( ( groups ) => {
			if ( query === searchText.value.trim() && query !== selected.value ) {
				// Display and submit the group ID even when searching by label.
				items.value = groups.map( ( item ) => ( {
					value: item.group, label: item.group, description: item.label
				} ) );
			}
		} );
	}, 250 );

	return createMwApp( {
		render: () => h( CdxLookup, {
			id: input.id,
			name: input.name,
			clearable: true,
			menuItems: items.value,
			inputValue: searchText.value,
			selected: selected.value,
			'onUpdate:selected': ( id ) => {
				selected.value = id;
			},
			'onUpdate:inputValue': ( text ) => {
				searchText.value = text;
				// Codex treats the first menu update as the completed search.
				if ( !text.trim() ) {
					items.value = [];
				} else {
					search();
				}
			}
		} )
	} );
}

$( () => {
	const filters = document.querySelector( '.mw-translationqa-filters' );
	if ( !filters ) {
		return;
	}
	const fields = filters.elements;
	const language = fields.namedItem( 'language' );
	const translator = fields.namedItem( 'translator' );
	const group = fields.namedItem( 'group' );

	const selector = getLookupLanguageSelector( {
		inputId: language.id,
		selectedLanguage: language.value || null,
		selectableLanguages: mw.language.getData( mw.config.get( 'wgUserLanguage' ), 'languageNames' ),
		onLanguageChange: ( code ) => {
			language.value = code || '';
		}
	} );
	const form = language.form;
	mount( language, selector );
	language.removeAttribute( 'id' );
	language.type = 'hidden';
	form.appendChild( language );

	mount( translator, createMwApp( {
		render: () => h( MwUserLookup, {
			id: translator.id,
			name: translator.name,
			modelValue: translator.value || null,
			clearable: true
		} )
	} ) );
	mount( group, groupLookup( group ) );
} );
