/**
 * Entry of the Plans list's drag order (build:admin → build/admin/plans.js), enqueued by the S1b module on
 * Rooster LMS → Plans only.
 */
import { init } from './order';

if ( typeof document !== 'undefined' ) {
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', () => init( document ) );
	} else {
		init( document );
	}
}
