/**
 * REST calls of the category tree (M2-PLAN 5.2: R15, R16, R17, R19, R22). apiFetch brings core's root URL and nonce
 * middleware; installLanguageMiddleware() adds the admin language (the root element's data-lang) to every request,
 * so names come back in the language WPML or Polylang shows in wp-admin.
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs, getQueryArg } from '@wordpress/url';

const NAMESPACE = '/rooster-lms/v1';

let installed = false;

/**
 * Adds `lang` to every apiFetch request that does not carry one already. Installed once.
 *
 * @param {string} lang BCP 47 code ('' = none).
 */
export function installLanguageMiddleware( lang ) {
	if ( installed || ! lang ) {
		return;
	}
	installed = true;
	apiFetch.use( ( options, next ) => {
		const key = [ 'path', 'url' ].find(
			( name ) => 'string' === typeof options[ name ]
		);
		if ( key && undefined === getQueryArg( options[ key ], 'lang' ) ) {
			return next( {
				...options,
				[ key ]: addQueryArgs( options[ key ], { lang } ),
			} );
		}
		return next( options );
	} );
}

/**
 * The plain message of a failed request.
 *
 * @param {*}      error    apiFetch rejection.
 * @param {string} fallback Message when the error has none.
 * @return {string} Message.
 */
export function errorMessage( error, fallback ) {
	return error && 'string' === typeof error.message && '' !== error.message
		? error.message
		: fallback;
}

/**
 * R15, edit context: the whole tree of a taxonomy, in tree order.
 *
 * @param {string} taxonomy 'course' | 'lesson'.
 * @return {Promise<{items: Array, next_rank: number}>} Response.
 */
export function fetchTree( taxonomy ) {
	return apiFetch( {
		path: addQueryArgs( `${ NAMESPACE }/categories`, {
			taxonomy,
			context: 'edit',
		} ),
	} );
}

/**
 * R17: one single-item move (the same parent = a sibling reorder).
 *
 * @param {{id:number,parent_id:number,position:number}} request Computed by tree-ops.js.
 * @return {Promise<Object>} Response.
 */
export function moveCategory( request ) {
	return apiFetch( {
		path: `${ NAMESPACE }/categories/${ request.id }/position`,
		method: 'PUT',
		data: { parent_id: request.parent_id, position: request.position },
	} );
}

/**
 * R16: the order of courses of a category.
 *
 * @param {number} id          Category.
 * @param {string} courseOrder 'manual' | 'title' | 'newest' | 'popularity'.
 * @return {Promise<Object>} Response.
 */
export function setCourseOrder( id, courseOrder ) {
	return apiFetch( {
		path: `${ NAMESPACE }/categories/${ id }`,
		method: 'PATCH',
		data: { course_order: courseOrder },
	} );
}

/**
 * R19: one page of the objects filed directly in a category, in manual order.
 *
 * @param {number} id      Category.
 * @param {string} after   Cursor of the previous page ('' = first page).
 * @param {number} perPage Page size.
 * @return {Promise<{items: Array, next: string, total: number|null, course_order: string}>} Page (total on the first page only).
 */
export function fetchObjects( id, after = '', perPage = 100 ) {
	const args = { per_page: perPage };
	if ( after ) {
		args.after = after;
	}
	return apiFetch( {
		path: addQueryArgs( `${ NAMESPACE }/categories/${ id }/objects`, args ),
		parse: false,
	} ).then(
		( response ) =>
			response.json().then( ( body ) => ( {
				items: Array.isArray( body.items ) ? body.items : [],
				next: 'string' === typeof body.next ? body.next : '',
				course_order: body.course_order || 'manual',
				// Sent with the first page only (R19 counts once): null on later pages.
				total: response.headers.get( 'X-WP-Total' )
					? parseInt( response.headers.get( 'X-WP-Total' ), 10 ) || 0
					: null,
			} ) ),
		// Without parsing, apiFetch rejects with the raw response: read its REST error body.
		( failure ) => {
			if ( failure && 'function' === typeof failure.json ) {
				return failure.json().then(
					( body ) => Promise.reject( body ),
					() => Promise.reject( failure )
				);
			}
			return Promise.reject( failure );
		}
	);
}

/**
 * R22: one object moved to a 1-based position of the category's manual order.
 *
 * @param {number} id       Category.
 * @param {number} objectId Object (course).
 * @param {number} position Position.
 * @return {Promise<Object>} Response.
 */
export function moveObject( id, objectId, position ) {
	return apiFetch( {
		path: `${ NAMESPACE }/categories/${ id }/objects/${ objectId }/position`,
		method: 'PUT',
		data: { position },
	} );
}
