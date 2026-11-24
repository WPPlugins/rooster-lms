/**
 * The chips field (0.102.0, CONTRACT §8.14): free text kept as a list (keywords, tags, aliases). `Fields::chips()`
 * prints it; `roosterAdmin.ui.chips()` is its twin (joining the kit's twins of assets/chrome.js). The chips are the
 * searchable select's (`rooster-admin-combo__chip`), so there is one chip look; typing happens in the input after
 * them, in one box on the field's recipe. The value is a hidden `select[multiple]` named `<name>[]` (the store): a
 * form posts it, and the states script's dirty tracking reads its options' `defaultSelected`; a saved chip removed
 * stays as an unselected option until the next settle, so its removal counts as a change.
 *
 * Adding: Enter or the separator (`,`) adds what was typed, trimmed, its spaces collapsed; a pasted text with the
 * separator adds each part; a suggestion picked adds it. Removing: a chip's button; Backspace in the empty input goes
 * to the last chip; Backspace or Delete on a chip removes it, the focus going to the next chip, else to the input;
 * Left and Right walk the chips and the input. The count with its noun is said under the box and every change through
 * the chrome's live region. After a change `rooster-admin:chips` (bubbles; detail: values, added, removed) and a
 * `change` on the store. A script reads and sets it with `roosterAdmin.chips` (values(), set(), add(), remove()).
 *
 * Every value is set as text (textContent, an option's text, an attribute), never parsed as HTML.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API from the kit's twins.
 */
( function ( root, factory ) {
	const node = typeof module === 'object' && module.exports;
	const ui = root.roosterAdminUi || ( node ? require( './chrome.js' ) : null );
	if ( ! ui ) {
		return;
	}
	const api = factory( root, ui );
	if ( ! ui.chips ) {
		ui.chips = api.chips;
	}
	if ( node ) {
		module.exports = api;
		return;
	}
	if ( root.document && ! root.roosterAdminChips ) {
		root.roosterAdminChips = api;
		if ( root.roosterAdmin ) {
			root.roosterAdmin.chips = api;
		}
		api.wire( root.document );
	}
} )( typeof window !== 'undefined' ? window : this, function ( root, ui ) {
	const L = () => root.roosterAdminChipsL10n || {};
	const w = ( key, fallback ) => L()[ key ] || fallback;
	const docOf = ( o ) => ( o && o.doc ) || root.document;
	const words = ( ...parts ) => parts.filter( Boolean ).join( ' ' );
	const tidy = ( s ) => String( null === s || undefined === s ? '' : s ).replace( /\s+/g, ' ' ).trim();
	const fillIn = ( text, ...values ) => {
		let n = 0;
		return String( text ).replace( /%(\d)\$[sd]|%[sd]/g, ( m, pos ) => String( values[ pos ? parseInt( pos, 10 ) - 1 : n++ ] ) );
	};

	function attrs( el, map ) {
		Object.keys( map || {} ).forEach( ( name ) => {
			const value = map[ name ];
			if ( value !== false && value !== null && value !== undefined ) {
				el.setAttribute( name, value === true ? '' : String( value ) );
			}
		} );
		return el;
	}
	// A caller's attributes (Ui::merge_attrs()): its class is added to the builder's own, never in place of it.
	function mergeAttrs( node, map ) {
		const more = { ...( map || {} ) };
		const cls = more.class;
		delete more.class;
		attrs( node, more );
		if ( cls ) {
			node.className = ( node.className + ' ' + cls ).trim();
		}
		return node;
	}
	function el( tag, cls, o ) {
		const n = docOf( o ).createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		return n;
	}
	const nounOf = ( o ) => ( Array.isArray( o.noun ) && o.noun.length ? o.noun : [ w( 'item', 'item' ), w( 'items', 'items' ) ] );
	const countText = ( n, noun ) => n + ' ' + ( 1 === n ? noun[ 0 ] : noun[ 1 ] || noun[ 0 ] );

	function chip( value, o ) {
		const li = attrs( el( 'li', 'rooster-admin-combo__chip', o ), { 'data-ra-chip': value } );
		const span = el( 'span', 'rooster-admin-combo__chip-text', o );
		span.textContent = value;
		const x = attrs( el( 'button', 'rooster-admin-combo__chip-remove', o ), { type: 'button', tabindex: '-1', 'aria-label': fillIn( w( 'remove', 'Remove %s' ), value ) } );
		x.appendChild( ui.icon( 'x', 12, '', o ) );
		li.append( span, x );
		return li;
	}

	/**
	 * Fields::chips()'s twin.
	 *
	 * @param {string}   name   The name (`[]` is added).
	 * @param {string[]} values The values, in order.
	 * @param {Object}   o      id, label, placeholder, suggestions, max, unique (default true), noun ([one, many]),
	 *                          separator, disabled, reason, required, invalid, help, attrs, doc.
	 * @return {Element} The field.
	 */
	function chips( name, values, o = {} ) {
		const id = o.id || String( name ).replace( /\[\]$/, '' ).replace( /[^A-Za-z0-9_-]+/g, '-' );
		const list = ( values || [] ).map( tidy ).filter( Boolean );
		const max = parseInt( o.max, 10 ) || 0;
		const noun = nounOf( o );
		const full = max > 0 && list.length >= max;
		const disabled = !! o.disabled || full;
		const reason = o.disabled ? o.reason || '' : full ? fillIn( w( 'upTo', 'Up to %1$d %2$s' ), max, noun[ 1 ] || noun[ 0 ] ) : '';
		const field = attrs( el( 'div', words( 'rooster-admin-chips', o.invalid && 'is-invalid' ), o ), {
			'data-ra-chips': true,
			'data-ra-chips-max': max || null,
			'data-ra-chips-off': o.disabled ? true : null, // disabled by its builder: stays so whatever its count
			'data-ra-chips-unique': false === o.unique ? '0' : null,
			'data-ra-chips-separator': o.separator && ',' !== o.separator ? o.separator : null,
			'data-ra-chips-noun': Array.isArray( o.noun ) && o.noun.length ? JSON.stringify( o.noun ) : null,
			'data-ra-chips-suggest': Array.isArray( o.suggestions ) && o.suggestions.length ? JSON.stringify( o.suggestions.map( tidy ).filter( Boolean ) ) : null,
		} );
		mergeAttrs( field, o.attrs );
		const box = el( 'div', 'rooster-admin-chips__box', o );
		const ul = attrs( el( 'ul', 'rooster-admin-combo__chips rooster-admin-chips__list', o ), { 'aria-label': o.label || null } );
		list.forEach( ( v ) => ul.appendChild( chip( v, o ) ) );
		const described = [ o.invalid && id + '-error', o.help && id + '-help', id + '-count', reason && id + '-reason' ].filter( Boolean ).join( ' ' );
		const input = attrs( el( 'input', 'rooster-admin-chips__input', o ), {
			type: 'text',
			id,
			autocomplete: 'off',
			spellcheck: 'false',
			placeholder: o.placeholder || null,
			'aria-label': o.label && ! o.labelled ? o.label : null,
			'aria-describedby': described,
			'aria-invalid': o.invalid ? 'true' : null,
			required: !! o.required && ! list.length,
			disabled,
		} );
		if ( field.hasAttribute( 'data-ra-chips-suggest' ) ) {
			attrs( input, { role: 'combobox', 'aria-autocomplete': 'list', 'aria-expanded': 'false', 'aria-controls': id + '-list', 'aria-haspopup': 'listbox' } );
		}
		box.append( ul, input );
		// 0.103.0: the store named, as Fields::chips() names it (every control is named, though this one is hidden).
		const store = attrs( el( 'select', 'rooster-admin-chips__store', o ), { name: String( name ).replace( /\[\]$/, '' ) + '[]', id: id + '-store', multiple: true, hidden: true, tabindex: '-1', 'aria-hidden': 'true', 'aria-label': o.label || null } );
		list.forEach( ( v ) => {
			const opt = el( 'option', '', o );
			opt.value = v;
			opt.textContent = v;
			opt.selected = true;
			opt.defaultSelected = true;
			store.appendChild( opt );
		} );
		const count = attrs( el( 'p', 'rooster-admin-chips__count', o ), { id: id + '-count' } );
		count.textContent = countText( list.length, noun );
		field.append( box, store, count );
		if ( reason ) {
			const p = attrs( el( 'p', 'rooster-admin-reason is-essential', o ), { id: id + '-reason', 'data-ra-chips-full': ! o.disabled ? true : null } );
			p.textContent = reason;
			field.appendChild( p );
		}
		// 0.103.0: the suggestions' list, empty and hidden, so the input's aria-controls points at it (listOf() fills it).
		if ( field.hasAttribute( 'data-ra-chips-suggest' ) ) {
			field.appendChild( attrs( el( 'ul', 'rooster-admin-combo__list rooster-admin-chips__suggest', o ), { id: id + '-list', role: 'listbox', hidden: true } ) );
		}
		return field;
	}

	/* ── The behaviour ── */
	const parts = ( field ) => ( {
		box: field.querySelector( ':scope > .rooster-admin-chips__box' ),
		list: field.querySelector( '.rooster-admin-chips__list' ),
		input: field.querySelector( '.rooster-admin-chips__input' ),
		store: field.querySelector( ':scope > .rooster-admin-chips__store' ),
		count: field.querySelector( ':scope > .rooster-admin-chips__count' ),
	} );
	const optsOf = ( field ) => {
		let noun = null;
		let suggest = [];
		try {
			noun = JSON.parse( field.getAttribute( 'data-ra-chips-noun' ) || 'null' );
			suggest = JSON.parse( field.getAttribute( 'data-ra-chips-suggest' ) || '[]' );
		} catch ( e ) {}
		return {
			max: parseInt( field.getAttribute( 'data-ra-chips-max' ) || '0', 10 ) || 0,
			unique: '0' !== field.getAttribute( 'data-ra-chips-unique' ),
			separator: field.getAttribute( 'data-ra-chips-separator' ) || ',',
			noun: Array.isArray( noun ) && noun.length ? noun : null,
			suggest: Array.isArray( suggest ) ? suggest : [],
		};
	};
	const say = ( text ) => ( root.roosterAdmin && root.roosterAdmin.announce ? root.roosterAdmin.announce( text ) : null );

	/**
	 * The field's values, in order.
	 *
	 * @param {Element} field The field (`[data-ra-chips]`).
	 * @return {string[]} The values.
	 */
	function values( field ) {
		const { store } = parts( field );
		return store ? Array.from( store.options ).filter( ( opt ) => opt.selected ).map( ( opt ) => opt.value ) : [];
	}

	// The chips drawn again from the store, in its order; the count, the limit and the required flag with them.
	function draw( field ) {
		const { list, input, store, count } = parts( field );
		const o = optsOf( field );
		const doc = field.ownerDocument;
		const now = values( field );
		list.textContent = '';
		now.forEach( ( v ) => list.appendChild( chip( v, { doc } ) ) );
		count.textContent = countText( now.length, o.noun || nounOf( {} ) );
		const full = o.max > 0 && now.length >= o.max;
		const was = field.querySelector( ':scope > .rooster-admin-reason[data-ra-chips-full]' );
		if ( full && ! was ) {
			const p = attrs( el( 'p', 'rooster-admin-reason is-essential', { doc } ), { id: input.id + '-reason', 'data-ra-chips-full': true } );
			p.textContent = fillIn( w( 'upTo', 'Up to %1$d %2$s' ), o.max, ( o.noun || nounOf( {} ) )[ 1 ] );
			field.appendChild( p );
			input.setAttribute( 'aria-describedby', words( input.getAttribute( 'aria-describedby' ), p.id ) );
		} else if ( ! full && was ) {
			input.setAttribute( 'aria-describedby', ( input.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( ( x ) => x && x !== was.id ).join( ' ' ) );
			was.remove();
		}
		if ( ! field.hasAttribute( 'data-ra-chips-off' ) ) {
			input.disabled = full;
		}
		if ( input.hasAttribute( 'data-ra-required' ) || input.required ) {
			input.setAttribute( 'data-ra-required', '' );
			input.required = ! now.length;
		}
	}

	function changed( field, added, removed ) {
		const { store } = parts( field );
		draw( field );
		store.dispatchEvent( new root.Event( 'change', { bubbles: true } ) );
		field.dispatchEvent( new root.CustomEvent( 'rooster-admin:chips', { bubbles: true, detail: { values: values( field ), added, removed } } ) );
	}

	/**
	 * Adds values (each trimmed; a duplicate refused while the field is unique; nothing past the limit).
	 *
	 * @param {Element}  field The field.
	 * @param {string[]} items The values.
	 * @param {Object}   o     quiet (say nothing).
	 * @return {string[]} What was added.
	 */
	function add( field, items, o = {} ) {
		const { store } = parts( field );
		const conf = optsOf( field );
		const added = [];
		[].concat( items ).map( tidy ).filter( Boolean ).forEach( ( v ) => {
			const now = values( field );
			if ( conf.max > 0 && now.length >= conf.max ) {
				return;
			}
			if ( conf.unique && now.includes( v ) ) {
				if ( ! o.quiet ) {
					say( fillIn( w( 'already', 'Already in the list: %s' ), v ) );
				}
				return;
			}
			// A saved chip removed and typed again takes its option back, so the store is as saved.
			let opt = Array.from( store.options ).find( ( x ) => x.value === v && ! x.selected );
			if ( opt ) {
				store.appendChild( opt ); // to the end: the order is the order of adding
			} else {
				opt = store.ownerDocument.createElement( 'option' );
				opt.value = v;
				opt.textContent = v;
				store.appendChild( opt );
			}
			opt.selected = true;
			added.push( v );
		} );
		if ( added.length ) {
			changed( field, added, [] );
			if ( ! o.quiet ) {
				say( fillIn( w( 'added', 'Added %s' ), added.join( ', ' ) ) );
			}
		}
		return added;
	}

	/**
	 * Removes a value.
	 *
	 * @param {Element} field The field.
	 * @param {string}  value The value.
	 * @param {Object}  o     quiet.
	 * @return {boolean} Whether it was there.
	 */
	function remove( field, value, o = {} ) {
		const { store } = parts( field );
		const opt = Array.from( store.options ).find( ( x ) => x.value === value && x.selected );
		if ( ! opt ) {
			return false;
		}
		opt.selected = false;
		if ( ! opt.defaultSelected ) {
			opt.remove(); // never saved: nothing to keep
		}
		changed( field, [], [ value ] );
		if ( ! o.quiet ) {
			say( fillIn( w( 'removed', 'Removed %s' ), value ) );
		}
		return true;
	}

	/**
	 * Sets the values (a script's: the schema form's fill). The saved baseline is the store's defaults: with `settle`
	 * the values become it; without, it stays (a saved value now absent is kept as an unselected option, so the field
	 * stays changed against what was saved).
	 *
	 * @param {Element}  field The field.
	 * @param {string[]} items The values.
	 * @param {Object}   o     settle.
	 */
	function set( field, items, o = {} ) {
		const { store } = parts( field );
		const unique = optsOf( field ).unique;
		const next = [];
		[].concat( items || [] ).map( tidy ).filter( Boolean ).forEach( ( v ) => ( unique && next.includes( v ) ? null : next.push( v ) ) );
		const base = o.settle ? next : Array.from( store.options ).filter( ( x ) => x.defaultSelected ).map( ( x ) => x.value );
		const option = ( v, isSaved, on ) => {
			const opt = store.ownerDocument.createElement( 'option' );
			opt.value = v;
			opt.textContent = v;
			opt.defaultSelected = isSaved; // the attribute first: it resets the selectedness of an option nobody touched
			opt.selected = on;
			store.appendChild( opt );
		};
		store.textContent = '';
		next.forEach( ( v ) => option( v, base.includes( v ), true ) );
		base.filter( ( v ) => ! next.includes( v ) ).forEach( ( v ) => option( v, true, false ) );
		draw( field );
	}

	/* ── The suggestions: a listbox the input controls ── */
	let open = null;
	function listOf( field ) {
		const { input } = parts( field );
		let list = field.querySelector( ':scope > .rooster-admin-chips__suggest' );
		if ( ! list ) {
			list = attrs( el( 'ul', 'rooster-admin-combo__list rooster-admin-chips__suggest', { doc: field.ownerDocument } ), { id: input.id + '-list', role: 'listbox', hidden: true } );
			field.appendChild( list );
		}
		return list;
	}
	function suggest( field ) {
		const { input } = parts( field );
		const o = optsOf( field );
		if ( ! o.suggest.length ) {
			return;
		}
		const list = listOf( field );
		const typed = tidy( input.value ).toLowerCase();
		const have = values( field );
		const shown = o.suggest.filter( ( s ) => ! have.includes( s ) && ( ! typed || s.toLowerCase().includes( typed ) ) ).slice( 0, 50 );
		list.textContent = '';
		shown.forEach( ( s, i ) => {
			const li = attrs( el( 'li', 'rooster-admin-combo__option', { doc: field.ownerDocument } ), { id: input.id + '-o' + i, role: 'option', 'aria-selected': 'false', 'data-ra-chips-value': s } );
			const t = el( 'span', 'rooster-admin-combo__option-text', { doc: field.ownerDocument } );
			t.textContent = s;
			li.appendChild( t );
			list.appendChild( li );
		} );
		list.hidden = ! shown.length;
		input.setAttribute( 'aria-expanded', shown.length ? 'true' : 'false' );
		input.removeAttribute( 'aria-activedescendant' );
		open = shown.length ? field : null;
	}
	function closeList( field ) {
		const list = field && field.querySelector( ':scope > .rooster-admin-chips__suggest' );
		if ( list ) {
			list.hidden = true;
			const { input } = parts( field );
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
		}
		if ( open === field ) {
			open = null;
		}
	}
	function walk( field, step ) {
		const list = listOf( field );
		const { input } = parts( field );
		const items = Array.from( list.querySelectorAll( '[role="option"]' ) );
		if ( list.hidden || ! items.length ) {
			suggest( field );
			return;
		}
		const at = items.findIndex( ( x ) => 'true' === x.getAttribute( 'aria-selected' ) );
		const next = items[ ( at + step + items.length ) % items.length ];
		items.forEach( ( x ) => x.setAttribute( 'aria-selected', x === next ? 'true' : 'false' ) );
		input.setAttribute( 'aria-activedescendant', next.id );
		if ( next.scrollIntoView ) {
			next.scrollIntoView( { block: 'nearest' } );
		}
	}

	// What was typed, added: the parts between the separators (a paste brings several).
	function take( field, text ) {
		const o = optsOf( field );
		const { input } = parts( field );
		const items = String( text ).split( o.separator ).map( tidy ).filter( Boolean );
		input.value = '';
		closeList( field );
		return add( field, items );
	}

	function wire( doc ) {
		const fieldOf = ( t ) => ( t && t.closest ? t.closest( '[data-ra-chips]' ) : null );
		doc.addEventListener( 'keydown', ( event ) => {
			const field = fieldOf( event.target );
			if ( ! field ) {
				return;
			}
			const { input } = parts( field );
			const o = optsOf( field );
			const isInput = event.target === input;
			const removeBtn = event.target.closest( '.rooster-admin-combo__chip-remove' );
			if ( isInput ) {
				const list = field.querySelector( ':scope > .rooster-admin-chips__suggest' );
				const picked = list && ! list.hidden ? list.querySelector( '[aria-selected="true"]' ) : null;
				if ( 'Enter' === event.key ) {
					if ( picked ) {
						event.preventDefault();
						input.value = '';
						closeList( field );
						add( field, [ picked.getAttribute( 'data-ra-chips-value' ) ] );
					} else if ( tidy( input.value ) ) {
						event.preventDefault(); // never the form's submit
						take( field, input.value );
					}
				} else if ( event.key === o.separator ) {
					event.preventDefault();
					take( field, input.value );
				} else if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) {
					if ( o.suggest.length ) {
						event.preventDefault();
						walk( field, 'ArrowDown' === event.key ? 1 : -1 );
					}
				} else if ( 'Escape' === event.key && list && ! list.hidden ) {
					event.preventDefault();
					event.stopPropagation(); // the list closes, not the dialog around it
					closeList( field );
				} else if ( ( 'Backspace' === event.key || 'ArrowLeft' === event.key ) && 0 === input.selectionStart && 0 === input.selectionEnd ) {
					const last = field.querySelector( '.rooster-admin-chips__list > li:last-child .rooster-admin-combo__chip-remove' );
					if ( last ) {
						event.preventDefault();
						last.focus();
					}
				}
				return;
			}
			if ( removeBtn ) {
				const all = Array.from( field.querySelectorAll( '.rooster-admin-chips__list .rooster-admin-combo__chip-remove' ) );
				const i = all.indexOf( removeBtn );
				if ( 'ArrowLeft' === event.key ) {
					event.preventDefault();
					( all[ i - 1 ] || removeBtn ).focus();
				} else if ( 'ArrowRight' === event.key ) {
					event.preventDefault();
					( all[ i + 1 ] || input ).focus();
				} else if ( 'Backspace' === event.key || 'Delete' === event.key ) {
					event.preventDefault();
					const value = removeBtn.closest( '[data-ra-chip]' ).getAttribute( 'data-ra-chip' );
					remove( field, value );
					const now = Array.from( field.querySelectorAll( '.rooster-admin-chips__list .rooster-admin-combo__chip-remove' ) );
					( now[ i ] || ( input.disabled ? now[ now.length - 1 ] : input ) || input ).focus();
				}
			}
		} );
		doc.addEventListener( 'click', ( event ) => {
			const field = fieldOf( event.target );
			if ( ! field ) {
				if ( open ) {
					closeList( open );
				}
				return;
			}
			const { input } = parts( field );
			const removeBtn = event.target.closest( '.rooster-admin-combo__chip-remove' );
			if ( removeBtn ) {
				remove( field, removeBtn.closest( '[data-ra-chip]' ).getAttribute( 'data-ra-chip' ) );
				if ( ! input.disabled ) {
					input.focus();
				}
				return;
			}
			const option = event.target.closest( '.rooster-admin-chips__suggest [role="option"]' );
			if ( option ) {
				input.value = '';
				closeList( field );
				add( field, [ option.getAttribute( 'data-ra-chips-value' ) ] );
				input.focus();
				return;
			}
			if ( event.target.closest( '.rooster-admin-chips__box' ) && ! input.disabled ) {
				input.focus(); // the box is the field: a click on it types
			}
		} );
		doc.addEventListener( 'input', ( event ) => {
			const field = fieldOf( event.target );
			if ( field && event.target.classList.contains( 'rooster-admin-chips__input' ) ) {
					suggest( field );
			}
		} );
		doc.addEventListener( 'paste', ( event ) => {
			const field = fieldOf( event.target );
			if ( ! field || ! event.target.classList.contains( 'rooster-admin-chips__input' ) || ! event.clipboardData ) {
				return;
			}
			const text = event.clipboardData.getData( 'text' );
			if ( text && text.includes( optsOf( field ).separator ) ) {
				event.preventDefault();
					take( field, event.target.value + text );
			}
		} );
		doc.addEventListener( 'focusout', ( event ) => {
			const field = fieldOf( event.target );
			if ( field && ! field.contains( event.relatedTarget ) ) {
				closeList( field );
			}
		} );
	}

	return { chips, values, add, remove, set, wire };
} );
