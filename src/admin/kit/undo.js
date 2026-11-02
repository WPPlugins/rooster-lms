/**
 * Kit (W2 cb0): moved from src/admin/org-builder/undo.js, behaviour unchanged. The model-specific parts are a last
 * `helpers` argument: {remap( ops, ids ), touchedBy( ops )} (defaults: the queue's remapRefs and the `id` / `tmp` of
 * each op); org-builder/undo.js binds the structure builder's remapOps and touchedBy.
 *
 * The undo stack (SB-T; STRUCTURE-BUILDER-PLAN SB-D05, SB-D15, §2.8): session only, per organisation, the last 50
 * steps, each entry = the label of the step and the inverse ops the server answered (computed under the lock), plus
 * the nodes it touches. Temporary IDs are replaced once known; when others change nodes (a conflict, a poll with
 * changes, a merged tree) the entries touching them are REMOVED, not greyed. No Redo in phase 1. Pure functions over
 * arrays (the app keeps the array).
 */
import { __, sprintf } from '@wordpress/i18n';
import { remapRefs } from './queue';

/** Most entries of a stack (the structure builder's LIMITS.max_undo). */
export const MAX_UNDO = 50;

/**
 * Kit default of `touchedBy`: the `id` and `tmp` of each op.
 *
 * @param {Array} ops Ops.
 * @return {Array} Touched node IDs.
 */
export function touchedIds( ops ) {
	const out = new Set();
	( ops || [] ).forEach( ( op ) => {
		[ op.id, op.tmp ].forEach( ( v ) => {
			if ( undefined !== v && null !== v ) {
				out.add( v );
			}
		} );
	} );
	return Array.from( out );
}

/**
 * The helpers with their defaults.
 *
 * @param {Object} [helpers] {remap, touchedBy}.
 * @return {{remap: Function, touchedBy: Function}} Helpers.
 */
function withDefaults( helpers ) {
	return {
		remap: ( helpers && helpers.remap ) || remapRefs,
		touchedBy: ( helpers && helpers.touchedBy ) || touchedIds,
	};
}

let entryCount = 0;

/**
 * Whether two entries are the same step (an entry is copied when its tmp IDs are remapped).
 *
 * @param {Object|null} a Entry.
 * @param {Object|null} b Entry.
 * @return {boolean} Whether.
 */
export function sameEntry( a, b ) {
	return !! a && !! b && ( a === b || ( !! a.key && a.key === b.key ) );
}

/**
 * The undo entry of an answered step, or null with the reason (`undo` null in the answer: not undoable, levels shape).
 *
 * @param {import('../org-builder/contract').Step}      step      Step.
 * @param {import('../org-builder/contract').OpsAnswer} answer    Answer.
 * @param {Object}                                      [helpers] {remap, touchedBy}.
 * @return {{entry: import('../org-builder/contract').UndoEntry|null, reason: string}} Entry.
 */
export function entryOf( step, answer, helpers ) {
	const { remap: remapOps, touchedBy } = withDefaults( helpers );
	if ( step.undo ) {
		return { entry: null, reason: '' };
	}
	const undo = answer && answer.undo;
	if ( ! undo || ! Array.isArray( undo.ops ) || ! undo.ops.length ) {
		return {
			entry: null,
			reason: ( answer && answer.undo_reason ) || 'not_undoable',
		};
	}
	const ids = ( answer && answer.ids ) || {};
	const touches = new Set(
		touchedBy( undo.ops ).concat( touchedBy( remapOps( step.ops, ids ) ) )
	);
	Object.keys( ids ).forEach( ( tmp ) => {
		touches.delete( tmp );
		touches.add( ids[ tmp ] );
	} );
	entryCount += 1;
	return {
		entry: {
			key: 'u' + entryCount,
			label: step.label || undo.label || '',
			ops: undo.ops,
			touches: Array.from( touches ),
			at: Date.now(),
		},
		reason: '',
	};
}

/**
 * The stack with an entry on top (at most `max`, the oldest dropped).
 *
 * @param {Array<import('../org-builder/contract').UndoEntry>} stack Stack.
 * @param {import('../org-builder/contract').UndoEntry}        entry Entry.
 * @param {number}                                             [max] Most entries.
 * @return {Array} Stack.
 */
export function pushEntry( stack, entry, max = MAX_UNDO ) {
	if ( ! entry ) {
		return stack;
	}
	const out = stack.concat( [ entry ] );
	return out.length > max ? out.slice( out.length - max ) : out;
}

/**
 * The stack without one entry.
 *
 * @param {Array}  stack Stack.
 * @param {Object} entry Entry.
 * @return {Array} Stack.
 */
export function removeEntry( stack, entry ) {
	return stack.filter( ( e ) => ! sameEntry( e, entry ) );
}

/**
 * The stack with tmp IDs replaced by the real ones (tmp → real remap).
 *
 * @param {Array}                  stack     Stack.
 * @param {Object<string, number>} ids       tmp → id.
 * @param {Object}                 [helpers] {remap}.
 * @return {Array} Stack (the same array when nothing changed).
 */
export function remapStack( stack, ids, helpers ) {
	const remapOps = withDefaults( helpers ).remap;
	if ( ! ids || ! Object.keys( ids ).length ) {
		return stack;
	}
	const has = ( v ) =>
		'string' === typeof v && Object.prototype.hasOwnProperty.call( ids, v );
	let changed = false;
	const out = stack.map( ( entry ) => {
		const ops = remapOps( entry.ops, ids );
		const touches = entry.touches.map( ( t ) =>
			has( t ) ? ids[ t ] : t
		);
		if (
			JSON.stringify( ops ) === JSON.stringify( entry.ops ) &&
			touches.every( ( t, i ) => t === entry.touches[ i ] )
		) {
			return entry;
		}
		changed = true;
		return { ...entry, ops, touches };
	} );
	return changed ? out : stack;
}

/**
 * The stack without the entries touching nodes others changed (SB-D15).
 *
 * @param {Array}  stack   Stack.
 * @param {Set<*>} changed Changed node IDs ('type:<id>' for types, 'org' for the organisation's settings).
 * @return {{stack: Array, dropped: number}} Stack and how many were dropped.
 */
export function dropTouching( stack, changed ) {
	if ( ! changed || ! changed.size ) {
		return { stack, dropped: 0 };
	}
	// SB-FIX CORRECT-2: a whole-body snapshot (template mode) would put others' changes back: any change drops it.
	const keep = stack.filter(
		( e ) => ! e.whole && ! e.touches.some( ( t ) => changed.has( t ) )
	);
	return { stack: keep, dropped: stack.length - keep.length };
}

/**
 * The step that applies an entry: an undo batch (`undo: true`) through the same queue.
 *
 * @param {import('../org-builder/contract').UndoEntry} entry Entry.
 * @return {import('../org-builder/contract').Step} Step.
 */
export function undoStepOf( entry ) {
	return {
		label: entry.label,
		ops: entry.ops,
		undo: true,
		announce: sprintf(
			/* translators: %s: step name ("Move Kitchen"). */
			__( 'Undone: %s.', 'rooster-lms' ),
			entry.label
		),
	};
}

/**
 * The Undo button's text.
 *
 * @param {import('../org-builder/contract').UndoEntry|undefined} entry Top entry.
 * @return {string} Text.
 */
export function undoLabel( entry ) {
	return entry
		? sprintf(
				/* translators: %s: step name ("Move Kitchen"). */
				__( 'Undo: %s', 'rooster-lms' ),
				entry.label
		  )
		: __( 'Nothing to undo', 'rooster-lms' );
}

/**
 * The sentence after entries were dropped.
 *
 * @param {number} dropped How many.
 * @return {string} Sentence ('' for none).
 */
export function droppedMessage( dropped ) {
	return dropped
		? __(
				'Some undo steps were cleared: others changed those units.',
				'rooster-lms'
		  )
		: '';
}
