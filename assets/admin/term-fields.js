/**
 * Rooster LMS term screens: the image field (core media modal), the "No colour" switch, and the reset of our fields
 * after core's "Add New Category" request succeeds (core clears only its own inputs). Vanilla JavaScript, no jQuery
 * API; the fields still post without it.
 */
( function () {
	'use strict';

	function fieldOf( element ) {
		return element.closest
			? element.closest( '[data-rooster-lms-image]' )
			: null;
	}

	function setImage( field, id, html ) {
		const input = field.querySelector( '[data-rooster-lms-image-id]' );
		const preview = field.querySelector(
			'[data-rooster-lms-image-preview]'
		);
		const remove = field.querySelector( '[data-rooster-lms-image-remove]' );
		if ( input ) {
			input.value = id ? String( id ) : '';
		}
		if ( preview ) {
			preview.textContent = '';
			if ( html ) {
				preview.appendChild( html );
			}
		}
		if ( remove ) {
			remove.hidden = ! id;
		}
	}

	function openModal( field ) {
		if ( ! window.wp || ! window.wp.media ) {
			return;
		}
		const frame = window.wp.media( {
			title: field.getAttribute( 'data-title' ) || '',
			button: { text: field.getAttribute( 'data-button' ) || '' },
			library: { type: 'image' },
			multiple: false,
		} );
		frame.on( 'select', function () {
			const attachment = frame.state().get( 'selection' ).first();
			if ( ! attachment ) {
				return;
			}
			const data = attachment.toJSON();
			const size =
				data.sizes &&
				( data.sizes.thumbnail ||
					data.sizes.medium ||
					data.sizes.full );
			let img = null;
			if ( size && size.url ) {
				img = document.createElement( 'img' );
				img.src = size.url;
				img.alt = '';
				img.width = Math.min( size.width || 150, 150 );
			}
			setImage( field, data.id, img );
		} );
		frame.open();
	}

	document.addEventListener( 'click', function ( event ) {
		const target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}
		const select = target.closest( '[data-rooster-lms-image-select]' );
		if ( select ) {
			event.preventDefault();
			const field = fieldOf( select );
			if ( field ) {
				openModal( field );
			}
			return;
		}
		const remove = target.closest( '[data-rooster-lms-image-remove]' );
		if ( remove ) {
			event.preventDefault();
			const owner = fieldOf( remove );
			if ( owner ) {
				setImage( owner, 0, null );
			}
		}
	} );

	// Picking a colour turns "No colour" off.
	document.addEventListener( 'input', function ( event ) {
		const target = event.target;
		if (
			target &&
			target.matches &&
			target.matches( '[data-rooster-lms-color]' )
		) {
			const form = target.form || document;
			const none = form.querySelector( '[data-rooster-lms-no-color]' );
			if ( none ) {
				none.checked = false;
			}
		}
	} );

	// Our fields of the add form back to their defaults: no image, no icon, no colour, manual order.
	function resetAddForm() {
		const wrap = document.querySelector(
			'[data-rooster-lms-term-fields="add"]'
		);
		if ( ! wrap ) {
			return;
		}
		wrap.querySelectorAll( '[data-rooster-lms-image]' ).forEach(
			function ( field ) {
				setImage( field, 0, null );
			}
		);
		wrap.querySelectorAll( '[data-rooster-lms-icon]' ).forEach(
			function ( input ) {
				input.value = '';
			}
		);
		wrap.querySelectorAll( '[data-rooster-lms-color]' ).forEach(
			function ( input ) {
				input.value = '#000000';
			}
		);
		wrap.querySelectorAll( '[data-rooster-lms-no-color]' ).forEach(
			function ( input ) {
				input.checked = true;
			}
		);
		wrap.querySelectorAll( '[data-rooster-lms-order]' ).forEach(
			function ( select ) {
				select.value = 'manual';
			}
		);
	}

	// Core adds the new term's row to #the-list when its request succeeds; that is our signal to reset.
	function watchList() {
		const list = document.getElementById( 'the-list' );
		if (
			! list ||
			! window.MutationObserver ||
			! document.querySelector( '[data-rooster-lms-term-fields="add"]' )
		) {
			return;
		}
		const observer = new window.MutationObserver( function ( mutations ) {
			const added = mutations.some( function ( mutation ) {
				return Array.prototype.some.call(
					mutation.addedNodes,
					function ( node ) {
						return node.nodeType === 1 && node.tagName === 'TR';
					}
				);
			} );
			if ( added ) {
				resetAddForm();
			}
		} );
		observer.observe( list, { childList: true } );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', watchList );
	} else {
		watchList();
	}
} )();
