/**
 * Accessibility repairs of the H5P libraries' markup (the Rooster Zero brief, item 18; axe on the showcase), applied to
 * what the libraries build and rebuild (retry, show solution, reorder):
 *
 * - `aria-dropeffect` and `aria-grabbed` (deprecated in ARIA 1.1; Drag the Words sets them on its drop zones, where
 *   they are not allowed) are removed;
 * - a multiple-answer choice is `li[role="checkbox"]`, a role a list item cannot take: it becomes `role="option"`
 *   (aria-checked, which the library keeps setting, is allowed there) inside a listbox that allows several;
 * - Sort the Paragraphs puts `role="listitem"` items in a `role="application"` container: the container becomes the
 *   list they need;
 * - a button whose `aria-label` leaves out its visible text ("Check answer" labelled "Check the answers. …") gets the
 *   visible text first, so voice control finds it by what it shows;
 * - Drag the Words' labelled drop zones get a role, Single Choice Set's radios their aria-checked, Find the Hotspot's
 *   picture an empty alt, an unnamed listbox (Image Sequencing) the question's task text as its name, and a viewport
 *   meta that forbids zooming goes.
 */

export const DEPRECATED = [ 'aria-dropeffect', 'aria-grabbed' ];

const CHOICE = 'li.h5p-answer[role="checkbox"]';
const SORT_LIST = '.h5p-sort-paragraphs-list[role="application"]';
const LABELLED =
	'.h5p-content button[aria-label], button.h5p-joubelui-button[aria-label]';

/**
 * The elements of a subtree (the root included) that match a selector.
 *
 * @param {Element|Document} root     Root.
 * @param {string}           selector Selector.
 * @return {Element[]} Elements.
 */
function within( root, selector ) {
	const found = Array.prototype.slice.call(
		root.querySelectorAll( selector )
	);
	if ( root.matches && root.matches( selector ) ) {
		found.push( root );
	}
	return found;
}

/**
 * A button's label with its visible text first, or null when it holds it already.
 *
 * @param {string} text  Visible text.
 * @param {string} label The aria-label.
 * @return {string|null} New label.
 */
export function labelWithText( text, label ) {
	const visible = String( text || '' )
		.replace( /\s+/g, ' ' )
		.trim();
	const current = String( label || '' );
	if (
		! visible ||
		current.toLowerCase().indexOf( visible.toLowerCase() ) >= 0
	) {
		return null;
	}
	return visible + '. ' + current;
}

/**
 * Repairs a subtree (the root included).
 *
 * @param {Element|Document|null} root Root.
 */
export function tidy( root ) {
	if ( ! root || ! root.querySelectorAll ) {
		return;
	}
	within( root, '[aria-dropeffect], [aria-grabbed]' ).forEach( ( el ) =>
		DEPRECATED.forEach( ( name ) => el.removeAttribute( name ) )
	);
	within( root, CHOICE ).forEach( ( li ) => {
		li.setAttribute( 'role', 'option' );
		const list = li.parentElement;
		if ( list && list.getAttribute( 'role' ) !== 'listbox' ) {
			list.setAttribute( 'role', 'listbox' );
			list.setAttribute( 'aria-multiselectable', 'true' );
		}
	} );
	// The items stay list items (they hold their own move buttons, which an option may not); their container is the
	// list they need (a list does not take the keys from the widget the way an application does: the items are
	// focusable and the widget's own keys work once one has the focus).
	within( root, SORT_LIST ).forEach( ( list ) =>
		list.setAttribute( 'role', 'list' )
	);
	within( root, LABELLED ).forEach( ( button ) => {
		const next = labelWithText(
			button.textContent,
			button.getAttribute( 'aria-label' )
		);
		if ( null !== next ) {
			button.setAttribute( 'aria-label', next );
		}
	} );
	// Drag the Words: a labelled drop zone without a role (a name needs a role to belong to).
	within( root, '.ui-droppable[aria-label]:not([role])' ).forEach( ( zone ) =>
		zone.setAttribute( 'role', 'group' )
	);
	// Single Choice Set: its radios carry no aria-checked (the state is a class).
	within(
		root,
		'li.h5p-sc-alternative[role="radio"]:not([aria-checked])'
	).forEach( ( radio ) =>
		radio.setAttribute(
			'aria-checked',
			radio.classList.contains( 'h5p-sc-selected' ) ? 'true' : 'false'
		)
	);
	// Image Sequencing: the alt text sits on the picture's wrapper (where it means nothing): it moves to the picture.
	within( root, '[alt] > img:not([alt])' ).forEach( ( img ) => {
		const wrap = img.parentElement;
		if ( wrap && wrap.tagName !== 'IMG' ) {
			img.setAttribute( 'alt', wrap.getAttribute( 'alt' ) || '' );
			wrap.removeAttribute( 'alt' );
		}
	} );
	// Find the Hotspot: the picture has no alt; the question's text says what to find.
	within( root, 'img.hotspot-image:not([alt])' ).forEach( ( img ) =>
		img.setAttribute( 'alt', '' )
	);
	// A listbox without a name (Image Sequencing's sortable list): named by the question's task text.
	within(
		root,
		'.h5p-content [role="listbox"]:not([aria-label]):not([aria-labelledby])'
	).forEach( ( box ) => {
		const content = box.closest( '.h5p-content' );
		const task = content
			? Array.prototype.slice
					.call(
						content.querySelectorAll(
							'.h5p-question-introduction, [class*="task-description"], [class*="taskDescription"], .h5p-question-content p'
						)
					)
					.find(
						( el ) =>
							el.textContent.trim() !== '' && ! box.contains( el )
					)
			: null;
		if ( ! task ) {
			return;
		}
		if ( ! task.id ) {
			uid += 1;
			task.id = 'rl-h5p-task-' + uid;
		}
		box.setAttribute( 'aria-labelledby', task.id );
	} );
}

let uid = 0;

/**
 * A viewport meta that forbids zooming (a library adds one for its full screen): removed when the page has another,
 * else made to allow zooming (axe meta-viewport).
 *
 * @param {Document} doc Document.
 */
export function viewport( doc ) {
	const metas = Array.prototype.slice.call(
		doc.querySelectorAll( 'meta[name="viewport"]' )
	);
	metas.forEach( ( meta ) => {
		const content = String( meta.getAttribute( 'content' ) || '' );
		if (
			! /user-scalable\s*=\s*(0|no)\b|maximum-scale\s*=\s*1(\.0*)?\s*(,|$)/i.test(
				content
			)
		) {
			return;
		}
		if ( metas.length > 1 ) {
			meta.remove();
			metas.splice( metas.indexOf( meta ), 1 );
			return;
		}
		meta.setAttribute( 'content', 'width=device-width, initial-scale=1' );
	} );
}

/**
 * Repairs the document now and whatever the libraries add or change later.
 *
 * @param {Document} doc Document.
 * @return {MutationObserver|null} The observer.
 */
export function watch( doc ) {
	tidy( doc );
	const Observer = doc.defaultView && doc.defaultView.MutationObserver;
	if ( ! Observer || ! doc.body ) {
		return null;
	}
	viewport( doc );
	if ( doc.head ) {
		new Observer( () => viewport( doc ) ).observe( doc.head, {
			childList: true,
		} );
	}
	const observer = new Observer( ( mutations ) => {
		mutations.forEach( ( m ) => {
			if ( m.type === 'attributes' ) {
				if ( DEPRECATED.indexOf( m.attributeName ) >= 0 ) {
					if ( m.target.hasAttribute( m.attributeName ) ) {
						m.target.removeAttribute( m.attributeName );
					}
					return;
				}
				// A role or label set again (retry, reorder): repair the element and its list.
				tidy( m.target.parentElement || m.target );
				return;
			}
			m.addedNodes.forEach( ( node ) => {
				if ( node.nodeType === 1 ) {
					tidy( node.parentElement || node );
				}
			} );
		} );
	} );
	observer.observe( doc.body, {
		subtree: true,
		childList: true,
		attributes: true,
		attributeFilter: DEPRECATED.concat( [ 'role', 'aria-label' ] ),
	} );
	return observer;
}
