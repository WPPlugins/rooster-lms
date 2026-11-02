/**
 * H5P content starts as it nears the view (the front-end lead, 29 Oct 2026, from the owner: the every-type quiz on a
 * phone). The core's H5P.init() starts every content of the page at once, and the content types measure the layout
 * as they draw (jQuery's :visible and css()), so on a quiz of every type that was one task of 1.7 s on a phone.
 *
 * The core's init is wrapped once: a content within a screen of the view starts as before; one further down is held
 * (marked as started, so the core passes it by: data-rl-waiting) and starts when it comes within a screen (an
 * IntersectionObserver), and one not drawn (a question not shown yet) when it is. A content that starts fires
 * rooster-lms:h5p-started (widgets.js binds a question's fields then).
 */

export const STARTED = 'rooster-lms:h5p-started';
const HELD = 'rlWaiting';

/**
 * Whether a content starts now: drawn, and within a screen above or below the view.
 *
 * @param {DOMRect} rect   Its box.
 * @param {number}  screen The view's height.
 * @return {boolean} Starts now.
 */
export function startsNow( rect, screen ) {
	if ( ! rect || ( 0 === rect.width && 0 === rect.height ) ) {
		return false;
	}
	return rect.top < screen * 2 && rect.bottom > -screen;
}

/**
 * Wraps the core's H5P.init (once; nothing without an IntersectionObserver).
 *
 * @param {Window} win Window.
 * @return {boolean} Whether the wrapper is in place.
 */
export function lazyStart( win ) {
	const H5P = win && win.H5P;
	if (
		! H5P ||
		'function' !== typeof H5P.init ||
		'function' !== typeof win.IntersectionObserver
	) {
		return false;
	}
	if ( H5P.rlLazy ) {
		return true;
	}
	const coreInit = H5P.init;

	/**
	 * Starts a held content through the core.
	 *
	 * @param {HTMLElement} content .h5p-content.
	 */
	function start( content ) {
		if ( ! content.dataset[ HELD ] ) {
			return;
		}
		delete content.dataset[ HELD ];
		content.classList.remove( 'h5p-initialized' );
		coreInit.call( H5P, content.parentNode );
		content.dispatchEvent(
			new win.CustomEvent( STARTED, { bubbles: true } )
		);
	}

	const observer = new win.IntersectionObserver(
		( entries ) => {
			entries.forEach( ( entry ) => {
				if ( entry.isIntersecting ) {
					observer.unobserve( entry.target );
					start( entry.target );
				}
			} );
		},
		{ rootMargin: '100% 0px' }
	);

	H5P.init = function ( target ) {
		let roots = [ target || win.document.body ];
		if ( target && target.jquery ) {
			roots = target.toArray();
		}
		const screen = win.innerHeight || 800;
		const found = [];
		roots.forEach( ( root ) => {
			if ( root && root.querySelectorAll ) {
				root.querySelectorAll(
					'.h5p-content:not(.h5p-initialized)'
				).forEach( ( content ) => found.push( content ) );
			}
		} );
		// Every box read before any mark is written: one layout for all of them.
		const held = found.filter(
			( content ) =>
				! startsNow( content.getBoundingClientRect(), screen )
		);
		held.forEach( ( content ) => {
			content.dataset[ HELD ] = '1';
			content.classList.add( 'h5p-initialized' );
			observer.observe( content );
		} );
		return coreInit.apply( this, arguments );
	};
	H5P.rlLazy = true;
	return true;
}

/**
 * Whether a content is held until it nears the view.
 *
 * @param {?Element} content .h5p-content.
 * @return {boolean} Held.
 */
export function isHeld( content ) {
	return !! ( content && content.dataset && content.dataset[ HELD ] );
}
