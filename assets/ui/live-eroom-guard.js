/**
 * Rooster LMS guard for eRoom's countdown (LS-PLAN F7). eRoom's countdown reloads the page when one second is left;
 * when the server still says "not started" (a clock a little behind, a cached page), the reloaded page counts down
 * again and reloads again: a loop. This guard wraps jQuery.fn.countdown before eRoom's main.js starts it: the reload
 * call is never made; when a countdown reaches zero the title says the meeting has started, in place. Only when the
 * join buttons are not on the page (eRoom's hide_content_before_start) is the page reloaded, once per meeting per
 * browser session (sessionStorage), so a loop cannot happen.
 *
 * Loaded only on pages where eRoom's countdown is rendered (Live\ERoom\Bridge), after eRoom's countdown script.
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const $ = root.jQuery;
	if (
		! $ ||
		! $.fn ||
		typeof $.fn.countdown !== 'function' ||
		$.fn.countdown.roosterLmsGuard
	) {
		return;
	}
	const original = $.fn.countdown;
	const config = root.roosterLmsEroomGuard || {};
	const startedText = config.started || 'The meeting has started.';

	/**
	 * Whether a key was set in this browser session (and sets it).
	 *
	 * @param {string} key Key.
	 * @return {boolean} Whether it was set before.
	 */
	function once( key ) {
		try {
			if ( root.sessionStorage.getItem( key ) ) {
				return true;
			}
			root.sessionStorage.setItem( key, '1' );
			return false;
		} catch ( e ) {
			return true; // No storage: never reload.
		}
	}

	/**
	 * Shows the started state in place.
	 *
	 * @param {Object} $el       The countdown element (jQuery).
	 * @param {number} timestamp Start (ms).
	 */
	function started( $el, timestamp ) {
		const $wrap = $el.closest( '.stm_zoom_wrapper' );
		$el.closest( '.zoom_countdown_wrap' )
			.find( '.countdown_title' )
			.text( startedText );
		if (
			$wrap.length &&
			! $wrap.find( '.stm_zoom_content' ).length &&
			! once( 'roosterLmsEroomStarted:' + timestamp )
		) {
			root.location.reload();
		}
	}

	$.fn.countdown = function ( prop ) {
		if ( prop && typeof prop.callback === 'function' ) {
			const callback = prop.callback;
			const $el = this;
			const timestamp = Number( prop.timestamp ) || 0;
			const future = timestamp > Date.now();
			let done = false;
			prop.callback = function ( d, h, m, s ) {
				if ( d === 0 && h === 0 && m === 0 && s <= 1 ) {
					if ( future && ! done ) {
						done = true;
						started( $el, timestamp );
					}
					return undefined;
				}
				return callback.apply( this, arguments );
			};
		}
		return original.apply( this, arguments );
	};
	$.fn.countdown.roosterLmsGuard = true;
} )( window );
