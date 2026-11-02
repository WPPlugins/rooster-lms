/**
 * Keyboard order and removal of the persons' tables (PERSONS-PLAN §7: every order has Move up / Move down buttons and
 * a live-region announcement): links and files of a person, a committee's members, a target's persons. A row is a
 * `tr[data-rl-row]` of a `[data-rl-rows]` body; its inputs are named `field[key][column]`, and PHP keeps the keys in
 * the order the browser sends them, so moving the element is the whole change. Remove buttons take a repeater row
 * out; Remove checkboxes (rows the server knows) mark the row and leave it to the save.
 */
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

/**
 * A row's name for announcements: its first link or strong text, else its first filled text input, else "Row".
 *
 * @param {Element} row Row.
 * @return {string} Name.
 */
export function rowName( row ) {
	const named = row.querySelector( '[data-rl-field="name"], a, strong' );
	if ( named && named.textContent.trim() ) {
		return named.textContent.trim();
	}
	const input = Array.from(
		row.querySelectorAll( 'input[type="text"], input[type="url"]' )
	).find( ( i ) => i.value.trim() );
	return input ? input.value.trim() : __( 'Row', 'rooster-lms' );
}

/**
 * The rows of a body that take part in the order (removed ones excluded).
 *
 * @param {Element} body Body.
 * @return {Element[]} Rows.
 */
export function rowsOf( body ) {
	return Array.from( body.querySelectorAll( ':scope > tr[data-rl-row]' ) );
}

/**
 * Moves a row one place up or down among its siblings and keeps the focus on the same button; announces the new
 * place ("Maria Papadopoulou moved to position 2 of 5."). Nothing at an end.
 *
 * @param {Element}  row       Row.
 * @param {string}   direction 'up' or 'down'.
 * @param {Function} announce  Announcer (speak by default).
 * @return {boolean} Whether it moved.
 */
export function moveRow( row, direction, announce = speak ) {
	const body = row.parentNode;
	if ( ! body ) {
		return false;
	}
	const rows = rowsOf( body );
	const at = rows.indexOf( row );
	const to = direction === 'up' ? at - 1 : at + 1;
	if ( at < 0 || to < 0 || to >= rows.length ) {
		announce(
			direction === 'up'
				? __( 'Already first.', 'rooster-lms' )
				: __( 'Already last.', 'rooster-lms' )
		);
		return false;
	}
	if ( direction === 'up' ) {
		body.insertBefore( row, rows[ to ] );
	} else {
		body.insertBefore( row, rows[ to ].nextSibling );
	}
	const button = row.querySelector( '[data-rl-move="' + direction + '"]' );
	if ( button ) {
		button.focus();
	}
	announce(
		sprintf(
			/* translators: 1: a row's name, 2: its new position, 3: number of rows. */
			__( '%1$s moved to position %2$d of %3$d.', 'rooster-lms' ),
			rowName( row ),
			to + 1,
			rows.length
		)
	);
	return true;
}

/**
 * Removes a repeater row (a row the server does not know yet, or a links / files row: the save takes the posted
 * rows as the whole set) and moves the focus to the next row's first control, or the table's Add button.
 *
 * @param {Element}  row      Row.
 * @param {Function} announce Announcer.
 */
export function removeRow( row, announce = speak ) {
	const body = row.parentNode;
	const scope = row.closest(
		'[data-rl-repeater], [data-rl-persons-table], [data-rl-links]'
	);
	const name = rowName( row );
	const next = row.nextElementSibling || row.previousElementSibling;
	row.remove();
	const focus =
		( next && next.querySelector( 'input, select, button' ) ) ||
		( scope && scope.querySelector( '[data-rl-add]' ) );
	if ( focus ) {
		focus.focus();
	}
	if ( body && scope ) {
		const empty = scope.querySelector( '[data-rl-empty]' );
		if ( empty ) {
			empty.hidden = rowsOf( body ).length > 0;
		}
	}
	/* translators: %s: a row's name. */
	announce( sprintf( __( '%s removed.', 'rooster-lms' ), name ) );
}

/**
 * Sets up the move and remove controls of a document (delegated: rows added later work too).
 *
 * @param {Document|Element} root     Root.
 * @param {Function}         announce Announcer.
 */
export function initOrder( root, announce = speak ) {
	root.addEventListener( 'click', ( event ) => {
		const target =
			event.target instanceof window.Element ? event.target : null;
		const move = target && target.closest( '[data-rl-move]' );
		if ( move ) {
			event.preventDefault();
			const row = move.closest( 'tr[data-rl-row]' );
			if ( row ) {
				moveRow( row, move.getAttribute( 'data-rl-move' ), announce );
			}
			return;
		}
		const remove = target && target.closest( 'button[data-rl-remove]' );
		if ( remove ) {
			event.preventDefault();
			const row = remove.closest( 'tr[data-rl-row]' );
			if ( row ) {
				removeRow( row, announce );
			}
		}
	} );
	root.addEventListener( 'change', ( event ) => {
		const box = event.target;
		if ( box && box.matches && box.matches( '[data-rl-remove-check]' ) ) {
			const row = box.closest( 'tr[data-rl-row]' );
			if ( row ) {
				row.classList.toggle( 'is-removed', box.checked );
				announce(
					box.checked
						? /* translators: %s: a row's name. */ sprintf(
								__(
									'%s will be removed when you save.',
									'rooster-lms'
								),
								rowName( row )
						  )
						: /* translators: %s: a row's name. */ sprintf(
								__( '%s kept.', 'rooster-lms' ),
								rowName( row )
						  )
				);
			}
		}
	} );
}
