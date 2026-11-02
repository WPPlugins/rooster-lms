/**
 * The side panel (0.46.0; its layouts since 0.67.0, Rooster One's request 46: the LMS's and the theme's dock pattern;
 * includes/Ui.php panel_*()): docked at the start or the end of the main column, floating over the page, or folded
 * away, per user and product (the prefs route's `panel_state`, one panel at a time). The server draws the layout; this
 * script switches it, and places a floating panel: pinned below the admin bar and the chrome's top bar while the page
 * scrolls, moved by its head (a drag, or its grip and the arrow keys), resized from its corner (or Shift and an arrow
 * key on its grip), kept inside the window, folded to its head, put back by Reset. Below 782 px a floating panel sits in
 * the page above the main column (CSS). Out of chrome.js since 0.67.0: loaded where a panel is printed, after chrome.js,
 * whose `roosterAdmin.panels` it fills: open(), close(), dock( on ), docked(), layout( name ).
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	const admin = root.roosterAdmin;
	if ( ! doc || ! admin || root.roosterAdminPanelReady ) {
		return;
	}
	root.roosterAdminPanelReady = true;
	admin.panels = admin.panels || {};
	const MARGIN = 8;
	const STEP = 16;
	const MIN_W = 240;
	const MIN_H = 120;
	const narrow = () => !! ( root.matchMedia && root.matchMedia( '(max-width: 781px)' ).matches );
	const clamp = ( v, lo, hi ) => Math.round( Math.min( Math.max( v, lo ), Math.max( lo, hi ) ) );
	// The lowest top a floating panel is drawn at, now: under a fixed admin bar and the chrome's sticky top bar where
	// they are (at the page's top the top bar sits lower than where it sticks), as a sticky column follows the page.
	const topLimit = () => {
		const bar = doc.getElementById( 'wpadminbar' );
		const sticky = doc.querySelector( '.rooster-admin-stickytop' );
		return Math.max( 0, bar && 'fixed' === root.getComputedStyle( bar ).position ? bar.getBoundingClientRect().bottom : 0, sticky ? sticky.getBoundingClientRect().bottom : 0 ) + MARGIN;
	};
	const num = ( v ) => ( null === v || '' === v || undefined === v || isNaN( Number( v ) ) ? null : Number( v ) ); // none stays none (0.68.15: a saved null read back)
	// Where a docked panel sticks (wide screens): under the admin bar and the chrome's top bar, a gap below.
	const stuckTop = () => {
		const bar = doc.getElementById( 'wpadminbar' );
		const sticky = doc.querySelector( '.rooster-admin-stickytop' );
		return ( bar && 'fixed' === root.getComputedStyle( bar ).position ? bar.offsetHeight : 0 ) + ( sticky ? sticky.offsetHeight : 0 ) + 2 * MARGIN;
	};
	const wide = () => !! ( root.matchMedia && root.matchMedia( '(min-width: 960px)' ).matches );

	function wire( split ) {
		const key = split.getAttribute( 'data-ra-panel' );
		const side = split.querySelector( '[data-ra-panel-side]' );
		if ( ! key || ! side || split.hasAttribute( 'data-ra-panel-ready' ) ) {
			return;
		}
		split.setAttribute( 'data-ra-panel-ready', '' );
		const at = ( split.getAttribute( 'data-ra-panel-at' ) || '' ).split( ',' );
		const state = {
			layout: split.getAttribute( 'data-ra-panel-layout' ) || 'folded',
			last: split.getAttribute( 'data-ra-panel-last' ) || 'right',
			x: num( at[ 0 ] ),
			y: num( at[ 1 ] ),
			w: num( at[ 2 ] ),
			h: num( at[ 3 ] ),
			min: split.classList.contains( 'is-collapsed' ),
		};
		// A state saved as the last page was left that the server had not taken when it drew this one (0.68.15): drawn
		// now, and saved again.
		const back = admin.prefs && admin.prefs.pending ? admin.prefs.pending( 'panel_state', { panel: key } ) : null;
		const restored = !! back && 'object' === typeof back && [ 'left', 'right', 'floating', 'folded' ].includes( back.layout );
		if ( restored ) {
			Object.assign( state, { layout: back.layout, last: [ 'left', 'right', 'floating' ].includes( back.last ) ? back.last : state.last, x: num( back.x ), y: num( back.y ), w: num( back.w ), h: num( back.h ), min: !! back.min } );
		}
		const toggles =Array.from( doc.querySelectorAll( '[data-ra-panel-toggle]' ) ).filter( ( t ) => t.getAttribute( 'data-ra-panel-toggle' ) === key );
		const isSwitch = ( t ) => 'checkbox' === t.type;
		const all = ( sel ) => Array.from( side.querySelectorAll( sel ) );
		const tools = side.querySelector( '[data-ra-panel-layouts]' );
		const head = ( tools && tools.closest( '.rooster-admin-card__head, .rooster-admin-split__bar' ) ) || side;
		const floating = () => 'floating' === state.layout && ! narrow();
		// The state saved at once (a choice, a drag's end), or after a pause (a key held down); one still waiting goes
		// with the page as it leaves.
		// One save at a time: a server answers requests side by side, so a newer state sent while an older one is out
		// could be written first; the latest waits for the one out, and goes when it is back.
		let timer = 0;
		let out = false;
		let again = false;
		const send = ( more ) => {
			root.clearTimeout( timer );
			timer = 0;
			if ( ! admin.prefs || ! admin.prefs.save ) {
				return;
			}
			if ( out && ! more ) {
				again = true;
				return;
			}
			out = true;
			again = false;
			Promise.resolve( admin.prefs.save( 'panel_state', Object.assign( {}, state ), { panel: key }, more ) )
				.catch( () => {} )
				.then( () => {
					out = false;
					if ( again ) {
						send();
					}
				} );
		};
		const store = ( soon ) => {
			root.clearTimeout( timer );
			if ( soon ) {
				timer = root.setTimeout( send, 300 );
			} else {
				send();
			}
		};
		root.addEventListener( 'pagehide', () => ( timer || again ) && send( { keepalive: true } ) ); // the page goes: what waits goes now
		// A floating panel at its place (kept in the window, written back), drawn no higher than the bars; or at the
		// stylesheet's corner (none chosen); its height within the window below its top. The place goes to the
		// stylesheet as custom properties (0.68.7, Rooster One's scan: no inline geometry, as the menus' in chrome.js),
		// so a narrow screen's rules still win over it.
		const placeSide = () => {
			const s = side.style;
			const at = ( name, px ) => s.setProperty( '--ra-side-' + name, px + 'px' );
			[ 'x', 'y', 'w', 'h', 'max-h' ].forEach( ( name ) => s.removeProperty( '--ra-side-' + name ) );
			const placed = floating() && null !== state.x;
			split.classList.toggle( 'is-placed', placed );
			split.classList.remove( 'is-placing' );
			const vw = doc.documentElement.clientWidth || root.innerWidth;
			const vh = root.innerHeight;
			if ( ( 'left' === state.layout || 'right' === state.layout ) && wide() ) {
				const stuck = stuckTop(); // docked: it sticks under the top bar, not under the admin bar alone
				at( 'y', stuck );
				at( 'max-h', Math.max( MIN_H, vh - stuck - 2 * MARGIN ) );
				return;
			}
			if ( ! floating() ) {
				return;
			}
			const lo = topLimit();
			if ( null !== state.w ) {
				state.w = clamp( state.w, MIN_W, vw - 2 * MARGIN );
				at( 'w', state.w );
			}
			if ( null !== state.h ) {
				state.h = clamp( state.h, MIN_H, vh - 2 * MARGIN );
			}
			let top = lo; // the stylesheet's corner, under the bars
			if ( placed ) {
				state.x = clamp( state.x, MARGIN, vw - side.offsetWidth - MARGIN );
				state.y = clamp( state.y, MARGIN, vh - Math.min( side.offsetHeight, 48 ) - MARGIN );
				top = Math.max( state.y, lo );
				at( 'x', state.x );
			}
			at( 'y', top );
			at( 'max-h', Math.max( MIN_H, vh - top - MARGIN ) );
			if ( null !== state.h && ! state.min ) {
				at( 'h', state.h );
			}
		};
		// A tip in the panel (0.68.8, the LMS's request; the owner: "not to be cut by the dimensions of the sidebar"): its
		// body scrolls and would clip it, so the tip is fixed to the window where its control is (`is-tip-fixed`, the
		// place in --ra-tip-*), measured as it shows and again as the panel moves or scrolls. A tip beside its control
		// (is-tip-start) stays as it is.
		let tipped = null;
		const tipAt = ( el ) => {
			const r = el.getBoundingClientRect();
			const rtl = 'rtl' === root.getComputedStyle( el ).direction;
			const end = el.classList.contains( 'is-tip-end' );
			const mid = r.left + r.width / 2;
			const put = ( name, value ) => el.style.setProperty( '--ra-tip-' + name, value );
			put( 'x', ( end ? ( rtl ? r.left : r.right ) : mid ) + 'px' );
			put( 'ax', ( end ? ( rtl ? r.left + 8 : r.right - 8 ) : mid ) + 'px' ); // the arrow 8 px in from the end, as before
			put( 'y', r.bottom + 'px' );
			put( 'shift', end ? ( rtl ? '0%' : '-100%' ) : '-50%' );
			el.classList.add( 'is-tip-fixed' );
		};
		const tip = ( event ) => {
			const el = event.target.closest && event.target.closest( '[data-ra-tip]' );
			if ( el && side.contains( el ) && ! el.classList.contains( 'is-tip-start' ) ) {
				tipped = el;
				tipAt( el );
			}
		};
		const retip = () => tipped && tipAt( tipped );
		side.addEventListener( 'pointerover', tip );
		side.addEventListener( 'focusin', tip );
		side.addEventListener( 'scroll', retip, { capture: true, passive: true } );
		const place = () => {
			placeSide();
			retip();
		};
		const draw = () => {
			const shown = 'folded' !== state.layout;
			split.classList.toggle( 'is-docked', 'left' === state.layout || 'right' === state.layout );
			split.classList.toggle( 'is-left', 'left' === state.layout );
			split.classList.toggle( 'is-floating', 'floating' === state.layout );
			split.classList.toggle( 'is-collapsed', 'floating' === state.layout && state.min );
			split.setAttribute( 'data-ra-panel-layout', state.layout );
			all( '[data-ra-panel-to]' ).forEach( ( b ) => b.setAttribute( 'aria-pressed', b.getAttribute( 'data-ra-panel-to' ) === state.layout ? 'true' : 'false' ) );
			all( '[data-ra-panel-collapse]' ).forEach( ( b ) => b.setAttribute( 'aria-expanded', state.min ? 'false' : 'true' ) );
			toggles.forEach( ( t ) => ( isSwitch( t ) ? ( t.checked = shown ) : t.setAttribute( 'aria-expanded', shown ? 'true' : 'false' ) ) );
			place();
		};
		const set = ( layout, focus ) => {
			if ( layout !== state.layout ) {
				if ( 'folded' !== layout ) {
					state.last = layout;
				}
				state.layout = layout;
				draw();
				store();
			}
			if ( focus ) {
				focus.focus( { preventScroll: true } );
			}
		};
		const open = ( focus ) => set( 'folded' !== state.last ? state.last : 'right', focus );

		toggles.forEach( ( t ) =>
			t.addEventListener( isSwitch( t ) ? 'change' : 'click', () => {
				const on = isSwitch( t ) ? t.checked : 'folded' === state.layout;
				if ( on ) {
					open( isSwitch( t ) ? null : side ); // the open button goes as the panel shows: the focus goes into it
				} else {
					set( 'folded', null );
				}
			} )
		);
		all( '[data-ra-panel-close]' ).forEach( ( b ) => b.addEventListener( 'click', () => set( 'folded', toggles.find( isSwitch ) || toggles[ 0 ] ) ) );
		all( '[data-ra-panel-to]' ).forEach( ( b ) => b.addEventListener( 'click', () => set( b.getAttribute( 'data-ra-panel-to' ), b ) ) );
		all( '[data-ra-panel-collapse]' ).forEach( ( b ) =>
			b.addEventListener( 'click', () => {
				state.min = ! state.min;
				draw();
				store();
			} )
		);
		all( '[data-ra-panel-reset]' ).forEach( ( b ) =>
			b.addEventListener( 'click', () => {
				state.x = state.y = state.w = state.h = null;
				state.min = false;
				draw();
				store();
			} )
		);

		// Moving and resizing: a drag of the head (not of a control in it), the corner, or the grip's keys.
		const from = () => {
			const box = side.getBoundingClientRect(); // where it is drawn (under the bars), not the place it was given
			return { x: Math.round( box.left ), y: Math.round( box.top ), w: null !== state.w ? state.w : Math.round( box.width ), h: null !== state.h ? state.h : Math.round( box.height ) };
		};
		const drag = ( event, resize ) => {
			if ( ! floating() || 0 !== event.button ) {
				return;
			}
			event.preventDefault();
			const start = from();
			const sx = event.clientX;
			const sy = event.clientY;
			const move = ( e ) => {
				if ( resize ) {
					state.w = start.w + e.clientX - sx;
					state.h = start.h + e.clientY - sy;
					state.x = start.x;
					state.y = start.y;
				} else {
					state.x = start.x + e.clientX - sx;
					state.y = start.y + e.clientY - sy;
				}
				place();
			};
			const up = () => {
				doc.removeEventListener( 'pointermove', move );
				doc.removeEventListener( 'pointerup', up );
				store();
			};
			doc.addEventListener( 'pointermove', move );
			doc.addEventListener( 'pointerup', up );
		};
		head.addEventListener( 'pointerdown', ( event ) => {
			const control = event.target.closest && event.target.closest( 'button, a, input, select, textarea, label, [contenteditable]' );
			if ( ! control || control.hasAttribute( 'data-ra-panel-grip' ) ) {
				drag( event, false );
			}
		} );
		const corner = doc.createElement( 'span' );
		corner.className = 'rooster-admin-split__corner';
		corner.setAttribute( 'aria-hidden', 'true' );
		corner.addEventListener( 'pointerdown', ( event ) => drag( event, true ) );
		side.appendChild( corner );
		all( '[data-ra-panel-grip]' ).forEach( ( grip ) =>
			grip.addEventListener( 'keydown', ( event ) => {
				const d = { ArrowLeft: [ -1, 0 ], ArrowRight: [ 1, 0 ], ArrowUp: [ 0, -1 ], ArrowDown: [ 0, 1 ] }[ event.key ];
				if ( ! d || ! floating() ) {
					return;
				}
				event.preventDefault();
				const now = from();
				if ( event.shiftKey ) {
					state.w = now.w + d[ 0 ] * STEP; // a size only: a move keeps the panel growing with its content
					state.h = now.h + d[ 1 ] * STEP;
				} else {
					state.x = now.x + d[ 0 ] * STEP;
					state.y = now.y + d[ 1 ] * STEP;
				}
				place();
				store( true );
			} )
		);
		let frame = 0;
		const later = () => {
			root.cancelAnimationFrame( frame );
			frame = root.requestAnimationFrame( place );
		};
		root.addEventListener( 'resize', later ); // kept inside the window; in the page below 782 px
		root.addEventListener( 'scroll', () => ( floating() ? later() : retip() ), { passive: true } ); // under the bars as they move; a docked one's tip with it

		admin.panels[ key ] = {
			open: () => open( null ),
			close: () => set( 'folded', null ),
			dock: ( on ) => ( on ? open( null ) : set( 'folded', null ) ),
			docked: () => 'folded' !== state.layout,
			layout: ( name ) => ( name ? set( name, null ) : state.layout ),
		};
		draw();
		if ( restored ) {
			send();
		}
	}

	doc.querySelectorAll( '[data-ra-panel]' ).forEach( wire );
} )( typeof window !== 'undefined' ? window : this );
