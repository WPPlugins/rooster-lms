/**
 * Rooster LMS admin screens: confirmation prompts, the option filter of long selects, the section select of the
 * Courses box (sections of the chosen course only), the logo picker of an
 * organisation's branding tab, the status of a running job, the fields of an exam window (M4c) and the deep link to
 * a card (ADMIN-CARDS-CONTRACT 5.2) and the uploader's drop highlight and file check (5.5). Vanilla JavaScript, no
 * dependencies; the screens work without it.
 */
( function () {
	'use strict';

	// Buttons with data-rooster-lms-confirm ask before their form is sent.
	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest
			? event.target.closest( '[data-rooster-lms-confirm]' )
			: null;
		if (
			button &&
			// eslint-disable-next-line no-alert -- a native confirmation keeps the screens free of dependencies.
			! window.confirm(
				button.getAttribute( 'data-rooster-lms-confirm' )
			)
		) {
			event.preventDefault();
		}
	} );

	// A select with data-rooster-lms-confirm-change asks before its form is sent with another value than the one the
	// screen showed; confirmed, the field whose ID is in data-rooster-lms-confirm-flag is set to 1 (the server
	// refuses the change without it), else the form stays.
	document.addEventListener( 'submit', function ( event ) {
		const form = event.target;
		if ( ! form.querySelectorAll ) {
			return;
		}
		Array.prototype.forEach.call(
			form.querySelectorAll( 'select[data-rooster-lms-confirm-change]' ),
			function ( select ) {
				const shown = Array.prototype.filter.call(
					select.options,
					function ( option ) {
						return option.defaultSelected;
					}
				)[ 0 ];
				if (
					event.defaultPrevented ||
					! shown ||
					shown.value === select.value
				) {
					return;
				}
				if (
					// eslint-disable-next-line no-alert -- a native confirmation keeps the screens free of dependencies.
					window.confirm(
						select.getAttribute( 'data-rooster-lms-confirm-change' )
					)
				) {
					const flag = document.getElementById(
						select.getAttribute( 'data-rooster-lms-confirm-flag' )
					);
					if ( flag ) {
						flag.value = '1';
					}
				} else {
					event.preventDefault();
				}
			}
		);
	} );

	// A search field with data-rooster-lms-filter="<select id>" hides the options whose text does not match.
	function filterOptions( field ) {
		const select = document.getElementById(
			field.getAttribute( 'data-rooster-lms-filter' )
		);
		if ( ! select ) {
			return;
		}
		const term = field.value.trim().toLocaleLowerCase();
		Array.prototype.forEach.call( select.options, function ( option ) {
			const match =
				'' === term ||
				option.text.toLocaleLowerCase().indexOf( term ) !== -1;
			option.hidden = ! match && ! option.selected;
		} );
	}

	document.addEventListener( 'input', function ( event ) {
		if (
			event.target.matches &&
			event.target.matches( '[data-rooster-lms-filter]' )
		) {
			filterOptions( event.target );
		}
	} );

	// A section select with data-rooster-lms-sections-for="<course select id>" (the Courses box of lessons and quizzes)
	// offers only the sections of the chosen course: one optgroup per course (data-course); the fixed options stay.
	function syncSections( select ) {
		const course = document.getElementById(
			select.getAttribute( 'data-rooster-lms-sections-for' )
		);
		if ( ! course ) {
			return;
		}
		Array.prototype.forEach.call(
			select.querySelectorAll( 'optgroup[data-course]' ),
			function ( group ) {
				const shown =
					group.getAttribute( 'data-course' ) === course.value;
				group.hidden = ! shown;
				group.disabled = ! shown;
			}
		);
		const chosen = select.options[ select.selectedIndex ];
		if ( chosen && chosen.parentNode && chosen.parentNode.disabled ) {
			select.value = 'last';
		}
	}

	function initSections() {
		Array.prototype.forEach.call(
			document.querySelectorAll( '[data-rooster-lms-sections-for]' ),
			syncSections
		);
	}

	document.addEventListener( 'change', function ( event ) {
		if ( ! event.target.id ) {
			return;
		}
		Array.prototype.forEach.call(
			document.querySelectorAll( '[data-rooster-lms-sections-for]' ),
			function ( select ) {
				if (
					select.getAttribute( 'data-rooster-lms-sections-for' ) ===
					event.target.id
				) {
					syncSections( select );
				}
			}
		);
	} );

	// Enter in the filter field must not submit the post form.
	document.addEventListener( 'keydown', function ( event ) {
		if (
			'Enter' === event.key &&
			event.target.matches &&
			event.target.matches( '[data-rooster-lms-filter]' )
		) {
			event.preventDefault();
		}
	} );

	// Logo picker: a button with data-rooster-lms-media="<input id>" opens the media library (when WordPress loaded
	// it) and puts the chosen image's ID into the input. Without the media library the ID is typed.
	function initMedia() {
		Array.prototype.forEach.call(
			document.querySelectorAll( '[data-rooster-lms-media]' ),
			function ( button ) {
				if ( ! window.wp || ! window.wp.media ) {
					return;
				}
				button.hidden = false;
				button.addEventListener( 'click', function () {
					const input = document.getElementById(
						button.getAttribute( 'data-rooster-lms-media' )
					);
					const frame = window.wp.media( {
						library: { type: 'image' },
						multiple: false,
					} );
					frame.on( 'select', function () {
						const chosen = frame.state().get( 'selection' ).first();
						if ( input && chosen ) {
							input.value = String( chosen.get( 'id' ) );
							const sizes = chosen.get( 'sizes' ) || {};
							const thumb = sizes.thumbnail || sizes.medium || {};
							logoPreview(
								input.id,
								thumb.url || chosen.get( 'url' ) || ''
							);
						}
					} );
					frame.open();
				} );
			}
		);
		// "Remove": empties the ID and the preview.
		Array.prototype.forEach.call(
			document.querySelectorAll( '[data-rooster-lms-media-clear]' ),
			function ( button ) {
				button.addEventListener( 'click', function () {
					const id = button.getAttribute(
						'data-rooster-lms-media-clear'
					);
					const input = document.getElementById( id );
					if ( input ) {
						input.value = '';
					}
					logoPreview( id, '' );
				} );
			}
		);
	}

	// The preview of a logo field and its Remove button after a choice ('' = none).
	function logoPreview( inputId, url ) {
		const box = document.querySelector(
			'[data-rooster-lms-logo-preview="' + inputId + '"]'
		);
		const clear = document.querySelector(
			'[data-rooster-lms-media-clear="' + inputId + '"]'
		);
		if ( clear ) {
			clear.hidden = '' === url;
		}
		if ( ! box ) {
			return;
		}
		box.textContent = '';
		if ( url ) {
			const img = document.createElement( 'img' );
			img.src = url;
			img.alt = '';
			box.appendChild( img );
		} else {
			const none = document.createElement( 'span' );
			none.className = 'rooster-lms-logo-none';
			none.textContent = box.getAttribute( 'data-none' ) || '';
			box.appendChild( none );
		}
	}

	// Run status: a block with data-rooster-lms-run polls the run route (R41) every few seconds while the run is not
	// final, and reloads the page (which renders the new status and counts) when its status or counts change.
	function initRuns() {
		Array.prototype.forEach.call(
			document.querySelectorAll( '[data-rooster-lms-run]' ),
			function ( block ) {
				if (
					'1' === block.getAttribute( 'data-final' ) ||
					! window.fetch
				) {
					return;
				}
				const url = block.getAttribute( 'data-url' );
				const nonce = block.getAttribute( 'data-nonce' );
				const status = block.getAttribute( 'data-status' );
				const totals = block.getAttribute( 'data-totals' );
				let tries = 0;
				const poll = function () {
					window
						.fetch( url, {
							credentials: 'same-origin',
							headers: {
								'X-WP-Nonce': nonce,
								Accept: 'application/json',
							},
						} )
						.then( function ( response ) {
							return response.ok ? response.json() : null;
						} )
						.then( function ( run ) {
							if (
								run &&
								( run.status !== status ||
									JSON.stringify( run.totals ) !== totals )
							) {
								window.location.reload();
								return;
							}
							tries++;
							window.setTimeout(
								poll,
								Math.min( 15000, 3000 + tries * 1000 )
							);
						} )
						.catch( function () {
							tries++;
							window.setTimeout( poll, 15000 );
						} );
				};
				window.setTimeout( poll, 3000 );
			}
		);
	}

	// The exam window of a policy form (data-rl-window): only the fields of the chosen kind show (dates, or days after
	// an anchor). Without JavaScript every field shows and the server ignores the others.
	function syncWindow( box ) {
		const kind = box.querySelector( 'select' );
		if ( ! kind ) {
			return;
		}
		box.querySelectorAll( '[data-rl-kind]' ).forEach( function ( part ) {
			part.hidden = part.getAttribute( 'data-rl-kind' ) !== kind.value;
		} );
	}

	function initWindows() {
		document.querySelectorAll( '[data-rl-window]' ).forEach( syncWindow );
	}

	document.addEventListener( 'change', function ( event ) {
		const box = event.target.closest
			? event.target.closest( '[data-rl-window]' )
			: null;
		if ( box && event.target === box.querySelector( 'select' ) ) {
			syncWindow( box );
		}
	} );

	// Deep link (ADMIN-CARDS-CONTRACT 5.2): a #fragment naming a card ([data-rl-card]) or an element inside one
	// scrolls that element below the sticky menu bar, rings the card for 1.6 s and moves the focus to it. While the
	// page settles (markup that scripts add above it, the `load` event) it lands again, for 1.5 s at most and never
	// after the user scrolls or types.
	const RING_MS = 1600;
	const SETTLE_MS = 1500;
	const QUIET_MS = 120;
	let ringed = null;
	let ringTimer = 0;
	let stopLanding = null;

	function reducedMotion() {
		return !! (
			window.matchMedia &&
			window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches
		);
	}

	// What covers the top of the window: the sticky menu bar once stuck (its `top` plus its height), else the
	// fixed admin bar; then 12 px of air.
	function topOffset() {
		let offset = 0;
		const bar = document.querySelector( '.rooster-lms-stickytop' );
		const style = bar ? window.getComputedStyle( bar ) : null;
		if (
			style &&
			( 'sticky' === style.position || 'fixed' === style.position )
		) {
			offset =
				( parseFloat( style.top ) || 0 ) +
				bar.getBoundingClientRect().height;
		} else {
			const admin = document.getElementById( 'wpadminbar' );
			if (
				admin &&
				'fixed' === window.getComputedStyle( admin ).position
			) {
				offset = admin.getBoundingClientRect().height;
			}
		}
		return offset + 12;
	}

	function land( target, smooth ) {
		const top =
			window.scrollY + target.getBoundingClientRect().top - topOffset();
		if ( Math.abs( window.scrollY - top ) < 2 ) {
			return;
		}
		window.scrollTo( {
			top: Math.max( 0, top ),
			behavior: smooth && ! reducedMotion() ? 'smooth' : 'auto',
		} );
	}

	function ring( card ) {
		if ( ringed && ringed !== card ) {
			ringed.classList.remove( 'is-rl-target' );
		}
		window.clearTimeout( ringTimer );
		ringed = card;
		card.classList.add( 'is-rl-target' );
		ringTimer = window.setTimeout( function () {
			card.classList.remove( 'is-rl-target' );
			ringed = null;
		}, RING_MS );
	}

	// Lands again when the document has been quiet for a moment and on `load`, until SETTLE_MS have passed or the
	// user scrolls or types.
	function keepLanding( target ) {
		if ( stopLanding ) {
			stopLanding();
		}
		let quiet = 0;
		const again = function () {
			land( target, false );
		};
		const observer = window.MutationObserver
			? new window.MutationObserver( function () {
					window.clearTimeout( quiet );
					quiet = window.setTimeout( again, QUIET_MS );
			  } )
			: null;
		const user = [ 'wheel', 'touchmove', 'keydown' ];
		const stop = function () {
			window.clearTimeout( quiet );
			window.clearTimeout( limit );
			if ( observer ) {
				observer.disconnect();
			}
			window.removeEventListener( 'load', again );
			user.forEach( function ( type ) {
				window.removeEventListener( type, stop, true );
			} );
			if ( stopLanding === stop ) {
				stopLanding = null;
			}
		};
		const limit = window.setTimeout( stop, SETTLE_MS );
		if ( observer ) {
			observer.observe( document.body, {
				childList: true,
				subtree: true,
			} );
		}
		window.addEventListener( 'load', again );
		user.forEach( function ( type ) {
			window.addEventListener( type, stop, {
				capture: true,
				passive: true,
			} );
		} );
		stopLanding = stop;
	}

	function deepLink() {
		const hash = window.location.hash.slice( 1 );
		if ( ! hash ) {
			return;
		}
		let target = null;
		try {
			target = document.getElementById( decodeURIComponent( hash ) );
		} catch ( error ) {
			return;
		}
		const card =
			target && target.closest
				? target.closest( '[data-rl-card]' )
				: null;
		if ( ! card ) {
			return;
		}
		land( target, true );
		ring( card );
		if ( ! card.hasAttribute( 'tabindex' ) ) {
			card.setAttribute( 'tabindex', '-1' );
		}
		card.focus( { preventScroll: true } );
		keepLanding( target );
	}

	/*
	 * The uploader (ADMIN-CARDS-CONTRACT §5.5; UI\Admin\Upload and the course box's invitations field): the native
	 * file input stays the control. Delegated listeners on the document, so uploaders built later by script work too:
	 * the drop highlight while a file is dragged over the input (the browser itself puts a dropped file into it), and on
	 * change the type and size check before the form is sent (the reason held by setCustomValidity(), so the form does
	 * not send) and the status line with the file's name and size or the reason. Nothing changes on load (§6.7). A
	 * convenience only: the server checks every upload again.
	 */
	const UPLOAD_INPUT = '.rooster-lms-upload__input';

	function uploadRoot( input ) {
		return input && input.closest
			? input.closest( '[data-rl-upload]' )
			: null;
	}

	function uploadParts( input ) {
		const root = uploadRoot( input );
		if ( ! root || ! input.matches || ! input.matches( UPLOAD_INPUT ) ) {
			return null;
		}
		return {
			root,
			status: root.querySelector( '.rooster-lms-upload__status' ),
		};
	}

	function uploadStatus( parts, text ) {
		if ( ! parts.status ) {
			return;
		}
		parts.status.textContent = text;
		parts.status.hidden = '' === text;
	}

	function uploadSize( bytes ) {
		const kb = bytes / 1024;
		const big = kb >= 1024;
		try {
			return new Intl.NumberFormat(
				document.documentElement.lang || undefined,
				{
					style: 'unit',
					unit: big ? 'megabyte' : 'kilobyte',
					unitDisplay: 'short',
					maximumFractionDigits: 1,
				}
			).format( big ? kb / 1024 : kb );
		} catch ( error ) {
			return (
				( big ? kb / 1024 : kb ).toFixed( 1 ) + ( big ? ' MB' : ' kB' )
			);
		}
	}

	function uploadAccepts( file, accept ) {
		const tokens = String( accept || '' )
			.split( ',' )
			.map( function ( token ) {
				return token.trim().toLowerCase();
			} )
			.filter( Boolean );
		if ( ! tokens.length ) {
			return true;
		}
		const name = String( file.name || '' ).toLowerCase();
		const type = String( file.type || '' ).toLowerCase();
		return tokens.some( function ( token ) {
			if ( '.' === token.charAt( 0 ) ) {
				return name.length > token.length && name.endsWith( token );
			}
			if ( token.endsWith( '/*' ) ) {
				return (
					'' !== type && 0 === type.indexOf( token.slice( 0, -1 ) )
				);
			}
			return type === token;
		} );
	}

	function uploadClear( parts, input ) {
		parts.root.classList.remove( 'is-chosen', 'is-invalid', 'is-dragover' );
		if ( input.setCustomValidity ) {
			input.setCustomValidity( '' );
		}
		uploadStatus( parts, '' );
	}

	function check( input ) {
		const parts = uploadParts( input );
		if ( ! parts ) {
			return true;
		}
		const file =
			input.files && input.files.length ? input.files[ 0 ] : null;
		uploadClear( parts, input );
		if ( ! file ) {
			return true;
		}
		const max = parseInt( parts.root.getAttribute( 'data-rl-max' ), 10 );
		let reason = '';
		if (
			! uploadAccepts( file, parts.root.getAttribute( 'data-rl-accept' ) )
		) {
			reason = parts.root.getAttribute( 'data-rl-msg-type' ) || '';
		} else if ( max > 0 && file.size > max ) {
			reason = parts.root.getAttribute( 'data-rl-msg-size' ) || '';
		}
		if ( '' !== reason ) {
			if ( input.setCustomValidity ) {
				input.setCustomValidity( reason );
			}
			parts.root.classList.add( 'is-invalid' );
			uploadStatus( parts, reason );
			return false;
		}
		parts.root.classList.add( 'is-chosen' );
		uploadStatus( parts, file.name + ' · ' + uploadSize( file.size ) );
		return true;
	}

	function uploadDrag( event ) {
		const parts = uploadParts( event.target );
		if ( ! parts ) {
			return;
		}
		parts.root.classList.toggle(
			'is-dragover',
			'dragenter' === event.type || 'dragover' === event.type
		);
	}

	[ 'dragenter', 'dragover', 'dragleave', 'drop', 'dragend' ].forEach(
		function ( type ) {
			document.addEventListener( type, uploadDrag, true );
		}
	);

	document.addEventListener( 'change', function ( event ) {
		if ( uploadParts( event.target ) ) {
			check( event.target );
		}
	} );

	document.addEventListener( 'reset', function ( event ) {
		const form = event.target;
		if ( ! form || ! form.querySelectorAll ) {
			return;
		}
		form.querySelectorAll( '[data-rl-upload] ' + UPLOAD_INPUT ).forEach(
			function ( input ) {
				const parts = uploadParts( input );
				if ( parts ) {
					uploadClear( parts, input );
				}
			}
		);
	} );

	window.roosterLmsUpload = { check };

	window.addEventListener( 'hashchange', deepLink );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			initMedia();
			initRuns();
			initSections();
			initWindows();
			deepLink();
		} );
	} else {
		initMedia();
		initRuns();
		initSections();
		initWindows();
		deepLink();
	}
} )();
