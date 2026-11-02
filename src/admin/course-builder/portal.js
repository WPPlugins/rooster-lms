/**
 * The Designer on the front end (W2 cb5; COURSE-BUILDER-PLAN §5.7): the glue between the account's Teaching section
 * (CourseBuilder\Portal\PortalMount) and the same app wp-admin runs. Only the URLs differ: in the portal the tab lives
 * in the path (`/<account>/teaching/courses/<id>/<tab>/`, boot.route.pattern with `__tab__`) and the links point at the
 * account (boot.links.course_pattern with `__course__`). Permissions are the REST routes' own: nothing here decides
 * who may edit what.
 */
import { applyFilters } from '@wordpress/hooks';

/** The tab's placeholder in boot.route.pattern (Teaching::TAB_PLACEHOLDER). */
export const TAB_PLACEHOLDER = '__tab__';

/** The course's placeholder in boot.links.course_pattern (Teaching::COURSE_PLACEHOLDER). */
export const COURSE_PLACEHOLDER = '__course__';

/**
 * CB-4 HOOK (cb4's portal body editor): filter `rooster_lms.courseBuilder.portalContentEditor` ( null, { boot, postId } )
 * → a function that opens the isolated block editor for a post, or null. Until cb4 answers it, "Edit content" in the
 * portal is the block editor link (boot.portal.content_editor 'link') for staff who reach wp-admin, and nothing for
 * those kept out of it ('none').
 */
export const CONTENT_EDITOR_HOOK =
	'rooster_lms.courseBuilder.portalContentEditor';

/**
 * Whether the boot is the portal's.
 *
 * @param {Object} boot Boot.
 * @return {boolean} Portal.
 */
export function isPortal( boot ) {
	return !! boot && 'portal' === boot.surface;
}

/**
 * The URL of a tab in the portal: the pattern with the tab, the current page's other arguments kept (lesson, …),
 * `lang` set when another language than the default is shown.
 *
 * @param {string} href    Current URL.
 * @param {string} pattern boot.route.pattern.
 * @param {string} tab     Tab.
 * @param {Object} lang    LangInfo {current, default}.
 * @return {string} URL.
 */
export function routeUrl( href, pattern, tab, lang ) {
	const url = new URL(
		pattern.split( TAB_PLACEHOLDER ).join( encodeURIComponent( tab ) ),
		href
	);
	const current = new URL( href );
	current.searchParams.forEach( ( value, key ) => {
		if ( 'tab' !== key && ! url.searchParams.has( key ) ) {
			url.searchParams.set( key, value );
		}
	} );
	if ( lang && lang.current && lang.current !== lang.default ) {
		url.searchParams.set( 'lang', lang.current );
	} else {
		url.searchParams.delete( 'lang' );
	}
	return url.toString();
}

/**
 * The Designer's URL of another course on the same surface (a new edition, …).
 *
 * @param {Object} boot     Boot.
 * @param {number} courseId Course.
 * @return {string} URL.
 */
export function builderUrl( boot, courseId ) {
	const links = ( boot && boot.links ) || {};
	if ( links.course_pattern ) {
		return links.course_pattern
			.split( COURSE_PLACEHOLDER )
			.join( String( courseId ) );
	}
	return String( links.builder || '' ).replace(
		/([?&]course=)\d+/,
		'$1' + courseId
	);
}

/**
 * The portal's body editor (cb4) for a post, or null: the CB-4 hook first, then the block editor link when wp-admin is
 * open to the user.
 *
 * @param {Object} boot   Boot.
 * @param {number} postId Post.
 * @param {string} url    The block editor's URL ('' = none).
 * @return {{kind: string, open?: Function, href?: string}|null} Editor.
 */
export function contentEditor( boot, postId, url ) {
	const open = applyFilters( CONTENT_EDITOR_HOOK, null, { boot, postId } );
	if ( 'function' === typeof open ) {
		return { kind: 'portal', open };
	}
	const mode = ( boot && boot.portal && boot.portal.content_editor ) || '';
	if ( url && ( ! isPortal( boot ) || 'none' !== mode ) ) {
		return { kind: 'link', href: url };
	}
	return null;
}

/**
 * Mounts the app on every `.rl-course-builder` of a root not mounted yet, marking the surface.
 *
 * @param {Document|Element} root   Document or element.
 * @param {Object}           boot   Boot.
 * @param {Function}         render ( el ) => void: renders the app into the element.
 * @return {number} Elements mounted.
 */
export function mountAll( root, boot, render ) {
	let n = 0;
	root.querySelectorAll( '.rl-course-builder' ).forEach( ( el ) => {
		if ( el.dataset.mounted ) {
			return;
		}
		el.dataset.mounted = '1';
		el.classList.add( 'is-mounted' );
		if ( isPortal( boot ) ) {
			el.classList.add( 'rl-course-builder--portal' );
		}
		render( el );
		n++;
	} );
	return n;
}
