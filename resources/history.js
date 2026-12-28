'use strict';

const MAX_REVISIONS = 3;

function revisionId( value ) {
	return typeof value === 'string' && /^[1-9]\d*$/.test( value ) ? Number( value ) : null;
}

function formatTimestamp( timestamp ) {
	const date = new Date( timestamp );
	if ( Number.isNaN( date.getTime() ) ) {
		return timestamp;
	}
	try {
		return date.toLocaleString( mw.config.get( 'wgUserLanguage' ), {
			dateStyle: 'short',
			timeStyle: 'short'
		} );
	} catch ( e ) {
		return date.toLocaleString();
	}
}

function appendHistory( container, title, revisions ) {
	const list = document.createElement( 'ol' );
	list.className = 'mw-translationqa-history-list';
	for ( const revision of revisions ) {
		const id = revisionId( String( revision.revid || '' ) );
		if ( id === null || revision.texthidden ) {
			continue;
		}
		const item = document.createElement( 'li' );
		item.className = 'mw-translationqa-history-item';

		const link = document.createElement( 'a' );
		link.href = mw.util.getUrl( title, { oldid: id } );
		link.textContent = mw.msg( 'translationqa-history-revision', id );
		item.appendChild( link );

		const time = document.createElement( 'time' );
		if ( typeof revision.timestamp === 'string' ) {
			time.dateTime = revision.timestamp;
			time.textContent = formatTimestamp( revision.timestamp );
			item.appendChild( document.createTextNode( ' · ' ) );
			item.appendChild( time );
		}

		const author = !revision.userhidden && revision.user;
		const authorNode = document.createElement( 'span' );
		authorNode.className = 'mw-translationqa-history-author';
		authorNode.dir = 'auto';
		if ( author ) {
			const authorLink = document.createElement( 'a' );
			authorLink.href = mw.util.getUrl( 'User:' + author );
			authorLink.textContent = author;
			authorNode.appendChild( authorLink );
		} else {
			authorNode.textContent = mw.msg( 'translationqa-history-author-unavailable' );
		}
		item.appendChild( document.createTextNode( ' · ' ) );
		item.appendChild( authorNode );

		const comment = !revision.commenthidden && revision.comment;
		if ( comment ) {
			const summary = document.createElement( 'span' );
			summary.className = 'mw-translationqa-history-summary';
			summary.dir = 'auto';
			summary.textContent = comment;
			item.appendChild( document.createTextNode( ' — ' ) );
			item.appendChild( summary );
		}
		list.appendChild( item );
	}
	if ( list.childElementCount ) {
		container.appendChild( list );
	}
}

function loadHistory( container ) {
	const reviewedId = Number( container.dataset.revisionId );
	const api = new mw.Api();
	api.get( {
		action: 'query',
		prop: 'revisions',
		pageids: container.dataset.pageId,
		rvstartid: reviewedId,
		rvlimit: MAX_REVISIONS,
		rvprop: 'ids|timestamp|user|comment|flags',
		formatversion: 2
	} ).then( ( data ) => {
		const page = data.query.pages[ 0 ];
		if ( page && page.revisions && page.revisions.length &&
			page.revisions[ 0 ].revid === reviewedId && !page.revisions[ 0 ].texthidden ) {
			appendHistory( container, page.title, page.revisions );
		}
	} );
}

function loadDiff( container, historyContainer ) {
	const fromId = revisionId( historyContainer.dataset.parentId );
	const toId = revisionId( historyContainer.dataset.revisionId );
	if ( fromId === null || toId === null ) {
		return;
	}
	const api = new mw.Api();
	api.get( {
		action: 'compare',
		fromrev: fromId,
		torev: toId,
		prop: 'ids|diff',
		formatversion: 2
	} ).then( ( data ) => {
		const compare = data && data.compare;
		if ( !compare || compare.fromtexthidden || compare.totexthidden ||
			revisionId( String( compare.fromrevid || '' ) ) !== fromId ||
			revisionId( String( compare.torevid || '' ) ) !== toId ||
			typeof compare.body !== 'string' || !compare.body ) {
			return;
		}
		container.setAttribute( 'role', 'region' );
		container.setAttribute( 'aria-label', mw.msg( 'translationqa-history-diff-label' ) );
		const body = document.createElement( 'table' );
		body.className = 'diff mw-translationqa-diff-body';
		// The compare API body is MediaWiki-generated diff markup.
		body.innerHTML = '<colgroup><col class="diff-marker"><col class="diff-content">' +
			'<col class="diff-marker"><col class="diff-content"></colgroup><tbody>' + compare.body + '</tbody>';
		container.appendChild( body );
	} );
}

$( () => {
	document.querySelectorAll( '.mw-translationqa-history' ).forEach( ( historyContainer ) => {
		loadHistory( historyContainer );
		const diffContainer = document.querySelector( '.mw-translationqa-diff' );
		if ( diffContainer ) {
			loadDiff( diffContainer, historyContainer );
		}
	} );
} );
