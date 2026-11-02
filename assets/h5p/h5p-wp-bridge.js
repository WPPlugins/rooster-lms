/**
 * Rooster LMS: H5P.jQuery is WordPress's own jQuery (wp-includes/js/jquery) instead of the copy H5P core ships
 * (wordpress.org review: out-of-date libraries). It takes the place of H5P core's js/jquery.js, after the `jquery`
 * handle and before h5p.js. H5P core's shim for old content types that call elem.load( fn ) is kept, once.
 */
( function ( $ ) {
	var H5P = ( window.H5P = window.H5P || {} );
	H5P.jQuery = $;
	if ( ! $ || ! $.fn || $.fn.roosterLmsH5pLoad ) {
		return;
	}
	$.fn.roosterLmsH5pLoad = true;
	var original = $.fn.load;
	$.fn.load = function ( url ) {
		if ( typeof url === 'function' ) {
			// The deprecated elem.load( fn ) of old libraries: an event handler, as jQuery 1 had it.
			var args = Array.prototype.slice.call( arguments );
			args.unshift( 'load' );
			return $.fn.on.apply( this, args );
		}
		return original.apply( this, arguments );
	};
} )( window.jQuery );
