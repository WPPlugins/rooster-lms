/**
 * The questions designer's REST calls (design/QUESTIONS-DESIGNER.md §3) on @wordpress/api-fetch (core installs the
 * nonce and root middleware for wp-admin). Every function answers the parsed JSON; a refusal rejects with core's
 * error object {code, message, data}.
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * The route of a quiz's questions.
 *
 * @param {number} unit Quiz unit.
 * @return {string} Path.
 */
export function basePath( unit ) {
	return '/rooster-lms/v1/quizzes/' + Number( unit ) + '/questions';
}

/**
 * The route of one question.
 *
 * @param {number} unit Quiz unit.
 * @param {string} uuid UUID.
 * @return {string} Path.
 */
export function questionPath( unit, uuid ) {
	return basePath( unit ) + '/' + String( uuid ).toLowerCase();
}

/**
 * The calls of one quiz.
 *
 * @param {number}   unit    Quiz unit.
 * @param {Function} [fetch] apiFetch (tests).
 * @return {Object} Calls.
 */
export function createApi( unit, fetch = apiFetch ) {
	const call = ( method, path, data ) =>
		fetch( data === undefined ? { method, path } : { method, path, data } );
	return {
		list: () => call( 'GET', basePath( unit ) ),
		add: ( body ) => call( 'POST', basePath( unit ), body ),
		patch: ( uuid, body ) =>
			call( 'PATCH', questionPath( unit, uuid ), body ),
		remove: ( uuid, rev ) =>
			call( 'DELETE', questionPath( unit, uuid ), rev ? { rev } : {} ),
		order: ( body ) => call( 'PATCH', basePath( unit ) + '/order', body ),
		duplicate: ( uuid ) =>
			call( 'POST', questionPath( unit, uuid ) + '/duplicate', {} ),
		copy: ( uuid, to, move ) =>
			call( 'POST', questionPath( unit, uuid ) + '/copy', {
				to: Number( to ),
				move: Boolean( move ),
			} ),
		bulk: ( body ) => call( 'POST', basePath( unit ) + '/bulk', body ),
		/**
		 * QT S11: the interactive question types (R419; the Designer's "Interactive (H5P)" menu reads the same).
		 *
		 * @return {Promise} Answer ({a: list A}).
		 */
		h5pCatalogue: () => call( 'GET', '/rooster-lms/v1/h5p/catalogue' ),
		/**
		 * QT S11: a new content of a type (R407), the stub the editor fills.
		 *
		 * @param {string} library "H5P.X 1.2".
		 * @param {string} title   Its title.
		 * @return {Promise} Answer ({id}).
		 */
		h5pContent: ( library, title ) =>
			call( 'POST', '/rooster-lms/v1/h5p/contents', {
				library,
				parameters: '{}',
				metadata: { title },
			} ),
		/**
		 * A delete in another quiz (the Undo of a copy there).
		 *
		 * @param {number} other Quiz unit.
		 * @param {string} uuid  UUID.
		 * @return {Promise} Answer.
		 */
		removeIn: ( other, uuid ) =>
			call( 'DELETE', questionPath( other, uuid ), {} ),
		/**
		 * A copy from another quiz back here (the Undo of a move).
		 *
		 * @param {number} other Quiz unit.
		 * @param {string} uuid  UUID.
		 * @return {Promise} Answer.
		 */
		moveBack: ( other, uuid ) =>
			call( 'POST', questionPath( other, uuid ) + '/copy', {
				to: Number( unit ),
				move: true,
			} ),
	};
}
