/**
 * Pure helpers of the register form's view script (unit-tested).
 */

/**
 * The field errors of an R113 error answer: { field: message }.
 *
 * @param {Object} body The JSON body.
 * @return {Object} Field name => message.
 */
export function fieldErrors( body ) {
	const fields = body && body.data && body.data.fields;
	if ( ! fields || typeof fields !== 'object' ) {
		return {};
	}
	const out = {};
	Object.keys( fields ).forEach( ( key ) => {
		if ( typeof fields[ key ] === 'string' && fields[ key ] !== '' ) {
			out[ key ] = fields[ key ];
		}
	} );
	return out;
}

/**
 * The required fields left empty (FB9, the front-end review of 28 Oct 2026: the form refuses in the site's words and on
 * the field, never with the browser's bubble): { name: message }, in the form's order. A box counts when unticked, a
 * select when it holds its "Choose…" value (0).
 *
 * @param {Array<Object>} fields  {name, type, value, checked, required, disabled} of the form's controls.
 * @param {string}        message The site's words for an empty field.
 * @return {Object} Field name => message.
 */
export function requiredErrors( fields, message ) {
	const out = {};
	( Array.isArray( fields ) ? fields : [] ).forEach( ( field ) => {
		if ( ! field || ! field.name || ! field.required || field.disabled ) {
			return;
		}
		const value = String( field.value || '' ).trim();
		const empty =
			field.type === 'checkbox'
				? ! field.checked
				: value === '' ||
				  ( field.type === 'select-one' && value === '0' );
		if ( empty && ! ( field.name in out ) ) {
			out[ field.name ] = message;
		}
	} );
	return out;
}

/**
 * What to do with an answer: { kind: 'redirect' | 'done' | 'error', message, url }.
 *
 * @param {boolean} ok   Whether the HTTP status was 2xx.
 * @param {Object}  body The JSON body.
 * @return {Object} The outcome.
 */
export function outcome( ok, body ) {
	const message = ( body && body.message ) || '';
	if ( ! ok ) {
		return { kind: 'error', message, url: '' };
	}
	if ( body && typeof body.redirect === 'string' && body.redirect !== '' ) {
		return { kind: 'redirect', message, url: body.redirect };
	}
	return { kind: 'done', message, url: '' };
}
