/**
 * W2 review C-9, C-2, C-3: the revs of the course builder's field groups (a detail, a setting, an item's sequencing rules,
 * the FAQ links, the notice …) as this page knows them, shared by every tab and section that writes them (one module
 * instance in all the chunks that import it). A write's body and its Undo's are bound to the group's rev: the newest
 * one this page received when they are sent (a read of the group, then each answer of its writes; the rev tracker of
 * the curriculum, CB1-D02), so a write queued behind another of the same group is checked against the rev that write
 * produced, and an Undo built on an older value answers 409 instead of overwriting another editor's.
 */
import { addAction } from '@wordpress/hooks';
import { EVENTS } from './contract';
import { createRevTracker } from './curriculum/revs';

/** Writes on their way, by group. */
const pending = new Map();

/** The newest rev of each group this page received, per course and language (W2 review C-9). */
let tracker = createRevTracker();

/**
 * The tracker's key of a group.
 *
 * @param {Object} api   CourseBuilderApi.
 * @param {string} group Group.
 * @return {string} Key.
 */
function trackKey( api, group ) {
	return (
		api.course.id +
		':' +
		( ( api.lang && api.lang.current ) || '' ) +
		':' +
		group
	);
}

/**
 * A body of a group's write (or of its Undo) bound to the group's rev: its `rev` is the newest one this page knows
 * when the body is sent — the data's rev while nothing of the group is on its way, then each answer of the group's
 * writes (W2 review C-9).
 *
 * @param {Object}      api   CourseBuilderApi.
 * @param {string}      group Group ('' = no rev).
 * @param {Object|null} revs  The data's revs (null: an Undo body, which only follows the answers).
 * @param {Object}      body  Body (a copy is bound).
 * @return {Object} The bound body.
 */
export function bindRev( api, group, revs, body ) {
	const out = { ...( body || {} ) };
	if ( ! group ) {
		return out;
	}
	const key = trackKey( api, group );
	const known = revs && revs[ group ];
	// The tracker knows the newest rev once a read or a write of the group answered (W2 review C-2: another part
	// of the builder may hold an older copy of the same group's rev); the caller's rev only seeds it.
	if ( known && ! tracker.current( key ) ) {
		tracker.seen( key, known );
	}
	return tracker.bind( key, out );
}

/**
 * The revs of a read (a tab's data, a section's): the newest of each group nothing is being written to; bodies bound
 * before keep their rev (W2 review C-2: an Undo built on the older value answers 409 instead of overwriting).
 *
 * @param {Object} api  CourseBuilderApi (or {course: {id}, lang}).
 * @param {Object} revs group => rev.
 */
export function noteRead( api, revs ) {
	Object.keys( revs || {} ).forEach( ( group ) => {
		if ( ! ( ( pending.get( group ) || 0 ) > 0 ) ) {
			tracker.reset( trackKey( api, group ), revs[ group ] );
		}
	} );
}

addAction(
	EVENTS.loaded,
	'rooster-lms/course-builder-revs',
	( tab, answer, api ) =>
		noteRead( api, answer && answer.data && answer.data.revs )
);

/**
 * The revs of an answer: every body bound to those groups takes them.
 *
 * @param {Object} api  CourseBuilderApi.
 * @param {Object} revs group => rev.
 */
export function seenRevs( api, revs ) {
	Object.keys( revs || {} ).forEach( ( group ) =>
		tracker.seen( trackKey( api, group ), revs[ group ] )
	);
}

/**
 * Counts a write of a group as on its way (bindRev() then follows the answers, not the data); call the answer when
 * it settled.
 *
 * @param {string} group Group ('' = none).
 * @return {Function} () when the write settled.
 */
export function holdGroup( group ) {
	if ( ! group ) {
		return () => {};
	}
	pending.set( group, ( pending.get( group ) || 0 ) + 1 );
	let done = false;
	return () => {
		if ( ! done ) {
			done = true;
			pending.set(
				group,
				Math.max( 0, ( pending.get( group ) || 1 ) - 1 )
			);
		}
	};
}

/**
 * The newest rev of a group this page knows ('' = none).
 *
 * @param {Object} api   CourseBuilderApi.
 * @param {string} group Group.
 * @return {string} Rev.
 */
export function currentRev( api, group ) {
	return tracker.current( trackKey( api, group ) );
}

/**
 * How many writes of a group are on their way.
 *
 * @param {string} group Group.
 * @return {number} Count.
 */
export function pendingOf( group ) {
	return pending.get( group ) || 0;
}

/**
 * Forgets every rev and pending count (tests).
 */
export function resetRevs() {
	pending.clear();
	tracker = createRevTracker();
}
