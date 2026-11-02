/**
 * The person editor's "Memberships and links" (PERSONS-PLAN §3.2 item 7): the "Add a membership or link" fieldset
 * becomes a dialog (target type → its picker, role, label, from, until) whose "Add" puts a row in the table; the save
 * posts the table as the person's whole set (R139's rows). Without this script the fieldset is part of the form and
 * the next save adds its link.
 *
 * Also the pickers that follow a type select: the dialog's target pickers and the committee editor's owner pickers
 * (only the chosen type's picker shows).
 */
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { freshKey, rowFrom } from './repeater';
import { chromeUi } from '../kit/chrome-kit';

/**
 * Shows only the picker of the chosen type: `[data-rl-{name}-picker="type"]` inside scope.
 *
 * @param {Element} scope  Container.
 * @param {string}  type   Chosen type.
 * @param {string}  picker Picker attribute (e.g. 'data-rl-add-picker').
 */
export function showPicker( scope, type, picker ) {
	scope.querySelectorAll( '[' + picker + ']' ).forEach( ( p ) => {
		p.hidden = p.getAttribute( picker ) !== type;
	} );
}

/**
 * The label of an option without the decorations of person pickers (the headline after " — ").
 *
 * @param {HTMLSelectElement} select Select.
 * @return {string} Label.
 */
export function chosenLabel( select ) {
	const option = select.options[ select.selectedIndex ];
	return option ? option.textContent.split( ' — ' )[ 0 ].trim() : '';
}

/**
 * Sets a row's field (an input or select whose name ends with "[column]").
 *
 * @param {Element} row    Row.
 * @param {string}  column Column.
 * @param {string}  value  Value.
 */
export function setField( row, column, value ) {
	const field = row.querySelector( '[name$="[' + column + ']"]' );
	if ( field ) {
		field.value = value;
	}
}

/**
 * Reads the add fieldset: type, target, its name, role, label, from, until; null without a target.
 *
 * @param {Element} fieldset The fieldset.
 * @return {Object|null} Values.
 */
export function readAdd( fieldset ) {
	const typeSelect = fieldset.querySelector( '[data-rl-add-type]' );
	const type = typeSelect ? typeSelect.value : '';
	const target = type
		? fieldset.querySelector( '[data-rl-add-target="' + type + '"]' )
		: null;
	if ( ! target || ! target.value ) {
		return null;
	}
	const value = ( suffix ) => {
		const field = fieldset.querySelector( '[name$="[' + suffix + ']"]' );
		return field ? field.value : '';
	};
	return {
		type,
		typeLabel: chosenLabel( typeSelect ),
		target: target.value,
		name: chosenLabel( target ),
		role: value( 'role_id' ),
		label: value( 'label' ),
		from: value( 'starts_on' ),
		until: value( 'ends_on' ),
	};
}

/**
 * Puts a link row made from the values in the table.
 *
 * @param {Element} links  The [data-rl-links] container.
 * @param {Object}  values readAdd().
 * @return {Element|null} The row.
 */
export function addLinkRow( links, values ) {
	const template = links.querySelector( 'template[data-rl-template]' );
	const body = links.querySelector( '[data-rl-rows]' );
	if ( ! template || ! body ) {
		return null;
	}
	const row = rowFrom( template, freshKey() );
	if ( ! row ) {
		return null;
	}
	row.querySelector( '[data-rl-field="target_type"]' ).value = values.type;
	row.querySelector( '[data-rl-field="target_id"]' ).value = values.target;
	row.querySelector( '[data-rl-field="type_label"]' ).textContent =
		values.typeLabel;
	row.querySelector( '[data-rl-field="name"]' ).textContent = values.name;
	setField( row, 'role_id', values.role || '0' );
	setField( row, 'label', values.label );
	setField( row, 'starts_on', values.from );
	setField( row, 'ends_on', values.until );
	body.appendChild( row );
	const empty = links.querySelector( '[data-rl-empty]' );
	if ( empty ) {
		empty.hidden = true;
	}
	return row;
}

/**
 * Empties the add fieldset (so the form does not post it again).
 *
 * @param {Element} fieldset Fieldset.
 */
export function resetAdd( fieldset ) {
	fieldset.querySelectorAll( 'input' ).forEach( ( input ) => {
		input.value = '';
	} );
	fieldset.querySelectorAll( 'select' ).forEach( ( select ) => {
		select.selectedIndex = 0;
		select.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
	} );
}

/**
 * Turns the add fieldset of a links table into a dialog with "Add" and "Cancel"; a button opens it.
 *
 * @param {Element}  links    The [data-rl-links] container.
 * @param {Function} announce Announcer.
 * @return {Object|null} Controls (tests).
 */
export function initLinks( links, announce = speak ) {
	const fieldset = links.querySelector( '[data-rl-add-link]' );
	if ( ! fieldset || links.dataset.rlReady ) {
		return null;
	}
	links.dataset.rlReady = '1';
	const typeSelect = fieldset.querySelector( '[data-rl-add-type]' );
	if ( typeSelect ) {
		showPicker( fieldset, typeSelect.value, 'data-rl-add-picker' );
		typeSelect.addEventListener( 'change', () =>
			showPicker( fieldset, typeSelect.value, 'data-rl-add-picker' )
		);
	}
	// On a chrome screen the kit's dialog (Ui::dialog(): the header with the title and the close, the fieldset in the
	// body, Cancel and Add in the footer) and the kit's buttons; elsewhere core's buttons, as before.
	const ui = chromeUi();
	const dialog = document.createElement( 'dialog' );
	dialog.className = ui
		? 'rooster-admin-dialog rooster-admin-dialog--kit rooster-lms-add-link-dialog'
		: 'rooster-lms-dialog rooster-lms-add-link-dialog';
	const title = document.createElement( 'h2' );
	title.id = 'rl-add-link-title-' + freshKey();
	title.textContent = __( 'Add a membership or link', 'rooster-lms' );
	dialog.setAttribute( 'aria-labelledby', title.id );
	fieldset.parentNode.insertBefore( dialog, fieldset );
	const legend = fieldset.querySelector( 'legend' );
	if ( legend ) {
		legend.classList.add( 'screen-reader-text' );
	}
	const add = document.createElement( 'button' );
	add.type = 'button';
	add.className = ui
		? ui.classes.button( 'primary' )
		: 'button button-primary';
	add.textContent = __( 'Add', 'rooster-lms' );
	const cancel = document.createElement( 'button' );
	cancel.type = 'button';
	cancel.className = ui ? ui.classes.button( 'outline' ) : 'button';
	cancel.textContent = __( 'Cancel', 'rooster-lms' );
	let x = null;
	if ( ui ) {
		const head = document.createElement( 'div' );
		head.className = 'rooster-admin-dialog__header';
		x = document.createElement( 'button' );
		x.type = 'button';
		x.className = 'rooster-admin-dialog__x';
		x.setAttribute( 'aria-label', __( 'Close', 'rooster-lms' ) );
		x.appendChild(
			ui.icon( 'x', 16, 'rooster-admin-icon rooster-admin-icon--close' )
		);
		head.append( title, x );
		const body = document.createElement( 'div' );
		body.className = 'rooster-admin-dialog__body';
		body.appendChild( fieldset );
		const foot = document.createElement( 'div' );
		foot.className = 'rooster-admin-dialog__footer';
		foot.append( cancel, add );
		dialog.append( head, body, foot );
	} else {
		dialog.appendChild( title );
		dialog.appendChild( fieldset );
		const actions = document.createElement( 'p' );
		actions.className = 'rooster-lms-dialog__actions';
		actions.append( add, ' ', cancel );
		dialog.appendChild( actions );
	}
	const open = document.createElement( 'button' );
	open.type = 'button';
	open.className = ui ? ui.classes.button( 'outline' ) : 'button';
	open.setAttribute( 'data-rl-add', '' );
	open.textContent = __( 'Add a membership or link…', 'rooster-lms' );
	dialog.parentNode.insertBefore( open, dialog );

	const close = () => {
		if ( typeof dialog.close === 'function' && dialog.open ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
		}
		open.focus();
	};
	open.addEventListener( 'click', () => {
		if ( typeof dialog.showModal === 'function' ) {
			dialog.showModal();
		} else {
			dialog.setAttribute( 'open', '' );
		}
		if ( typeSelect ) {
			typeSelect.focus();
		}
	} );
	cancel.addEventListener( 'click', close );
	if ( x ) {
		x.addEventListener( 'click', close );
	}
	add.addEventListener( 'click', () => {
		const values = readAdd( fieldset );
		if ( ! values ) {
			announce(
				__(
					'Choose what to show the person with first.',
					'rooster-lms'
				),
				'assertive'
			);
			const picker =
				typeSelect && typeSelect.value
					? fieldset.querySelector(
							'[data-rl-add-target="' + typeSelect.value + '"]'
					  )
					: typeSelect;
			if ( picker ) {
				picker.focus();
			}
			return;
		}
		const row = addLinkRow( links, values );
		resetAdd( fieldset );
		close();
		if ( row ) {
			const role = row.querySelector( 'select' );
			if ( role ) {
				role.focus();
			}
			announce(
				sprintf(
					/* translators: %s: name of a committee, organisation, course … */
					__(
						'%s added. Save the person to keep it.',
						'rooster-lms'
					),
					values.name
				)
			);
		}
	} );
	return { dialog, open, add, cancel };
}

/**
 * Sets up the owner pickers of the committee editor ([data-rl-owner]: the owner type select shows its picker).
 *
 * @param {Document|Element} root Root.
 */
export function initOwner( root ) {
	root.querySelectorAll( '[data-rl-owner]' ).forEach( ( box ) => {
		const select = box.querySelector( '[data-rl-owner-type]' );
		if ( ! select ) {
			return;
		}
		showPicker( box, select.value, 'data-rl-owner-picker' );
		select.addEventListener( 'change', () =>
			showPicker( box, select.value, 'data-rl-owner-picker' )
		);
	} );
}
