/**
 * OW-KIND: step 1 of the organisations wizard. While "Type of these organisations" still holds the suggestion of the
 * template chosen (its data-rl-auto), choosing another template card puts that card's label there instead (its radio's
 * data-rl-kind; '' for a built-in). A type the user typed or emptied is never changed. The server does the same without
 * this script (kind_auto), so it only keeps the field on screen in step with the cards.
 */
( function () {
	'use strict';
	const field = document.getElementById( 'rooster-lms-ow-kind' );
	if ( ! field || ! field.form ) {
		return;
	}
	const auto = field.form.querySelector(
		'input[type="hidden"][name="kind_auto"]'
	);
	field.form.addEventListener( 'change', function ( event ) {
		const radio = event.target;
		if ( ! radio || 'template' !== radio.name || ! radio.checked ) {
			return;
		}
		if (
			! field.hasAttribute( 'data-rl-auto' ) ||
			field.value !== field.getAttribute( 'data-rl-auto' )
		) {
			return;
		}
		const next = radio.getAttribute( 'data-rl-kind' ) || '';
		field.value = next;
		field.setAttribute( 'data-rl-auto', next );
		if ( auto ) {
			auto.value = next;
		}
	} );
} )();
