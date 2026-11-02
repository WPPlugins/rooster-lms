/**
 * Kit (W2 cb4; COURSE-BUILDER-PLAN §5.2, CB-D02): body content — the small, always-loaded part. The editors themselves
 * are lazy: the wp-admin frame (the real block editor of the post, `post.php` with the frame flag) and the portal's
 * isolated block editor load only when someone presses "Edit content". Import from here (tracks cb1, cb2, cb5):
 *
 * - `openContentEditor( { postId, lang, api?, surface?, container? } )` → Promise<{ changed, summary }>: opens the body
 *   of a course, lesson or quiz post (any language of it; `lang` = a code or the builder's LangInfo: the language's
 *   own post under WPML) full screen under the Designer's top bar (or inside `container`), and resolves when it closes
 *   with the fresh summary (excerpt, word count, modified). With the builder's `api`, saving in the editor shows in
 *   the top bar's save status. `surface` 'portal' (default: the builder's boot.surface) loads the portal editor.
 * - The builder's `api.openContentEditor( { postId, lang } )` is the same with the api passed (app.js).
 * - `<ContentCard … />` (kit/content-card.js): the "Content" card — word count, excerpt, "Edit content", "Edit with
 *   Elementor" — refreshed when the editor closes.
 * - `mountContentEditor( el, opts )`: CB-5's mount of the editor inside a page element (portal "Teaching" area).
 * - `CONTENT_ROUTES.R290( postId )`, `.R291( postId )`: the summary and the portal editor settings.
 */

/** Routes (CB R290–R291). */
export const CONTENT_ROUTES = Object.freeze( {
	R290: ( id ) => '/rooster-lms/v1/posts/' + id + '/content',
	R291: ( id ) => '/rooster-lms/v1/posts/' + id + '/editor-settings',
} );

/** The action fired when an editor closes: doAction( CONTENT_CLOSED, { changed, summary, postId } ). */
export const CONTENT_CLOSED = 'rooster_lms.courseBuilder.contentClosed';

/**
 * The language code of a `lang` option ('' = the post's own).
 *
 * @param {string|Object} lang Code, or LangInfo {current, default}.
 * @return {string} Code.
 */
export function langCode( lang ) {
	if ( ! lang ) {
		return '';
	}
	return 'string' === typeof lang ? lang : String( lang.current || '' );
}

/**
 * R290's path for a post and a language.
 *
 * @param {number}        postId Post.
 * @param {string|Object} lang   Language.
 * @return {string} Path.
 */
export function summaryPath( postId, lang ) {
	const code = langCode( lang );
	return (
		CONTENT_ROUTES.R290( postId ) +
		( code ? '?lang=' + encodeURIComponent( code ) : '' )
	);
}

/**
 * Loads the editor chunk and opens it.
 *
 * @param {Object} opts Options (see the file's comment).
 * @return {Promise<{changed: boolean, summary: Object|null}>} Closed.
 */
export function openContentEditor( opts ) {
	return import(
		/* webpackChunkName: "course-builder-content-editor" */ './content-editor-frame'
	).then( ( m ) => m.open( opts ) );
}

/**
 * CB-5: the editor inside a page element (no overlay); resolves when it closes.
 *
 * @param {Element} el   Element.
 * @param {Object}  opts Options (postId, lang, fetch?, onClose?).
 * @return {Promise<{changed: boolean, summary: Object|null}>} Closed.
 */
export function mountContentEditor( el, opts ) {
	return openContentEditor( { surface: 'portal', ...opts, container: el } );
}
