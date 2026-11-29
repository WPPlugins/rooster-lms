/**
 * Part D of the block fixes (27 Nov 2026): under Rooster Zero H5P's sheets are a vendor's, in `rooster.vendor`. A
 * library that links a sheet of its own at run time (TimelineJS's css/timeline.css) would add it unlayered, and an
 * unlayered sheet beats every layer: its rules would win over the library's other rules and the look's, which it met
 * by weight before. The server names such sheets and their layered copies (H5PIntegration.rooster.layered: the sheet's
 * address => its copy's, H5P\Player::RUNTIME_SHEETS). As the library adds the link, the copy is linked right after it,
 * so it ranks where the sheet did, and the sheet itself applies to nothing (media="not all"): the library's loader
 * still finds its sheet among the page's (TimelineJS's LazyLoad waits for a sheet with that address, so the address
 * itself is never changed).
 */

/**
 * The layered copy of a sheet's address, or null.
 *
 * @param {string}                 href The link's address.
 * @param {Object<string, string>} map  Sheet address => copy address.
 * @param {string}                 base The page's address (relative links).
 * @return {?string} The copy's address.
 */
export function copyOf( href, map, base ) {
	let path;
	try {
		path = new URL( href, base ).pathname;
	} catch ( e ) {
		return null;
	}
	for ( const [ sheet, copy ] of Object.entries( map || {} ) ) {
		try {
			if ( new URL( sheet, base ).pathname === path ) {
				return copy;
			}
		} catch ( e ) {}
	}
	return null;
}

/**
 * Links the layered copy after every stylesheet link a script adds to the head, where the server named one, and
 * turns the link it follows off.
 *
 * @param {Window}                 win Window.
 * @param {Object<string, string>} map Sheet address => copy address.
 * @return {boolean} Whether it watches.
 */
export function layerSheets( win, map ) {
	const doc = win && win.document;
	if (
		! doc ||
		! doc.head ||
		! map ||
		! Object.keys( map ).length ||
		'function' !== typeof win.MutationObserver
	) {
		return false;
	}
	new win.MutationObserver( ( records ) => {
		records.forEach( ( record ) =>
			record.addedNodes.forEach( ( node ) => {
				if (
					node.nodeName === 'LINK' &&
					/(^|\s)stylesheet(\s|$)/i.test( node.rel || '' )
				) {
					const copy = copyOf( node.href, map, doc.baseURI );
					if ( copy ) {
						const link = doc.createElement( 'link' );
						link.rel = 'stylesheet';
						link.href = copy;
						node.media = 'not all';
						node.after( link );
					}
				}
			} )
		);
	} ).observe( doc.head, { childList: true } );
	return true;
}
