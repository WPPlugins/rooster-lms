/**
 * Rooster LMS dock (UI\Dock): floating navigators. A floating panel is pinned in the window (position: fixed) at its
 * default place, level with the top of the content's first card on its side and, while the page scrolls, never
 * higher than the top of the window (below the admin bar), so it reads like a sticky column that takes no space.
 * Visitors drag it by its head (or focus the grip and use the arrow keys) anywhere in the window; the place and the
 * fold are remembered per dock key in localStorage, kept inside the window when it shrinks, and Reset puts it back.
 * Phones (below 782 px) leave it in the page. Without this script, the panel stays at its default place (CSS).
 * The layout buttons switch a dock between floating, docked left and docked right for this visitor: the classes
 * change at once and a cookie (rooster_lms_dock_{key}) lets the server draw that layout on the next page.
 * Brief item 31: under a Rooster theme (body class rooster-lms-theme-docks) an undocked panel resizes from its corner
 * (its size is kept with its place and drawn by the server), and the navigator's layout is the theme's shop filters'
 * choice too (localStorage rooster-filters: start, end, float), read and written both ways.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}
	root.roosterLmsDock = api;
	if ( root.document ) {
		if ( root.document.readyState === 'loading' ) {
			root.document.addEventListener( 'DOMContentLoaded', () =>
				api.init( root.document )
			);
		} else {
			api.init( root.document );
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const MARGIN = 8;
	const STEP = 16;
	const GAP = 16;
	const NARROW = '(max-width: 781px)';
	const THEMED = 'rooster-lms-theme-docks';
	const FILTERS = 'rooster-filters';
	const TO_THEME = { left: 'start', right: 'end', floating: 'float' };
	const FROM_THEME = { start: 'left', end: 'right', float: 'floating' };

	/**
	 * A stored state, or {} (no storage, private mode, damaged value).
	 *
	 * @param {string} key Storage key.
	 * @return {Object} {x, y, folded}.
	 */
	function read( key ) {
		try {
			const value = JSON.parse(
				root.localStorage.getItem( key ) || '{}'
			);
			return value && typeof value === 'object' ? value : {};
		} catch ( e ) {
			return {};
		}
	}

	/**
	 * Stores a state (silently nothing without storage).
	 *
	 * @param {string} key   Storage key.
	 * @param {Object} value State.
	 */
	function write( key, value ) {
		try {
			root.localStorage.setItem( key, JSON.stringify( value ) );
		} catch ( e ) {
			// Private mode or full storage: the place lasts until the page closes.
		}
	}

	/**
	 * Keeps a box inside the window.
	 *
	 * @param {number} x      Left.
	 * @param {number} y      Top.
	 * @param {number} w      Width.
	 * @param {number} h      Height.
	 * @param {number} vw     Window width.
	 * @param {number} vh     Window height.
	 * @param {number} minTop Lowest top (below a fixed admin bar).
	 * @return {{x: number, y: number}} Place.
	 */
	function clamp( x, y, w, h, vw, vh, minTop ) {
		const maxX = Math.max( MARGIN, vw - w - MARGIN );
		const maxY = Math.max( minTop, vh - Math.min( h, 48 ) - MARGIN );
		return {
			x: Math.round( Math.min( Math.max( x, MARGIN ), maxX ) ),
			y: Math.round( Math.min( Math.max( y, minTop ), maxY ) ),
		};
	}

	/**
	 * The default place: beside the container, in the page margin on the dock's side (GAP away, so the panel does
	 * not cover the content), level with its top, never above the window's top. clamp() keeps it in the window when
	 * the margin is too narrow.
	 *
	 * @param {DOMRect} box    Container box (viewport coordinates).
	 * @param {number}  w      Panel width.
	 * @param {string}  side   'left' or 'right'.
	 * @param {number}  minTop Lowest top.
	 * @return {{x: number, y: number}} Place.
	 */
	function defaultPlace( box, w, side, minTop ) {
		return {
			x: Math.round(
				side === 'left' ? box.left - GAP - w : box.right + GAP
			),
			y: Math.round( Math.max( box.top, minTop ) ),
		};
	}

	/**
	 * The top a pinned panel keeps clear of: a fixed admin bar, plus a margin.
	 *
	 * @param {Document} doc Document.
	 * @return {number} Pixels.
	 */
	function topLimit( doc ) {
		const bar = doc.getElementById( 'wpadminbar' );
		const fixed =
			bar && root.getComputedStyle
				? root.getComputedStyle( bar ).position === 'fixed'
				: false;
		return ( fixed ? bar.offsetHeight : 0 ) + MARGIN;
	}

	/**
	 * Sets up one floating dock.
	 *
	 * @param {HTMLElement} dock Container ([data-rl-dock]).
	 */
	function setup( dock ) {
		if ( dock.dataset.rlDockReady ) {
			return;
		}
		dock.dataset.rlDockReady = '1';
		const panel = dock.querySelector( '[data-rl-dock-panel]' );
		if ( ! panel ) {
			return;
		}
		const doc = dock.ownerDocument;
		const key = 'rooster-lms-dock:' + dock.getAttribute( 'data-rl-dock' );
		const narrow = root.matchMedia ? root.matchMedia( NARROW ) : null;
		const grip = panel.querySelector( '[data-rl-dock-grip]' );
		const fold = panel.querySelector( '[data-rl-dock-fold]' );
		const reset = panel.querySelector( '[data-rl-dock-reset]' );
		const layouts = Array.prototype.slice.call(
			panel.querySelectorAll( '[data-rl-dock-set]' )
		);
		const name = dock.getAttribute( 'data-rl-dock' );
		const plain = !! doc.body && doc.body.classList.contains( THEMED );
		const themed = plain && name === 'nav';
		let state = read( key );
		let frame = 0;

		function floating() {
			return dock.getAttribute( 'data-rl-dock-mode' ) === 'floating';
		}

		function placed() {
			return typeof state.x === 'number' && typeof state.y === 'number';
		}

		function sized() {
			return typeof state.w === 'number' && typeof state.h === 'number';
		}
		// The size the visitor gave the undocked panel (none docked, on phones, or folded: the head alone).
		function size() {
			const on = floating() && ! ( narrow && narrow.matches ) && sized();
			panel.style.width = on ? state.w + 'px' : '';
			panel.style.height = on && ! state.folded ? state.h + 'px' : '';
		}
		function place() {
			frame = 0;
			size();
			if ( ! floating() || ( narrow && narrow.matches ) ) {
				panel.classList.remove( 'is-pinned' );
				panel.style.left = '';
				panel.style.top = '';
				panel.style.maxHeight = '';
				return;
			}
			const minTop = topLimit( doc );
			const w = panel.offsetWidth;
			const h = panel.offsetHeight;
			const vw = doc.documentElement.clientWidth;
			const vh = root.innerHeight;
			const at = placed()
				? state
				: defaultPlace(
						dock.getBoundingClientRect(),
						w,
						dock.getAttribute( 'data-rl-dock-side' ) || 'right',
						minTop
				  );
			const p = clamp( at.x, at.y, w, h, vw, vh, minTop );
			panel.style.left = p.x + 'px';
			panel.style.top = p.y + 'px';
			// Under a Rooster theme the undocked card ends inside the window, so its resize corner is always in reach.
			if ( plain ) {
				panel.style.maxHeight =
					Math.max( 160, vh - p.y - MARGIN ) + 'px';
			}
			panel.classList.add( 'is-pinned' );
		}

		function schedule() {
			if ( ! frame ) {
				frame = root.requestAnimationFrame( place );
			}
		}

		function setFolded( folded ) {
			panel.classList.toggle( 'is-folded', !! folded );
			if ( fold ) {
				fold.setAttribute( 'aria-expanded', folded ? 'false' : 'true' );
			}
		}

		// Also a cookie, so the server draws the panel at its place (no flash at the default place).
		function save() {
			write( key, state );
			doc.cookie =
				'rooster_lms_dock_' +
				name +
				'_at=' +
				( placed()
					? Math.round( state.x ) + '.' + Math.round( state.y )
					: '.' ) +
				'.' +
				( state.folded ? '1' : '0' ) +
				( sized()
					? '.' + Math.round( state.w ) + '.' + Math.round( state.h )
					: '' ) +
				';path=/;max-age=31536000;SameSite=Lax';
		}

		// Drag by the head (not by its buttons other than the grip).
		const head = panel.querySelector( '[data-rl-dock-handle]' );
		if ( head ) {
			head.addEventListener( 'pointerdown', ( event ) => {
				const button = event.target.closest( 'button' );
				if (
					event.button !== 0 ||
					( button && button !== grip ) ||
					! floating() ||
					( narrow && narrow.matches )
				) {
					return;
				}
				event.preventDefault();
				const box = panel.getBoundingClientRect();
				const dx = event.clientX - box.left;
				const dy = event.clientY - box.top;
				panel.classList.add( 'is-dragging' );
				panel.setAttribute( 'data-state', 'dragging' );
				if ( head.setPointerCapture ) {
					head.setPointerCapture( event.pointerId );
				}
				const move = ( e ) => {
					const p = clamp(
						e.clientX - dx,
						e.clientY - dy,
						panel.offsetWidth,
						panel.offsetHeight,
						doc.documentElement.clientWidth,
						root.innerHeight,
						topLimit( doc )
					);
					state = Object.assign( {}, state, p );
					panel.style.left = p.x + 'px';
					panel.style.top = p.y + 'px';
				};
				const up = () => {
					panel.classList.remove( 'is-dragging' );
					panel.removeAttribute( 'data-state' );
					head.removeEventListener( 'pointermove', move );
					head.removeEventListener( 'pointerup', up );
					head.removeEventListener( 'pointercancel', up );
					save();
				};
				head.addEventListener( 'pointermove', move );
				head.addEventListener( 'pointerup', up );
				head.addEventListener( 'pointercancel', up );
			} );
		}

		if ( grip ) {
			grip.addEventListener( 'keydown', ( event ) => {
				const moves = {
					ArrowLeft: [ -STEP, 0 ],
					ArrowRight: [ STEP, 0 ],
					ArrowUp: [ 0, -STEP ],
					ArrowDown: [ 0, STEP ],
				};
				if ( ! moves[ event.key ] ) {
					return;
				}
				event.preventDefault();
				const box = panel.getBoundingClientRect();
				state = Object.assign( {}, state, {
					x: box.left + moves[ event.key ][ 0 ],
					y: box.top + moves[ event.key ][ 1 ],
				} );
				place();
				state = Object.assign( {}, state, {
					x: parseInt( panel.style.left, 10 ),
					y: parseInt( panel.style.top, 10 ),
				} );
				save();
			} );
		}

		if ( reset ) {
			// Reset: back to the default place (beside the content, in the page margin), unfolded.
			reset.addEventListener( 'click', () => {
				state = { folded: false };
				panel.style.width = '';
				panel.style.height = '';
				setFolded( false );
				save();
				place();
			} );
		}

		if ( fold ) {
			fold.addEventListener( 'click', () => {
				state = Object.assign( {}, state, {
					folded: ! panel.classList.contains( 'is-folded' ),
				} );
				setFolded( state.folded );
				size();
				save();
				schedule();
			} );
		}

		// The theme's shop filters follow (and the last value written is remembered, to see the shop's own changes).
		function share( layout ) {
			if ( ! themed || ! TO_THEME[ layout ] ) {
				return;
			}
			try {
				root.localStorage.setItem( FILTERS, TO_THEME[ layout ] );
				root.localStorage.setItem(
					key + ':filters',
					TO_THEME[ layout ]
				);
			} catch ( e ) {
				// No storage: this page only.
			}
		}
		// The visitor's choice, kept for the next page.
		function choose( layout ) {
			share( layout );
			doc.cookie =
				'rooster_lms_dock_' +
				name +
				'=' +
				layout +
				';path=/;max-age=31536000;SameSite=Lax';
			setLayout( layout );
		}

		// The visitor's layout: floating, docked left or docked right (the cookie draws it on the next page).
		function setLayout( layout ) {
			const mode = layout === 'floating' ? 'floating' : 'fixed';
			const side = layout === 'left' ? 'left' : 'right';
			[ 'floating', 'fixed', 'left', 'right' ].forEach( ( c ) =>
				dock.classList.remove( 'rooster-lms-dock--' + c )
			);
			dock.classList.add(
				'rooster-lms-dock--' + mode,
				'rooster-lms-dock--' + side
			);
			dock.setAttribute( 'data-rl-dock-mode', mode );
			dock.setAttribute( 'data-rl-dock-side', side );
			dock.setAttribute( 'data-rl-dock-layout', layout );
			layouts.forEach( ( b ) =>
				b.setAttribute(
					'aria-pressed',
					b.getAttribute( 'data-rl-dock-set' ) === layout
						? 'true'
						: 'false'
				)
			);
			place();
		}

		layouts.forEach( ( b ) =>
			b.addEventListener( 'click', () => {
				choose( b.getAttribute( 'data-rl-dock-set' ) );
				b.focus();
			} )
		);

		// A page from a page cache shows the default layout: the visitor's own (the cookie) replaces it.
		const chosen = new RegExp(
			'(?:^|; )rooster_lms_dock_' + name + '=(floating|left|right)(?:;|$)'
		).exec( doc.cookie );
		if (
			chosen &&
			chosen[ 1 ] !== dock.getAttribute( 'data-rl-dock-layout' )
		) {
			setLayout( chosen[ 1 ] );
		}
		// The shop's filters moved since this browser last wrote the shared choice: the navigator follows.
		if ( themed ) {
			let theirs = '';
			let mine = '';
			try {
				theirs = root.localStorage.getItem( FILTERS ) || '';
				mine = root.localStorage.getItem( key + ':filters' ) || '';
			} catch ( e ) {
				theirs = '';
			}
			if ( FROM_THEME[ theirs ] && theirs !== mine ) {
				choose( FROM_THEME[ theirs ] );
			}
		}
		// The corner's size (undocked): the browser writes it on the panel; kept a moment after the visitor stops.
		if ( root.ResizeObserver ) {
			let wait = 0;
			new root.ResizeObserver( () => {
				root.clearTimeout( wait );
				wait = root.setTimeout( () => {
					// The cheap tests first: a phone, a docked or folded panel reads no layout.
					if (
						! floating() ||
						state.folded ||
						( narrow && narrow.matches ) ||
						( ! panel.style.width && ! panel.style.height )
					) {
						return;
					}
					const w = panel.offsetWidth;
					const h = panel.offsetHeight;
					if (
						Math.abs( w - ( state.w || 0 ) ) < 4 &&
						Math.abs( h - ( state.h || 0 ) ) < 4
					) {
						return;
					}
					state = Object.assign( {}, state, { w, h } );
					save();
				}, 300 );
			} ).observe( panel );
		}
		setFolded( state.folded );
		// Keeps the server's cookie in step with what this browser remembers.
		save();
		place();
		dock.classList.add( 'is-ready' );
		dock.setAttribute( 'data-ready', '' );
		// The head now shows: place again with the final height (same frame, before paint).
		place();
		root.addEventListener( 'resize', schedule );
		root.addEventListener(
			'scroll',
			() => {
				if ( floating() && ! placed() ) {
					schedule();
				}
			},
			{ passive: true }
		);
		if ( narrow && narrow.addEventListener ) {
			narrow.addEventListener( 'change', schedule );
		}
	}

	// A docked course or lesson aside (lesson-layout.css): one sticky unit with no scroll bar of its own (the owner,
	// 28 Oct 2026). Fitting the window, it sticks under its top; taller, its top is the window's height less its own,
	// so its end sticks to the window's bottom and the page's scroll reads all of it. Without this script it stays in
	// the page's flow. Below STICKY (lesson-layout.css's sticky asides) it reads and writes nothing: a phone's aside is in
	// the page's flow anyway.
	const ASIDE =
		'.rooster-lms-dock--fixed > .rooster-lms-dock__panel:is(.rooster-lms-lesson-layout__aside, .rooster-lesson__aside, .rooster-lms-course-layout__aside, .rooster-course__aside)';
	const STICKY = '(min-width: 1024px)';
	const stuck = new WeakSet();

	function stick( doc ) {
		if ( typeof root.ResizeObserver !== 'function' ) {
			return;
		}
		const asides = Array.from( doc.querySelectorAll( ASIDE ) ).filter(
			( panel ) => ! stuck.has( panel )
		);
		if ( ! asides.length ) {
			return;
		}
		const wide = root.matchMedia ? root.matchMedia( STICKY ) : null;
		const place = ( panel ) => {
			if ( wide && ! wide.matches ) {
				return;
			}
			const top = topLimit( doc ) + MARGIN;
			const fit = root.innerHeight - panel.offsetHeight - 2 * MARGIN;
			panel.style.setProperty(
				'--rl-aside-top',
				Math.min( top, fit ) + 'px'
			);
			panel.classList.add( 'is-sticky' );
		};
		const observer = new root.ResizeObserver( ( entries ) =>
			entries.forEach( ( entry ) => place( entry.target ) )
		);
		asides.forEach( ( panel ) => {
			stuck.add( panel );
			observer.observe( panel );
		} );
		root.addEventListener( 'resize', () => asides.forEach( place ) );
	}

	/**
	 * Sets up every dock in a scope.
	 *
	 * @param {Document|Element} scope Document or element.
	 */
	function init( scope ) {
		Array.prototype.forEach.call(
			scope.querySelectorAll( '[data-rl-dock]' ),
			setup
		);
		stick( scope.ownerDocument || scope );
	}

	return { init, clamp, defaultPlace };
} );
