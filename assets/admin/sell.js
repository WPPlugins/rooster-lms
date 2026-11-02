/**
 * The course screen's "Sell" box (S1d, S1-PLAN 4.3). Plain script, no build step.
 *
 * The box sits inside the course's post form, so its buttons are type="button" controls: a click on
 * [data-rl-sell-op] asks [data-rl-sell-confirm] when present, then posts the operation, the nonce, the course, the
 * post and the [data-rl-sell-field] values of the same paragraph (or the button's offer and value) as a form of its
 * own to the box's data-rl-sell-url (admin-post.php, action rooster_lms_sell).
 */
( function () {
	'use strict';

	function hidden( form, name, value ) {
		const input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = name;
		input.value = value === undefined || value === null ? '' : value;
		form.appendChild( input );
	}

	function submit( box, button ) {
		const confirmText = button.getAttribute( 'data-rl-sell-confirm' );
		// eslint-disable-next-line no-alert -- the same confirmation as the other admin screens.
		if ( confirmText && ! window.confirm( confirmText ) ) {
			return;
		}
		const form = document.createElement( 'form' );
		form.method = 'post';
		form.action = box.getAttribute( 'data-rl-sell-url' );
		hidden( form, 'action', box.getAttribute( 'data-rl-sell-action' ) );
		hidden( form, '_wpnonce', box.getAttribute( 'data-rl-sell-nonce' ) );
		hidden( form, 'course', box.getAttribute( 'data-rl-sell-course' ) );
		hidden( form, 'post', box.getAttribute( 'data-rl-sell-post' ) );
		hidden( form, 'op', button.getAttribute( 'data-rl-sell-op' ) );
		hidden( form, 'offer', button.getAttribute( 'data-rl-sell-offer' ) );
		hidden( form, 'value', button.getAttribute( 'data-rl-sell-value' ) );
		const scope = button.closest( 'p' ) || box;
		Array.prototype.forEach.call(
			scope.querySelectorAll( '[data-rl-sell-field]' ),
			function ( field ) {
				hidden(
					form,
					field.getAttribute( 'data-rl-sell-field' ),
					field.value
				);
			}
		);
		document.body.appendChild( form );
		button.disabled = true;
		form.submit();
	}

	document.addEventListener( 'click', function ( event ) {
		const button =
			event.target && event.target.closest
				? event.target.closest( '[data-rl-sell-op]' )
				: null;
		if ( ! button ) {
			return;
		}
		const box = button.closest( '[data-rl-sell]' );
		if ( ! box ) {
			return;
		}
		event.preventDefault();
		submit( box, button );
	} );
} )();
