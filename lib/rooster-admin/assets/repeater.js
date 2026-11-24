/**
 * The Rooster admin chrome's repeater (0.103.0, CONTRACT §8.15): rows a person adds, removes and reorders, each a group
 * of fields under its numbered title, and a media picker's files with their own fields. Add clones the row template
 * (its ids keyed, its names numbered), puts it at the end, moves the focus into it and says so; Remove takes a row out,
 * moves the focus to the row that took its place (else Add) and says so; a move (assets/board.js) or any change names
 * the rows again, so the form posts them as an ordered list of row objects (`<name>[0][<key>]`, …). At `max` rows Add
 * is off and the reason after it says why (FR7). An icon field shows the chosen icon beside its select. Every change
 * sends `rooster-admin:order` (window.roosterAdminOrder). Loaded only where a repeater or a picker with fields prints
 * (Library::part( 'repeater' )), the board's and the fields' scripts beside it; window.roosterAdminRows = { renumber,
 * item } for the media picker (assets/fields.js).
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	if ( ! doc || root.roosterAdminRows ) {
		return;
	}
	const fill = ( text, value ) => String( text || '' ).replace( '%s', value );
	const numbered = ( text, n ) => String( text || '' ).replace( '%d', n );
	const words = ( el ) => {
		try {
			return JSON.parse( el.getAttribute( 'data-ra-words' ) || '{}' );
		} catch ( e ) {
			return {};
		}
	};
	const changed = ( wrap, extra ) => root.roosterAdminOrder && root.roosterAdminOrder.changed( wrap, extra );
	const rowsOf = ( wrap ) => Array.from( wrap.querySelector( 'ol' ).children ).filter( ( li ) => li.hasAttribute( 'data-ra-item' ) );
	let seq = 0;

	// A row cloned from its template takes a key of its own in its ids and in the attributes that point at them.
	function rekey( li, key ) {
		li.querySelectorAll( '*' ).forEach( ( el ) => {
			[ 'id', 'for', 'aria-describedby', 'aria-labelledby', 'aria-controls' ].forEach( ( attr ) => {
				const value = el.getAttribute( attr );
				if ( value && value.indexOf( '__row__' ) > -1 ) {
					el.setAttribute( attr, value.split( '__row__' ).join( key ) );
				}
			} );
		} );
	}

	// The names as the rows stand, so the form posts the list in its order (`<name>[0][<key>]`, …; a single picker's
	// `<name>[<key>]`), and a repeater's numbered titles, in its legends, grips and Remove buttons.
	function renumber( wrap ) {
		const base = wrap.getAttribute( 'data-ra-name' ) || '';
		const single = 'single' === wrap.getAttribute( 'data-ra-media' );
		const repeater = wrap.hasAttribute( 'data-ra-repeater' );
		const w = words( wrap );
		rowsOf( wrap ).forEach( ( li, i ) => {
			li.querySelectorAll( '[data-ra-field]' ).forEach( ( el ) => {
				const key = el.getAttribute( 'data-ra-field' );
				el.name = single ? base + '[' + key + ']' : base + '[' + i + '][' + key + ']';
			} );
			if ( ! repeater ) {
				return;
			}
			const title = numbered( w.item, i + 1 );
			const legend = li.querySelector( '[data-ra-repeater-title]' );
			const grip = li.querySelector( '[data-ra-item-grip]' );
			const remove = li.querySelector( '[data-ra-repeater-remove]' );
			if ( legend ) {
				legend.textContent = title;
			}
			if ( grip ) {
				grip.setAttribute( 'aria-label', fill( w.grip, title ) );
			}
			if ( remove ) {
				remove.setAttribute( 'aria-label', fill( w.remove, title ) );
				remove.setAttribute( 'data-ra-tip', fill( w.remove, title ) );
				const text = remove.querySelector( '.screen-reader-text' );
				if ( text ) {
					text.textContent = fill( w.remove, title );
				}
			}
		} );
	}

	// A media picker's new file (assets/fields.js): its fields keyed, and named by the file's title.
	function item( li, title ) {
		rekey( li, 'n' + ++seq );
		const legend = li.querySelector( '[data-ra-media-legend]' );
		if ( legend ) {
			legend.textContent = title;
		}
	}
	root.roosterAdminRows = { renumber, item };

	// After a move (assets/board.js), a reset, an addition or a removal, the rows take their new numbers.
	doc.addEventListener( 'rooster-admin:order', ( event ) => {
		const wrap = event.target;
		if ( wrap && wrap.matches && wrap.matches( '[data-ra-repeater], [data-ra-media][data-ra-fields]' ) && 'change' !== ( event.detail || {} ).reason ) {
			renumber( wrap );
		}
	} );

	// An icon field shows the chosen icon beside its select, from the drawings its list carries.
	doc.addEventListener( 'change', ( event ) => {
		const select = event.target;
		if ( ! select.matches || ! select.matches( '[data-ra-icon-select]' ) ) {
			return;
		}
		const wrap = select.closest( '[data-ra-repeater], [data-ra-media]' );
		const box = select.closest( '.rooster-admin-iconfield' );
		const preview = box && box.querySelector( '[data-ra-icon-preview]' );
		if ( ! wrap || ! preview ) {
			return;
		}
		const template = Array.from( wrap.querySelectorAll( 'template[data-ra-icons]' ) ).find( ( t ) => t.getAttribute( 'data-ra-icons' ) === select.getAttribute( 'data-ra-field' ) );
		const drawing = template && Array.from( template.content.querySelectorAll( '[data-ra-icon-of]' ) ).find( ( d ) => d.getAttribute( 'data-ra-icon-of' ) === select.value );
		preview.replaceChildren( ...( drawing ? Array.from( drawing.childNodes ).map( ( node ) => doc.importNode( node, true ) ) : [] ) );
	} );

	/* ── Add puts an empty row at the end, Remove takes one out; both said in the repeater's live region ── */
	function filled( wrap ) {
		const count = rowsOf( wrap ).length;
		const max = parseInt( wrap.getAttribute( 'data-ra-max' ) || '0', 10 );
		const full = max > 0 && count >= max;
		const empty = wrap.querySelector( '[data-ra-repeater-empty]' );
		const add = wrap.querySelector( '[data-ra-repeater-add]' );
		const reason = wrap.querySelector( '[data-ra-repeater-full]' );
		if ( empty ) {
			empty.hidden = count > 0;
		}
		if ( reason ) {
			reason.hidden = ! full;
		}
		if ( add ) {
			add.disabled = full; // FR7: the reason after it says why
			if ( full && reason ) {
				add.setAttribute( 'aria-describedby', reason.id );
			} else {
				add.removeAttribute( 'aria-describedby' );
			}
		}
	}
	function tell( wrap, text ) {
		const live = wrap.querySelector( '[data-ra-repeater-live]' );
		if ( live ) {
			live.textContent = '';
			root.setTimeout( () => ( live.textContent = text ), 30 );
		}
	}
	// A new row's first field (a searchable select's box where its select became one).
	function firstField( li ) {
		const select = root.roosterAdmin && root.roosterAdmin.select;
		if ( select && select.scan ) {
			select.scan( li );
		}
		// An upgraded select hides itself from assistive technology (aria-hidden): its combobox takes the focus.
		return Array.from( li.querySelectorAll( 'input:not([type="hidden"]), textarea, select, [role="combobox"]' ) ).find( ( el ) => ! el.disabled && 'true' !== el.getAttribute( 'aria-hidden' ) && ! el.closest( '[hidden]' ) ) || null;
	}
	doc.addEventListener( 'click', ( event ) => {
		const button = event.target.closest && event.target.closest( '[data-ra-repeater-add], [data-ra-repeater-remove]' );
		const wrap = button && button.closest( '[data-ra-repeater]' );
		if ( ! wrap ) {
			return;
		}
		event.preventDefault();
		const w = words( wrap );
		const list = wrap.querySelector( 'ol' );
		if ( button.hasAttribute( 'data-ra-repeater-add' ) ) {
			const template = wrap.querySelector( 'template[data-ra-repeater-row]' );
			if ( button.disabled || ! template ) {
				return;
			}
			const li = template.content.firstElementChild.cloneNode( true );
			const key = 'n' + ++seq;
			rekey( li, key );
			li.setAttribute( 'data-ra-item', key );
			list.insertBefore( li, list.querySelector( ':scope > [data-ra-repeater-empty]' ) );
			renumber( wrap );
			filled( wrap );
			tell( wrap, fill( w.added, numbered( w.item, rowsOf( wrap ).length ) ) );
			( firstField( li ) || li.querySelector( '[data-ra-repeater-remove]' ) ).focus();
			changed( wrap, { reason: 'add', item: key } );
			return;
		}
		const li = button.closest( '[data-ra-item]' );
		const at = rowsOf( wrap ).indexOf( li );
		const gone = li.getAttribute( 'data-ra-item' );
		li.remove();
		renumber( wrap );
		filled( wrap );
		const left = rowsOf( wrap );
		const next = left[ Math.min( at, left.length - 1 ) ];
		// The focus to the row that took its place (or the one before it), else to Add.
		( next ? next.querySelector( '[data-ra-repeater-remove]' ) : wrap.querySelector( '[data-ra-repeater-add]' ) ).focus();
		tell( wrap, fill( w.removed, numbered( w.item, at + 1 ) ) );
		changed( wrap, { reason: 'remove', item: gone } );
	} );
} )( typeof window !== 'undefined' ? window : this );
