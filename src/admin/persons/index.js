/**
 * The persons' admin script (build/admin/persons.js; PERSONS-PLAN §3, design/PERSONS-CONTRACT.md §10, track PE-A):
 * the slug that follows the name, the links and files repeaters, keyboard order with announcements, the media
 * pickers, the memberships dialog, the persons tables (add, show former), the owner pickers and the "Today" buttons.
 * Every part enhances server markup that already works without it.
 */
import './style.scss';
import { speak } from '@wordpress/a11y';
import { __, _n, sprintf } from '@wordpress/i18n';
import { initSlug } from './slug';
import { initOrder } from './order';
import { initRepeaters } from './repeater';
import { initMedia } from './media';
import { initLinks, initOwner } from './links';
import { initPersonsTables } from './persons-table';

/**
 * The "Today" buttons ([data-rl-today="input id"], data-rl-today-value = the site's date) and the summary's
 * character counter ([data-rl-counter] with maxlength).
 *
 * @param {Document|Element} root Root.
 */
export function initSmall( root ) {
	root.addEventListener( 'click', ( event ) => {
		const target =
			event.target instanceof window.Element
				? event.target.closest( '[data-rl-today]' )
				: null;
		if ( ! target ) {
			return;
		}
		const input = root.ownerDocument
			? root.ownerDocument.getElementById( target.dataset.rlToday )
			: document.getElementById( target.dataset.rlToday );
		if ( input ) {
			input.value = target.dataset.rlTodayValue || '';
			input.focus();
		}
	} );
	root.querySelectorAll( 'textarea[data-rl-counter][maxlength]' ).forEach(
		( area ) => {
			const max = Number( area.getAttribute( 'maxlength' ) );
			const out = document.createElement( 'span' );
			out.className = 'rooster-lms-counter description';
			out.setAttribute( 'aria-live', 'polite' );
			const update = () => {
				const left = max - area.value.length;
				out.textContent = sprintf(
					/* translators: %d: characters left. */
					_n(
						'%d character left',
						'%d characters left',
						left,
						'rooster-lms'
					),
					left
				);
			};
			area.insertAdjacentElement( 'afterend', out );
			area.addEventListener( 'input', update );
			update();
		}
	);
}

/**
 * Sets up a document.
 *
 * @param {Document} doc Document.
 */
export function init( doc ) {
	const root = doc.querySelector( '.rooster-lms-persons-admin' ) || doc.body;
	if ( ! root ) {
		return;
	}
	initSlug( doc );
	initOrder( doc, speak );
	initRepeaters( doc, speak );
	initMedia( doc );
	doc.querySelectorAll( '[data-rl-links]' ).forEach( ( links ) =>
		initLinks( links, speak )
	);
	initOwner( doc );
	initPersonsTables( doc, speak );
	initSmall( doc.body );
	// The course's Connections box is fetched again after the block editor saves its meta boxes: tables and slug
	// boxes that arrive later are set up too (each set-up marks its element, so nothing is set up twice).
	if ( doc.defaultView && doc.defaultView.MutationObserver ) {
		let pending = false;
		new doc.defaultView.MutationObserver( () => {
			if ( pending ) {
				return;
			}
			pending = true;
			doc.defaultView.requestAnimationFrame( () => {
				pending = false;
				initSlug( doc );
				initRepeaters( doc, speak );
				initPersonsTables( doc, speak );
			} );
		} ).observe( doc.body, { childList: true, subtree: true } );
	}
	// A table's rows left behind by "Remove" in the person editor are never posted: confirm leaving with changes.
	const form = doc.querySelector(
		'.rooster-lms-person-editor-form, .rooster-lms-group-editor-form'
	);
	if ( form ) {
		let dirty = false;
		// UI wave 2: on the page board the editor's controls stand outside the form and name it (form="…"): an input
		// reaches the document, not the form, so the document listens and asks the control's form.
		doc.addEventListener( 'input', ( event ) => {
			if ( event.target && event.target.form === form ) {
				dirty = true;
			}
		} );
		form.addEventListener( 'submit', () => {
			dirty = false;
		} );
		doc.defaultView.addEventListener( 'beforeunload', ( event ) => {
			if ( dirty ) {
				event.preventDefault();
				event.returnValue = __(
					'Your changes are not saved yet.',
					'rooster-lms'
				);
			}
		} );
	}
}

if ( typeof document !== 'undefined' ) {
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', () => init( document ) );
	} else {
		init( document );
	}
}
