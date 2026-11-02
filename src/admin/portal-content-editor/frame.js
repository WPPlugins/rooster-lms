/**
 * W2 gaps 2 (CB-4 open findings): the portal editor in a document of its own (an iframe). On the front end the
 * theme's stylesheets reached the editor's toolbar, panels and popovers; in its own document only the editor's
 * stylesheets apply. They are copied in from the page (WordPress printed them, or kit/lazy-assets.js added them from
 * the manifest): the manifest's `frame` names their handles (PHP CourseBuilder\PortalEditor::frame_styles()).
 */

/** The editor's document. */
export const FRAME_DOC =
	'<!DOCTYPE html><html class="rl-pce-html"><head><meta charset="utf-8"></head><body class="rl-pce-doc"></body></html>';

/**
 * Copies stylesheets by handle from one document to another (WordPress's ids: `<handle>-css` for the link,
 * `<handle>-inline-css` for its inline part), in the order given; those already there are skipped.
 *
 * @param {Document}      from    The page.
 * @param {Document}      to      The editor's document.
 * @param {Array<string>} handles Style handles.
 * @return {number} Elements copied.
 */
export function copyStyles( from, to, handles ) {
	let copied = 0;
	( handles || [] ).forEach( ( handle ) => {
		[ handle + '-css', handle + '-inline-css' ].forEach( ( id ) => {
			const node = from.getElementById( id );
			if ( node && ! to.getElementById( id ) ) {
				to.head.appendChild( to.importNode( node, true ) );
				copied++;
			}
		} );
	} );
	return copied;
}

/**
 * Makes the editor's frame in an element; ready( doc ) runs once its document is there (with the page's language,
 * direction and the editor's stylesheets).
 *
 * @param {Element}       el      Host element.
 * @param {string}        title   The frame's accessible name.
 * @param {Array<string>} handles Style handles (the manifest's `frame`).
 * @param {Function}      ready   ( doc ).
 * @return {Function} Removes the frame.
 */
export function createFrame( el, title, handles, ready ) {
	const page = el.ownerDocument;
	const frame = page.createElement( 'iframe' );
	frame.className = 'rl-pce-frame';
	frame.title = title;
	let done = false;
	frame.addEventListener( 'load', () => {
		const doc = frame.contentDocument;
		if ( done || ! doc || ! doc.body ) {
			return;
		}
		done = true;
		doc.documentElement.lang = page.documentElement.lang || '';
		doc.documentElement.dir = page.documentElement.dir || 'ltr';
		copyStyles( page, doc, handles );
		ready( doc );
	} );
	frame.srcdoc = FRAME_DOC;
	el.appendChild( frame );
	return () => {
		done = true;
		frame.remove();
	};
}
