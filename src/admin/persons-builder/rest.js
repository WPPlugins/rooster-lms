/**
 * PE-B: the REST calls of the builder panel (rooster-lms/v1; design/PERSONS-CONTRACT.md §4): R143 (a target's
 * persons), R140 / R141 / R142 (the node's committees and their members), R137 (the person search and the quick
 * create), R144 / R144-T (roles, committee types). Every read passes the builder's editing language as `lang` and
 * every write it as `text_lang` (names are written in the language the builder edits in, I18N-NAMES).
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

/**
 * The namespace.
 *
 * @type {string}
 */
export const NS = '/rooster-lms/v1';

/**
 * A GET.
 *
 * @param {string} path  Path under the namespace.
 * @param {Object} query Query arguments (empty values dropped).
 * @return {Promise<*>} Answer.
 */
function get( path, query = {} ) {
	const clean = {};
	Object.keys( query ).forEach( ( key ) => {
		const value = query[ key ];
		if ( undefined !== value && null !== value && '' !== value ) {
			clean[ key ] = value;
		}
	} );
	return apiFetch( { path: addQueryArgs( NS + path, clean ) } );
}

/**
 * A write.
 *
 * @param {string} method Method.
 * @param {string} path   Path under the namespace.
 * @param {Object} data   Body.
 * @return {Promise<*>} Answer.
 */
function send( method, path, data ) {
	return apiFetch( { path: NS + path, method, data } );
}

/**
 * The REST client bound to the builder's editing language.
 *
 * @param {string} lang Editing language ('' = the site's).
 * @return {Object} Client.
 */
export function createClient( lang = '' ) {
	const withLang = ( data ) =>
		lang ? { ...data, text_lang: lang, lang } : data;
	return {
		/**
		 * R143 GET: a target's set {target_type, target_id, hash, links}.
		 *
		 * @param {string} type 'org' | 'org_unit'.
		 * @param {number} id   Target.
		 * @return {Promise<Object>} Set.
		 */
		targetSet: ( type, id ) =>
			get( '/person-links/' + type + '/' + id, { lang } ),
		/**
		 * R143 PUT: replaces a target's persons (409 rooster_lms_conflict with the fresh set).
		 *
		 * @param {string}        type   'org' | 'org_unit'.
		 * @param {number}        id     Target.
		 * @param {Array<Object>} rows   Rows in order.
		 * @param {string}        expect The set's hash as read.
		 * @return {Promise<Object>} Set.
		 */
		saveTargetSet: ( type, id, rows, expect ) =>
			apiFetch( {
				path: NS + '/person-links/' + type + '/' + id,
				method: 'PUT',
				data: lang
					? { persons: rows, expect, lang }
					: { persons: rows, expect },
			} ),
		/**
		 * R140 GET: the committees an owner holds ({groups, total}).
		 *
		 * @param {string} ownerType 'org' | 'org_unit'.
		 * @param {number} ownerId   Owner.
		 * @return {Promise<Object>} Answer.
		 */
		groups: ( ownerType, ownerId ) =>
			get( '/person-groups', {
				owner_type: ownerType,
				owner_id: ownerId,
				per_page: 100,
				lang,
			} ),
		/**
		 * R141 GET: one committee with its members and their hash.
		 *
		 * @param {number} id Committee.
		 * @return {Promise<Object>} Committee.
		 */
		group: ( id ) => get( '/person-groups/' + id, { lang } ),
		/**
		 * R140 POST: a new committee.
		 *
		 * @param {Object} data {name, type_id, owner_type, owner_id}.
		 * @return {Promise<Object>} Committee.
		 */
		createGroup: ( data ) =>
			send( 'POST', '/person-groups', withLang( data ) ),
		/**
		 * R141 PATCH: renames, reorders or changes a committee.
		 *
		 * @param {number} id    Committee.
		 * @param {Object} patch Fields.
		 * @return {Promise<Object>} Committee.
		 */
		updateGroup: ( id, patch ) =>
			send( 'PATCH', '/person-groups/' + id, withLang( patch ) ),
		/**
		 * R142 PUT: replaces a committee's members (409 with the fresh set).
		 *
		 * @param {number}        id     Committee.
		 * @param {Array<Object>} rows   Rows in order.
		 * @param {string}        expect Hash as read.
		 * @return {Promise<Object>} Set.
		 */
		saveMembers: ( id, rows, expect ) =>
			apiFetch( {
				path: NS + '/person-groups/' + id + '/members',
				method: 'PUT',
				data: lang
					? { members: rows, expect, lang }
					: { members: rows, expect },
			} ),
		/**
		 * R137 GET: the person search ({persons, total}); the server limits a manager to the persons they may pick.
		 *
		 * @param {string} search Search.
		 * @return {Promise<Object>} Answer.
		 */
		searchPersons: ( search ) =>
			get( '/persons', { search, per_page: 10, lang } ),
		/**
		 * R137 POST: the quick create (name only; a draft until someone publishes it).
		 *
		 * @param {Object} data {given_name, family_name, org_id}.
		 * @return {Promise<Object>} Person.
		 */
		createPerson: ( data ) => send( 'POST', '/persons', withLang( data ) ),
		/**
		 * R144 / R144-T GET: a vocabulary ({items}).
		 *
		 * @param {string} route 'person-roles' | 'person-group-types'.
		 * @return {Promise<Object>} Answer.
		 */
		vocabulary: ( route ) => get( '/' + route, { lang } ),
	};
}

/**
 * Whether an error is the 409 conflict of a set (its data carries the fresh set).
 *
 * @param {*} error apiFetch's rejection.
 * @return {boolean} Conflict with a fresh set.
 */
export function isSetConflict( error ) {
	return !! (
		error &&
		'rooster_lms_conflict' === error.code &&
		error.data &&
		Array.isArray( error.data.links )
	);
}
