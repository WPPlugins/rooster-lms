/**
 * The structure builder's undo stack: the shared kit's (src/admin/kit/undo.js, W2 cb0: moved there unchanged) bound to
 * the structure model's remapOps and touchedBy and to LIMITS.max_undo.
 */
import {
	entryOf as kitEntryOf,
	pushEntry as kitPushEntry,
	remapStack as kitRemapStack,
} from '../kit/undo';
import { LIMITS } from './contract';
import { remapOps, touchedBy } from './model';

export {
	sameEntry,
	removeEntry,
	dropTouching,
	undoStepOf,
	undoLabel,
	droppedMessage,
} from '../kit/undo';

const HELPERS = { remap: remapOps, touchedBy };

/**
 * The undo entry of an answered step (kit entryOf() with the structure model).
 *
 * @param {import('./contract').Step}      step   Step.
 * @param {import('./contract').OpsAnswer} answer Answer.
 * @return {{entry: import('./contract').UndoEntry|null, reason: string}} Entry.
 */
export function entryOf( step, answer ) {
	return kitEntryOf( step, answer, HELPERS );
}

/**
 * The stack with an entry on top (at most LIMITS.max_undo).
 *
 * @param {Array}  stack Stack.
 * @param {Object} entry Entry.
 * @param {number} [max] Most entries.
 * @return {Array} Stack.
 */
export function pushEntry( stack, entry, max = LIMITS.max_undo ) {
	return kitPushEntry( stack, entry, max );
}

/**
 * The stack with tmp IDs replaced (kit remapStack() with the structure model's remapOps).
 *
 * @param {Array}                  stack Stack.
 * @param {Object<string, number>} ids   tmp → id.
 * @return {Array} Stack.
 */
export function remapStack( stack, ids ) {
	return kitRemapStack( stack, ids, HELPERS );
}
