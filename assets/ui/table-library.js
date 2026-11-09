/**
 * The LMS's part of a data table the admin library draws (UI\LibraryTable):
 *
 * - Its REST exports. The library's export pair prints a button (data-ra-export) for a file the product makes; this POSTs
 *   the view the table shows (its filters, order and search, read from the address the library keeps in step) to the
 *   export's route under rooster-lms/v1 and follows the download URL it answers, as table.js does for DataTable's own
 *   frame.
 * - Its bulk bar. Each action is a plain button (`data-rl-bulk`, `form`: a card's submits are its footer's, rule H11):
 *   a click posts the bulk form with `rl_bulk` set to the action's key, so the LMS's handlers read what they read. One
 *   that asks first (`data-ra-confirm`) posts only after the library's confirmation (`rooster-admin:confirm`, then the
 *   library clicks it again).
 *
 * @package RoosterLMS
 */
( function ( root ) {
	'use strict';

	function json( el, name, fallback ) {
		try {
			return JSON.parse( el.getAttribute( name ) || '' ) || fallback;
		} catch ( e ) {
			return fallback;
		}
	}

	// The view in the address: every argument but the page's own and the paging, a list's values as a list, in any of
	// its forms: key=a,b (what the library writes), key[]=a, and key[0]=a (a key[]= address rewritten after load).
	function view( map ) {
		const data = {};
		const skip = [ 'page', 'paged', 'per_page' ];
		new root.URL( root.location.href ).searchParams.forEach( ( value, name ) => {
			const key = name.replace( /\[\d*\]$/, '' );
			if ( skip.indexOf( key ) > -1 || '' === value ) {
				return;
			}
			const out = 's' === key ? 'search' : map[ key ] || key;
			if ( /\[\d*\]$/.test( name ) || value.indexOf( ',' ) > -1 ) {
				data[ out ] = ( data[ out ] || [] ).concat( value.split( ',' ) );
			} else {
				data[ out ] = value;
			}
		} );
		return data;
	}

	// A bulk action's post: rl_bulk in its form, then the form submitted (the library's glue adds the rows ticked on
	// other pages on its submit event).
	function bulk( button ) {
		const form = root.document.getElementById( button.getAttribute( 'form' ) || '' );
		if ( ! form || button.disabled ) {
			return;
		}
		let input = form.querySelector( 'input[name="rl_bulk"]' );
		if ( ! input ) {
			input = root.document.createElement( 'input' );
			input.type = 'hidden';
			input.name = 'rl_bulk';
			form.appendChild( input );
		}
		input.value = button.getAttribute( 'data-rl-bulk' );
		if ( form.requestSubmit ) {
			form.requestSubmit();
		} else {
			form.submit();
		}
	}

	function onConfirm( event ) {
		const button = event.target && event.target.closest && event.target.closest( 'button[data-rl-bulk]' );
		if ( button ) {
			button.setAttribute( 'data-rl-confirmed', '1' ); // the library clicks it next
		}
	}

	function onBulk( event ) {
		const button = event.target && event.target.closest && event.target.closest( 'button[data-rl-bulk]' );
		if ( ! button ) {
			return false;
		}
		if ( button.hasAttribute( 'data-ra-confirm' ) && ! button.hasAttribute( 'data-rl-confirmed' ) ) {
			return true; // the library asks first
		}
		button.removeAttribute( 'data-rl-confirmed' );
		event.preventDefault();
		bulk( button );
		return true;
	}

	function onClick( event ) {
		if ( onBulk( event ) ) {
			return;
		}
		const button = event.target && event.target.closest && event.target.closest( '[data-ra-export][data-rl-export]' );
		const apiFetch = root.wp && root.wp.apiFetch;
		if ( ! button || ! apiFetch ) {
			return;
		}
		event.preventDefault();
		const data = view( json( button, 'data-rl-map', {} ) );
		data.format = button.getAttribute( 'data-ra-export' );
		button.setAttribute( 'aria-busy', 'true' );
		apiFetch( {
			path: '/rooster-lms/v1/' + button.getAttribute( 'data-rl-export' ).replace( /^\/+/, '' ),
			method: 'POST',
			data,
		} )
			.then( ( res ) => {
				if ( res && res.url ) {
					root.location.assign( res.url );
				}
			} )
			.catch( () => {} )
			.finally( () => button.removeAttribute( 'aria-busy' ) );
	}

	if ( root.document ) {
		root.document.addEventListener( 'click', onClick );
		root.document.addEventListener( 'rooster-admin:confirm', onConfirm );
	}
} )( typeof window !== 'undefined' ? window : this );
