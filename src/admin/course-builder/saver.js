/**
 * The course builder's save pipeline (W2 cb0; COURSE-BUILDER-PLAN CB-D03): every field write goes through the kit's
 * serial queue (one request at a time, retries with the same key on network failures, waiting writes of one field
 * merged) and leaves an Undo entry (kit undo stack) when it can be undone. A write is a REST call to an entity route
 * (contract.js `Write`); its undo is the call that puts the old value back.
 *
 * W2 review C-1: an op's `data` may be a function (async allowed), called when the op is sent: an Undo that re-applies
 * the inverse of a step to the newest state this page knows (the curriculum, the FAQ links) instead of a snapshot
 * taken when the step was made. It throws (status 422) when the step can no longer be undone.
 */
import { createQueue } from '../kit/queue';
import { pushEntry, removeEntry, undoStepOf } from '../kit/undo';

let entryCount = 0;

/**
 * The saver.
 *
 * @param {Object}   options           Options.
 * @param {Function} options.fetch     ( {method, path, data} ) → Promise (apiFetch).
 * @param {Function} [options.onState] ( queue state ) on every change.
 * @param {Object}   [options.timers]  {set, clear} (tests).
 * @return {Object} {save( write ), undo( entry ), stack(), retryNow(), size(), idle(), drop( entry ), onStack( fn )}.
 */
export function createSaver( { fetch, onState = () => {}, timers } ) {
	let stack = [];
	let listener = () => {};
	// coalesce key → {undoOps, revert} of the step that is still WAITING in the queue for that key (W2 review C-9:
	// keyed on the waiting step, not on its promise: a write behind an in-flight one of the same field is a step of
	// its own with its own Undo, the value the first write set).
	const waiting = new Map();
	const entered = new WeakSet();
	const idlers = [];
	const queue = createQueue( {
		send: async ( body ) => {
			let answer = null;
			for ( const op of body.ops ) {
				let data = op.data;
				if ( 'function' === typeof data ) {
					try {
						data = await data();
					} catch ( e ) {
						// Never a retry: the step cannot be built (what it changed is gone).
						throw e && e.status
							? e
							: {
									status: 422,
									code: 'rooster_lms_undo_gone',
									message: ( e && e.message ) || '',
									data: {},
							  };
					}
				}
				answer = await fetch( {
					method: op.method,
					path: op.path,
					data,
				} );
			}
			return answer;
		},
		onChange: ( state ) => {
			onState( state );
			if ( ! state.waiting ) {
				idlers.splice( 0 ).forEach( ( resolve ) => resolve() );
			}
		},
		timers,
	} );
	const setStack = ( next ) => {
		stack = next;
		listener( stack );
	};

	return {
		/**
		 * Queues a write.
		 *
		 * @param {import('./contract').Write} write Write.
		 * @return {Promise<{answer: Object, entry: Object|null}>} Settles once.
		 */
		save( write ) {
			const key = write.coalesce ? 'w:' + write.coalesce : '';
			let data = write.data;
			if ( write.rev ) {
				data =
					'function' === typeof write.data
						? () =>
								Promise.resolve( write.data() ).then(
									( d ) => ( {
										...( d || {} ),
										rev: write.rev,
									} )
								)
						: { ...( write.data || {} ), rev: write.rev };
			}
			const step = {
				label: write.label,
				ops: [ { method: write.method, path: write.path, data } ],
				coalesce: key,
				undoOps: write.undo ? [].concat( write.undo ) : null, // W2 cb1: one op or a list.
				revert: write.revert || null,
				apply: write.apply,
				tab: write.tab || '',
			};
			let mine = null;
			if ( key && queue.wouldMerge( step ) && waiting.has( key ) ) {
				// It merges into the waiting write of the same field: one step, whose Undo puts back the value before
				// that write.
				mine = waiting.get( key );
				step.undoOps = mine.undoOps;
				step.revert = mine.revert;
			} else if ( key ) {
				mine = { undoOps: step.undoOps, revert: step.revert };
				waiting.set( key, mine );
			}
			const settled = () => {
				if ( key && waiting.get( key ) === mine ) {
					waiting.delete( key );
				}
			};
			return queue.push( step ).then(
				( { answer, step: done } ) => {
					settled();
					let entry = null;
					if ( ! entered.has( done ) ) {
						entered.add( done );
						if ( 'function' === typeof done.apply ) {
							done.apply( answer );
						}
						if ( done.undoOps ) {
							entryCount += 1;
							entry = {
								key: 'cb' + entryCount,
								label: done.label,
								ops: done.undoOps,
								touches: [ done.tab ],
								revert: done.revert,
								at: Date.now(),
							};
							setStack( pushEntry( stack, entry ) );
						}
					}
					return { answer, entry };
				},
				( error ) => {
					settled();
					throw error;
				}
			);
		},
		/**
		 * Undoes an entry (the top one in practice): its ops through the same queue, then its revert().
		 *
		 * @param {Object} entry Entry.
		 * @return {Promise<Object>} The answer.
		 */
		undo( entry ) {
			setStack( removeEntry( stack, entry ) );
			return queue.push( undoStepOf( entry ) ).then(
				( { answer } ) => {
					if ( 'function' === typeof entry.revert ) {
						entry.revert( answer );
					}
					return answer;
				},
				( error ) => {
					setStack( pushEntry( stack, entry ) );
					throw error;
				}
			);
		},
		/**
		 * Forgets the entries of a tab (its data was reloaded: Take theirs, another language).
		 *
		 * @param {string} tab Tab ('' = all).
		 */
		forget( tab ) {
			setStack(
				tab ? stack.filter( ( e ) => ! e.touches.includes( tab ) ) : []
			);
		},
		stack: () => stack,
		onStack( fn ) {
			listener = fn;
		},
		retryNow: () => queue.retryNow(),
		size: () => queue.size(),
		/**
		 * Resolves once nothing waits or is in flight (W2 review C-1: a conflict's "Keep mine" is rebuilt on the server's
		 * state after the writes before it answered).
		 *
		 * @return {Promise} Idle.
		 */
		idle: () =>
			queue.size()
				? new Promise( ( resolve ) => idlers.push( resolve ) )
				: Promise.resolve(),
		/**
		 * Drops an entry from the stack (its Undo was resolved another way).
		 *
		 * @param {Object} entry Entry.
		 */
		drop( entry ) {
			setStack( removeEntry( stack, entry ) );
		},
	};
}
