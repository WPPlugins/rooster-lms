/**
 * Drag order of the Plans list (Rooster LMS → Plans): rows are dragged by their handle and dropped before or after
 * another row; the hidden order[] inputs travel with the rows, so "Save order" posts the new order. The up / down
 * arrows (links since UI wave 1) keep working without this script (they post at once); after a drag they wait for Save
 * order, since each carries the order the page was drawn with.
 */

import { __ } from '@wordpress/i18n';

/** The id of the line that says why the arrows wait after a drag (UI wave 2, the admin library's FR7). */
export const REASON_ID = 'rooster-lms-plans-order-reason';

/**
 * The new order of IDs after moving one ID next to another.
 *
 * @param {number[]} ids    Current order.
 * @param {number}   moved  The moved ID.
 * @param {number}   target The ID it was dropped on.
 * @param {boolean}  after  Whether it goes after the target (else before).
 * @return {number[]} New order (a copy; unchanged when either ID is missing or they are the same).
 */
export function reorder( ids, moved, target, after ) {
	if (
		moved === target ||
		! ids.includes( moved ) ||
		! ids.includes( target )
	) {
		return ids.slice();
	}
	const out = ids.filter( ( id ) => id !== moved );
	const at = out.indexOf( target ) + ( after ? 1 : 0 );
	out.splice( at, 0, moved );
	return out;
}

/**
 * Whether two orders differ.
 *
 * @param {number[]} a Order.
 * @param {number[]} b Order.
 * @return {boolean} Changed.
 */
export function changed( a, b ) {
	return a.length !== b.length || a.some( ( id, i ) => id !== b[ i ] );
}

/**
 * Sets up the list in a document.
 *
 * @param {Document} doc Document.
 * @return {Object|null} Controls for tests, or null without a list.
 */
export function init( doc ) {
	const body = doc.querySelector( '.rooster-lms-plans-order table tbody' );
	if ( ! body ) {
		return null;
	}
	const save = doc.querySelector( '[data-rl-plans-save]' );
	const ids = () =>
		Array.from( body.querySelectorAll( 'tr[data-plan]' ) ).map( ( tr ) =>
			Number( tr.getAttribute( 'data-plan' ) )
		);
	const start = ids();
	let dragged = null;
	// After a drag the arrows wait for Save order (they would post the old order): the reason, after Save order.
	let reason = null;
	if ( save && save.parentNode ) {
		reason = doc.createElement( 'span' );
		reason.id = REASON_ID;
		reason.className = save.classList.contains( 'rooster-admin-button' )
			? 'rooster-admin-reason is-essential'
			: 'rooster-lms-muted';
		reason.textContent = __(
			'Save the order first: the arrows wait for it.',
			'rooster-lms'
		);
		reason.hidden = true;
		save.after( reason );
	}
	const mark = () => {
		const dirty = changed( start, ids() );
		if ( reason ) {
			reason.hidden = ! dirty;
		}
		if ( save && save.classList.contains( 'rooster-admin-button' ) ) {
			// On a chrome screen Ui::button prints the kit's button: its outline until the order changes, then primary.
			save.classList.toggle( 'rooster-admin-button--primary', dirty );
		} else if ( save ) {
			// Admin cards: the Save order button is ours (Ui::button): secondary until the order changes, then primary.
			save.classList.toggle( 'rooster-lms-button--primary', dirty );
			save.classList.toggle( 'rooster-lms-button--secondary', ! dirty );
		}
		body.querySelectorAll( 'a[data-move]' ).forEach( ( a ) => {
			if ( dirty ) {
				a.setAttribute( 'aria-disabled', 'true' );
				if ( reason ) {
					a.setAttribute( 'aria-describedby', REASON_ID );
				}
			} else {
				a.removeAttribute( 'aria-disabled' );
				a.removeAttribute( 'aria-describedby' );
			}
		} );
	};
	body.addEventListener( 'click', ( event ) => {
		const arrow = event.target.closest( 'a[data-move]' );
		if ( arrow && 'true' === arrow.getAttribute( 'aria-disabled' ) ) {
			event.preventDefault();
		}
	} );
	body.addEventListener( 'dragstart', ( event ) => {
		dragged = event.target.closest( 'tr[data-plan]' );
		if ( dragged && event.dataTransfer ) {
			event.dataTransfer.effectAllowed = 'move';
			event.dataTransfer.setData(
				'text/plain',
				dragged.getAttribute( 'data-plan' )
			);
		}
	} );
	body.addEventListener( 'dragover', ( event ) => {
		if ( dragged ) {
			event.preventDefault();
		}
	} );
	body.addEventListener( 'drop', ( event ) => {
		const target = event.target.closest( 'tr[data-plan]' );
		if ( ! dragged || ! target || target === dragged ) {
			return;
		}
		event.preventDefault();
		const rect = target.getBoundingClientRect();
		const after = event.clientY > rect.top + rect.height / 2;
		target.parentNode.insertBefore(
			dragged,
			after ? target.nextSibling : target
		);
		dragged = null;
		mark();
	} );
	body.addEventListener( 'dragend', () => {
		dragged = null;
	} );
	return { ids, mark };
}
