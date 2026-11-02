/**
 * The view nonce (0.69.0, the wordpress.org review; docs/CONTRACT.md §1): a Rooster screen reads its view arguments
 * (tab, filters, search, page number, the object it shows) only when its address carries rooster_view, the person's
 * nonce. On every wp-admin screen, a link or a GET form to a Rooster page gets the current one when it is followed
 * (click, middle click, context menu, drag) or sent: one a product, a script or another plugin built without it, or
 * with an older one (a cached fragment). The address bar keeps the current one when the server verified the one it
 * came with, so a reload keeps the view. Data: window.roosterAdminView (Request::view_data()): nonce, pages (the
 * Rooster pages' slugs), admin (wp-admin's path), ok.
 */
( function ( root ) {
	const doc = root.document;
	const view = root.roosterAdminView;
	if ( ! doc || ! view || ! view.nonce || ! Array.isArray( view.pages ) || ! view.pages.length || ! root.URL || root.roosterAdminViewReady ) {
		return;
	}
	root.roosterAdminViewReady = true;
	const pages = new Set( view.pages );
	const adminPath = new URL( view.admin || '/wp-admin/', root.location.href ).pathname;
	const ours = ( url ) => url.origin === root.location.origin && url.pathname.startsWith( adminPath ) && pages.has( url.searchParams.get( 'page' ) || '' );
	const parse = ( href ) => {
		try {
			return new URL( href, root.location.href );
		} catch ( e ) {
			return null;
		}
	};
	const signLink = ( link ) => {
		const url = parse( link.getAttribute( 'href' ) || '' );
		if ( url && ours( url ) && url.searchParams.get( 'rooster_view' ) !== view.nonce ) {
			url.searchParams.set( 'rooster_view', view.nonce );
			link.setAttribute( 'href', url.href );
		}
	};
	const signForm = ( form ) => {
		if ( 'get' !== ( form.getAttribute( 'method' ) || 'get' ).toLowerCase() ) {
			return;
		}
		const url = parse( form.getAttribute( 'action' ) || root.location.href );
		const page = form.querySelector( 'input[name="page"]' );
		if ( ! url || url.origin !== root.location.origin || ! url.pathname.startsWith( adminPath ) || ! pages.has( page ? page.value : url.searchParams.get( 'page' ) || '' ) ) {
			return;
		}
		let field = form.querySelector( 'input[name="rooster_view"]' );
		if ( ! field ) {
			field = doc.createElement( 'input' );
			field.type = 'hidden';
			field.name = 'rooster_view';
			form.appendChild( field );
		}
		field.value = view.nonce;
	};
	const onLink = ( event ) => {
		const link = event.target && event.target.closest ? event.target.closest( 'a[href]' ) : null;
		if ( link ) {
			signLink( link );
		}
	};
	[ 'click', 'auxclick', 'contextmenu', 'dragstart' ].forEach( ( type ) => doc.addEventListener( type, onLink, true ) );
	doc.addEventListener( 'submit', ( event ) => event.target && 'FORM' === event.target.tagName && signForm( event.target ), true );
	const here = parse( root.location.href );
	if ( view.ok && here && ours( here ) && here.searchParams.get( 'rooster_view' ) !== view.nonce && root.history && root.history.replaceState ) {
		here.searchParams.set( 'rooster_view', view.nonce );
		root.history.replaceState( root.history.state, '', here.href );
	}
	root.roosterAdminView.sign = signLink; // a script that builds links may sign one at once (roosterAdminView.sign( a ))
} )( typeof window !== 'undefined' ? window : this );
