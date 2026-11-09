/**
 * The persons table of a target (a committee's members, a course's, a lesson's, a category's or an organisation's
 * persons; PERSONS-PLAN §3.3, §3.4): "Add" puts the person chosen in the add fieldset at the end of the table at once
 * (the save posts the table in its order), and "Show former" hides or shows the members whose term is over. Without
 * this script the fieldset is posted with the form and the save adds the person last; former members stay visible.
 */
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { freshKey, rowFrom } from './repeater';
import { chosenLabel, setField } from './links';
import { kitClass } from '../kit/chrome-kit';

/**
 * Initials of a name ("Maria Papadopoulou" → "MP"), for the photo cell of a new row.
 *
 * @param {string} name Name.
 * @return {string} Initials.
 */
export function initials( name ) {
	const words = String( name )
		.replace( /\(.*\)$/, '' )
		.trim()
		.split( /\s+/ )
		.filter( Boolean );
	if ( words.length === 0 ) {
		return '';
	}
	const first = Array.from( words[ 0 ] )[ 0 ] || '';
	const last =
		words.length > 1
			? Array.from( words[ words.length - 1 ] )[ 0 ] || ''
			: '';
	return ( first + last ).toUpperCase();
}

/**
 * The values of an add fieldset; null without a person.
 *
 * @param {Element} fieldset The [data-rl-add-person] fieldset.
 * @return {Object|null} Values.
 */
export function readPerson( fieldset ) {
	const field = ( key ) =>
		fieldset.querySelector( '[data-rl-add-field="' + key + '"]' );
	const person = field( 'person_id' );
	if ( ! person || ! person.value ) {
		return null;
	}
	const value = ( key ) => ( field( key ) ? field( key ).value : '' );
	return {
		person: person.value,
		name: chosenLabel( person ).replace( /\s*\([^)]*\)$/, '' ),
		role: value( 'role_id' ),
		label: value( 'label' ),
		from: value( 'starts_on' ),
		until: value( 'ends_on' ),
	};
}

/**
 * Puts a row for the values at the end of the table.
 *
 * @param {Element} table  The [data-rl-persons-table] container.
 * @param {Object}  values readPerson().
 * @return {Element|null} Row.
 */
export function addPersonRow( table, values ) {
	const template = table.querySelector( 'template[data-rl-template]' );
	const body = table.querySelector( '[data-rl-rows]' );
	if ( ! template || ! body ) {
		return null;
	}
	const row = rowFrom( template, freshKey() );
	if ( ! row ) {
		return null;
	}
	setField( row, 'person_id', values.person );
	row.setAttribute( 'data-person', values.person );
	row.querySelector( '[data-rl-field="name"]' ).textContent = values.name;
	const photo = row.querySelector( '[data-rl-field="initials"]' );
	if ( photo ) {
		photo.textContent = initials( values.name );
	}
	setField( row, 'role_id', values.role || '0' );
	setField( row, 'label', values.label );
	setField( row, 'starts_on', values.from );
	setField( row, 'ends_on', values.until );
	body.appendChild( row );
	const empty = table.querySelector( '[data-rl-empty]' );
	if ( empty ) {
		empty.hidden = true;
	}
	return row;
}

/**
 * Hides or shows the former members' rows; the button says how many there are and whether they show.
 *
 * @param {Element} table  Container.
 * @param {boolean} expand Whether they show.
 */
export function showFormer( table, expand ) {
	const rows = table.querySelectorAll( 'tr.is-former' );
	rows.forEach( ( row ) => {
		row.hidden = ! expand;
	} );
	const button = table.querySelector( '[data-rl-show-former]' );
	if ( button ) {
		button.setAttribute( 'aria-expanded', expand ? 'true' : 'false' );
		button.textContent = expand
			? __( 'Hide former', 'rooster-lms' )
			: sprintf(
					/* translators: %s: number of former members. */
					_n(
						'Show %s former member',
						'Show %s former members',
						rows.length,
						'rooster-lms'
					),
					rows.length
			  );
	}
}

/**
 * Sets up one persons table.
 *
 * @param {Element}  table    The [data-rl-persons-table] container.
 * @param {Function} announce Announcer.
 * @return {Object|null} Controls (tests).
 */
export function initPersonsTable( table, announce = speak ) {
	if ( table.dataset.rlReady ) {
		return null;
	}
	table.dataset.rlReady = '1';
	const former = table.querySelector( '[data-rl-show-former]' );
	if ( former ) {
		showFormer( table, false );
		former.addEventListener( 'click', () => {
			showFormer(
				table,
				former.getAttribute( 'aria-expanded' ) !== 'true'
			);
		} );
	}
	const fieldset = table.parentNode
		? table.parentNode.querySelector(
				'[data-rl-add-person="' + table.dataset.rlPersonsTable + '"]'
		  )
		: null;
	if ( ! fieldset ) {
		return { former };
	}
	const note = fieldset.querySelector( '[data-rl-add-note]' );
	if ( note ) {
		note.textContent = __(
			'Added at the end of the list: move it, then save.',
			'rooster-lms'
		);
	}
	const add = document.createElement( 'button' );
	add.type = 'button';
	// UI wave 2: the kit's button, not WordPress's.
	add.className = kitClass(
		'rooster-lms-button rooster-lms-button--secondary'
	);
	add.setAttribute( 'data-rl-add', '' );
	add.textContent = __( 'Add to the list', 'rooster-lms' );
	fieldset.appendChild( add );
	add.addEventListener( 'click', () => {
		const values = readPerson( fieldset );
		if ( ! values ) {
			announce(
				_x( 'Choose a person first.', 'persons', 'rooster-lms' ),
				'assertive'
			);
			const picker = fieldset.querySelector(
				'[data-rl-add-field="person_id"]'
			);
			if ( picker ) {
				picker.focus();
			}
			return;
		}
		const row = addPersonRow( table, values );
		fieldset
			.querySelectorAll( '[data-rl-add-field]' )
			.forEach( ( field ) => {
				if ( field.tagName === 'SELECT' ) {
					field.selectedIndex = 0;
					field.dispatchEvent(
						new window.Event( 'change', { bubbles: true } )
					);
				} else {
					field.value = '';
				}
			} );
		if ( row ) {
			const role = row.querySelector( 'select' );
			if ( role ) {
				role.focus();
			}
			announce(
				sprintf(
					/* translators: %s: a person's name. */
					__( '%s added at the end of the list.', 'rooster-lms' ),
					values.name
				)
			);
		}
	} );
	return { former, add };
}

/**
 * Sets up every persons table of a root (the add fieldset follows its table).
 *
 * @param {Document|Element} root     Root.
 * @param {Function}         announce Announcer.
 * @return {number} Tables set up.
 */
export function initPersonsTables( root, announce = speak ) {
	let n = 0;
	root.querySelectorAll( '[data-rl-persons-table]' ).forEach( ( table ) => {
		if ( initPersonsTable( table, announce ) ) {
			n++;
		}
	} );
	return n;
}
