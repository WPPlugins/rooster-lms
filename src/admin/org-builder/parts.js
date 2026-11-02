/**
 * SB-FX (STRUCTURE-BUILDER-PLAN §6 budget: the main chunk ≤ 160 KB minified / ≤ 50 KB gzip, asserted by
 * tests/phpunit/SB/BundleBudgetTest.php on build/admin/org-builder.js): the builder's second-tier parts load as ONE
 * lazy chunk, `org-builder-ui` (parts-all.js) — the right-click menu with free's items, the Levels pane, the
 * onboarding checklist's body, the Allows tab and the template-apply flow. The app starts loading it as soon as it
 * mounts (the Levels pane and the checklist are on the first screen), so in practice it is there before anyone
 * right-clicks; until then each part shows its fallback (nothing, or the panels' "Loading…" line).
 *
 * Admin\Builder::register_script() registers every `org-builder-<name>.js` chunk with its translations, so the
 * chunk's strings are translated like the main script's.
 */
import { Suspense, createElement, lazy } from '@wordpress/element';

let loading = null;

/**
 * Loads the parts' chunk once (the same promise for every caller; a failed load may be retried).
 *
 * @return {Promise<Object>} The module of parts-all.js.
 */
export function loadParts() {
	if ( ! loading ) {
		loading = import(
			/* webpackChunkName: "org-builder-ui" */ './parts-all'
		).catch( ( error ) => {
			loading = null;
			throw error;
		} );
	}
	return loading;
}

/**
 * A component that renders an export of the parts' chunk with the same props, and `fallback` until it is loaded.
 *
 * @param {string}   name       Export of parts-all.js.
 * @param {Function} [fallback] () → the element shown while loading (null: nothing).
 * @return {Function} Component.
 */
export function lazyPart( name, fallback = () => null ) {
	// eslint-disable-next-line @wordpress/no-unused-vars-before-return -- used by the returned component.
	const Body = lazy( () =>
		loadParts().then( ( module ) => ( { default: module[ name ] } ) )
	);
	return function LazyPart( props ) {
		return createElement(
			Suspense,
			{ fallback: fallback() },
			createElement( Body, props )
		);
	};
}
