/**
 * A page's windows (0.68.13, Rooster One's request 52; includes/Ui.php windows()): several windows in one row, each laid
 * out by its user with the tools in its head (docked in the row, floating over the page, folded away), the docked ones
 * in the user's order (a drag of a head, or the grip's arrow keys). The server draws the layout in the user's order;
 * this script switches it, places a floating window (under the admin bar and the chrome's top bar, moved by its head or
 * its grip's keys, resized from its corner or with Shift, kept inside the browser window, folded to its head, the one
 * touched last on top, put back by Reset) and saves the layout whole (the prefs route's `windows`, one save at a time).
 * A window's content is never re-created: a layout is classes and custom properties, and a reorder moves the window's
 * own element (moveBefore() where the browser has it), its scroll and its focus kept. Each change sends
 * `rooster-admin:window` on the window (bubbles; detail: layout, window, state, order). Below 960 px the docked windows
 * stack (their order moves up and down), below 782 px the floating ones join them (CSS). Loaded where a layout is
 * printed, after chrome.js, whose `roosterAdmin.windows` it fills: [ layout ].open( key ), close( key ),
 * layout( key, name ), order().
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	const admin = root.roosterAdmin;
	if ( ! doc || ! admin || root.roosterAdminWindowsReady ) {
		return;
	}
	root.roosterAdminWindowsReady = true;
	admin.windows = admin.windows || {};
	const MARGIN = 8;
	const STEP = 16;
	const MIN_W = 240;
	const MIN_H = 120;
	const CASCADE = 32; // a window floated beside another one: this far from it
	const SLOP = 4; // a press that moves less is a click, not a drag
	const media = ( query ) => !! ( root.matchMedia && root.matchMedia( query ).matches );
	const narrow = () => media( '(max-width: 781px)' ); // a phone: the floating windows in the page
	const stacked = () => ! media( '(min-width: 960px)' ); // the docked windows one under another
	const clamp = ( v, lo, hi ) => Math.round( Math.min( Math.max( v, lo ), Math.max( lo, hi ) ) );
	const num = ( v ) => ( null === v || '' === v || undefined === v || isNaN( Number( v ) ) ? null : Number( v ) ); // none stays none (0.68.15: a saved null read back)
	const fixedBar = () => {
		const bar = doc.getElementById( 'wpadminbar' );
		return bar && 'fixed' === root.getComputedStyle( bar ).position ? bar : null;
	};
	// The lowest top a floating window is drawn at, now (as the side panel's): under a fixed admin bar and the chrome's
	// sticky top bar where they are.
	const topLimit = () => {
		const bar = fixedBar();
		const sticky = doc.querySelector( '.rooster-admin-stickytop' );
		return Math.max( 0, bar ? bar.getBoundingClientRect().bottom : 0, sticky ? sticky.getBoundingClientRect().bottom : 0 ) + MARGIN;
	};
	// Where a docked window sticks: under the admin bar and the chrome's top bar, a gap below.
	const stuckTop = () => {
		const bar = fixedBar();
		const sticky = doc.querySelector( '.rooster-admin-stickytop' );
		return ( bar ? bar.offsetHeight : 0 ) + ( sticky ? sticky.offsetHeight : 0 ) + 2 * MARGIN;
	};
	const rtl = ( el ) => 'rtl' === root.getComputedStyle( el ).direction;

	function wire( box ) {
		const key = box.getAttribute( 'data-ra-windows' );
		const row = box.querySelector( '.rooster-admin-windows__row' );
		const tray = box.querySelector( '.rooster-admin-windows__tray' );
		if ( ! key || ! row || box.hasAttribute( 'data-ra-windows-ready' ) ) {
			return;
		}
		box.setAttribute( 'data-ra-windows-ready', '' );
		let words = {};
		try {
			words = JSON.parse( box.getAttribute( 'data-ra-words' ) || '{}' ) || {};
		} catch ( e ) {}
		const nameOf = ( win ) => win.getAttribute( 'data-ra-window' );
		const wins = Array.from( row.children ).filter( ( el ) => el.hasAttribute( 'data-ra-window' ) );
		const byName = ( name ) => wins.find( ( win ) => nameOf( win ) === name ) || null;
		const inOrder = () => Array.from( row.children ).filter( ( el ) => wins.includes( el ) );
		const order = () => inOrder().map( nameOf );
		const main = wins.find( ( win ) => win.classList.contains( 'is-main' ) ) || null;
		// A window's own tools: those that control it (a window's content may hold other buttons).
		const own = ( win, sel ) => Array.from( win.querySelectorAll( sel ) ).filter( ( el ) => el.getAttribute( 'aria-controls' ) === win.id );
		const states = {};
		wins.forEach( ( win ) => {
			const at = ( win.getAttribute( 'data-ra-window-at' ) || '' ).split( ',' );
			let layout = 'docked';
			if ( win.classList.contains( 'is-floating' ) ) {
				layout = 'floating';
			} else if ( win.classList.contains( 'is-folded' ) ) {
				layout = 'folded';
			}
			states[ nameOf( win ) ] = { layout, last: win.getAttribute( 'data-ra-window-last' ) || 'docked', x: num( at[ 0 ] ), y: num( at[ 1 ] ), w: num( at[ 2 ] ), h: num( at[ 3 ] ), min: win.classList.contains( 'is-collapsed' ) };
		} );
		const stateOf = ( win ) => states[ nameOf( win ) ];
		const floating = ( win ) => 'floating' === stateOf( win ).layout && ! narrow();
		const docked = () => inOrder().filter( ( win ) => 'docked' === stateOf( win ).layout );
		// The floating windows by the time they were touched: the last one on top.
		const stack = wins.filter( ( win ) => 'floating' === stateOf( win ).layout );

		// The layout saved whole, at once (a choice, a drag's end) or after a pause (a key held down); one save out at a
		// time (a newer state waits for the one out); what still waits goes with the page as it leaves.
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
			const s = {};
			Object.keys( states ).forEach( ( name ) => ( s[ name ] = Object.assign( {}, states[ name ] ) ) );
			Promise.resolve( admin.prefs.save( 'windows', { o: order(), s }, { layout: key }, more ) )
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
		root.addEventListener( 'pagehide', () => ( timer || again ) && send( { keepalive: true } ) );
		const tell = ( win ) =>
			win.dispatchEvent( new root.CustomEvent( 'rooster-admin:window', { bubbles: true, detail: { layout: key, window: nameOf( win ), state: Object.assign( {}, stateOf( win ) ), order: order() } } ) );

		// A window at its place: docked, its top and height under the bars (the stylesheet makes a docked window beside
		// the main one sticky); floating, kept in the browser window and written back, at the stylesheet's corner when it
		// has no place, its height within the window below its top, its rank among the floating ones. The place goes to
		// the stylesheet as custom properties (no inline geometry), as the side panel's.
		const placeOne = ( win ) => {
			const state = stateOf( win );
			const s = win.style;
			const at = ( name, px ) => s.setProperty( '--ra-side-' + name, px + 'px' );
			[ 'x', 'y', 'w', 'h', 'max-h' ].forEach( ( name ) => s.removeProperty( '--ra-side-' + name ) );
			s.removeProperty( '--ra-win-z' );
			const float = floating( win );
			const placed = float && null !== state.x;
			win.classList.toggle( 'is-placed', placed );
			win.classList.remove( 'is-placing' );
			const vw = doc.documentElement.clientWidth || root.innerWidth;
			const vh = root.innerHeight;
			if ( 'docked' === state.layout && ! stacked() ) {
				const stuck = stuckTop();
				at( 'y', stuck );
				at( 'max-h', Math.max( MIN_H, vh - stuck - 2 * MARGIN ) );
				return;
			}
			if ( ! float ) {
				return;
			}
			s.setProperty( '--ra-win-z', String( Math.max( 0, stack.indexOf( win ) ) ) );
			const lo = topLimit();
			if ( null !== state.w ) {
				state.w = clamp( state.w, MIN_W, vw - 2 * MARGIN );
				at( 'w', state.w );
			}
			if ( null !== state.h ) {
				state.h = clamp( state.h, MIN_H, vh - 2 * MARGIN );
			}
			let top = lo;
			if ( placed ) {
				state.x = clamp( state.x, MARGIN, vw - win.offsetWidth - MARGIN );
				state.y = clamp( state.y, MARGIN, vh - Math.min( win.offsetHeight, 48 ) - MARGIN );
				top = Math.max( state.y, lo );
				at( 'x', state.x );
			}
			at( 'y', top );
			at( 'max-h', Math.max( MIN_H, vh - top - MARGIN ) );
			if ( null !== state.h && ! state.min ) {
				at( 'h', state.h );
			}
		};
		// A tip in a window's head (as the side panel's, 0.68.8): the window's body scrolls and would clip it, so the tip
		// is fixed to the browser window where its control is (`is-tip-fixed`, its place in --ra-tip-*).
		let tipped = null;
		const tipAt = ( el ) => {
			const r = el.getBoundingClientRect();
			const back = rtl( el );
			const end = el.classList.contains( 'is-tip-end' );
			const mid = r.left + r.width / 2;
			const put = ( name, value ) => el.style.setProperty( '--ra-tip-' + name, value );
			put( 'x', ( end ? ( back ? r.left : r.right ) : mid ) + 'px' );
			put( 'ax', ( end ? ( back ? r.left + 8 : r.right - 8 ) : mid ) + 'px' );
			put( 'y', r.bottom + 'px' );
			put( 'shift', end ? ( back ? '0%' : '-100%' ) : '-50%' );
			el.classList.add( 'is-tip-fixed' );
		};
		const tip = ( event ) => {
			const el = event.target.closest && event.target.closest( '[data-ra-tip]' );
			if ( el && row.contains( el ) && ! el.classList.contains( 'is-tip-start' ) ) {
				tipped = el;
				tipAt( el );
			}
		};
		const retip = () => tipped && tipped.isConnected && tipAt( tipped );
		row.addEventListener( 'pointerover', tip );
		row.addEventListener( 'focusin', tip );
		row.addEventListener( 'scroll', retip, { capture: true, passive: true } );
		const place = () => {
			wins.forEach( placeOne );
			retip();
		};

		const draw = () => {
			const names = order();
			const shown = docked();
			wins.forEach( ( win ) => {
				const state = stateOf( win );
				const i = names.indexOf( nameOf( win ) );
				[ 'docked', 'floating', 'folded' ].forEach( ( layout ) => win.classList.toggle( 'is-' + layout, layout === state.layout ) );
				win.classList.toggle( 'is-collapsed', 'floating' === state.layout && state.min );
				win.classList.toggle( 'is-end', shown[ shown.length - 1 ] === win ); // 0.68.16: its gutter between the columns
				let at = state.layout;
				if ( 'docked' === at ) {
					// Pressed: the first or the last of the docked ones (in the middle, neither); alone, its side of the order.
					const d = shown.indexOf( win );
					if ( shown.length > 1 ) {
						at = 0 === d ? 'start' : '';
						at = shown.length - 1 === d ? 'end' : at;
					} else {
						at = 0 === i ? 'start' : 'end';
					}
				}
				own( win, '[data-ra-window-to]' ).forEach( ( b ) => b.setAttribute( 'aria-pressed', b.getAttribute( 'data-ra-window-to' ) === at ? 'true' : 'false' ) );
				own( win, '[data-ra-window-collapse]' ).forEach( ( b ) => b.setAttribute( 'aria-expanded', state.min ? 'false' : 'true' ) );
			} );
			box.classList.toggle( 'has-main', !! main && 'docked' === stateOf( main ).layout );
			box.classList.toggle( 'is-many', shown.length > 1 );
			let lined = false;
			if ( tray ) {
				tray.querySelectorAll( '[data-ra-window-show], [data-ra-window-dock]' ).forEach( ( b ) => {
					const win = byName( b.getAttribute( 'data-ra-window-show' ) || b.getAttribute( 'data-ra-window-dock' ) );
					const layout = win ? stateOf( win ).layout : '';
					const on = b.hasAttribute( 'data-ra-window-show' ) ? 'folded' === layout : 'floating' === layout && ! shown.length;
					b.hidden = ! on;
					lined = lined || on;
				} );
				tray.hidden = ! lined;
			}
			place();
		};
		const lift = ( win ) => {
			if ( 'floating' !== stateOf( win ).layout || stack[ stack.length - 1 ] === win ) {
				return;
			}
			stack.splice( stack.indexOf( win ), stack.includes( win ) ? 1 : 0 );
			stack.push( win );
			stack.forEach( placeOne );
		};

		// A reorder moves the window's own element: its content, its scroll and its focus stay as they were.
		const put = ( win, before ) => {
			if ( before === win || ( before === win.nextElementSibling && null !== before ) || ( null === before && row.lastElementChild === win ) ) {
				return false;
			}
			const active = doc.activeElement;
			const scrolled = [ win, ...win.querySelectorAll( '*' ) ].filter( ( el ) => el.scrollTop > 0 || el.scrollLeft > 0 ).map( ( el ) => [ el, el.scrollTop, el.scrollLeft ] );
			try {
				row.moveBefore( win, before );
			} catch ( e ) {
				row.insertBefore( win, before ); // a browser without moveBefore(): the same element, moved
			}
			scrolled.forEach( ( [ el, top, left ] ) => {
				el.scrollTop = top;
				el.scrollLeft = left;
			} );
			if ( active && win.contains( active ) && doc.activeElement !== active ) {
				active.focus( { preventScroll: true } );
			}
			return true;
		};
		const say = ( win ) => {
			const list = docked();
			if ( words.moved && admin.announce && list.includes( win ) ) {
				admin.announce( words.moved.replace( '%1$s', win.getAttribute( 'data-ra-window-name' ) || '' ).replace( '%2$d', String( list.indexOf( win ) + 1 ) ).replace( '%3$d', String( list.length ) ) );
			}
		};
		// To a place among the docked windows (0 the first), the others in their order around it.
		const moveTo = ( win, to ) => {
			const others = docked().filter( ( w ) => w !== win );
			const at = clamp( to, 0, others.length );
			const before = at < others.length ? others[ at ] : ( others.length ? others[ others.length - 1 ].nextElementSibling : win );
			if ( put( win, before ) ) {
				draw();
				store();
				tell( win );
			}
			say( win );
		};

		const set = ( win, layout, focus ) => {
			const state = stateOf( win );
			if ( layout !== state.layout ) {
				const was = state.layout;
				if ( 'folded' !== layout ) {
					state.last = layout;
				}
				state.layout = layout;
				if ( 'floating' === layout ) {
					lift( win );
				}
				draw();
				if ( 'floating' === layout && 'floating' !== was && null === state.x && ! narrow() ) {
					// Floated beside another floating window: a step from the one on top, never on it.
					const other = stack.filter( ( w ) => w !== win && 'floating' === stateOf( w ).layout ).pop();
					if ( other ) {
						const r = other.getBoundingClientRect();
						const mine = win.getBoundingClientRect();
						state.x = Math.round( rtl( win ) ? r.left + CASCADE : r.right - mine.width - CASCADE );
						state.y = Math.round( r.top + CASCADE );
						place();
					}
				}
				store();
				tell( win );
			}
			if ( focus ) {
				focus.focus( { preventScroll: true } );
			}
		};
		const open = ( win, focus ) => set( win, 'folded' !== stateOf( win ).last ? stateOf( win ).last : 'docked', focus );
		const dockAt = ( win, end, focus ) => {
			const moved = put( win, end ? null : inOrder()[ 0 ] );
			if ( 'docked' !== stateOf( win ).layout ) {
				set( win, 'docked', focus );
				return;
			}
			if ( moved ) {
				draw();
				store();
				tell( win );
			}
			say( win );
			if ( focus ) {
				focus.focus( { preventScroll: true } );
			}
		};

		wins.forEach( ( win ) => {
			const state = stateOf( win );
			own( win, '[data-ra-window-to]' ).forEach( ( b ) =>
				b.addEventListener( 'click', () => {
					const to = b.getAttribute( 'data-ra-window-to' );
					if ( 'floating' === to ) {
						set( win, 'floating', b );
					} else {
						dockAt( win, 'end' === to, b );
					}
				} )
			);
			own( win, '[data-ra-window-close]' ).forEach( ( b ) =>
				b.addEventListener( 'click', () => set( win, 'folded', tray ? tray.querySelector( '[data-ra-window-show="' + nameOf( win ) + '"]' ) : null ) )
			);
			own( win, '[data-ra-window-collapse]' ).forEach( ( b ) =>
				b.addEventListener( 'click', () => {
					state.min = ! state.min;
					draw();
					store();
					tell( win );
				} )
			);
			own( win, '[data-ra-window-reset]' ).forEach( ( b ) =>
				b.addEventListener( 'click', () => {
					state.x = state.y = state.w = state.h = null;
					state.min = false;
					draw();
					store();
					tell( win );
				} )
			);
			win.addEventListener( 'pointerdown', () => lift( win ), true );
			win.addEventListener( 'focusin', () => lift( win ) );

			// A drag of the head (not of a control in it; the grip is the head's): a floating window moves, a docked one
			// finds its place among the docked ones (a line shows where it goes).
			const group = win.querySelector( '[data-ra-window-layouts]' );
			const head = ( group && group.closest( '.rooster-admin-card__head, .rooster-admin-window__bar' ) ) || null;
			const from = () => {
				const r = win.getBoundingClientRect();
				const x = Math.round( r.left );
				const y = Math.round( r.top );
				return { x, y, w: null !== state.w ? state.w : Math.round( r.right ) - x, h: null !== state.h ? state.h : Math.round( r.bottom ) - y }; // its edges where they are drawn
			};
			// A move (edge ''), or a resize from an edge or a bottom corner (0.68.15, the owner: "from the left and right and
			// bottom edges, not just from the bottom right corner"): `w`, `e`, `s`, `sw` or `se`. The left edge moves the
			// window's left as its width changes, its right edge staying; each edge stops at the browser window's.
			const glide = ( event, edge ) => {
				event.preventDefault();
				const start = from();
				const sx = event.clientX;
				const sy = event.clientY;
				const move = ( e ) => {
					const dx = e.clientX - sx;
					const dy = e.clientY - sy;
					if ( ! edge ) {
						state.x = start.x + dx;
						state.y = start.y + dy;
					} else {
						const vw = doc.documentElement.clientWidth || root.innerWidth;
						state.x = start.x;
						state.y = start.y;
						state.w = start.w;
						state.h = edge.includes( 's' ) ? Math.min( start.h + dy, root.innerHeight - MARGIN - start.y ) : start.h;
						if ( edge.includes( 'e' ) ) {
							state.w = Math.min( start.w + dx, vw - MARGIN - start.x );
						} else if ( edge.includes( 'w' ) ) {
							state.x = clamp( start.x + dx, MARGIN, start.x + start.w - MIN_W );
							state.w = start.x + start.w - state.x;
						}
					}
					placeOne( win );
					retip();
				};
				const up = () => {
					doc.removeEventListener( 'pointermove', move );
					doc.removeEventListener( 'pointerup', up );
					doc.removeEventListener( 'pointercancel', up );
					store();
					tell( win );
				};
				doc.addEventListener( 'pointermove', move );
				doc.addEventListener( 'pointerup', up );
				doc.addEventListener( 'pointercancel', up );
			};
			let line = null;
			const sort = ( event ) => {
				event.preventDefault(); // no text selected on the way
				const sx = event.clientX;
				const sy = event.clientY;
				let going = false;
				let to = -1;
				const others = () => docked().filter( ( w ) => w !== win );
				const move = ( e ) => {
					if ( ! going && Math.abs( e.clientX - sx ) + Math.abs( e.clientY - sy ) < SLOP ) {
						return;
					}
					if ( ! going ) {
						going = true;
						win.classList.add( 'is-dragging' );
						line = line || doc.createElement( 'span' );
						line.className = 'rooster-admin-windows__drop';
						line.setAttribute( 'aria-hidden', 'true' );
						box.appendChild( line );
					}
					e.preventDefault();
					const list = others();
					const down = stacked();
					const back = ! down && rtl( row );
					// Its place: the docked windows whose middle the pointer has passed go before it.
					to = list.filter( ( w ) => {
						const r = w.getBoundingClientRect();
						if ( down ) {
							return e.clientY > r.top + r.height / 2;
						}
						return back ? e.clientX < r.left + r.width / 2 : e.clientX > r.left + r.width / 2;
					} ).length;
					const b = box.getBoundingClientRect();
					const edge = list[ to ] ? list[ to ].getBoundingClientRect() : null;
					const prev = list[ to - 1 ] ? list[ to - 1 ].getBoundingClientRect() : null;
					const ref = edge || prev || win.getBoundingClientRect();
					const ls = line.style;
					if ( down ) {
						const y = edge ? edge.top - MARGIN : ref.bottom + MARGIN;
						ls.setProperty( '--ra-drop-x', Math.round( ref.left - b.left ) + 'px' );
						ls.setProperty( '--ra-drop-y', Math.round( y - b.top - 1 ) + 'px' );
						ls.setProperty( '--ra-drop-w', Math.round( ref.width ) + 'px' );
						ls.setProperty( '--ra-drop-h', '3px' );
					} else {
						let x = edge ? ( back ? edge.right + MARGIN : edge.left - MARGIN ) : back ? ref.left - MARGIN : ref.right + MARGIN;
						x = Math.round( x - b.left - 1 );
						ls.setProperty( '--ra-drop-x', x + 'px' );
						ls.setProperty( '--ra-drop-y', Math.round( ref.top - b.top ) + 'px' );
						ls.setProperty( '--ra-drop-w', '3px' );
						ls.setProperty( '--ra-drop-h', Math.round( ref.height ) + 'px' );
					}
				};
				const up = () => {
					doc.removeEventListener( 'pointermove', move );
					doc.removeEventListener( 'pointerup', up );
					doc.removeEventListener( 'pointercancel', up );
					if ( going ) {
						win.classList.remove( 'is-dragging' );
						if ( line ) {
							line.remove();
						}
						moveTo( win, to );
					}
				};
				doc.addEventListener( 'pointermove', move );
				doc.addEventListener( 'pointerup', up );
				doc.addEventListener( 'pointercancel', up );
			};
			if ( head ) {
				head.classList.add( 'rooster-admin-window__head' ); // the stylesheet's hook: its cursor, the touch it takes
				head.addEventListener( 'pointerdown', ( event ) => {
					const control = event.target.closest && event.target.closest( 'button, a, input, select, textarea, label, [contenteditable]' );
					if ( 0 !== event.button || ( control && ! control.hasAttribute( 'data-ra-window-grip' ) ) ) {
						return;
					}
					if ( floating( win ) ) {
						glide( event, '' );
					} else if ( 'docked' === state.layout && docked().length > 1 ) {
						sort( event );
					}
				} );
			}
			// The handles a floating window resizes by: its bottom-right corner (drawn), its left, right and bottom edges and
			// its two bottom corners (strips on its border, each with its cursor; 0.68.16: the bottom-right's strip too, so
			// both corners answer at their outermost pixels).
			[ [ 'rooster-admin-window__corner', 'se' ], [ 'rooster-admin-window__edge is-w', 'w' ], [ 'rooster-admin-window__edge is-e', 'e' ], [ 'rooster-admin-window__edge is-s', 's' ], [ 'rooster-admin-window__edge is-sw', 'sw' ], [ 'rooster-admin-window__edge is-se', 'se' ] ].forEach( ( [ cls, edge ] ) => {
				const handle = doc.createElement( 'span' );
				handle.className = cls;
				handle.setAttribute( 'aria-hidden', 'true' );
				handle.setAttribute( 'data-ra-window-edge', edge );
				handle.addEventListener( 'pointerdown', ( event ) => 0 === event.button && floating( win ) && glide( event, edge ) );
				win.appendChild( handle );
			} );
			// The grip's keys: a floating window moves (Shift: resizes); a docked one goes earlier or later among the docked
			// ones (Home and End: first and last), left and right mirrored in a right-to-left page.
			own( win, '[data-ra-window-grip]' ).forEach( ( grip ) =>
				grip.addEventListener( 'keydown', ( event ) => {
					if ( floating( win ) ) {
						const d = { ArrowLeft: [ -1, 0 ], ArrowRight: [ 1, 0 ], ArrowUp: [ 0, -1 ], ArrowDown: [ 0, 1 ] }[ event.key ];
						if ( ! d ) {
							return;
						}
						event.preventDefault();
						const now = from();
						if ( event.shiftKey ) {
							state.w = now.w + d[ 0 ] * STEP;
							state.h = now.h + d[ 1 ] * STEP;
						} else {
							state.x = now.x + d[ 0 ] * STEP;
							state.y = now.y + d[ 1 ] * STEP;
						}
						placeOne( win );
						store( true );
						return;
					}
					if ( 'docked' !== state.layout ) {
						return;
					}
					const back = rtl( row );
					const step = { ArrowUp: -1, ArrowDown: 1, ArrowLeft: back ? 1 : -1, ArrowRight: back ? -1 : 1 }[ event.key ];
					const list = docked();
					const at = list.indexOf( win );
					let to = null;
					if ( step ) {
						to = at + step;
					} else if ( 'Home' === event.key ) {
						to = 0;
					} else if ( 'End' === event.key ) {
						to = list.length - 1;
					}
					if ( null === to ) {
						return;
					}
					event.preventDefault();
					moveTo( win, to );
				} )
			);
		} );
		if ( tray ) {
			tray.addEventListener( 'click', ( event ) => {
				const b = event.target.closest && event.target.closest( '[data-ra-window-show], [data-ra-window-dock]' );
				const win = b ? byName( b.getAttribute( 'data-ra-window-show' ) || b.getAttribute( 'data-ra-window-dock' ) ) : null;
				if ( ! win ) {
					return;
				}
				if ( b.hasAttribute( 'data-ra-window-show' ) ) {
					open( win, win );
				} else {
					set( win, 'docked', win );
				}
			} );
		}

		let frame = 0;
		const later = () => {
			root.cancelAnimationFrame( frame );
			frame = root.requestAnimationFrame( place );
		};
		root.addEventListener( 'resize', later );
		root.addEventListener( 'scroll', () => ( wins.some( floating ) ? later() : retip() ), { passive: true } );

		admin.windows[ key ] = {
			open: ( name ) => byName( name ) && open( byName( name ), null ),
			close: ( name ) => byName( name ) && set( byName( name ), 'folded', null ),
			layout: ( name, layout ) => {
				const win = byName( name );
				if ( ! win ) {
					return '';
				}
				if ( layout ) {
					set( win, layout, null );
				}
				return stateOf( win ).layout;
			},
			order,
		};
		// A layout saved as the last page was left that the server had not taken when it drew this one (0.68.15): its
		// order and its states drawn now, and saved again.
		const back = admin.prefs && admin.prefs.pending ? admin.prefs.pending( 'windows', { layout: key } ) : null;
		const restored = !! back && Array.isArray( back.o ) && !! back.s && 'object' === typeof back.s;
		if ( restored ) {
			back.o.forEach( ( name ) => byName( name ) && put( byName( name ), null ) );
			Object.keys( back.s ).forEach( ( name ) => {
				const s = back.s[ name ];
				if ( states[ name ] && s && [ 'docked', 'floating', 'folded' ].includes( s.layout ) ) {
					Object.assign( states[ name ], { layout: s.layout, last: [ 'docked', 'floating' ].includes( s.last ) ? s.last : states[ name ].last, x: num( s.x ), y: num( s.y ), w: num( s.w ), h: num( s.h ), min: !! s.min } );
				}
			} );
			stack.splice( 0, stack.length, ...wins.filter( ( win ) => 'floating' === stateOf( win ).layout ) );
		}
		draw();
		if ( restored ) {
			send();
		}
		// Floating windows the user never placed share the stylesheet's corner: each after the first a step from the one
		// before it (placed now, so the next visit draws them there).
		const unplaced = stack.filter( ( win ) => null === stateOf( win ).x );
		if ( unplaced.length > 1 && ! narrow() ) {
			unplaced.slice( 1 ).forEach( ( win, i ) => {
				const r = unplaced[ i ].getBoundingClientRect();
				const mine = win.getBoundingClientRect();
				stateOf( win ).x = Math.round( rtl( win ) ? r.left + CASCADE : r.right - mine.width - CASCADE );
				stateOf( win ).y = Math.round( r.top + CASCADE );
				placeOne( win );
			} );
		}
	}

	doc.querySelectorAll( '[data-ra-windows]' ).forEach( wire );
} )( typeof window !== 'undefined' ? window : this );
