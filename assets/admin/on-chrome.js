/**
 * Our pieces on the Rooster admin chrome (Admin\Home\HomeModule, since 24 Oct 2026; the chrome itself, its pins, its
 * palette and its Home page are the library's script): the "Designer" switch (W2 ed, CourseBuilder\EditorToggle) and
 * the language switch (OW-LANG, Admin\Home\LanguageToggle) in the menu bar's tools area, saved through our ui-prefs
 * route; and the one-click trial's poll (H2) on the Home page. Data: window.roosterLmsOnChrome
 * (HomeModule::script_data()).
 */
( function ( root ) {
	'use strict';
	const doc = root.document;
	const data = root.roosterLmsOnChrome || {};
	const l10n = data.l10n || {};

	let live = null;
	function announce( text ) {
		if ( ! live ) {
			live = doc.createElement( 'p' );
			live.className = 'screen-reader-text';
			live.setAttribute( 'aria-live', 'polite' );
			doc.body.appendChild( live );
		}
		live.textContent = '';
		root.setTimeout( () => {
			live.textContent = text;
		}, 30 );
	}

	// One preference to our ui-prefs route (POST with the value, DELETE without), the REST nonce in the header.
	function save( key, value ) {
		const body = null === value ? { key } : { key, value };
		return root
			.fetch( data.rest, {
				method: null === value ? 'DELETE' : 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': data.nonce,
				},
				body: JSON.stringify( body ),
			} )
			.then( ( response ) => {
				if ( ! response.ok ) {
					throw new Error( String( response.status ) );
				}
				return response.json();
			} )
			.catch( ( error ) => {
				announce( l10n.failed || '' );
				throw error;
			} );
	}

	/* ── W2 ed: the "Designer" switch ───────────────────────────────── */
	// The user's own default editor, saved at once without a reload (ui-prefs key `editor`); the lists follow it from
	// their next render. A refused or failed save puts the switch back.
	const editorPref = doc.querySelector( '[data-rl-editor-pref]' );
	const editorInput = editorPref ? editorPref.querySelector( '[data-rl-editor-toggle]' ) : null;
	if ( editorInput ) {
		editorInput.addEventListener( 'change', () => {
			const on = editorInput.checked;
			editorPref.setAttribute( 'aria-busy', 'true' );
			save( 'editor', on ? 'designer' : 'block' )
				.then( () => announce( editorPref.getAttribute( on ? 'data-rl-on' : 'data-rl-off' ) || '' ) )
				.catch( () => {
					editorInput.checked = ! on;
				} )
				.then( () => editorPref.removeAttribute( 'aria-busy' ) );
		} );
	}

	/* ── OW-LANG: the language switch ───────────────────────────────── */
	// On: the screens follow the translation plugin's admin bar language; off: the user's own WordPress language
	// (ui-prefs key `ui_language`). The texts change with it, so the page reloads after the save; a refused or failed
	// save puts the switch back.
	const langPref = doc.querySelector( '[data-rl-lang-pref]' );
	const langInput = langPref ? langPref.querySelector( '[data-rl-lang-toggle]' ) : null;
	if ( langInput ) {
		langInput.addEventListener( 'change', () => {
			const on = langInput.checked;
			langPref.setAttribute( 'aria-busy', 'true' );
			save( 'ui_language', on ? 'switcher' : 'profile' )
				.then( () => root.location.reload() )
				.catch( () => {
					langInput.checked = ! on;
					langPref.removeAttribute( 'aria-busy' );
				} );
		} );
	}

	/* ── The one-click trial (H2): poll until the site is connected ──── */
	const waiting = doc.querySelector( '[data-rl-signup-poll]' );
	if ( waiting && data.signup && root.fetch ) {
		let tries = 0;
		const done = [ 'connected', 'expired', 'rejected', 'mismatch', 'none' ];
		const land = ( outcome ) => {
			const url = new URL( root.location.href );
			url.searchParams.set( 'rooster_lms_notice', 'signup_' + ( 'none' === outcome ? 'expired' : outcome ) );
			url.hash = 'connected' === outcome ? 'rooster-lms-account' : 'rooster-lms-pro-adds';
			root.location.assign( url.toString() );
		};
		const schedule = () => {
			if ( tries < 360 ) {
				root.setTimeout( tick, tries < 12 ? 5000 : 15000 );
			}
		};
		function tick() {
			tries++;
			root.fetch( data.signup, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': data.nonce },
			} )
				.then( ( r ) => r.json() )
				.then( ( j ) => {
					const outcome = j && j.status;
					if ( done.includes( outcome ) ) {
						land( outcome );
						return;
					}
					schedule();
				} )
				.catch( schedule );
		}
		schedule();
	}
} )( window );
