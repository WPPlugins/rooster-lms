/**
 * Long-press arbitration for touch (SB-T; STRUCTURE-BUILDER-PLAN §2.3, §2.4). Its own module (SB-FX): the tree needs
 * it at once, while the menu itself (menu.js) loads with the builder's lazy "ui" chunk (plan §6 budget).
 */

/* -------------------------------------------------------------------------------------------------------------
 * Long press (touch).
 * ----------------------------------------------------------------------------------------------------------- */

/**
 * Long-press arbitration for touch: 500 ms still (≤ 10 px) opens the menu; a move beyond that is a scroll (cancelled);
 * a release before is a tap. The grip handle never long-presses (drag starts there at once). After a long press the
 * browser's own contextmenu event (Android) is swallowed for 800 ms so the menu does not open twice.
 *
 * @param {Object}   options             Options.
 * @param {Function} options.onLongPress ( event, {x, y} ).
 * @param {number}   [options.delay]     ms (500).
 * @param {number}   [options.tolerance] px (10).
 * @param {Object}   [options.timers]    {set, clear, now} (tests).
 * @return {Object} {down, move, up, cancel, swallowContextMenu()}.
 */
export function createLongPress( options ) {
	const delay = options.delay || 500;
	const tolerance = options.tolerance || 10;
	const timers = options.timers || {
		set: ( fn, ms ) => setTimeout( fn, ms ),
		clear: ( t ) => clearTimeout( t ),
		now: () => Date.now(),
	};
	let timer = null;
	let start = null;
	let firedAt = -Infinity;
	const stop = () => {
		if ( timer ) {
			timers.clear( timer );
			timer = null;
		}
		start = null;
	};
	return {
		down( event ) {
			stop();
			if (
				'touch' !== event.pointerType &&
				'pen' !== event.pointerType
			) {
				return;
			}
			if (
				event.target &&
				event.target.closest &&
				event.target.closest( '[data-grip]' )
			) {
				return;
			}
			start = { x: event.clientX, y: event.clientY };
			const at = { ...start };
			timer = timers.set( () => {
				timer = null;
				start = null;
				firedAt = timers.now ? timers.now() : Date.now();
				options.onLongPress( event, at );
			}, delay );
		},
		move( event ) {
			if ( ! start ) {
				return;
			}
			if (
				Math.hypot( event.clientX - start.x, event.clientY - start.y ) >
				tolerance
			) {
				stop();
			}
		},
		up: stop,
		cancel: stop,
		/**
		 * Whether a contextmenu event right after a long press should be ignored.
		 *
		 * @return {boolean} Whether.
		 */
		swallowContextMenu() {
			const now = timers.now ? timers.now() : Date.now();
			return now - firedAt < 800;
		},
		pending: () => !! timer,
	};
}
