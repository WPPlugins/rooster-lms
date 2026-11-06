/**
 * A row's menu (0.79.0, Ui::row_menu(), CONTRACT §8.5; Rooster LMS's request, the owner's go of 6 Nov 2026): the "⋮"
 * button opens the row's actions as a list. The server prints both, and the browser's popover opens and closes it
 * (the button again, Escape, a click outside) and keeps one list open at a time. This script places the list under its
 * button, its end edge on the button's (the table's middle side), inside the window: above the button where the room
 * below is short, shifted where the window is narrow; it keeps it there while a frame or the page scrolls and closes it
 * when the button scrolls out of its frame. It keeps aria-expanded and gives the list the menu's keys: Enter, Space or
 * Down on the button opens it on the first item, Up on the last; Down, Up, Home, End and a letter move; Space acts on a
 * link item as Enter does; Escape closes it and the focus goes back to the button; Tab closes it and goes on from the
 * button. A click on an item closes the list; a disabled item does nothing. Placed by the script in every browser, not
 * by CSS anchor positioning (Firefox's ESR lacks it). Delegated: a list a script or a REST answer draws later works
 * with nothing to call. roosterAdminRowMenu.open( wrap, 'first'|'last' ) and .close( wrap, focus ) for a product's own.
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	if ( ! doc || root.roosterAdminRowMenu || ! root.HTMLElement || ! ( 'showPopover' in root.HTMLElement.prototype ) ) {
		return; // without the popover the list shows in its place, its items plain links and buttons
	}
	const WRAP = '[data-ra-rowmenu]';
	const LIST = WRAP + ' > [role="menu"][popover]';
	const ITEM = '[role="menuitem"]';
	const GAP = 4; // between the button and the list
	const EDGE = 8; // the room kept to the window's edges
	let open = null; // the open menu: { button, list }
	let focusOn = 'first'; // the item the next opening focuses: first or last
	let pending = 0; // a placement waiting for the next frame

	const partsOf = ( wrap ) => {
		const button = wrap ? wrap.querySelector( ':scope > button[popovertarget]' ) : null;
		const list = button ? doc.getElementById( button.getAttribute( 'popovertarget' ) || '' ) : null;
		return button && list ? { button, list } : null;
	};
	const isList = ( node ) => !! ( node && node.matches && node.matches( LIST ) );
	const isOpen = ( list ) => list.matches( ':popover-open' );
	const itemsOf = ( list ) => Array.from( list.querySelectorAll( ITEM ) );
	const enabled = ( item ) => 'true' !== item.getAttribute( 'aria-disabled' );
	const room = () => ( { width: doc.documentElement.clientWidth || root.innerWidth, height: doc.documentElement.clientHeight || root.innerHeight } );

	// The list under its button, its end edge on the button's (its start edge where that leaves the window); above the
	// button where the room below is short and the room above is larger; never past the window's edges.
	function place( button, list ) {
		const at = button.getBoundingClientRect();
		const win = room();
		const rtl = 'rtl' === root.getComputedStyle( button ).direction;
		list.style.removeProperty( '--ra-max-h' );
		list.classList.add( 'is-placed' );
		const box = list.getBoundingClientRect();
		const fits = ( x ) => x >= EDGE && x + box.width <= win.width - EDGE;
		const end = rtl ? at.left : at.right - box.width;
		const start = rtl ? at.right - box.width : at.left;
		const left = Math.max( EDGE, Math.min( fits( end ) || ! fits( start ) ? end : start, win.width - EDGE - box.width ) );
		const below = win.height - at.bottom - GAP - EDGE;
		const above = at.top - GAP - EDGE;
		const up = box.height > below && above > below;
		const most = Math.max( 96, Math.floor( up ? above : below ) );
		list.style.setProperty( '--ra-left', Math.round( left ) + 'px' );
		list.style.setProperty( '--ra-top', Math.round( up ? at.top - GAP - Math.min( box.height, most ) : at.bottom + GAP ) + 'px' );
		list.style.setProperty( '--ra-max-h', most + 'px' );
	}

	// Whether the button is still in view: inside the window and inside every frame that clips it (a scrolled table's).
	function inView( button ) {
		const r = button.getBoundingClientRect();
		const x = ( r.left + r.right ) / 2;
		const y = ( r.top + r.bottom ) / 2;
		const win = room();
		if ( ! r.width || x < 0 || y < 0 || x > win.width || y > win.height ) {
			return false;
		}
		for ( let node = button.parentElement; node && node !== doc.body; node = node.parentElement ) {
			const style = root.getComputedStyle( node );
			if ( 'visible' !== style.overflowX || 'visible' !== style.overflowY ) {
				const b = node.getBoundingClientRect();
				if ( x < b.left || x > b.right || y < b.top || y > b.bottom ) {
					return false;
				}
			}
		}
		return true;
	}

	function focusItem( list, which ) {
		const all = itemsOf( list );
		const live = all.filter( enabled );
		const item = 'last' === which ? live[ live.length - 1 ] || all[ all.length - 1 ] : live[ 0 ] || all[ 0 ];
		if ( item ) {
			item.focus( { preventScroll: true } );
		}
	}

	function show( parts, which ) {
		if ( isOpen( parts.list ) ) {
			focusItem( parts.list, which );
			return;
		}
		focusOn = which;
		parts.list.showPopover( { source: parts.button } ); // the button as its invoker, as a click on it would make it
	}

	// The focus goes to the button first, so the browser's own return of the focus has nothing left to do.
	function hide( parts, focus ) {
		if ( focus ) {
			parts.button.focus( { preventScroll: true } );
		}
		if ( isOpen( parts.list ) ) {
			parts.list.hidePopover();
		}
	}

	// Opening: placed in the frame after the browser shows it, before that frame paints (the first paint is the final
	// place), then the first item (or the last) takes the focus.
	doc.addEventListener(
		'beforetoggle',
		( event ) => {
			const list = event.target;
			const parts = isList( list ) ? partsOf( list.parentElement ) : null;
			if ( ! parts ) {
				return;
			}
			parts.button.setAttribute( 'aria-expanded', 'open' === event.newState ? 'true' : 'false' );
			if ( 'open' !== event.newState ) {
				return;
			}
			const which = focusOn;
			focusOn = 'first';
			open = parts;
			root.requestAnimationFrame( () => {
				if ( open !== parts || ! isOpen( list ) ) {
					return;
				}
				place( parts.button, list );
				focusItem( list, which );
			} );
		},
		true
	);
	doc.addEventListener(
		'toggle',
		( event ) => {
			const list = event.target;
			const parts = isList( list ) ? partsOf( list.parentElement ) : null;
			if ( ! parts ) {
				return;
			}
			parts.button.setAttribute( 'aria-expanded', isOpen( list ) ? 'true' : 'false' );
			if ( ! isOpen( list ) && open && open.list === list ) {
				open = null;
			}
		},
		true
	);

	// A letter moves to the next item whose label starts with it.
	function typeahead( all, at, key ) {
		if ( 1 !== key.length || ! /\S/.test( key ) ) {
			return -1;
		}
		const letter = key.toLocaleLowerCase();
		for ( let n = 1; n <= all.length; n++ ) {
			const k = ( at + n ) % all.length;
			const label = all[ k ].querySelector( '.rooster-admin-rowmenu__label' ) || all[ k ];
			if ( label.textContent.trim().toLocaleLowerCase().startsWith( letter ) ) {
				return k;
			}
		}
		return -1;
	}

	doc.addEventListener( 'keydown', ( event ) => {
		if ( event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey ) {
			return;
		}
		const target = event.target;
		const parts = target && target.closest ? partsOf( target.closest( WRAP ) ) : null;
		if ( ! parts ) {
			return;
		}
		if ( target === parts.button ) {
			if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) {
				event.preventDefault();
				show( parts, 'ArrowUp' === event.key ? 'last' : 'first' );
			}
			return; // Enter and Space are the button's own: the browser toggles the list
		}
		const item = parts.list.contains( target ) ? target.closest( ITEM ) : null;
		if ( ! item ) {
			return;
		}
		const all = itemsOf( parts.list );
		const at = all.indexOf( item );
		let go = -1;
		switch ( event.key ) {
			case 'ArrowDown':
				go = ( at + 1 ) % all.length;
				break;
			case 'ArrowUp':
				go = ( at - 1 + all.length ) % all.length;
				break;
			case 'Home':
			case 'PageUp':
				go = 0;
				break;
			case 'End':
			case 'PageDown':
				go = all.length - 1;
				break;
			case 'Escape':
				event.preventDefault();
				hide( parts, true );
				return;
			case 'Tab':
				hide( parts, true ); // not prevented: the browser's Tab goes on from the button, forwards or back
				return;
			case 'Enter':
			case ' ':
				if ( ! enabled( item ) ) {
					event.preventDefault();
				} else if ( ' ' === event.key && item.matches( 'a[href]' ) ) {
					event.preventDefault(); // a menu item acts on Space too; a link alone would scroll the page
					item.click();
				}
				return;
			default:
				go = typeahead( all, at, event.key );
		}
		if ( go >= 0 ) {
			event.preventDefault();
			all[ go ].focus();
		}
	} );

	// A click on an item: a disabled one does nothing (its reason is under it); another closes the list once it acted,
	// a button's focus back on the menu's button (a link leaves the page). A confirmation's item never gets here: the
	// confirmation takes its click first (states.js), closes the list, and gives the focus back to the button on Cancel.
	doc.addEventListener( 'click', ( event ) => {
		const item = event.target && event.target.closest ? event.target.closest( ITEM ) : null;
		const list = item ? item.closest( LIST ) : null;
		const parts = list ? partsOf( list.parentElement ) : null;
		if ( ! parts ) {
			return;
		}
		if ( ! enabled( item ) ) {
			event.preventDefault();
			return;
		}
		if ( isOpen( list ) ) {
			hide( parts, ! item.matches( 'a[href]' ) );
		}
	} );

	// A frame or the page scrolled, the window resized: the open list follows its button, once a frame; it closes
	// when the button has left its frame or the window (the focus back on the button without scrolling to it).
	function follow() {
		if ( pending || ! open ) {
			return;
		}
		pending = root.requestAnimationFrame( () => {
			pending = 0;
			if ( ! open || ! isOpen( open.list ) ) {
				return;
			}
			if ( inView( open.button ) ) {
				place( open.button, open.list );
			} else {
				hide( open, open.list.contains( doc.activeElement ) );
			}
		} );
	}
	root.addEventListener(
		'scroll',
		( event ) => {
			if ( open && ! open.list.contains( event.target ) ) {
				follow();
			}
		},
		{ capture: true, passive: true }
	);
	root.addEventListener( 'resize', follow, { passive: true } );

	root.roosterAdminRowMenu = {
		open: ( wrap, which ) => {
			const parts = partsOf( wrap );
			if ( parts ) {
				show( parts, 'last' === which ? 'last' : 'first' );
			}
		},
		close: ( wrap, focus ) => {
			const parts = partsOf( wrap );
			if ( parts ) {
				hide( parts, !! focus );
			}
		},
	};
} )( window );
