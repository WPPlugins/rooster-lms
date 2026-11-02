/**
 * Kit (W2 cb0): the client's idempotency keys (moved from org-builder/contract.js, which re-exports it).
 */

/**
 * A new op_key: 32 lower-case hex characters (crypto.getRandomValues; Math.random only where it is missing).
 *
 * @return {string} Key.
 */
export function newOpKey() {
	const bytes = new Uint8Array( 16 );
	const cryptoApi =
		'undefined' !== typeof window && window.crypto ? window.crypto : null;
	if ( cryptoApi && 'function' === typeof cryptoApi.getRandomValues ) {
		cryptoApi.getRandomValues( bytes );
	} else {
		for ( let i = 0; i < bytes.length; i++ ) {
			bytes[ i ] = Math.floor( Math.random() * 256 );
		}
	}
	return Array.from( bytes, ( b ) =>
		b.toString( 16 ).padStart( 2, '0' )
	).join( '' );
}
