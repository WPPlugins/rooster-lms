/**
 * Rooster LMS → Live sessions and the live sessions of the course box (LS-PLAN 4). Plain script, no build step.
 *
 * - Edit form: the placement select ([data-rl-live-placement]) shows the rows of its choice ([data-rl-live-for]);
 *   the repeat select ([data-rl-live-freq]) the parts of its frequency ([data-rl-live-repeat]); the end select
 *   ([data-rl-live-end]) its count or date ([data-rl-live-end-for]); the provider select
 *   ([data-rl-live-provider-select]) the chosen provider's panel ([data-rl-live-provider]), the others hidden and
 *   their fields disabled, so only the chosen provider's fields are posted.
 * - "Copy join link" ([data-rl-live-copy]): copies the meeting's join link, then says so for two seconds.
 * - Course box: "Remove" (a type="button" control inside the post form, [data-rl-live-form]) asks
 *   [data-rl-live-confirm], then posts its fields as a form of its own to the block's data-rl-live-url.
 */
( function () {
	'use strict';

	function words( value ) {
		return String( value || '' ).split( /\s+/ );
	}

	function showFor( root, attribute, value ) {
		Array.prototype.forEach.call(
			root.querySelectorAll( '[' + attribute + ']' ),
			function ( el ) {
				el.hidden =
					words( el.getAttribute( attribute ) ).indexOf( value ) < 0;
			}
		);
	}

	// The rows a select shows: in its form when it sits inside it; on the page board its card stands outside the form
	// it names (form="…", UI wave 2), so the page.
	function scope( select ) {
		return select.form && select.form.contains( select )
			? select.form
			: document;
	}

	function syncPlacement( select ) {
		showFor( scope( select ), 'data-rl-live-for', select.value );
	}

	function syncFreq( select ) {
		showFor( scope( select ), 'data-rl-live-repeat', select.value );
	}

	function syncEnd( select ) {
		showFor( scope( select ), 'data-rl-live-end-for', select.value );
	}

	function syncProvider( select ) {
		const root = scope( select );
		Array.prototype.forEach.call(
			root.querySelectorAll( '[data-rl-live-provider]' ),
			function ( panel ) {
				const on =
					panel.getAttribute( 'data-rl-live-provider' ) ===
					select.value;
				panel.hidden = ! on;
				Array.prototype.forEach.call(
					panel.querySelectorAll( 'input, select, textarea, button' ),
					function ( field ) {
						field.disabled = ! on;
					}
				);
			}
		);
	}

	const SYNC = {
		'data-rl-live-placement': syncPlacement,
		'data-rl-live-freq': syncFreq,
		'data-rl-live-end': syncEnd,
		'data-rl-live-provider-select': syncProvider,
	};

	function syncAll() {
		Object.keys( SYNC ).forEach( function ( attribute ) {
			Array.prototype.forEach.call(
				document.querySelectorAll( '[' + attribute + ']' ),
				SYNC[ attribute ]
			);
		} );
	}

	document.addEventListener( 'change', function ( event ) {
		const target = event.target;
		if ( ! target || ! target.hasAttribute ) {
			return;
		}
		Object.keys( SYNC ).forEach( function ( attribute ) {
			if ( target.hasAttribute( attribute ) ) {
				SYNC[ attribute ]( target );
			}
		} );
	} );

	function copied( button ) {
		const label = button.textContent;
		button.textContent =
			button.getAttribute( 'data-rl-live-copied' ) || label;
		window.setTimeout( function () {
			button.textContent = label;
		}, 2000 );
	}

	function copy( button ) {
		const text = button.getAttribute( 'data-rl-live-copy' ) || '';
		if ( window.navigator.clipboard && window.isSecureContext ) {
			window.navigator.clipboard.writeText( text ).then(
				function () {
					copied( button );
				},
				function () {
					// eslint-disable-next-line no-alert -- the link to copy by hand when the clipboard is refused.
					window.prompt( '', text );
				}
			);
			return;
		}
		const area = document.createElement( 'textarea' );
		area.value = text;
		area.setAttribute( 'readonly', '' );
		area.style.position = 'absolute';
		area.style.left = '-9999px';
		document.body.appendChild( area );
		area.select();
		try {
			document.execCommand( 'copy' );
			copied( button );
		} catch ( e ) {
			// eslint-disable-next-line no-alert -- the link to copy by hand when the clipboard is refused.
			window.prompt( '', text );
		}
		document.body.removeChild( area );
	}

	function post( button ) {
		const block = button.closest( '[data-rl-live-url]' );
		let fields;
		if ( ! block || button.disabled ) {
			return;
		}
		try {
			fields = JSON.parse( button.getAttribute( 'data-rl-live-form' ) );
		} catch ( e ) {
			return;
		}
		if (
			button.hasAttribute( 'data-rl-live-confirm' ) &&
			// eslint-disable-next-line no-alert -- a native confirmation, as admin.js.
			! window.confirm( button.getAttribute( 'data-rl-live-confirm' ) )
		) {
			return;
		}
		const form = document.createElement( 'form' );
		form.method = 'post';
		form.action = block.getAttribute( 'data-rl-live-url' );
		form.style.display = 'none';
		Object.keys( fields ).forEach( function ( name ) {
			const input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = name;
			input.value = String( fields[ name ] );
			form.appendChild( input );
		} );
		document.body.appendChild( form );
		form.submit();
	}

	document.addEventListener( 'click', function ( event ) {
		const button =
			event.target && event.target.closest
				? event.target.closest(
						'[data-rl-live-copy], .rooster-lms-live-course button[data-rl-live-form]'
				  )
				: null;
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		if ( button.hasAttribute( 'data-rl-live-copy' ) ) {
			copy( button );
		} else {
			post( button );
		}
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', syncAll );
	} else {
		syncAll();
	}
} )();
