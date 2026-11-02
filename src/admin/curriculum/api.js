/**
 * REST calls of the curriculum builder: R65 GET|PUT /courses/{id}/curriculum, R66 POST /courses/{id}/curriculum/units
 * and the core post search of lessons and quizzes (/wp/v2/{rest base}?search=). wp.apiFetch adds the REST nonce.
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { __ } from '@wordpress/i18n';

const base = ( courseId ) =>
	'/rooster-lms/v1/courses/' + Number( courseId ) + '/curriculum';

/**
 * The language the builder shows and writes section titles in (CurriculumEditor::settings() textLang: the
 * editor's own language; design/I18N-NAMES.md "Edit in the current language"); '' = the stored titles.
 *
 * @return {string} BCP 47 code or ''.
 */
const textLang = () =>
	( window.roosterLmsCurriculum && window.roosterLmsCurriculum.textLang ) ||
	'';

/**
 * R65 GET.
 *
 * @param {number} courseId Canonical course ID.
 * @return {Promise<Object>} Body.
 */
export function fetchCurriculum( courseId ) {
	const lang = textLang();
	return apiFetch( {
		path: lang
			? addQueryArgs( base( courseId ), { text_lang: lang } )
			: base( courseId ),
	} );
}

/**
 * R65 PUT.
 *
 * @param {number} courseId Canonical course ID.
 * @param {Object} payload  Body (model.toPayload()).
 * @return {Promise<Object>} Body.
 */
export function saveCurriculum( courseId, payload ) {
	const lang = textLang();
	return apiFetch( {
		path: base( courseId ),
		method: 'PUT',
		data: lang ? { ...payload, text_lang: lang } : payload,
	} );
}

/**
 * R66 POST: places a post, or creates and places a draft.
 *
 * @param {number} courseId Canonical course ID.
 * @param {Object} pending  { postId } or { create: { kind, title } } (W2 lt: a Designer kind).
 * @return {Promise<Object>} Body (with added).
 */
export function placeUnit( courseId, pending ) {
	const data = pending.create
		? { create: pending.create, section_id: 0 }
		: { post_ids: [ pending.postId ], section_id: 0 };
	return apiFetch( {
		path: base( courseId ) + '/units',
		method: 'POST',
		data,
	} );
}

/**
 * Lessons or quizzes the user may edit whose title matches (published, draft, pending).
 *
 * @param {string} restBase Post type REST base.
 * @param {string} search   Search term.
 * @return {Promise<Array<Object>>} { id, title, status }.
 */
export function searchPosts( restBase, search ) {
	return apiFetch( {
		path: addQueryArgs( '/wp/v2/' + restBase, {
			search,
			per_page: 20,
			status: 'publish,draft,pending',
			context: 'edit',
			_fields: 'id,title,status',
		} ),
	} ).then( ( posts ) =>
		( posts || [] ).map( ( p ) => ( {
			id: p.id,
			title:
				( p.title && ( p.title.raw || p.title.rendered ) ) ||
				__( '(no title)', 'rooster-lms' ),
			status: p.status,
		} ) )
	);
}

/**
 * A readable message of a failed call.
 *
 * @param {Object} error apiFetch error.
 * @return {string} Message.
 */
export function errorMessage( error ) {
	if ( error && 'rooster_lms_stale_curriculum' === error.code ) {
		return __(
			'The curriculum was changed elsewhere since you opened it. Close the builder and open it again to see the changes.',
			'rooster-lms'
		);
	}
	return (
		( error && error.message ) ||
		__( 'The curriculum could not be saved. Try again.', 'rooster-lms' )
	);
}
