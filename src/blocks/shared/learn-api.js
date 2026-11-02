/**
 * W2 map: what the learner-side view scripts share (lesson-media, lesson-qa, review-form, assignment, online-test).
 * Each block prints its configuration as JSON in a data attribute (Learn\Front::config(): rest, nonce, lang, i18n).
 */

/**
 * The block's configuration from a JSON data attribute ({} when broken).
 *
 * @param {Element} el   Element.
 * @param {string}  attr Attribute name.
 * @return {Object} Configuration.
 */
export function readConfig( el, attr ) {
	try {
		const cfg = JSON.parse( el.getAttribute( attr ) || '{}' );
		return cfg && typeof cfg === 'object' ? cfg : {};
	} catch ( e ) {
		return {};
	}
}

/**
 * The message of a failed REST answer: the server's own (translated) message, else the fallback.
 *
 * @param {?Object} body     Response body.
 * @param {string}  fallback Fallback text.
 * @return {string} Message.
 */
export function errorText( body, fallback ) {
	if ( body && typeof body.message === 'string' && body.message !== '' ) {
		return body.message;
	}
	return fallback;
}

/**
 * A REST call with the page's nonce; JSON bodies are sent with `lang`.
 *
 * @param {Object} cfg       Configuration (rest, nonce, lang).
 * @param {string} path      Path under rooster-lms/v1/.
 * @param {Object} [options] { method, json, form, signal }.
 * @return {Promise<Object>} JSON body; rejects with an Error carrying the message and the status.
 */
export async function call( cfg, path, options = {} ) {
	const init = {
		method: options.method || 'GET',
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': cfg.nonce || '' },
	};
	let url = ( cfg.rest || '' ) + path;
	if ( options.json ) {
		init.headers[ 'Content-Type' ] = 'application/json';
		init.body = JSON.stringify( { ...options.json, lang: cfg.lang } );
	} else if ( options.form ) {
		options.form.append( 'lang', cfg.lang || '' );
		init.body = options.form;
	} else {
		url +=
			( url.indexOf( '?' ) === -1 ? '?' : '&' ) +
			'lang=' +
			encodeURIComponent( cfg.lang || '' );
	}
	if ( options.signal ) {
		init.signal = options.signal;
	}
	const response = await window.fetch( url, init );
	let body = null;
	try {
		body = await response.json();
	} catch ( e ) {
		body = null;
	}
	if ( ! response.ok ) {
		const err = new Error(
			errorText( body, ( cfg.i18n && cfg.i18n.failed ) || '' )
		);
		err.status = response.status;
		err.body = body;
		throw err;
	}
	return body;
}

/**
 * Writes a text in a polite live region (and the visible message slot when given).
 *
 * @param {?Element} slot Element.
 * @param {string}   text Text.
 */
export function say( slot, text ) {
	if ( slot ) {
		slot.textContent = text;
	}
}
