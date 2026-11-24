/**
 * The field patterns' behaviour (0.59.0, R2; includes/Fields.php): the colour field's swatch and hex kept in step (and
 * 0.63.1's colour with alpha: any CSS colour checked by the browser, its chip and picker in step, an invalid one said), a
 * segmented switch that turns into radios on one line when it does not fit its place (UI-Final-Review FR9) and back
 * when it fits again, a saved secret's Replace and Keep (FR18: the saved value is never in the page), and the media
 * picker's Choose (the Media Library's frame) and Remove. Moving a list's rows is assets/board.js's; a picker's change
 * is sent through it (`rooster-admin:order`, window.roosterAdminOrder).
 *
 * Enqueued by the builder that prints one of these, after the chrome's script, whose live region it uses.
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	if ( ! doc || root.roosterAdminFieldsReady ) {
		return;
	}
	root.roosterAdminFieldsReady = true;
	const say = ( text ) => root.roosterAdmin && root.roosterAdmin.announce && root.roosterAdmin.announce( text );
	const fill = ( text, value ) => String( text || '' ).replace( '%s', value );
	const words = ( el ) => {
		try {
			return JSON.parse( el.getAttribute( 'data-ra-words' ) || '{}' );
		} catch ( e ) {
			return {};
		}
	};

	/* ── The colour field: the swatch and the hex in step ──────────────── */
	const HEX = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i;
	function hex( value ) {
		const m = HEX.exec( String( value ).trim() );
		if ( ! m ) {
			return '';
		}
		const h = m[ 1 ].toLowerCase();
		return '#' + ( 3 === h.length ? h.replace( /./g, '$&$&' ) : h );
	}
	/* ── The colour field that takes alpha (0.63.1): any CSS colour, checked by the browser's own parser; the chip
	   shows it over a checkerboard; the picker sets the red, green and blue and the alpha stays ── */
	const two = ( n ) => Math.round( Math.max( 0, Math.min( 255, n ) ) ).toString( 16 ).padStart( 2, '0' );
	const valid = ( v ) => ( root.CSS && root.CSS.supports ? root.CSS.supports( 'color', v ) : !! channels( v ) );
	// Red, green, blue (0 to 255) and alpha (0 to 1) of a hex, rgb(), rgba(), hsl(), hsla() or transparent; else null.
	function channels( value ) {
		const v = String( value ).trim().toLowerCase();
		let m = /^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/.exec( v );
		if ( m ) {
			const h = m[ 1 ].length <= 4 ? m[ 1 ].replace( /./g, '$&$&' ) : m[ 1 ];
			const at = ( i ) => parseInt( h.slice( i, i + 2 ), 16 );
			return { r: at( 0 ), g: at( 2 ), b: at( 4 ), a: 8 === h.length ? at( 6 ) / 255 : 1 };
		}
		if ( 'transparent' === v ) {
			return { r: 0, g: 0, b: 0, a: 0 };
		}
		m = /^(rgb|hsl)a?\(([^()]*)\)$/.exec( v );
		const p = m ? m[ 2 ].trim().split( /\s*[,/]\s*|\s+/ ) : [];
		if ( p.length < 3 || p.length > 4 || p.some( ( x ) => isNaN( parseFloat( x ) ) ) ) {
			return null;
		}
		const n = ( x, whole ) => ( x.endsWith( '%' ) ? ( parseFloat( x ) * whole ) / 100 : parseFloat( x ) );
		const a = Math.max( 0, Math.min( 1, 4 === p.length ? n( p[ 3 ], 1 ) : 1 ) );
		if ( 'rgb' === m[ 1 ] ) {
			return { r: n( p[ 0 ], 255 ), g: n( p[ 1 ], 255 ), b: n( p[ 2 ], 255 ), a };
		}
		const s = parseFloat( p[ 1 ] ) / 100;
		const l = parseFloat( p[ 2 ] ) / 100;
		const k = ( x ) => ( x + parseFloat( p[ 0 ] ) / 30 ) % 12;
		const f = ( x ) => 255 * ( l - s * Math.min( l, 1 - l ) * Math.max( -1, Math.min( k( x ) - 3, 9 - k( x ), 1 ) ) );
		return { r: f( 0 ), g: f( 8 ), b: f( 4 ), a };
	}
	// Any other colour the browser paints (a name): the chip's computed fill, in rgb().
	function read( box, value ) {
		const own = channels( value );
		const paint = box.querySelector( '[data-ra-colour-paint]' );
		if ( own || ! paint || ! root.getComputedStyle ) {
			return own;
		}
		const was = paint.getAttribute( 'fill' );
		paint.setAttribute( 'fill', value );
		const got = root.getComputedStyle( paint ).fill;
		paint.setAttribute( 'fill', was );
		return got ? channels( got ) : null;
	}
	let made = 0;
	const marked = new WeakSet(); // the fields this script said were wrong (a server's own error is left alone)
	// The invalid value said under the field and tied to it (FR6); its card's Save is blocked meanwhile (FR11).
	function mark( box, text, message ) {
		const row = box.closest( '.rooster-admin-field' );
		text.id = text.id || 'rooster-admin-colour-' + ++made;
		const id = text.id + '-error';
		const ids = ( text.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( ( x ) => x && x !== id );
		let note = doc.getElementById( id );
		if ( row ) {
			row.classList.toggle( 'is-invalid', !! message );
		}
		if ( ! message ) {
			if ( note ) {
				note.remove();
			}
			text.removeAttribute( 'aria-invalid' );
			text.setAttribute( 'aria-describedby', ids.join( ' ' ) );
			if ( ! ids.length ) {
				text.removeAttribute( 'aria-describedby' );
			}
			return;
		}
		if ( ! note ) {
			note = doc.createElement( row ? 'p' : 'span' );
			note.className = 'rooster-admin-field__error';
			note.id = id;
			if ( row ) {
				row.insertBefore( note, row.querySelector( ':scope > .rooster-admin-field__help' ) );
			} else {
				box.after( note );
			}
		}
		note.textContent = message;
		text.setAttribute( 'aria-invalid', 'true' );
		text.setAttribute( 'aria-describedby', [ id, ...ids ].join( ' ' ) );
	}
	// The text typed (said on a change, cleared as soon as it is a colour again); the chip and the picker follow it.
	function alphaText( box, text, say ) {
		const value = text.value.trim();
		const shown = value || box.getAttribute( 'data-ra-colour-default' ) || '';
		const good = ! value || valid( value );
		const paints = !! shown && valid( shown );
		const c = paints ? read( box, shown ) : null;
		const swatch = box.querySelector( '[data-ra-colour-swatch]' );
		box.querySelector( '[data-ra-colour-paint]' ).setAttribute( 'fill', paints ? shown : 'none' );
		box.classList.toggle( 'is-empty', ! value );
		if ( c && swatch ) {
			swatch.value = '#' + two( c.r ) + two( c.g ) + two( c.b );
		}
		const message = good ? '' : words( box ).invalid || 'x';
		text.setCustomValidity( message );
		if ( message && say ) {
			mark( box, text, message );
			marked.add( text );
		} else if ( ! message && marked.has( text ) ) {
			mark( box, text, '' );
			marked.delete( text );
		}
	}
	// The picker sets the red, green and blue; the alpha stays (in the text's own form: a hex of 8, or rgba()), except
	// transparent, which turns opaque.
	function alphaPick( box, swatch, text, change ) {
		const value = text.value.trim();
		const c = value && valid( value ) ? read( box, value ) : null;
		const a = c ? c.a : 1;
		const at = ( i ) => parseInt( swatch.value.slice( i, i + 2 ), 16 );
		if ( a >= 1 || a <= 0 ) {
			text.value = swatch.value;
		} else if ( value.includes( '(' ) ) {
			text.value = 'rgba(' + at( 1 ) + ', ' + at( 3 ) + ', ' + at( 5 ) + ', ' + Math.round( a * 100 ) / 100 + ')';
		} else {
			text.value = swatch.value + two( a * 255 );
		}
		alphaText( box, text, false );
		if ( change ) {
			text.dispatchEvent( new root.Event( 'change', { bubbles: true } ) ); // the posted field changed
		}
	}
	function colour( event ) {
		const box = event.target.closest && event.target.closest( '[data-ra-colour]' );
		if ( ! box ) {
			return;
		}
		const swatch = box.querySelector( '[data-ra-colour-swatch]' );
		const text = box.querySelector( '[data-ra-colour-hex]' );
		if ( 'alpha' === box.getAttribute( 'data-ra-colour' ) ) {
			if ( event.target === swatch ) {
				alphaPick( box, swatch, text, 'change' === event.type );
			} else if ( event.target === text ) {
				alphaText( box, text, 'change' === event.type );
			}
			return;
		}
		if ( event.target === swatch ) {
			text.value = swatch.value;
			box.classList.remove( 'is-empty' );
			if ( 'change' === event.type ) {
				text.dispatchEvent( new root.Event( 'change', { bubbles: true } ) ); // the posted field changed
			}
		} else if ( event.target === text ) {
			const value = hex( text.value );
			if ( value ) {
				swatch.value = value;
			}
			box.classList.toggle( 'is-empty', '' === text.value.trim() );
		}
	}
	// A range's value said beside it as the slider moves (0.78.0); the server printed both, nothing is redrawn.
	doc.addEventListener( 'input', ( event ) => {
		const slider = event.target;
		if ( ! slider.matches || ! slider.matches( '[data-ra-range]' ) ) {
			return;
		}
		const output = slider.parentNode && slider.parentNode.querySelector( '.rooster-admin-range__value' );
		if ( output ) {
			output.textContent = slider.value + ( output.getAttribute( 'data-ra-range-unit' ) || '' );
		}
	} );
	doc.addEventListener( 'input', colour );
	doc.addEventListener( 'change', colour );
	// A stored value is checked as the page opens (0.65.5: and in content drawn later, enhance()): one the browser cannot
	// paint is said at once.
	const enhance = ( scope ) =>
		scope.querySelectorAll( '[data-ra-colour="alpha"]' ).forEach( ( box ) => {
			const text = box.querySelector( '[data-ra-colour-hex]' );
			if ( text && ! text.disabled ) {
				alphaText( box, text, true );
			}
		} );
	enhance( doc );
	root.roosterAdminFields = { enhance };

	/* ── The segmented switch: radios on one line when it does not fit (FR9) ── */
	function fit( seg ) {
		seg.classList.remove( 'is-radios' );
		seg.classList.toggle( 'is-radios', seg.scrollWidth > seg.clientWidth + 1 );
	}
	const segs = Array.from( doc.querySelectorAll( '[data-ra-segmented=""]' ) );
	if ( segs.length && root.ResizeObserver ) {
		const widths = new Map();
		const watch = new root.ResizeObserver( ( entries ) =>
			entries.forEach( ( entry ) => {
				const width = Math.round( entry.contentRect.width );
				if ( widths.get( entry.target ) === width ) {
					return; // its height changed (the switch became radios): nothing to measure again
				}
				widths.set( entry.target, width );
				segs.filter( ( seg ) => seg.parentElement === entry.target ).forEach( fit );
			} )
		);
		segs.forEach( ( seg ) => watch.observe( seg.parentElement ) );
	} else {
		segs.forEach( fit );
	}

	/* ── A saved secret: Replace empties the box and names it; Keep puts the mask back ── */
	doc.addEventListener( 'click', ( event ) => {
		const button = event.target.closest && event.target.closest( '[data-ra-secret-replace], [data-ra-secret-keep]' );
		const box = button && button.closest( '[data-ra-secret]' );
		if ( ! box ) {
			return;
		}
		const input = box.querySelector( '[data-ra-secret-name]' );
		const replace = box.querySelector( '[data-ra-secret-replace]' );
		const keep = box.querySelector( '[data-ra-secret-keep]' );
		const open = button === replace;
		input.readOnly = ! open;
		input.type = open ? 'password' : 'text';
		input.value = open ? '' : input.getAttribute( 'data-ra-secret-mask' );
		input.setAttribute( 'autocomplete', open ? 'new-password' : 'off' );
		if ( open ) {
			input.name = input.getAttribute( 'data-ra-secret-name' );
		} else {
			input.removeAttribute( 'name' ); // nothing posted: the saved value stays
		}
		replace.hidden = open;
		keep.hidden = ! open;
		( open ? input : replace ).focus();
	} );

	/* ── The media picker: Choose opens the Media Library, Remove takes a file out ── */
	const frames = new WeakMap();
	const changed = ( box, extra ) => root.roosterAdminOrder && root.roosterAdminOrder.changed( box, extra );
	// A picker whose files carry their own fields (0.103.0): assets/repeater.js keys and names them.
	const rows = ( box ) => box.hasAttribute( 'data-ra-fields' ) && root.roosterAdminRows;
	const shown = ( box ) => {
		const empty = box.querySelector( '[data-ra-media-empty]' );
		if ( empty ) {
			empty.hidden = !! box.querySelector( 'ol > [data-ra-item]' );
		}
	};
	function row( box, file ) {
		const template = box.querySelector( 'template[data-ra-media-row]' );
		const li = template.content.firstElementChild.cloneNode( true );
		const id = String( file.id );
		const title = file.title || file.filename || id;
		const w = words( box );
		const sizes = file.sizes || {};
		const src = ( sizes.thumbnail || sizes.medium || sizes.full || {} ).url || ( 'image' === file.type ? file.url : file.icon ) || '';
		li.setAttribute( 'data-ra-item', id );
		li.querySelector( '.rooster-admin-media__title' ).textContent = title;
		( li.querySelector( 'input[type="hidden"][data-ra-field="id"]' ) || li.querySelector( 'input[type="hidden"]' ) ).value = id;
		if ( rows( box ) ) {
			rows( box ).item( li, title ); // its own fields keyed (assets/repeater.js), named once it is in the list
		}
		li.querySelector( '[data-ra-item-grip]' ).setAttribute( 'aria-label', fill( w.grip, title ) );
		const remove = li.querySelector( '[data-ra-media-remove]' );
		remove.setAttribute( 'aria-label', fill( w.remove, title ) );
		remove.setAttribute( 'data-ra-tip', fill( w.remove, title ) );
		remove.querySelector( '.screen-reader-text' ).textContent = fill( w.remove, title );
		const thumb = li.querySelector( '.rooster-admin-media__thumb' );
		if ( src && thumb ) {
			const img = doc.createElement( 'img' );
			img.className = 'rooster-admin-media__thumb';
			img.src = src;
			img.alt = '';
			thumb.replaceWith( img );
		}
		return li;
	}
	function choose( box ) {
		const media = root.wp && root.wp.media;
		if ( ! media ) {
			return;
		}
		let frame = frames.get( box );
		if ( ! frame ) {
			const multiple = 'multiple' === box.getAttribute( 'data-ra-media' );
			const type = box.getAttribute( 'data-ra-type' );
			frame = media( { title: box.getAttribute( 'data-ra-title' ), multiple: multiple ? 'add' : false, library: type ? { type } : {} } );
			frame.on( 'select', () => {
				const list = box.querySelector( 'ol' );
				const files = frame.state().get( 'selection' ).toJSON();
				if ( ! multiple ) {
					list.querySelectorAll( ':scope > [data-ra-item]' ).forEach( ( li ) => li.remove() );
				}
				files.forEach( ( file ) => {
					if ( ! Array.from( list.children ).some( ( li ) => li.getAttribute( 'data-ra-item' ) === String( file.id ) ) ) {
						list.insertBefore( row( box, file ), list.querySelector( ':scope > [data-ra-media-empty]' ) );
					}
				} );
				shown( box );
				if ( rows( box ) ) {
					rows( box ).renumber( box );
				}
				changed( box, { reason: 'add' } );
			} );
			frames.set( box, frame );
		}
		frame.open();
	}
	doc.addEventListener( 'click', ( event ) => {
		const button = event.target.closest && event.target.closest( '[data-ra-media-choose], [data-ra-media-remove]' );
		const box = button && button.closest( '[data-ra-media]' );
		if ( ! box ) {
			return;
		}
		event.preventDefault();
		if ( button.hasAttribute( 'data-ra-media-choose' ) ) {
			choose( box );
			return;
		}
		const li = button.closest( '[data-ra-item]' );
		const next = li.nextElementSibling && li.nextElementSibling.querySelector( '[data-ra-media-remove]' );
		const title = li.querySelector( '.rooster-admin-media__title' );
		const item = li.getAttribute( 'data-ra-item' );
		li.remove();
		shown( box );
		if ( rows( box ) ) {
			rows( box ).renumber( box );
		}
		( next || box.querySelector( '[data-ra-media-choose]' ) ).focus();
		say( fill( words( box ).removed, title ? title.textContent : '' ) );
		changed( box, { reason: 'remove', item } );
	} );
} )( typeof window !== 'undefined' ? window : this );
