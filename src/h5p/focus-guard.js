/**
 * H5P's Image pair and Image sequencing focus their first item as they draw, and the browser scrolls the page to it:
 * a quiz page of every question type opened 14,000 px down and moved under the learner (census 3 of 28 Oct 2026, a
 * layout shift of 0.85 on load). Until the visitor first acts on the page (a press, a key, a touch), a focus inside
 * H5P content is not taken; after it, every focus behaves as the browser's. Shared by player.js and widgets.js; set
 * once per page.
 */

const CONTENT = '.rooster-lms-h5p, .rooster-lms-quiz__widget, .h5p-content';

/**
 * Installs the guard on an element prototype (window.HTMLElement's by default).
 *
 * @param {Object} root    The window.
 * @param {Object} [proto] The prototype whose focus() it wraps.
 * @return {boolean} Whether it was installed now (false: already there, or no prototype).
 */
export function guardFocus( root, proto ) {
	const target =
		proto || ( root && root.HTMLElement && root.HTMLElement.prototype );
	if ( ! target || typeof target.focus !== 'function' ) {
		return false;
	}
	if ( target.focus.rlGuarded ) {
		return false;
	}
	const original = target.focus;
	let acted = false;
	const act = () => {
		acted = true;
	};
	[ 'pointerdown', 'keydown', 'touchstart' ].forEach( ( type ) =>
		root.addEventListener( type, act, { capture: true, once: true } )
	);
	const guarded = function ( ...args ) {
		if ( ! acted && this.closest && this.closest( CONTENT ) ) {
			return undefined;
		}
		return original.apply( this, args );
	};
	guarded.rlGuarded = true;
	target.focus = guarded;
	return true;
}
