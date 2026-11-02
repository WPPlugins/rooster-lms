/**
 * The online test's "Start test" (OnlineTests\OnlineTestView, state join): R351 POST /online-tests/{unit}/start enrols
 * the learner in the online tests and starts the attempt; the page then renders the open attempt.
 */
import { call, readConfig, say } from '../shared/learn-api';

function init() {
	document.querySelectorAll( '[data-rl-online]' ).forEach( ( root ) => {
		const button = root.querySelector( '[data-rl-online-start]' );
		if ( ! button ) {
			return;
		}
		const cfg = readConfig( root, 'data-rl-online' );
		const msg = root.querySelector( '[data-rl-online-msg]' );
		button.addEventListener( 'click', async () => {
			if ( button.disabled ) {
				return;
			}
			button.disabled = true;
			button.setAttribute( 'aria-busy', 'true' );
			say( msg, cfg.i18n.starting || '' );
			try {
				await call( cfg, 'online-tests/' + cfg.unit + '/start', {
					method: 'POST',
					json: {},
				} );
				window.location.reload();
			} catch ( e ) {
				say( msg, e.message || cfg.i18n.failed || '' );
				button.disabled = false;
				button.removeAttribute( 'aria-busy' );
			}
		} );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
