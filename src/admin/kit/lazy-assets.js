/**
 * Kit (W2 cb4): loads WordPress scripts and styles on demand from a manifest printed by the server
 * (CourseBuilder\PortalEditor::manifest(): {scripts: [{handle, src, before, after}], styles: [{handle, href,
 * inline}]}, in dependency order, the ones the page already has left out). Every script is preloaded at once (the
 * browser fetches them in parallel), then each runs in order with its inline parts (translations, settings) around
 * it, as WordPress prints them. Handles already on the page (an element with WordPress's id) are skipped.
 */

const DONE = new Map();

/**
 * Appends an inline script (runs at once).
 *
 * @param {Document} doc  Document.
 * @param {string}   code Code.
 * @param {string}   id   Element id.
 */
function inline( doc, code, id ) {
	if ( ! code ) {
		return;
	}
	const el = doc.createElement( 'script' );
	el.id = id;
	el.text = code;
	doc.head.appendChild( el );
}

/**
 * Appends a script and waits for it.
 *
 * @param {Document} doc    Document.
 * @param {string}   src    URL.
 * @param {string}   handle Handle.
 * @return {Promise} Loaded.
 */
function external( doc, src, handle ) {
	return new Promise( ( resolve, reject ) => {
		const el = doc.createElement( 'script' );
		el.id = handle + '-js';
		el.src = src;
		el.async = false;
		el.onload = () => resolve();
		el.onerror = () =>
			reject( new Error( 'The editor could not load ' + handle + '.' ) );
		doc.head.appendChild( el );
	} );
}

/**
 * The style element of the Designer's shield on a front-end page (PHP CourseBuilder\Portal\StyleShield::STYLE_ID)
 * and its cascade layer (StyleShield::LAYER).
 */
export const SHIELD_ID = 'rooster-lms-designer-shield-inline-css';
export const SHIELD_LAYER = 'rooster-lms-designer';

/**
 * W2-LEFT 5: where the shield keeps the theme off the Designer, a stylesheet loaded now is imported once more into
 * its cascade layer (the shield rolls the Designer's elements back to that layer), so WordPress's own dialogs the
 * portal editor opens on <body> (core's Modal: a block's "Rename") keep their styles and lose the theme's.
 *
 * @param {Document} doc Document.
 * @param {Object}   s   Style {handle, href, inline}.
 */
function addLayered( doc, s ) {
	if ( ! doc.getElementById( SHIELD_ID ) ) {
		return;
	}
	const style = doc.createElement( 'style' );
	style.id = s.handle + '-layer-css';
	style.textContent =
		( s.href
			? '@import url("' +
			  String( s.href ).replace( /["\\\n\r]/g, '' ) +
			  '") layer(' +
			  SHIELD_LAYER +
			  ');'
			: '' ) +
		( s.inline ? '@layer ' + SHIELD_LAYER + '{' + s.inline + '}' : '' );
	doc.head.appendChild( style );
}

/**
 * Adds the styles (links and their inline parts).
 *
 * @param {Document} doc    Document.
 * @param {Array}    styles Styles.
 */
function addStyles( doc, styles ) {
	( styles || [] ).forEach( ( s ) => {
		if ( doc.getElementById( s.handle + '-css' ) ) {
			return;
		}
		if ( s.href ) {
			const link = doc.createElement( 'link' );
			link.id = s.handle + '-css';
			link.rel = 'stylesheet';
			link.href = s.href;
			doc.head.appendChild( link );
		}
		if ( s.inline ) {
			const style = doc.createElement( 'style' );
			style.id = s.handle + '-inline-css';
			style.textContent = s.inline;
			doc.head.appendChild( style );
		}
		if ( s.href || s.inline ) {
			addLayered( doc, s );
		}
	} );
}

/**
 * Loads a manifest once per page.
 *
 * @param {Object}   manifest Manifest.
 * @param {Document} [doc]    Document.
 * @return {Promise} Everything loaded.
 */
export function loadManifest( manifest, doc = document ) {
	if ( ! manifest || ! Array.isArray( manifest.scripts ) ) {
		return Promise.reject(
			new Error( 'No editor manifest on this page.' )
		);
	}
	if ( DONE.has( manifest ) ) {
		return DONE.get( manifest );
	}
	addStyles( doc, manifest.styles );
	const todo = manifest.scripts.filter(
		( s ) => ! doc.getElementById( s.handle + '-js' )
	);
	todo.forEach( ( s ) => {
		if ( s.src ) {
			const link = doc.createElement( 'link' );
			link.rel = 'preload';
			link.as = 'script';
			link.href = s.src;
			doc.head.appendChild( link );
		}
	} );
	const run = todo.reduce(
		( chain, s ) =>
			chain.then( () => {
				inline( doc, s.before, s.handle + '-js-before' );
				return (
					s.src ? external( doc, s.src, s.handle ) : Promise.resolve()
				).then( () => inline( doc, s.after, s.handle + '-js-after' ) );
			} ),
		Promise.resolve()
	);
	const promise = run.catch( ( error ) => {
		DONE.delete( manifest );
		throw error;
	} );
	DONE.set( manifest, promise );
	return promise;
}
