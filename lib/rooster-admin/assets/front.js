/**
 * The storefront's base (0.75.0, front-app.php; CONTRACT §1 "An application page"): what the page board's moves
 * (assets/board.js) and a page's windows (assets/windows.js) take from the chrome's script in the admin, and nothing
 * else: `roosterAdmin.prefs.save` (one preference to the prefs route, the wp_rest nonce in the header; POST with the
 * value, DELETE without; `extra` adds arguments: a board's key), `roosterAdmin.prefs.pending` (nothing is kept across
 * pages on the storefront: null), `roosterAdmin.announce` (a polite live region); and the kit's dialogs open and close
 * (`[data-ra-dialog]`, `[data-ra-dialog-close]`). Its data, printed before it: window.roosterAdminFront = { rest,
 * nonce, product, failed }. Registered by rooster_admin_front() with `dialogs`, the board or the windows component, and
 * loaded by `dialogs` or through a component's script's dependency, so a page with none of them never carries it.
 * No chrome, no jQuery.
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	const data = root.roosterAdminFront || {};
	if ( ! doc || ! data.rest ) {
		return;
	}
	const api = ( root.roosterAdmin = root.roosterAdmin || {} );
	let live = null;
	function announce( text ) {
		if ( ! live ) {
			live = doc.createElement( 'p' );
			live.className = 'screen-reader-text';
			live.setAttribute( 'aria-live', 'polite' );
			doc.body.appendChild( live );
		}
		live.textContent = '';
		root.setTimeout( () => {
			live.textContent = text;
		}, 30 );
	}
	function save( key, value, extra, options ) {
		const remove = null === value;
		const more = Object.entries( extra || {} );
		const product = data.product || '';
		const url = remove
			? data.rest + ( data.rest.includes( '?' ) ? '&' : '?' ) + 'key=' + encodeURIComponent( key ) + '&product=' + encodeURIComponent( product ) + more.map( ( [ k, v ] ) => '&' + encodeURIComponent( k ) + '=' + encodeURIComponent( v ) ).join( '' )
			: data.rest;
		const init = Object.assign( { method: remove ? 'DELETE' : 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': data.nonce || '', Accept: 'application/json' } }, options || {} );
		if ( ! remove ) {
			init.headers[ 'Content-Type' ] = 'application/json';
			init.body = JSON.stringify( Object.assign( { key, product, value }, extra || {} ) );
		}
		return root.fetch( url, init ).then( ( response ) => {
			if ( ! response.ok ) {
				announce( data.failed || '' );
				throw new Error( String( response.status ) );
			}
			return response.json();
		} );
	}
	api.prefs = api.prefs || { save, pending: () => null };
	api.announce = api.announce || announce;
	// The kit's dialogs (Ui::dialog(); FB10: a <dialog>, never the browser's confirm()): opened by any [data-ra-dialog="<id>"]
	// control, closed by [data-ra-dialog-close]; the confirming button is the screen's own (a form's submit, a link).
	doc.addEventListener( 'click', ( event ) => {
		const opener = event.target.closest( '[data-ra-dialog]' );
		if ( opener ) {
			const dialog = doc.getElementById( opener.getAttribute( 'data-ra-dialog' ) || '' );
			if ( dialog && dialog.showModal ) {
				event.preventDefault();
				dialog.showModal();
			}
			return;
		}
		const closer = event.target.closest( '[data-ra-dialog-close]' );
		if ( closer ) {
			const dialog = closer.closest( 'dialog' );
			if ( dialog ) {
				event.preventDefault();
				dialog.close();
			}
		}
	} );
} )( window );
