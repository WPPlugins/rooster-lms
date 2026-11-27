/**
 * The next live class as a one-line chip (Blocks\Render\LiveSession::chip(); the multi-look demo's Raw, 22 Nov 2026).
 * Every `[data-rl-live-chip]` counts down from the visitor's own clock to its data-start (UTC), every second: its
 * words are the server's, translated (data-next with %s, data-format with %1$s days and %2$s hh:mm:ss, data-live);
 * at the start it says data-live, at data-end it hides itself. A page cache may hold the page: nothing is taken from
 * the server's clock. Where the visitor paused the page's motion (the theme's «Pause motion», WCAG 2.2.2,
 * :root[data-rooster-motion="paused"]) the count stands until they let it go again. A module with no words of its own.
 */
const chips = Array.from( document.querySelectorAll( '[data-rl-live-chip]' ) );

/**
 * Milliseconds as the chip's countdown: whole days, then hh:mm:ss, in the given format.
 *
 * @param {number} ms     Milliseconds (0 or more).
 * @param {string} format "%1$sd %2$s".
 * @return {string} The countdown.
 */
function left( ms, format ) {
	const s = Math.max( 0, Math.floor( ms / 1000 ) );
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	const clock =
		pad( Math.floor( ( s % 86400 ) / 3600 ) ) +
		':' +
		pad( Math.floor( ( s % 3600 ) / 60 ) ) +
		':' +
		pad( s % 60 );
	return format
		.replace( '%1$s', String( Math.floor( s / 86400 ) ) )
		.replace( '%2$s', clock );
}

/**
 * Brings every chip up to date.
 */
function tick() {
	if (
		document.documentElement.getAttribute( 'data-rooster-motion' ) ===
		'paused'
	) {
		return;
	}
	const now = Date.now();
	for ( const chip of chips ) {
		const start = Date.parse( chip.getAttribute( 'data-start' ) || '' );
		const end = Date.parse( chip.getAttribute( 'data-end' ) || '' );
		const words = chip.querySelector( '.rooster-lms-live-chip__words' );
		if ( ! words || Number.isNaN( start ) || Number.isNaN( end ) ) {
			continue;
		}
		if ( now >= end ) {
			chip.hidden = true;
			chip.setAttribute( 'data-state', 'ended' );
			chip.setAttribute( 'data-status', 'ended' );
			chip.removeAttribute( 'data-view' );
			continue;
		}
		const running = now >= start;
		const text = running
			? chip.getAttribute( 'data-live' ) || ''
			: ( chip.getAttribute( 'data-next' ) || '%s' ).replace(
					'%s',
					left( start - now, chip.getAttribute( 'data-format' ) || '%1$sd %2$s' )
			  );
		if ( words.textContent !== text ) {
			words.textContent = text;
		}
		chip.setAttribute( 'data-state', running ? 'running' : 'upcoming' );
		// The status word beside it (the vocabulary's rule 3): upcoming; «running» is not one of its words.
		// «running» is a view (data-view).
		if ( running ) {
			chip.removeAttribute( 'data-status' );
			chip.setAttribute( 'data-view', 'running' );
		} else {
			chip.setAttribute( 'data-status', 'upcoming' );
			chip.removeAttribute( 'data-view' );
		}
	}
}

if ( chips.length ) {
	tick();
	// On the second's edge, then every second.
	setTimeout( () => {
		tick();
		setInterval( tick, 1000 );
	}, 1000 - ( Date.now() % 1000 ) );
}
