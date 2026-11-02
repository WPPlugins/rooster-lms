/**
 * Revisions of the builder's own queued writes (W2 cb1; CB1-D02): every write carries the `rev` its view was based on
 * (CB-D03), but the queue sends writes one after another, so a write queued before the previous one answered would
 * carry a rev the previous one has just replaced. A tracker keeps, per key (the curriculum layout, one item's flags,
 * a lesson's header …), the latest rev the server answered, and puts it into every body bound to that key that has not
 * been sent yet, and into the bodies of the Undo steps. A change made elsewhere still answers 409: the tracker only
 * ever holds revs this page received.
 */

/** Most bodies kept per key (older ones were sent long ago). */
const KEEP = 60;

/**
 * A tracker.
 *
 * @return {Object} {current( key ), seen( key, rev ), bind( key, body ) → body, each( key, fn ), reset( key, rev ), forget( key )}.
 */
export function createRevTracker() {
	const revs = new Map();
	const bodies = new Map();
	return {
		/**
		 * The latest rev of a key.
		 *
		 * @param {string} key Key.
		 * @return {string} Rev ('' = unknown).
		 */
		current: ( key ) => revs.get( key ) || '',
		/**
		 * A rev the server answered for a key: every bound body gets it.
		 *
		 * @param {string} key Key.
		 * @param {string} rev Rev.
		 */
		seen( key, rev ) {
			if ( 'string' !== typeof rev || '' === rev ) {
				return;
			}
			revs.set( key, rev );
			( bodies.get( key ) || [] ).forEach( ( body ) => {
				body.rev = rev;
			} );
		},
		/**
		 * Binds a body (it is sent later): its `rev` follows the key.
		 *
		 * @param {string} key  Key.
		 * @param {Object} body Body (mutated: rev).
		 * @return {Object} The body.
		 */
		bind( key, body ) {
			const list = bodies.get( key ) || [];
			list.push( body );
			if ( list.length > KEEP ) {
				list.splice( 0, list.length - KEEP );
			}
			bodies.set( key, list );
			const rev = revs.get( key );
			if ( rev ) {
				body.rev = rev;
			}
			return body;
		},
		/**
		 * Calls fn on every body bound to a key (new IDs put into bodies not sent yet).
		 *
		 * @param {string}   key Key.
		 * @param {Function} fn  ( body ).
		 */
		each( key, fn ) {
			( bodies.get( key ) || [] ).forEach( fn );
		},
		/**
		 * A rev this page did not produce (its data was read again: another editor's change): the key takes it, and the
		 * bodies bound so far keep the rev they had (W2 review C-1: a body built on the older state must not pass the
		 * check now; it answers 409 and is rebuilt on the new state).
		 *
		 * @param {string} key Key.
		 * @param {string} rev Rev.
		 */
		reset( key, rev ) {
			bodies.delete( key );
			if ( 'string' === typeof rev && '' !== rev ) {
				revs.set( key, rev );
			} else {
				revs.delete( key );
			}
		},
		/**
		 * Forgets a key (its data was reloaded: the next seen() starts it again).
		 *
		 * @param {string} key Key.
		 */
		forget( key ) {
			revs.delete( key );
			bodies.delete( key );
		},
	};
}
