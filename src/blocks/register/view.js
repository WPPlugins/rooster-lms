/**
 * Front-end script module of the register form: posts the form to R113 (POST /rooster-lms/v1/register) and shows
 * the answer in place (field errors under their fields, the outcome above the button); a redirect answer opens the
 * next page. Without this script the form posts to admin-post.php and the page shows the outcome.
 *
 * What happened is said to a look's own script (the block fixes' second round, 27 Nov 2026), as bubbling events on
 * the block's root (.rooster-lms-register; the popup's form has the same root), nothing personal in them:
 * - rooster-lms:register:sent {next}: the server took the registration (next done: the answer shows in place;
 *   redirect: the next page opens after the event);
 * - rooster-lms:register:refused {reason, fields, code}: the form (reason fields: a required field left empty) or the
 *   server (reason server, its error code) refused it; fields the names of the fields refused.
 */
import { fieldErrors, outcome, requiredErrors } from './helpers';

function announce( form, name, detail ) {
	( form.closest( '.rooster-lms-register' ) || form ).dispatchEvent(
		new window.CustomEvent( name, { bubbles: true, detail } )
	);
}

function showErrors( form, errors ) {
	form.querySelectorAll( '[data-rl-error]' ).forEach( ( el ) => {
		const key = el.getAttribute( 'data-rl-error' );
		const message = errors[ key ] || '';
		el.textContent = message;
		el.hidden = message === '';
		const field = form.querySelector( '[name="' + key + '"]' );
		if ( field ) {
			if ( message ) {
				field.setAttribute( 'aria-invalid', 'true' );
			} else {
				field.removeAttribute( 'aria-invalid' );
			}
		}
	} );
	const first = form.querySelector( '[aria-invalid="true"]' );
	if ( first ) {
		first.focus();
	}
}

function showStatus( form, message, good ) {
	const status = form.querySelector( '.rooster-lms-register__status' );
	if ( ! status ) {
		return;
	}
	status.textContent = message;
	status.hidden = message === '';
	status.className =
		'rooster-lms-register__status rooster-lms-notice rooster-lms-notice--' +
		( good ? 'success' : 'destructive' );
	return status;
}

function hideFields( form ) {
	form.querySelectorAll(
		'.rooster-lms-field, .rooster-lms-register__actions, .rooster-lms-register__captcha'
	).forEach( ( el ) => {
		el.hidden = true;
	} );
}

async function submit( event ) {
	const form = event.currentTarget;
	const url = form.getAttribute( 'data-rest' );
	if ( ! url || ! window.fetch || ! window.FormData ) {
		return;
	}
	event.preventDefault();
	// FB9: empty required fields are refused on their fields at once, in the site's words.
	const empty = requiredErrors(
		Array.from( form.elements ).map( ( el ) => ( {
			name: el.name,
			type: el.type,
			value: el.value,
			checked: !! el.checked,
			required: !! el.required,
			disabled: !! el.disabled,
		} ) ),
		form.getAttribute( 'data-rl-required' ) || ''
	);
	if ( Object.keys( empty ).length > 0 ) {
		showErrors( form, empty );
		announce( form, 'rooster-lms:register:refused', {
			reason: 'fields',
			fields: Object.keys( empty ),
			code: '',
		} );
		if ( ! form.querySelector( '[aria-invalid="true"]' ) ) {
			// A required field without a place for its message (an add-on's): the words above the button.
			showStatus( form, form.getAttribute( 'data-rl-required' ), false );
		}
		return;
	}
	const button = form.querySelector( 'button[type="submit"]' );
	if ( button ) {
		button.setAttribute( 'aria-busy', 'true' );
	}
	if ( button ) {
		button.disabled = true;
	}
	let ok = false;
	let body = {};
	try {
		const response = await window.fetch( url, {
			method: 'POST',
			body: new window.FormData( form ),
			credentials: 'same-origin',
			headers: { Accept: 'application/json' },
		} );
		ok = response.ok;
		body = await response.json();
	} catch ( e ) {
		ok = false;
		body = {};
	}
	const result = outcome( ok, body );
	const refusedFields = ok ? {} : fieldErrors( body );
	showErrors( form, refusedFields );
	if ( result.kind === 'error' ) {
		announce( form, 'rooster-lms:register:refused', {
			reason: 'server',
			fields: Object.keys( refusedFields ),
			code: body && typeof body.code === 'string' ? body.code : '',
		} );
	} else {
		announce( form, 'rooster-lms:register:sent', { next: result.kind } );
	}
	if ( result.kind === 'redirect' ) {
		window.location.assign( result.url );
		return;
	}
	if ( button ) {
		button.disabled = false;
		button.removeAttribute( 'aria-busy' );
	}
	if ( result.kind === 'done' ) {
		// FE-M1: the card keeps its height for the answer, so the page under it does not move up.
		form.style.minHeight = form.offsetHeight + 'px';
		hideFields( form );
	}
	const status = showStatus( form, result.message, result.kind !== 'error' );
	// FB6: the form gave way to its answer, so the answer takes the focus (an error keeps it on the first field).
	if ( status && result.kind === 'done' ) {
		status.setAttribute( 'tabindex', '-1' );
		status.focus();
	}
}

document
	.querySelectorAll( 'form[data-rl-register]' )
	.forEach( ( form ) => form.addEventListener( 'submit', submit ) );
