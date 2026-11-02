/**
 * Kit (W2 cb0): moved from src/admin/org-builder/queue.js, behaviour unchanged. The model-specific parts are options:
 * `remap( ops, ids )` (tmp → real IDs in the waiting steps; default remapRefs()) and `refersTo( ops, tmps )` (default:
 * the structure builder's reference fields). The structure builder passes its own remapOps (org-builder/queue.js).
 *
 * The serial queue of R135 requests (SB-T; STRUCTURE-BUILDER-PLAN SB-D04, §2.8, §2.10): one request in flight per
 * organisation; each step carries an op_key that every retry keeps (the server answers a replay, never applies twice);
 * consecutive renames of one unit, reorders under one parent and pool edits of one unit coalesce while they wait;
 * temporary IDs of an answered step are replaced in the waiting steps; network failures and 5xx answers retry at 2, 5,
 * 15 and 30 s, then every 30 s ("Offline"); a refusal rejects that step (and the waiting steps that build on units it
 * would have created) and the queue goes on.
 */
import { newOpKey } from './ids';

/** Retry delays (ms); the last repeats. */
export const RETRY_DELAYS = Object.freeze( [ 2000, 5000, 15000, 30000 ] );

/**
 * A StepError from whatever apiFetch (or a test) threw.
 *
 * @param {*} error Thrown value.
 * @return {import('../org-builder/contract').StepError & {retry: boolean}} Error.
 */
export function toStepError( error ) {
	const e = error && 'object' === typeof error ? error : {};
	const data = e.data && 'object' === typeof e.data ? e.data : {};
	let status = Number( e.status || data.status ) || 0;
	const code = 'string' === typeof e.code ? e.code : '';
	if ( 'invalid_json' === code && ! status ) {
		status = 500; // A PHP fatal or a proxy page: the site answered, not with JSON.
	}
	const retry =
		0 === status ||
		'fetch_error' === code ||
		408 === status ||
		429 === status ||
		status >= 500;
	return {
		status,
		code: code || ( 0 === status ? 'network' : '' ),
		message: 'string' === typeof e.message ? e.message : '',
		data,
		retry,
	};
}

/**
 * Merges a waiting step with the next one of the same coalesce key: the later values, the earlier `expect` (what the
 * server holds now), the earlier label (the Undo button names the step as it began), the later announcement.
 *
 * @param {import('../org-builder/contract').Step} a Earlier (waiting).
 * @param {import('../org-builder/contract').Step} b Later.
 * @return {import('../org-builder/contract').Step|null} Merged, or null when they cannot merge.
 */
export function coalesceSteps( a, b ) {
	if (
		! a.coalesce ||
		a.coalesce !== b.coalesce ||
		a.ops.length !== b.ops.length ||
		a.undo ||
		b.undo
	) {
		return null;
	}
	const ops = [];
	for ( let i = 0; i < a.ops.length; i++ ) {
		const x = a.ops[ i ];
		const y = b.ops[ i ];
		if ( x.op !== y.op || x.id !== y.id || x.parent !== y.parent ) {
			return null;
		}
		const merged = { ...x, ...y };
		if ( x.expect || y.expect ) {
			merged.expect = { ...( y.expect || {} ), ...( x.expect || {} ) };
		}
		ops.push( merged );
	}
	return { ...a, ...b, label: a.label, ops };
}

/**
 * The queue.
 *
 * @param {Object}   options            Options.
 * @param {Function} options.send       ( body ) → Promise<OpsAnswer>; body = {base_rev, op_key, undo, ops}.
 * @param {Function} [options.baseRev]  () → the rev to send as base_rev.
 * @param {Function} [options.onChange] ( state ) on every change: {waiting, inFlight, offline, retryIn}.
 * @param {Function} [options.onAnswer] ( answer, step ) before the step's promise resolves (merge into the model).
 * @param {Array}    [options.delays]   Retry delays.
 * @param {Object}   [options.timers]   {set, clear} (tests).
 * @param {Function} [options.remap]    ( ops, ids ) → ops with tmp IDs replaced (default remapRefs).
 * @param {Function} [options.refersTo] ( ops, Set<tmp> ) → whether the ops refer to one of the tmps.
 * @return {Object} Queue: push( step ) → Promise<{answer, step}>, state(), retryNow(), size(), clear().
 */
export function createQueue( options ) {
	const send = options.send;
	const baseRev = options.baseRev || ( () => '' );
	const onChange = options.onChange || ( () => {} );
	const onAnswer = options.onAnswer || ( () => {} );
	const delays = options.delays || RETRY_DELAYS;
	const remap = options.remap || remapRefs;
	const refers = options.refersTo || refersTo;
	const timers = options.timers || {
		set: ( fn, ms ) => setTimeout( fn, ms ),
		clear: ( t ) => clearTimeout( t ),
	};

	/** @type {Array<{step: Object, opKey: string, resolvers: Array, attempts: number}>} */
	let items = [];
	let flying = null;
	let offline = false;
	let timer = null;
	let retryIn = 0;

	const state = () => ( {
		waiting: items.length + ( flying ? 1 : 0 ),
		inFlight: !! flying,
		offline,
		retryIn,
	} );
	const changed = () => onChange( state() );

	const settle = ( item, method, value ) =>
		item.resolvers.forEach( ( r ) => r[ method ]( value ) );

	const pump = () => {
		if ( flying || timer || ! items.length ) {
			changed();
			return;
		}
		flying = items.shift();
		const item = flying;
		item.attempts += 1;
		changed();
		const body = {
			base_rev: baseRev(),
			op_key: item.opKey,
			undo: !! item.step.undo,
			ops: item.step.ops,
		};
		if ( item.step.textLang ) {
			body.text_lang = item.step.textLang;
		}
		Promise.resolve()
			.then( () => send( body ) )
			.then(
				( answer ) => {
					flying = null;
					offline = false;
					retryIn = 0;
					const ids = ( answer && answer.ids ) || {};
					if ( Object.keys( ids ).length ) {
						items = items.map( ( other ) => ( {
							...other,
							step: {
								...other.step,
								ops: remap( other.step.ops, ids ),
							},
						} ) );
					}
					try {
						onAnswer( answer, item.step );
					} finally {
						settle( item, 'resolve', { answer, step: item.step } );
						pump();
					}
				},
				( thrown ) => {
					const error = toStepError( thrown );
					if ( error.retry ) {
						// Same op_key on every retry (SB-D04): put it back in front and wait.
						flying = null;
						items.unshift( item );
						offline = true;
						const delay =
							delays[
								Math.min( item.attempts - 1, delays.length - 1 )
							];
						retryIn = delay;
						timer = timers.set( () => {
							timer = null;
							retryIn = 0;
							pump();
						}, delay );
						changed();
						return;
					}
					flying = null;
					offline = false;
					retryIn = 0;
					// Steps that build on units this one would have created cannot succeed either.
					const lost = new Set(
						item.step.ops.map( ( o ) => o.tmp ).filter( Boolean )
					);
					const dropped = [];
					if ( lost.size ) {
						items = items.filter( ( other ) => {
							if ( refers( other.step.ops, lost ) ) {
								dropped.push( other );
								other.step.ops.forEach(
									( o ) => o.tmp && lost.add( o.tmp )
								);
								return false;
							}
							return true;
						} );
					}
					settle( item, 'reject', error );
					dropped.forEach( ( other ) =>
						settle( other, 'reject', { ...error, dependent: true } )
					);
					pump();
				}
			);
	};

	return {
		/**
		 * Queues a step.
		 *
		 * @param {import('../org-builder/contract').Step} step Step.
		 * @return {Promise<{answer: Object, step: Object}>} Settles once with the answer or a StepError.
		 */
		push( step ) {
			return new Promise( ( resolve, reject ) => {
				const last = items[ items.length - 1 ];
				const merged = last ? coalesceSteps( last.step, step ) : null;
				if ( merged ) {
					last.step = merged;
					last.resolvers.push( { resolve, reject } );
					changed();
					return;
				}
				items.push( {
					step,
					opKey: step.opKey || newOpKey(),
					resolvers: [ { resolve, reject } ],
					attempts: 0,
				} );
				pump();
			} );
		},
		state,
		/**
		 * Whether a step would merge into the last waiting step (W2 review C-9: the course builder's saver gives a
		 * write behind an in-flight one of the same field its own Undo).
		 *
		 * @param {import('../org-builder/contract').Step} step Step.
		 * @return {boolean} Whether.
		 */
		wouldMerge( step ) {
			const last = items[ items.length - 1 ];
			return !! last && null !== coalesceSteps( last.step, step );
		},
		size: () => items.length + ( flying ? 1 : 0 ),
		/** Retries at once (the browser came back online, the user pressed Retry). */
		retryNow() {
			if ( timer ) {
				timers.clear( timer );
				timer = null;
				retryIn = 0;
				pump();
			}
		},
		/** Drops every waiting step (an organisation switch); the one in flight still settles. */
		clear() {
			const gone = items;
			items = [];
			if ( timer ) {
				timers.clear( timer );
				timer = null;
			}
			offline = false;
			retryIn = 0;
			gone.forEach( ( item ) =>
				settle( item, 'reject', {
					status: 0,
					code: 'cleared',
					message: '',
					data: {},
					retry: false,
				} )
			);
			changed();
		},
	};
}

/**
 * Whether ops refer to one of the given tmps.
 *
 * @param {Array} ops  Ops.
 * @param {Set}   tmps tmps.
 * @return {boolean} Whether.
 */
export function refersTo( ops, tmps ) {
	return ops.some( ( op ) =>
		[ op.id, op.parent, op.unit, op.type_id ]
			.concat( op.ids || [], op.parents || [], op.children || [] )
			.some( ( v ) => 'string' === typeof v && tmps.has( v ) )
	);
}

/**
 * Kit default of `remap`: every string value of an op (top level, arrays included; not `op` or `tmp`) that is a known
 * tmp becomes its real ID.
 *
 * @param {Array}                  ops Ops.
 * @param {Object<string, number>} ids tmp → id.
 * @return {Array} Ops (the same array when there is nothing to map).
 */
export function remapRefs( ops, ids ) {
	if ( ! ids || ! Object.keys( ids ).length ) {
		return ops;
	}
	const map = ( v ) =>
		'string' === typeof v && Object.prototype.hasOwnProperty.call( ids, v )
			? ids[ v ]
			: v;
	return ops.map( ( op ) => {
		const out = { ...op };
		Object.keys( out ).forEach( ( key ) => {
			if ( 'op' === key || 'tmp' === key ) {
				return;
			}
			out[ key ] = Array.isArray( out[ key ] )
				? out[ key ].map( map )
				: map( out[ key ] );
		} );
		return out;
	} );
}
