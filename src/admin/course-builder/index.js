/**
 * The course builder's entry (W2 cb0): exposes the public API (window.roosterLms.courseBuilder) for add-ons, reads
 * the inline boot (window.roosterLmsCourseBuilder: no request before the first paint) and mounts the app on every
 * `.rl-course-builder` (one per page in practice).
 */
import domReady from '@wordpress/dom-ready';
import { createRoot, lazy, Suspense } from '@wordpress/element';
import App from './app';

// W2 cb1: the standalone lesson editor (`&lesson=<unit>` without a course), a lazy chunk.
const LessonApp = lazy( () =>
	import( /* webpackChunkName: "course-builder-lesson-app" */ './lesson-app' )
);
import { COURSE_BUILDER_API, exposeGlobal } from './contract';
import { mountAll } from './portal';
import './builder.scss';

exposeGlobal();

domReady( () => {
	const boot = window.roosterLmsCourseBuilder;
	if ( ! boot || COURSE_BUILDER_API !== boot.api ) {
		return;
	}
	// W2 cb5: the same mount in wp-admin and in the account (portal.js mountAll marks the surface).
	mountAll( document, boot, ( el ) =>
		createRoot( el ).render(
			boot.standalone ? (
				<Suspense fallback={ null }>
					<LessonApp boot={ boot } />
				</Suspense>
			) : (
				<App boot={ boot } />
			)
		)
	);
} );
