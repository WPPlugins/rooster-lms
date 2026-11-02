/**
 * Entry of the category tree screen: mounts the app on the shell's root element (CategoryTreePage). The taxonomy,
 * the admin language and the course-only parts come from its data attributes; there is no inline data. Mounted once
 * the document is read, as every admin app: the admin chrome's script (printed after this bundle) has then set
 * `window.roosterAdmin.ui`, so the first render already prints the kit's markup (kit/chrome-kit.js).
 */
import domReady from '@wordpress/dom-ready';
import { createRoot } from '@wordpress/element';
import App from './app';
import { installLanguageMiddleware } from './api';
import './style.scss';

domReady( () => {
	const root = document.getElementById( 'rooster-lms-category-tree' );
	if ( ! root ) {
		return;
	}
	installLanguageMiddleware( root.dataset.lang || '' );
	createRoot( root ).render(
		<App
			taxonomy={
				'lesson' === root.dataset.taxonomy ? 'lesson' : 'course'
			}
			showCourseOrder={ '1' === root.dataset.courseOrder }
			showObjects={ '1' === root.dataset.objectsPanel }
			focusCategory={ Number( root.dataset.focus || 0 ) }
			onDrawn={ () => root.style.removeProperty( '--rl-tree-rows' ) }
		/>
	);
} );
