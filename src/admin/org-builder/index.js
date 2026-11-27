/**
 * Entry of build/admin/org-builder.js (SB-T; handle rooster-lms-org-builder, PHP Admin\Builder::register_script();
 * design/SB-CONTRACT.md §9.3): exposeGlobal() before anything else (window.roosterLms.builder for add-ons and themes);
 * the boot object from window.roosterLmsBuilder (PHP Admin\Builder::boot()); the adapters through contract.js
 * getAdapters( { org: createOrgAdapter() }, boot ) (FILTERS.adapters; Pro adds `template`); a mount on every
 * `.rl-org-builder` element (Admin\Builder::mount_html(); data-mode, data-org, …), replacing its read-only fallback.
 * Each mount gets its own organisation adapter (its own serial queue and rev).
 */
import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import { exposeGlobal, getAdapters } from './contract';
import { createOrgAdapter } from './org-adapter';
import { registerApparentRootHeader } from './apparent-root';
import App from './app';

exposeGlobal();

/**
 * Mounts the builder on every mount point of the page.
 *
 * @param {Document|HTMLElement} [scope] Where to look (the document).
 * @return {number} Mounted.
 */
export function mountAll( scope = document ) {
	const boot = window.roosterLmsBuilder || null;
	if ( ! boot ) {
		return 0;
	}
	let count = 0;
	registerApparentRootHeader(); // SB-AR: the portal's apparent root travels with the builder's calls.
	scope.querySelectorAll( '.rl-org-builder' ).forEach( ( element ) => {
		if ( element.dataset.rlMounted ) {
			return;
		}
		element.dataset.rlMounted = '1';
		const mode = 'template' === element.dataset.mode ? 'template' : 'org';
		const adapters = getAdapters( { org: createOrgAdapter() }, boot );
		const local =
			'org' === mode &&
			element.dataset.org &&
			boot.orgId &&
			Number( element.dataset.org ) !== Number( boot.orgId )
				? {
						...boot,
						orgId: Number( element.dataset.org ),
						payload: null,
				  }
				: boot;
		element.classList.add( 'is-mounted' );
		element.setAttribute( 'data-ready', '' );
		createRoot( element ).render(
			<App boot={ local } adapter={ adapters[ mode ] || null } />
		);
		count += 1;
	} );
	return count;
}

domReady( () => mountAll() );
