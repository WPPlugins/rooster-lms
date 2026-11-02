/**
 * Rooster LMS: the block editor inside the Designer's frame (CB-4, design/COURSE-BUILDER-PLAN.md §5.2; PHP
 * CourseBuilder\ContentFrame, loaded only with the frame flag for a user who may edit the post). It removes the
 * document panels that duplicate the Designer and the "Edit with Designer" panel, tells the Designer (the parent
 * window, same origin only) the editor's save state — ready, dirty, saving, saved, error — and saves when the
 * Designer asks (Save, or Save and close). Vanilla JavaScript over the editor's own packages; no build step.
 *
 * Messages to the parent: { source: 'rooster-lms-content-frame', type: 'ready' | 'status', postId, state?, reason? }.
 * Messages from the parent: { source: 'rooster-lms-designer', type: 'save', postId }.
 *
 * @param {Object} wp  The WordPress script globals.
 * @param {Object} cfg window.roosterLmsContentFrame ({postId, source, panels, plugins}).
 */
( function ( wp, cfg ) {
	'use strict';

	if ( ! wp || ! wp.data || ! cfg || ! cfg.postId ) {
		return;
	}
	const ORIGIN = window.location.origin;
	const PARENT =
		window.parent && window.parent !== window ? window.parent : null;
	let last = '';
	let wasSaving = false;

	function send( type, extra ) {
		if ( ! PARENT ) {
			return;
		}
		const message = { source: cfg.source, type, postId: cfg.postId };
		Object.keys( extra || {} ).forEach( function ( key ) {
			message[ key ] = extra[ key ];
		} );
		PARENT.postMessage( message, ORIGIN );
	}

	function editor() {
		return wp.data.select( 'core/editor' );
	}

	// The last error notice of a failed save (the editor's own words), else ''.
	function failure() {
		const notices = wp.data.select( 'core/notices' );
		const list = notices ? notices.getNotices() : [];
		for ( let i = list.length - 1; i >= 0; i-- ) {
			if ( 'error' === list[ i ].status && list[ i ].content ) {
				return String( list[ i ].content );
			}
		}
		return '';
	}

	function state() {
		const s = editor();
		if (
			! s ||
			! s.getCurrentPostId ||
			s.getCurrentPostId() !== cfg.postId
		) {
			return '';
		}
		const saving = s.isSavingPost() && ! s.isAutosavingPost();
		if ( saving ) {
			wasSaving = true;
			return 'saving';
		}
		if ( wasSaving ) {
			wasSaving = false;
			if ( s.didPostSaveRequestFail() ) {
				return 'error';
			}
			return s.isEditedPostDirty() ? 'dirty' : 'saved';
		}
		if ( s.isEditedPostDirty() ) {
			return 'dirty';
		}
		return 'saved' === last || 'error' === last ? last : 'clean';
	}

	wp.data.subscribe( function () {
		const now = state();
		if ( '' === now || now === last ) {
			return;
		}
		last = now;
		send( 'status', {
			state: now,
			reason: 'error' === now ? failure() : '',
		} );
	} );

	window.addEventListener( 'message', function ( event ) {
		const data = event.data || {};
		if (
			event.origin !== ORIGIN ||
			event.source !== PARENT ||
			'rooster-lms-designer' !== data.source ||
			data.postId !== cfg.postId
		) {
			return;
		}
		if ( 'save' === data.type ) {
			const s = editor();
			if ( s && s.isEditedPostDirty() && ! s.isSavingPost() ) {
				wp.data.dispatch( 'core/editor' ).savePost();
			} else {
				send( 'status', { state: 'saved', reason: '' } );
			}
		}
	} );

	// The welcome guide would cover the body in the frame: off for this page only (the defaults, not the user's
	// stored preference; nothing is written).
	function noWelcomeGuide() {
		const preferences = wp.data.dispatch( 'core/preferences' );
		if ( preferences && preferences.setDefaults ) {
			preferences.setDefaults( 'core/edit-post', {
				welcomeGuide: false,
			} );
		}
	}
	noWelcomeGuide();

	wp.domReady( function () {
		noWelcomeGuide();
		const dispatch = wp.data.dispatch( 'core/editor' );
		( cfg.panels || [] ).forEach( function ( panel ) {
			if ( dispatch && dispatch.removeEditorPanel ) {
				dispatch.removeEditorPanel( panel );
			}
		} );
		( cfg.plugins || [] ).forEach( function ( name ) {
			if (
				wp.plugins &&
				wp.plugins.getPlugin &&
				wp.plugins.getPlugin( name )
			) {
				wp.plugins.unregisterPlugin( name );
			}
		} );
		send( 'ready', {} );
	} );
} )( window.wp, window.roosterLmsContentFrame );
