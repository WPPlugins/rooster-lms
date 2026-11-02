/**
 * Rooster LMS: anchors to our meta boxes in the block editor (CL review UX-1). The block editor prints the meta boxes
 * in a hidden container, moves them into its meta box pane after it loads, and (WordPress 6.7+) the pane itself can
 * be collapsed, so the browser's own scroll to "#rooster-lms-…" does nothing there. This script opens the pane, opens
 * the box when it is collapsed, scrolls to the target and focuses it: when the page is opened with such a hash (the
 * "come back to the course / lesson / quiz" redirects), when the hash changes, and when a link to one is clicked
 * inside a box (Manage, "and N more"). In the classic editor the browser already does this, so it does nothing.
 * Vanilla JavaScript over the editor's own packages (wp.data, core/preferences); no build step.
 *
 * window.roosterLmsEditorAnchor.open( boxId, targetId, focusId ) is shared with unit-courses.js.
 *
 * @param {Object} wp The WordPress script globals.
 */
( function ( wp ) {
	'use strict';

	const PREFIX = 'rooster-lms-';
	const TRIES = 40;
	const STEP = 150;

	function blockEditor() {
		return !! (
			wp &&
			wp.data &&
			wp.data.select &&
			wp.data.select( 'core/edit-post' )
		);
	}

	// Opens the meta box pane (a preference since WordPress 6.7).
	function openPane() {
		const preferences =
			wp && wp.data && wp.data.dispatch
				? wp.data.dispatch( 'core/preferences' )
				: null;
		if ( preferences && preferences.set ) {
			preferences.set( 'core/edit-post', 'metaBoxesMainIsOpen', true );
		}
	}

	// Whether the box sits in the editor's meta box pane and the pane is shown.
	function placed( box ) {
		return (
			!! box &&
			!! box.closest( '.edit-post-meta-boxes-area' ) &&
			! box.closest( '[hidden]' )
		);
	}

	function expand( box ) {
		if ( ! box.classList.contains( 'closed' ) ) {
			return;
		}
		const toggle = box.querySelector( '.handlediv' );
		if ( toggle ) {
			toggle.click();
		} else {
			box.classList.remove( 'closed' );
		}
	}

	function heading( box ) {
		return box.querySelector( '.hndle, .postbox-header h2' );
	}

	// Shows the target: the pane open, the box open, the target scrolled into view and the focus field (or the
	// box's heading) focused. Waits for the editor to move the box into its pane (up to TRIES × STEP ms).
	function open( boxId, targetId, focusId, done ) {
		openPane();
		let tries = 0;
		const step = function () {
			const found = document.getElementById( boxId );
			const box =
				found && ! found.classList.contains( 'postbox' )
					? found.closest( '.postbox' ) || found
					: found;
			if ( ! placed( box ) ) {
				tries++;
				if ( tries < TRIES ) {
					window.setTimeout( step, STEP );
				} else if ( done ) {
					done( false );
				}
				return;
			}
			expand( box );
			const target =
				( targetId && document.getElementById( targetId ) ) || box;
			target.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			const field =
				( focusId && document.getElementById( focusId ) ) ||
				heading( box );
			if ( field ) {
				if (
					! field.hasAttribute( 'tabindex' ) &&
					! field.matches( 'a, button, input, select, textarea' )
				) {
					field.setAttribute( 'tabindex', '-1' );
				}
				field.focus( { preventScroll: true } );
			}
			if ( done ) {
				done( true );
			}
		};
		step();
	}

	// The box and target of one of our anchors ("#rooster-lms-…"), or null.
	function resolve( hash ) {
		if ( 'string' !== typeof hash || 0 !== hash.indexOf( '#' + PREFIX ) ) {
			return null;
		}
		const id = decodeURIComponent( hash.slice( 1 ) );
		const target = document.getElementById( id );
		if ( ! target ) {
			// Not printed yet (the editor is still loading): the box is the target itself when it is one.
			return { box: id, target: id };
		}
		const box = target.classList.contains( 'postbox' )
			? target
			: target.closest( '.postbox' );
		return box ? { box: box.id, target: id } : null;
	}

	function openHash( hash, done ) {
		const where = resolve( hash );
		if ( ! where ) {
			return false;
		}
		open( where.box, where.target, '', done );
		return true;
	}

	window.roosterLmsEditorAnchor = { open, openHash, resolve };

	if ( ! blockEditor() ) {
		return;
	}

	function start() {
		openHash( window.location.hash );
		window.addEventListener( 'hashchange', function () {
			openHash( window.location.hash );
		} );
		document.addEventListener( 'click', function ( event ) {
			const link =
				event.target && event.target.closest
					? event.target.closest( 'a[href^="#' + PREFIX + '"]' )
					: null;
			if ( ! link || ! link.closest( '.postbox' ) ) {
				return;
			}
			const where = resolve( link.getAttribute( 'href' ) );
			if ( ! where || ! document.getElementById( where.target ) ) {
				return;
			}
			event.preventDefault();
			open( where.box, where.target, '' );
		} );
	}

	if ( wp.domReady ) {
		wp.domReady( start );
	} else {
		start();
	}
} )( window.wp );
