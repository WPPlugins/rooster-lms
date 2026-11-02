/**
 * Rooster LMS: redraws the content-link boxes after the block editor saved the meta boxes (CL review UX-2). The block
 * editor saves meta boxes in the background and never reloads them, so the course's Connections box and the
 * certificate template's "Courses using this template" box would keep their old lists, the chosen plan or course
 * would stay selected (and be sent again), a new post would keep "Save … first", and a refused save would say
 * nothing. When a meta box save ends, this script fetches the edit screen again (same origin, the user's own session;
 * the box result argument asks the server for the result of that save), and replaces each box's content with the
 * fresh markup the server printed (escaped there). Vanilla JavaScript over wp.data; no build step.
 *
 * @param {Object} wp       The WordPress script globals.
 * @param {Object} settings {boxes: list of meta box IDs, arg: the box result argument} (ConnectionsModule).
 */
( function ( wp, settings ) {
	'use strict';

	if ( ! wp || ! wp.data || ! settings || ! window.fetch ) {
		return;
	}

	// The edit screen of the post being edited, with the box result argument (post.php even when the editor was
	// opened from post-new.php, which would create another draft).
	function refreshUrl() {
		const url = new URL( window.location.href );
		const editor = wp.data.select( 'core/editor' );
		const id =
			editor && editor.getCurrentPostId ? editor.getCurrentPostId() : 0;
		if ( /post-new\.php$/.test( url.pathname ) ) {
			if ( ! id ) {
				return '';
			}
			url.pathname = url.pathname.replace( /post-new\.php$/, 'post.php' );
			url.search = '';
			url.searchParams.set( 'post', String( id ) );
			url.searchParams.set( 'action', 'edit' );
		}
		url.hash = '';
		url.searchParams.set( settings.arg, '1' );
		return url.toString();
	}

	// Replaces the content of each box that is on this screen with the same box of the fetched page.
	function apply( html ) {
		const doc = new window.DOMParser().parseFromString( html, 'text/html' );
		( settings.boxes || [] ).forEach( function ( id ) {
			const here = document.querySelector( '#' + id + ' > .inside' );
			const fresh = doc.querySelector( '#' + id + ' > .inside' );
			if ( here && fresh ) {
				here.innerHTML = fresh.innerHTML;
			}
		} );
	}

	function refresh() {
		const present = ( settings.boxes || [] ).some( function ( id ) {
			return !! document.getElementById( id );
		} );
		const url = present ? refreshUrl() : '';
		if ( '' === url ) {
			return Promise.resolve( false );
		}
		return window
			.fetch( url, { credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.ok ? response.text() : '';
			} )
			.then( function ( html ) {
				if ( '' !== html ) {
					apply( html );
				}
				return '' !== html;
			} )
			.catch( function () {
				return false;
			} );
	}

	window.roosterLmsConnections = Object.assign(
		window.roosterLmsConnections || {},
		{
			refresh,
			apply,
			refreshUrl,
		}
	);

	let wasSaving = false;
	wp.data.subscribe( function () {
		const editPost = wp.data.select( 'core/edit-post' );
		const saving = !! (
			editPost &&
			editPost.isSavingMetaBoxes &&
			editPost.isSavingMetaBoxes()
		);
		if ( wasSaving && ! saving ) {
			refresh();
		}
		wasSaving = saving;
	} );
} )( window.wp, window.roosterLmsConnections );
