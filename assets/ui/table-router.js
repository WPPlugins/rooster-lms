/**
 * Router mode of the Rooster LMS data table (A2-PLAN 4.3, A2-D20): a script module, enqueued only with portal tables.
 * table.js fetches the page itself (GET, or POST with the search; the latest request wins) and, when the parts it
 * swaps carry Interactivity directives (rows with actions), dispatches the cancelable `rooster-lms-table:navigate`
 * event with the HTML. This module cancels it and renders the HTML with the Interactivity router (loaded on demand),
 * so the router regions are replaced and their directives hydrated; the address is replaced, not pushed. The
 * promise it leaves in `detail.promise` settles when the router is done; if the router cannot load, table.js swaps
 * the parts itself.
 */
document.addEventListener( 'rooster-lms-table:navigate', ( event ) => {
	const detail = event.detail || {};
	if ( ! detail.url || ! detail.html ) {
		return;
	}
	event.preventDefault();
	detail.promise = import( '@wordpress/interactivity-router' ).then(
		( { actions } ) =>
			actions.navigate( detail.url, {
				html: detail.html,
				force: true,
				replace: detail.replace !== false,
				loadingAnimation: false,
				screenReaderAnnouncement: false,
			} )
	);
} );
