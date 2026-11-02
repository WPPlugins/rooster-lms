/**
 * W2 mas: the behaviours of the MA admin screens (FAQ library, levels and badges, Q&A, reviews, waitlists, points,
 * grade scales, question banks, the gradebook), declared in the markup with data-rl-ma-* attributes (Admin\MA\Screen).
 *
 * - Instant save: [data-rl-ma-path][data-rl-ma-field] inputs send {field: value} to the REST route on change; the
 *   status line offers Undo (the old value is sent back).
 * - Order: in a [data-rl-ma-order] container the [data-rl-ma-id] siblings move by drag (the handle) or by the
 *   up / down buttons; the new order is PUT to the container's route ({ids, ...extra}); Undo puts the old order back.
 * - Dialogs: [data-rl-ma-open] opens a <dialog> (Ui::dialog()) filled from data-rl-ma-values or a GET of
 *   data-rl-ma-load; "Save" sends the form's fields (JSON) to data-rl-ma-save with data-rl-ma-method, then reloads.
 *   A textarea[data-rl-ma-editor] becomes the WordPress editor (wp.editor) while the dialog is open.
 * - Calls: [data-rl-ma-call] buttons send data-rl-ma-body to their route (after data-rl-ma-confirm), then reload.
 * - Preview: [data-rl-ma-preview] shows the band of a percent from the [data-rl-ma-band] rows of its form.
 *
 * No framework; the REST nonce and texts come from roosterLmsMa (wp_localize_script).
 */
( function () {
	'use strict';
	const cfg = window.roosterLmsMa;
	if ( ! cfg ) {
		return;
	}
	const l10n = cfg.l10n || {};
	let status = null;
	let statusTimer = 0;

	function statusEl() {
		if ( ! status ) {
			status = document.createElement( 'div' );
			status.className = 'rooster-lms-ma-status';
			status.setAttribute( 'role', 'status' );
			status.setAttribute( 'aria-live', 'polite' );
			document.body.appendChild( status );
		}
		return status;
	}

	/**
	 * Shows a message, with an Undo button when undo is given.
	 *
	 * @param {string}        text  Message.
	 * @param {Function|null} undo  Undo callback.
	 * @param {boolean}       error Error message.
	 */
	function say( text, undo, error ) {
		const el = statusEl();
		el.textContent = '';
		el.classList.toggle( 'is-error', !! error );
		el.classList.add( 'is-shown' );
		const span = document.createElement( 'span' );
		span.textContent = text;
		el.appendChild( span );
		if ( undo ) {
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'button-link';
			button.textContent = l10n.undo || 'Undo';
			button.addEventListener( 'click', function () {
				el.classList.remove( 'is-shown' );
				undo();
			} );
			el.appendChild( button );
		}
		window.clearTimeout( statusTimer );
		statusTimer = window.setTimeout(
			function () {
				el.classList.remove( 'is-shown' );
			},
			undo ? 10000 : 4000
		);
	}

	/**
	 * A REST request under rooster-lms/v1.
	 *
	 * @param {string} method HTTP method.
	 * @param {string} path   Path (may carry a query).
	 * @param {Object} body   JSON body (not for GET).
	 * @return {Promise<Object>} The JSON answer; rejects on an error status.
	 */
	function api( method, path, body ) {
		const init = {
			method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce, Accept: 'application/json' },
		};
		if ( 'GET' !== method ) {
			init.headers[ 'Content-Type' ] = 'application/json';
			init.body = JSON.stringify( body || {} );
		}
		// `_locale=user`: the answer in the user's own language, not the site's (owner 2026-10-20).
		const url = cfg.root + path.replace( /^\//, '' );
		return window
			.fetch(
				url +
					( url.indexOf( '?' ) === -1 ? '?' : '&' ) +
					'_locale=user',
				init
			)
			.then( function ( response ) {
				return response.json().then(
					function ( json ) {
						if ( ! response.ok ) {
							throw json;
						}
						return json;
					},
					function () {
						if ( ! response.ok ) {
							throw {};
						}
						return {};
					}
				);
			} );
	}

	function json( text, fallback ) {
		if ( ! text ) {
			return fallback;
		}
		try {
			return JSON.parse( text );
		} catch ( e ) {
			return fallback;
		}
	}

	function failed( error ) {
		say( ( error && error.message ) || l10n.failed, null, true );
	}

	// ---- Instant save.

	function valueOf( input ) {
		if ( 'checkbox' === input.type ) {
			return input.checked;
		}
		if ( 'number' === input.type ) {
			return '' === input.value ? null : Number( input.value );
		}
		return input.value;
	}

	function saveField( input, value, old, undoing ) {
		const body = Object.assign( {}, json( input.dataset.rlMaExtra, {} ) );
		body[ input.dataset.rlMaField ] = value;
		input.setAttribute( 'aria-busy', 'true' );
		return api(
			input.dataset.rlMaMethod || 'PATCH',
			input.dataset.rlMaPath,
			body
		)
			.then( function () {
				input.removeAttribute( 'aria-busy' );
				input.dataset.rlMaValue = String( value );
				if ( undoing ) {
					say( l10n.undone );
					return;
				}
				say( l10n.saved, function () {
					setInput( input, old );
					saveField( input, old, value, true );
				} );
			} )
			.catch( function ( error ) {
				input.removeAttribute( 'aria-busy' );
				setInput( input, old );
				failed( error );
			} );
	}

	function setInput( input, value ) {
		if ( 'checkbox' === input.type ) {
			input.checked = !! value && 'false' !== value;
		} else {
			input.value = null === value ? '' : String( value );
		}
	}

	document.addEventListener( 'change', function ( event ) {
		const input =
			event.target.closest &&
			event.target.closest( '[data-rl-ma-path][data-rl-ma-field]' );
		if ( ! input ) {
			return;
		}
		const value = valueOf( input );
		let old = input.dataset.rlMaValue;
		if ( 'checkbox' === input.type ) {
			old = ! value;
		} else if ( 'number' === input.type ) {
			old = '' === old || undefined === old ? null : Number( old );
		}
		if (
			'text' === input.type &&
			'' === String( value ).trim() &&
			input.hasAttribute( 'required' )
		) {
			setInput( input, old );
			return;
		}
		saveField( input, value, old, false );
	} );

	// Enter in an inline text field saves it (the change event) without submitting the table's forms.
	document.addEventListener( 'keydown', function ( event ) {
		const input = event.target;
		if (
			'Enter' === event.key &&
			input.matches &&
			input.matches( 'input[data-rl-ma-path]' )
		) {
			event.preventDefault();
			input.blur();
		}
		if (
			'Escape' === event.key &&
			input.matches &&
			input.matches( 'input[data-rl-ma-path]' ) &&
			'checkbox' !== input.type
		) {
			setInput( input, input.dataset.rlMaValue || '' );
		}
	} );

	// ---- Order.

	function items( item ) {
		return Array.prototype.filter.call(
			item.parentElement.children,
			function ( el ) {
				return el.hasAttribute( 'data-rl-ma-id' );
			}
		);
	}

	function idsOf( list ) {
		return list.map( function ( el ) {
			return Number( el.getAttribute( 'data-rl-ma-id' ) );
		} );
	}

	function containerOf( item ) {
		const box =
			item.parentElement &&
			item.parentElement.closest( '[data-rl-ma-order]' );
		return box && ! box.closest( '[data-rl-ma-noorder]' ) ? box : null;
	}

	function place( parent, ids ) {
		const byId = {};
		Array.prototype.forEach.call( parent.children, function ( el ) {
			if ( el.hasAttribute( 'data-rl-ma-id' ) ) {
				byId[ el.getAttribute( 'data-rl-ma-id' ) ] = el;
			}
		} );
		ids.forEach( function ( id ) {
			if ( byId[ id ] ) {
				parent.appendChild( byId[ id ] );
			}
		} );
	}

	function saveOrder( item, before, message ) {
		const box = containerOf( item );
		if ( ! box ) {
			return;
		}
		const parent = item.parentElement;
		const after = idsOf( items( item ) );
		if ( before.join( ',' ) === after.join( ',' ) ) {
			return;
		}
		const send = function ( ids, undoing ) {
			const body = Object.assign( {}, json( box.dataset.rlMaExtra, {} ), {
				ids,
			} );
			parent.setAttribute( 'aria-busy', 'true' );
			return api( 'PUT', box.dataset.rlMaOrder, body )
				.then( function () {
					parent.removeAttribute( 'aria-busy' );
					if ( undoing ) {
						say( l10n.undone );
						return;
					}
					say( message || l10n.moved, function () {
						place( parent, before );
						send( before, true );
					} );
				} )
				.catch( function ( error ) {
					parent.removeAttribute( 'aria-busy' );
					place( parent, undoing ? after : before );
					failed( error );
				} );
		};
		send( after, false );
	}

	document.addEventListener( 'click', function ( event ) {
		const button =
			event.target.closest && event.target.closest( '[data-rl-ma-move]' );
		if ( ! button ) {
			return;
		}
		const item = button.closest( '[data-rl-ma-id]' );
		if ( ! item || ! containerOf( item ) ) {
			return;
		}
		event.preventDefault();
		const list = items( item );
		const before = idsOf( list );
		const index = list.indexOf( item );
		const up = 'up' === button.dataset.rlMaMove;
		if ( ( up && 0 === index ) || ( ! up && index === list.length - 1 ) ) {
			return;
		}
		if ( up ) {
			item.parentElement.insertBefore( item, list[ index - 1 ] );
		} else {
			item.parentElement.insertBefore( list[ index + 1 ], item );
		}
		button.focus();
		saveOrder( item, before, up ? l10n.up : l10n.down );
	} );

	let dragged = null;
	let dragBefore = [];
	document.addEventListener( 'mousedown', function ( event ) {
		const handle =
			event.target.closest &&
			event.target.closest( '[data-rl-ma-handle]' );
		const item = handle && handle.closest( '[data-rl-ma-id]' );
		if ( item && containerOf( item ) ) {
			item.setAttribute( 'draggable', 'true' );
		}
	} );
	document.addEventListener( 'dragstart', function ( event ) {
		const item =
			event.target.closest &&
			event.target.closest( '[data-rl-ma-id][draggable="true"]' );
		if ( ! item ) {
			return;
		}
		dragged = item;
		dragBefore = idsOf( items( item ) );
		item.classList.add( 'is-dragging' );
		event.dataTransfer.effectAllowed = 'move';
		event.dataTransfer.setData(
			'text/plain',
			item.getAttribute( 'data-rl-ma-id' )
		);
	} );
	document.addEventListener( 'dragover', function ( event ) {
		if ( ! dragged ) {
			return;
		}
		const over =
			event.target.closest && event.target.closest( '[data-rl-ma-id]' );
		if (
			! over ||
			over === dragged ||
			over.parentElement !== dragged.parentElement
		) {
			return;
		}
		event.preventDefault();
		const rect = over.getBoundingClientRect();
		const below = event.clientY > rect.top + rect.height / 2;
		over.parentElement.insertBefore(
			dragged,
			below ? over.nextSibling : over
		);
	} );
	document.addEventListener( 'dragend', function () {
		if ( ! dragged ) {
			return;
		}
		const item = dragged;
		dragged = null;
		item.classList.remove( 'is-dragging' );
		item.removeAttribute( 'draggable' );
		saveOrder( item, dragBefore );
	} );

	// ---- Dialogs.

	let opener = null;

	function fill( form, values ) {
		Object.keys( values || {} ).forEach( function ( key ) {
			const field = form.elements.namedItem( key );
			if ( ! field || ! field.tagName ) {
				return;
			}
			const value = values[ key ];
			if ( 'checkbox' === field.type ) {
				field.checked = !! value;
			} else {
				field.value =
					null === value || undefined === value
						? ''
						: String( value );
			}
		} );
	}

	function editorOf( dialog ) {
		return dialog.querySelector( 'textarea[data-rl-ma-editor]' );
	}

	function startEditor( dialog ) {
		const area = editorOf( dialog );
		if (
			! area ||
			! window.wp ||
			! window.wp.editor ||
			! window.wp.editor.initialize
		) {
			return;
		}
		window.wp.editor.remove( area.id );
		window.wp.editor.initialize( area.id, {
			tinymce: {
				wpautop: true,
				toolbar1:
					'formatselect,bold,italic,bullist,numlist,blockquote,link,unlink,undo,redo',
			},
			quicktags: true,
			mediaButtons: false,
		} );
	}

	function stopEditor( dialog ) {
		const area = editorOf( dialog );
		if (
			area &&
			window.wp &&
			window.wp.editor &&
			window.wp.editor.remove
		) {
			const content = window.wp.editor.getContent
				? window.wp.editor.getContent( area.id )
				: area.value;
			window.wp.editor.remove( area.id );
			area.value = content;
		}
	}

	function open( button ) {
		const dialog = document.getElementById( button.dataset.rlMaOpen );
		if ( ! dialog || ! dialog.showModal ) {
			return;
		}
		const form = dialog.querySelector( 'form' );
		opener = button;
		form.reset();
		const title = dialog.querySelector( 'h2' );
		if ( title && button.dataset.rlMaTitle ) {
			title.textContent = button.dataset.rlMaTitle;
		}
		fill( form, json( button.dataset.rlMaValues, {} ) );
		dialog.showModal();
		if ( button.dataset.rlMaLoad ) {
			form.setAttribute( 'aria-busy', 'true' );
			api( 'GET', button.dataset.rlMaLoad )
				.then( function ( data ) {
					form.removeAttribute( 'aria-busy' );
					fill( form, data );
					startEditor( dialog );
				} )
				.catch( function ( error ) {
					form.removeAttribute( 'aria-busy' );
					dialog.close();
					failed( error );
				} );
		} else {
			startEditor( dialog );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		const button =
			event.target.closest && event.target.closest( '[data-rl-ma-open]' );
		if ( button ) {
			event.preventDefault();
			open( button );
		}
	} );

	document.addEventListener(
		'submit',
		function ( event ) {
			const form = event.target;
			const dialog = form.closest && form.closest( 'dialog' );
			if (
				! dialog ||
				! opener ||
				dialog.id !== opener.dataset.rlMaOpen ||
				! opener.dataset.rlMaSave
			) {
				return;
			}
			const submitter = event.submitter;
			if ( submitter && 'cancel' === submitter.value ) {
				stopEditor( dialog );
				return;
			}
			event.preventDefault();
			stopEditor( dialog );
			const body = Object.assign(
				{},
				json( opener.dataset.rlMaExtra, {} )
			);
			Array.prototype.forEach.call( form.elements, function ( field ) {
				if ( ! field.name || field.disabled ) {
					return;
				}
				if ( 'checkbox' === field.type ) {
					body[ field.name ] = field.checked;
				} else if ( field.hasAttribute( 'data-rl-ma-int' ) ) {
					body[ field.name ] = Number( field.value ) || 0;
				} else {
					body[ field.name ] = field.value;
				}
			} );
			form.setAttribute( 'aria-busy', 'true' );
			say( l10n.saving );
			api(
				opener.dataset.rlMaMethod || 'POST',
				opener.dataset.rlMaSave,
				body
			)
				.then( function () {
					window.location.reload();
				} )
				.catch( function ( error ) {
					form.removeAttribute( 'aria-busy' );
					startEditor( dialog );
					failed( error );
				} );
		},
		true
	);

	document.addEventListener(
		'close',
		function ( event ) {
			if ( event.target && 'DIALOG' === event.target.tagName ) {
				stopEditor( event.target );
				if ( opener && opener.isConnected && ! opener.hidden ) {
					opener.focus();
				}
			}
		},
		true
	);

	// ---- Calls.

	document.addEventListener( 'click', function ( event ) {
		const button =
			event.target.closest && event.target.closest( '[data-rl-ma-call]' );
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		// eslint-disable-next-line no-alert -- a native confirmation, as admin.js asks.
		if (
			button.dataset.rlMaConfirm &&
			! window.confirm( button.dataset.rlMaConfirm )
		) {
			return;
		}
		button.disabled = true;
		say( l10n.saving );
		api(
			button.dataset.rlMaMethod || 'POST',
			button.dataset.rlMaCall,
			json( button.dataset.rlMaBody, {} )
		)
			.then( function () {
				window.location.reload();
			} )
			.catch( function ( error ) {
				button.disabled = false;
				failed( error );
			} );
	} );

	// ---- Grade-scale preview.

	function preview( input ) {
		const form = input.closest( 'form' ) || document;
		const out = document.getElementById(
			input.getAttribute( 'aria-controls' )
		);
		if ( ! out ) {
			return;
		}
		const pct = Number( input.value );
		let best = null;
		form.querySelectorAll( '[data-rl-ma-band]' ).forEach( function ( row ) {
			const min = row.querySelector( '[data-rl-ma-min]' );
			const label = row.querySelector( '[data-rl-ma-label]' );
			if (
				! min ||
				! label ||
				'' === min.value ||
				'' === label.value.trim()
			) {
				return;
			}
			const value = Number( min.value );
			if (
				pct + 0.005 >= value &&
				( null === best || value >= best.min )
			) {
				best = { min: value, label: label.value.trim() };
			}
		} );
		out.textContent =
			'' === input.value ? '' : best ? best.label : l10n.none;
	}

	document.addEventListener( 'input', function ( event ) {
		const target = event.target;
		if ( target.matches && target.matches( '[data-rl-ma-preview]' ) ) {
			preview( target );
		} else if ( target.closest && target.closest( '[data-rl-ma-band]' ) ) {
			const form = target.closest( 'form' );
			const input = form && form.querySelector( '[data-rl-ma-preview]' );
			if ( input ) {
				preview( input );
			}
		}
	} );

	// A band row added from its template (the scale editor's "Add band").
	document.addEventListener( 'click', function ( event ) {
		const add =
			event.target.closest &&
			event.target.closest( '[data-rl-ma-add-band]' );
		const remove =
			event.target.closest &&
			event.target.closest( '[data-rl-ma-remove-band]' );
		if ( add ) {
			event.preventDefault();
			// The block the button names holds the table (its rows' body marked [data-rl-rows], the admin library's
			// editable table) and, after the table, the <template> of the row to clone (TABLES-PLAN step 2).
			const root = document.getElementById( add.dataset.rlMaAddBand );
			const body =
				root && ( root.querySelector( '[data-rl-rows]' ) || root );
			const template = root && root.querySelector( 'template' );
			if ( body && template ) {
				const index =
					body.querySelectorAll( '[data-rl-ma-band]' ).length +
					Date.now();
				const html = template.innerHTML.replace(
					/__i__/g,
					String( index )
				);
				body.insertAdjacentHTML( 'beforeend', html );
			}
		} else if ( remove ) {
			event.preventDefault();
			const row = remove.closest( '[data-rl-ma-band]' );
			if ( row ) {
				row.remove();
			}
		}
	} );

	function init() {
		document.querySelectorAll( '[data-rl-ma-preview]' ).forEach( preview );
		const auto = document.querySelector( '[data-rl-ma-autoopen]' );
		if ( auto ) {
			open( auto );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
