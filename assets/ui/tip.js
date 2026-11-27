/**
 * Rooster LMS tooltips: a styled bubble (the Rooster One look) instead of the browser's plain title text, on hover
 * and on keyboard focus. Elements with data-rl-tip, and the title of toggles (.rooster-lms-toggle) and of the dock's
 * head buttons; the title moves to data-rl-tip on first use so the browser's own tooltip does not show as well
 * (their aria-label / aria-describedby keep the text for screen readers). One delegated listener, so copies made by
 * other scripts (the player's bar) work too. Escape, scroll and leaving hide it.
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	// RX2: the tooltip's sheet (kit/tip.css) on the first tooltip, unless the page has it (wp-admin's bundle).
	const script = doc.currentScript;
	function sheet() {
		if ( ! script || ! script.src || doc.querySelector( '#rooster-lms-ui-tip-css, #rooster-lms-ui-tip-inline-css, #rooster-lms-admin-bundle-css' ) ) {
			return;
		}
		// tip.min.js takes kit/tip.min.css; another src (a combined file) none, never the script itself (6 Nov 2026).
		const href =
			root.roosterLmsTipCss ||
			script.src.replace( /tip(\.min)?\.js(\?.*)?$/, 'kit/tip$1.css$2' );
		if ( href === script.src ) {
			return;
		}
		const link = doc.createElement( 'link' );
		link.rel = 'stylesheet';
		link.id = 'rooster-lms-ui-tip-css';
		link.href = href;
		doc.head.appendChild( link );
	}
	if ( ! doc || root.roosterLmsTip ) {
		return;
	}
	root.roosterLmsTip = true;
	const SELECTOR =
		'[data-rl-tip], .rooster-lms-toggle[title], .rooster-lms-dock__head [title]';
	let bubble = null;
	let owner = null;

	function target( node ) {
		const el = node && node.closest ? node.closest( SELECTOR ) : null;
		if ( el && el.hasAttribute( 'title' ) ) {
			el.setAttribute( 'data-rl-tip', el.getAttribute( 'title' ) );
			el.removeAttribute( 'title' );
		}
		return el && el.getAttribute( 'data-rl-tip' ) ? el : null;
	}

	function hide() {
		if ( bubble ) {
			bubble.hidden = true;
		}
		owner = null;
	}

	function show( el ) {
		if ( owner === el ) {
			return;
		}
		owner = el;
		if ( ! bubble ) {
			sheet();
			bubble = doc.createElement( 'div' );
			bubble.className = 'rooster-lms-tip';
			bubble.setAttribute( 'role', 'presentation' );
			bubble.setAttribute( 'data-rooster-ui', 'rooster-lms/tip' ); // In the body: its own marker (contract C12).
			doc.body.appendChild( bubble );
		}
		// A pop-over (data-rl-tip-title: the persons' cards, owner 2026-10-19): a title and the text, as text nodes.
		const title = el.getAttribute( 'data-rl-tip-title' );
		bubble.textContent = '';
		bubble.classList.toggle( 'rooster-lms-tip--pop', !! title );
		if ( title ) {
			const strong = doc.createElement( 'strong' );
			strong.className = 'rooster-lms-tip__title';
			strong.textContent = title;
			bubble.appendChild( strong );
			el.getAttribute( 'data-rl-tip' )
				.split( '\n' )
				.forEach( ( line ) => {
					const p = doc.createElement( 'span' );
					p.className = 'rooster-lms-tip__text';
					p.textContent = line;
					bubble.appendChild( p );
				} );
		} else {
			bubble.textContent = el.getAttribute( 'data-rl-tip' );
		}
		bubble.hidden = false;
		bubble.classList.remove( 'is-below' );
		const box = el.getBoundingClientRect();
		const tip = bubble.getBoundingClientRect();
		const width = doc.documentElement.clientWidth;
		let top = box.top - tip.height - 8;
		if ( top < 4 ) {
			top = box.bottom + 8;
			bubble.classList.add( 'is-below' );
		}
		const left = Math.min(
			Math.max( 4, box.left + box.width / 2 - tip.width / 2 ),
			width - tip.width - 4
		);
		bubble.style.top = Math.round( top ) + 'px';
		bubble.style.left = Math.round( left ) + 'px';
		bubble.style.setProperty(
			'--rooster-lms-tip-arrow',
			Math.round( box.left + box.width / 2 - left ) + 'px'
		);
	}

	doc.addEventListener( 'mouseover', ( e ) => {
		const el = target( e.target );
		if ( el ) {
			show( el );
		} else if ( owner && ! owner.contains( e.target ) ) {
			hide();
		}
	} );
	doc.addEventListener( 'focusin', ( e ) => {
		const el = target( e.target );
		if ( el ) {
			show( el );
		}
	} );
	doc.addEventListener( 'focusout', hide );
	doc.addEventListener( 'keydown', ( e ) => {
		if ( 'Escape' === e.key ) {
			hide();
		}
	} );
	root.addEventListener( 'scroll', hide, { passive: true, capture: true } );
} )( window );
