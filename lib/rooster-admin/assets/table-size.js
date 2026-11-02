/**
 * A table's text size (0.68.0, the owner: busy tables, the tiered ones especially; CONTRACT §8.2 "A table's text size";
 * Ui::text_size_button(), rooster_table_text_size_attrs()): one button cycles a table through five sizes, 100 → 110 →
 * 125 → 80 → 90 % (Shift goes back), scaling the table's body (CSS zoom: its text, its rows and its icons alike, the
 * toolbar as it was), and keeps the choice per person and table: through the library's prefs route for a signed-in
 * person (`text_sizes`, one table at a time; the button carries the route, the nonce and the product), else in the
 * browser (localStorage). The server draws a signed-in person's size (data-ra-text-size on the table); a visitor's is
 * set as this loads. Front-end safe (no admin global): the front end loads it as `rooster-table-size`. Delegated, so a
 * table drawn later has it too; enhance( scope ) sets a later table's size from the browser's choice.
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	if ( ! doc || root.roosterTableSize ) {
		return;
	}
	const ZOOM = { 1: 0.8, 2: 0.9, 3: 1, 4: 1.1, 5: 1.25 };
	const STORE = 'rooster-table-size:';
	const target = ( button ) => doc.getElementById( button.getAttribute( 'data-ra-text-size-for' ) || '' );
	const keyOf = ( button ) => button.getAttribute( 'data-ra-text-size-key' ) || button.getAttribute( 'data-ra-text-size-for' ) || '';
	// The element scaled: a library table's body (its toolbar keeps its size), else the element itself.
	const body = ( el ) => ( el.classList.contains( 'rooster-admin-table' ) && el.querySelector( ':scope > .rooster-admin-table__scroll' ) ) || el;
	const levelOf = ( el ) => {
		const n = parseInt( el ? el.getAttribute( 'data-ra-text-size' ) : '', 10 );
		return ZOOM[ n ] ? n : 3;
	};

	// A table at a level, the button saying it (its name, its tip).
	function apply( button, level ) {
		const el = target( button );
		if ( ! el ) {
			return;
		}
		el.setAttribute( 'data-ra-text-size', String( level ) );
		body( el ).style.zoom = 3 === level ? '' : String( ZOOM[ level ] ); // the stylesheet's too, where it is loaded (the first paint)
		const said = ( button.getAttribute( 'data-ra-text-size-label' ) || 'Text size: %s' ).replace( '%s', Math.round( ZOOM[ level ] * 100 ) + ' %' );
		button.setAttribute( 'aria-label', said );
		if ( button.hasAttribute( 'data-ra-tip' ) ) {
			button.setAttribute( 'data-ra-tip', said );
		}
		button.querySelectorAll( '.screen-reader-text' ).forEach( ( s ) => ( s.textContent = said ) );
	}

	// The person's choice: the prefs route, one table at a time (the latest waits for the one out; each outlives the
	// page, and what waits goes as the page leaves); a visitor's, the browser's.
	const out = {};
	function send( slot ) {
		const button = slot.button;
		const key = keyOf( button );
		const rest = button.getAttribute( 'data-ra-text-size-rest' );
		const n = slot.next;
		slot.next = null;
		slot.busy = true;
		const product = button.getAttribute( 'data-ra-text-size-product' ) || '';
		const remove = 3 === n;
		const url = remove ? rest + ( rest.includes( '?' ) ? '&' : '?' ) + 'key=text_sizes&product=' + encodeURIComponent( product ) + '&table=' + encodeURIComponent( key ) : rest;
		const init = { method: remove ? 'DELETE' : 'POST', credentials: 'same-origin', keepalive: true, headers: { 'X-WP-Nonce': button.getAttribute( 'data-ra-text-size-nonce' ) || '', Accept: 'application/json' } };
		if ( ! remove ) {
			init.headers[ 'Content-Type' ] = 'application/json';
			init.body = JSON.stringify( { key: 'text_sizes', product, table: key, value: String( n ) } );
		}
		Promise.resolve( root.fetch( url, init ) )
			.catch( () => {} )
			.then( () => {
				slot.busy = false;
				if ( null !== slot.next ) {
					send( slot );
				}
			} );
	}
	function save( button, level ) {
		const key = keyOf( button );
		if ( ! button.getAttribute( 'data-ra-text-size-rest' ) || ! root.fetch ) {
			try {
				if ( 3 === level ) {
					root.localStorage.removeItem( STORE + key );
				} else {
					root.localStorage.setItem( STORE + key, String( level ) );
				}
			} catch ( e ) {
				// Private mode or full storage: the size lasts until the page closes.
			}
			return;
		}
		const slot = out[ key ] || ( out[ key ] = { busy: false, next: null } );
		slot.next = level;
		slot.button = button;
		if ( ! slot.busy ) {
			send( slot );
		}
	}
	root.addEventListener( 'pagehide', () => Object.keys( out ).forEach( ( key ) => null !== out[ key ].next && send( out[ key ] ) ) );

	doc.addEventListener( 'click', ( event ) => {
		const button = event.target.closest && event.target.closest( '[data-ra-text-size-for]' );
		if ( ! button || ! target( button ) ) {
			return;
		}
		event.preventDefault();
		const now = levelOf( target( button ) );
		const next = event.shiftKey ? ( 1 === now ? 5 : now - 1 ) : ( 5 === now ? 1 : now + 1 );
		apply( button, next );
		save( button, next );
	} );

	// A scope's buttons: a visitor's size from the browser; a signed-in person's as the server drew it.
	function enhance( scope ) {
		( scope || doc ).querySelectorAll( '[data-ra-text-size-for]' ).forEach( ( button ) => {
			let level = levelOf( target( button ) );
			if ( ! button.getAttribute( 'data-ra-text-size-rest' ) ) {
				try {
					level = parseInt( root.localStorage.getItem( STORE + keyOf( button ) ), 10 ) || level;
				} catch ( e ) {}
			}
			apply( button, ZOOM[ level ] ? level : 3 );
		} );
	}

	root.roosterTableSize = { enhance, apply, levels: ZOOM };
	if ( 'loading' === doc.readyState ) {
		doc.addEventListener( 'DOMContentLoaded', () => enhance( doc ) );
	} else {
		enhance( doc );
	}
} )( typeof window !== 'undefined' ? window : this );
