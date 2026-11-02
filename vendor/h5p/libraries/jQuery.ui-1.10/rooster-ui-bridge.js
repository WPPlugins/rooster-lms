/**
 * Rooster LMS: this H5P library takes jQuery UI from WordPress (wp-includes/js/jquery/ui and jquery-touch-punch)
 * instead of the copy it shipped (jQuery UI 1.13.0 with Touch Punch 0.2.2): a plugin uses the libraries WordPress
 * ships (wordpress.org review). RoosterLMS\H5P\Player and the editor load those handles before this file, and
 * H5P.jQuery is WordPress's jQuery (assets/h5p/h5p-wp-bridge.js), so H5P.jQuery.ui is WordPress's jQuery UI.
 * Kept from H5P's copy: its dialog changes (a dialog lets the page behind it be used, and does not move the focus).
 */
( function ( $ ) {
	if ( ! $ || ! $.ui || ! $.ui.dialog || $.ui.dialog.prototype.roosterLmsH5p ) {
		return;
	}
	$.widget( 'ui.dialog', $.ui.dialog, {
		roosterLmsH5p: true,
		_allowInteraction: function () {
			return true;
		},
		_focusTabbable: function () {},
	} );
} )( window.H5P && window.H5P.jQuery ? window.H5P.jQuery : window.jQuery );
