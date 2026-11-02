/**
 * The portal's isolated block editor (W2 cb4; COURSE-BUILDER-PLAN §5.2 "CB-4a spike result"). Its own script
 * (build/admin/portal-content-editor.js, PHP CourseBuilder\PortalEditor), loaded with core's block editor packages
 * only when someone presses "Edit content" (kit/lazy-assets.js reads the page's manifest). Core's
 * `@wordpress/block-editor` with an allow-list of blocks (core's and our lesson blocks), the post content read and
 * saved through core's REST posts route (one write path with the wp-admin frame; core's capabilities and kses).
 *
 * W2 gaps 2: the editor runs in a document of its own (frame.js: an iframe with the editor's stylesheets only), so
 * the theme's CSS never reaches its toolbar, panels and popovers; wp-components' runtime styles go there too
 * (StyleProvider). The Media Library (media.js) for users who may upload.
 *
 * window.roosterLms.portalContentEditor.mount( el, { summary, settings, fetch, onStatus } ) → { save(), dirty(),
 * unmount() }; onStatus( 'clean' | 'dirty' | 'saving' | 'saved' | 'error', reason ).
 */
import {
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis -- the style container of an iframed editor, as core's Iframe uses it.
	__experimentalStyleProvider as StyleProvider,
} from '@wordpress/components';
import { createRoot } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { PortalEditor, registerAllowed } from './editor';
import { createFrame } from './frame';
import './portal.scss';

/**
 * Mounts the editor.
 *
 * @param {Element} el   Element.
 * @param {Object}  opts Options.
 * @return {Object} Handle.
 */
export function mount( el, opts ) {
	const settings = opts.settings || {};
	registerAllowed( settings.blocks || [], !! settings.can_upload );
	const handle = { save: () => Promise.resolve(), dirty: () => false };
	let root = null;
	const remove = createFrame(
		el,
		__( 'Content editor', 'rooster-lms' ),
		( window.roosterLmsPortalEditor &&
			window.roosterLmsPortalEditor.frame ) ||
			[],
		( doc ) => {
			const host = doc.createElement( 'div' );
			host.className = 'rl-pce-root';
			doc.body.appendChild( host );
			root = createRoot( host );
			root.render(
				<StyleProvider document={ doc }>
					<PortalEditor
						summary={ opts.summary }
						answer={ settings }
						fetch={ opts.fetch }
						onStatus={ opts.onStatus || ( () => {} ) }
						handle={ handle }
					/>
				</StyleProvider>
			);
		}
	);
	handle.unmount = () => {
		if ( root ) {
			root.unmount();
		}
		remove();
	};
	return handle;
}

window.roosterLms = window.roosterLms || {};
window.roosterLms.portalContentEditor = Object.freeze( { api: 1, mount } );
