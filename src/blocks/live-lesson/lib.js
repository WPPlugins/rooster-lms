/**
 * Pure helpers of the live lesson view (view.js; tested by lib.test.js).
 */

/**
 * Milliseconds a timer may wait (setTimeout's limit is about 24.8 days).
 */
export const MAX_WAIT = 2147e6;

/**
 * How long a phase reload is not repeated (no reload loop, LS-D04 F7).
 */
export const RELOAD_GUARD = 20000;

/**
 * Milliseconds until the next poll of the state, or null when none is needed.
 *
 * - scheduled: once the join window opens (openAt), then the clock makes it live;
 * - live: every `poll` seconds (30);
 * - ended: every minute for three hours (a recording may arrive), then none;
 * - recorded: none.
 *
 * @param {string} phase scheduled|live|ended|recorded.
 * @param {number} now   Now (ms, the server's clock).
 * @param {Object} cfg   {openAt, endAt, poll}.
 * @return {?number} Delay (ms).
 */
export function nextDelay( phase, now, cfg ) {
	const poll = Math.max( 5, cfg.poll || 30 ) * 1000;
	if ( phase === 'live' ) {
		return poll;
	}
	if ( phase === 'scheduled' ) {
		if ( ! cfg.openAt ) {
			return null;
		}
		return Math.min( MAX_WAIT, Math.max( 1000, cfg.openAt - now + 500 ) );
	}
	if ( phase === 'ended' ) {
		return cfg.endAt && now < cfg.endAt + 3 * 3600e3 ? 60000 : null;
	}
	return null;
}

/**
 * Whether the page must be rendered again: the server's phase differs from the page's.
 *
 * @param {string} rendered The page's phase.
 * @param {string} server   The poll's phase.
 * @return {boolean} Reload.
 */
export function needsReload( rendered, server ) {
	return !! server && !! rendered && server !== rendered;
}

/**
 * Whether a reload is allowed now (none within RELOAD_GUARD of the last one for the same occurrence).
 *
 * @param {?number} last Time of the last reload (ms), or null.
 * @param {number}  now  Now (ms).
 * @return {boolean} Allowed.
 */
export function reloadAllowed( last, now ) {
	return ! last || now - last > RELOAD_GUARD;
}

/**
 * A signature of a materials list (changes when one is added, removed or renamed).
 *
 * @param {Array} list Materials ({id, title, url}).
 * @return {string} Signature.
 */
export function signature( list ) {
	return ( list || [] )
		.map( ( m ) => m.id + ':' + m.title + ':' + ( m.release || '' ) )
		.join( '|' );
}

/**
 * Whether the poll's list differs from the list the page was rendered with (IDs and titles, in order). The poll's
 * first answer replaces the list only then: a material added between the page load and the first poll appears at
 * once instead of waiting for the next change.
 *
 * @param {Array} rendered The page's list ({id, title}).
 * @param {Array} list     The poll's list ({id, title}).
 * @return {boolean} Differs.
 */
export function differsFromRendered( rendered, list ) {
	const key = ( items ) =>
		( items || [] )
			.map( ( m ) => String( m.id ) + ':' + m.title )
			.join( '|' );
	return key( rendered ) !== key( list );
}

/**
 * The number of chunks of a file.
 *
 * @param {number} size  Bytes.
 * @param {number} chunk Bytes per chunk.
 * @return {number} Chunks (at least 1).
 */
export function chunkCount( size, chunk ) {
	return Math.max( 1, Math.ceil( size / Math.max( 1, chunk ) ) );
}

/**
 * The byte range of a chunk.
 *
 * @param {number} index Chunk index.
 * @param {number} size  File size.
 * @param {number} chunk Bytes per chunk.
 * @return {Array<number>} [start, end) bytes.
 */
export function chunkRange( index, size, chunk ) {
	const start = index * chunk;
	return [ start, Math.min( size, start + chunk ) ];
}

/**
 * Whole percent done.
 *
 * @param {number} done  Units done.
 * @param {number} total Units.
 * @return {number} 0..100.
 */
export function percent( done, total ) {
	if ( ! total ) {
		return 100;
	}
	return Math.max( 0, Math.min( 100, Math.floor( ( done / total ) * 100 ) ) );
}

/**
 * A random upload ID (32 hex characters).
 *
 * @param {Object} cryptoApi window.crypto (or a stand-in).
 * @return {string} ID.
 */
export function uploadId( cryptoApi ) {
	const bytes = new Uint8Array( 16 );
	if ( cryptoApi && cryptoApi.getRandomValues ) {
		cryptoApi.getRandomValues( bytes );
	} else {
		for ( let i = 0; i < bytes.length; i++ ) {
			bytes[ i ] = Math.floor( Math.random() * 256 );
		}
	}
	return Array.from(
		bytes,
		( b ) => ( b < 16 ? '0' : '' ) + b.toString( 16 )
	).join( '' );
}

/**
 * The extension of a file name allowed for a recording.
 *
 * @param {string} name File name.
 * @return {boolean} Allowed.
 */
export function isRecording( name ) {
	return /\.(mp4|m4v|webm|mp3|m4a|ogg)$/i.test( name || '' );
}

/**
 * The message of a failed request's JSON ({message}) or the fallback.
 *
 * @param {*}      body     Parsed body.
 * @param {string} fallback Text.
 * @return {string} Message.
 */
export function errorText( body, fallback ) {
	return body && typeof body.message === 'string' && body.message
		? body.message
		: fallback;
}
