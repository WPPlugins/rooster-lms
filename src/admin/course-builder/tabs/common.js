/**
 * Shared bits of the tabs (W2 cb0): the placeholder of a part that a later step fills, and the write of MA's course
 * details (R206 PATCH courses/{id}/details: columns, texts and points, in the language shown) with its Undo.
 */
import { __ } from '@wordpress/i18n';
import { restPath } from '../contract';
import { Empty } from '../../kit/frame';
import { bindRev, holdGroup, seenRevs } from '../group-revs';
import { kitClass } from '../../kit/chrome-kit';

/**
 * A part that is not in the builder yet: what it will hold, and the block editor meanwhile.
 *
 * @param {Object} props       Props.
 * @param {Object} props.api   CourseBuilderApi.
 * @param {string} props.title Title.
 * @param {string} props.text  What it will hold.
 * @return {Element} Placeholder.
 */
export function Placeholder( { api, title, text } ) {
	return (
		<Empty
			title={ title }
			text={ text }
			action={
				api.course.edit_url ? (
					<a
						className={ kitClass(
							'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
						) }
						href={ api.course.edit_url }
					>
						{ __( 'Open the block editor', 'rooster-lms' ) }
					</a>
				) : null
			}
		/>
	);
}

/**
 * Saves a part of the course details with its Undo. W2 review C-3: with a `group` (RevGuard's: 'texts.notice' …) the
 * write and its Undo carry the group's newest rev (a stale write answers 409: Keep mine / Take theirs), and the
 * answer's revs go back into the tab's data.
 *
 * @param {Object}   api             CourseBuilderApi.
 * @param {Object}   opts            Options.
 * @param {string}   opts.label      Step name.
 * @param {Object}   opts.patch      New values (R206 fields).
 * @param {Object}   opts.old        Old values (same keys).
 * @param {Function} opts.set        ( values ) puts values into the tab's local state.
 * @param {string}   [opts.coalesce] Coalesce key (typing in one field).
 * @param {string}   [opts.group]    The rev group ('' = none).
 * @param {Object}   [opts.revs]     The tab data's revs.
 * @param {string}   [opts.tab]      The tab whose data holds the revs.
 * @return {Promise} The save.
 */
export function saveDetails(
	api,
	{ label, patch, old, set, coalesce, group = '', revs = null, tab = '' }
) {
	const path = restPath(
		'/rooster-lms/v1/courses/' + api.course.id + '/details',
		api.lang
	);
	const take = ( answer ) => {
		if ( answer && answer.revs ) {
			seenRevs( api, answer.revs );
			if ( tab ) {
				api.patchData( tab, ( d ) => ( {
					...d,
					revs: { ...( d.revs || {} ), ...answer.revs },
				} ) );
			}
		}
	};
	const data = bindRev( api, group, revs, patch );
	const done = holdGroup( group );
	set( patch );
	return api
		.save( {
			label,
			method: 'PATCH',
			path,
			data,
			undo: {
				method: 'PATCH',
				path,
				data: bindRev( api, group, null, old ),
			},
			revert: ( answer ) => {
				set( old );
				take( answer );
			},
			apply: take,
			coalesce,
		} )
		.then(
			( answer ) => {
				done();
				return answer;
			},
			( error ) => {
				done();
				set( old );
				throw error;
			}
		);
}
