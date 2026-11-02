/**
 * The filter controls (0.64.4, CONTRACT §8.2 "The filter controls", includes/Filters.php): the calendar (a date range
 * on two months, with presets), the presets (recency: 7, 30, 90 days), the slider (two thumbs bound to the two number
 * fields) and the buckets (skewed counts: 0, 1-10, 11-50, 50+). Each writes the range's two inputs the server printed
 * (`<name>[from]` and `<name>[to]`, with data-ra-filter and data-ra-range) and sends one `change` on them, so the local
 * table's glue, the engine, the address, the remote request and the chips read them unchanged; and each follows those
 * inputs when something else moves them (a chip removed, Clear filters, a date typed). Without this script each control
 * is its GET form. Front-end safe: no admin global, nothing but the DOM, Intl and the history (on the front end
 * rooster_table_engine( …, array( 'filters' => true ) ) loads it as `rooster-table-filters`). It wires the page's
 * controls once the document is read; enhance( scope ) wires those drawn later, and leaves alone a control inside
 * `[data-ra-fc-static]` (the kit's card of the GET forms).
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	root.roosterTableFilters = api;
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	const doc = root && root.document;
	if ( doc && doc.querySelectorAll ) {
		const wire = () => api.enhance( doc );
		if ( 'loading' === doc.readyState ) {
			doc.addEventListener( 'DOMContentLoaded', wire );
		} else {
			wire();
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	// A JSON data attribute as an object ({} when it is missing or broken).
	function json( el, name ) {
		try {
			const values = JSON.parse( el.getAttribute( name ) || '{}' );
			return values && typeof values === 'object' ? values : {};
		} catch ( e ) {
			return {};
		}
	}

	// "%s" and "%1$s" in a translated string.
	function fill( text, args ) {
		let i = 0;
		return String( text ).replace( /%(\d+)\$s|%s/g, ( m, n ) => String( args[ n ? parseInt( n, 10 ) - 1 : i++ ] ?? '' ) );
	}

	/* ── Days: ISO dates as UTC midnights, so no time zone or daylight saving moves a day ── */
	function parse( text ) {
		const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec( String( text || '' ) );
		if ( ! m ) {
			return null;
		}
		const d = new Date( Date.UTC( Number( m[ 1 ] ), Number( m[ 2 ] ) - 1, Number( m[ 3 ] ) ) );
		return d.getUTCMonth() === Number( m[ 2 ] ) - 1 ? d : null; // 31 February is no day
	}
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	const iso = ( d ) => String( d.getUTCFullYear() ).padStart( 4, '0' ) + '-' + pad( d.getUTCMonth() + 1 ) + '-' + pad( d.getUTCDate() );
	const day = ( y, m, d ) => new Date( Date.UTC( y, m, d ) );
	const plus = ( d, n ) => day( d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate() + n );
	const first = ( d ) => day( d.getUTCFullYear(), d.getUTCMonth(), 1 );
	const length = ( y, m ) => day( y, m + 1, 0 ).getUTCDate();
	// The same day n months on, the month's last day when it has fewer.
	function months( d, n ) {
		const to = day( d.getUTCFullYear(), d.getUTCMonth() + n, 1 );
		return day( to.getUTCFullYear(), to.getUTCMonth(), Math.min( d.getUTCDate(), length( to.getUTCFullYear(), to.getUTCMonth() ) ) );
	}

	/**
	 * A preset's dates from the site's today (Filters::preset_range() computes the same): a calendar's today, yesterday,
	 * `<n>d` (the last n days, today among them), this_month, last_month, this_year; a presets filter's `<n>d` (recency:
	 * from n days before today, the end open).
	 *
	 * @param {string}  key     The preset.
	 * @param {string}  today   The site's today (Y-m-d).
	 * @param {boolean} recency A presets filter's (else a calendar's).
	 * @return {Object|null} {from, to}, or null for a key that is none.
	 */
	function presetRange( key, today, recency ) {
		const t = parse( today );
		if ( ! t ) {
			return null;
		}
		const n = /^([1-9]\d{0,3})d$/.exec( String( key ) );
		if ( n ) {
			return recency ? { from: iso( plus( t, -Number( n[ 1 ] ) ) ), to: '' } : { from: iso( plus( t, 1 - Number( n[ 1 ] ) ) ), to: iso( t ) };
		}
		if ( recency ) {
			return null;
		}
		const y = t.getUTCFullYear();
		const m = t.getUTCMonth();
		const pair = ( a, b ) => ( { from: iso( a ), to: iso( b ) } );
		switch ( key ) {
			case 'today':
				return pair( t, t );
			case 'yesterday':
				return pair( plus( t, -1 ), plus( t, -1 ) );
			case 'this_month':
				return pair( day( y, m, 1 ), day( y, m + 1, 0 ) );
			case 'last_month':
				return pair( day( y, m - 1, 1 ), day( y, m, 0 ) );
			case 'this_year':
				return pair( day( y, 0, 1 ), day( y, 11, 31 ) );
		}
		return null;
	}

	// The range's two inputs inside a control.
	function endsOf( box ) {
		return { from: box.querySelector( '[data-ra-range="from"]' ), to: box.querySelector( '[data-ra-range="to"]' ) };
	}

	// `change` on an input, as a person's change sends it.
	function changed( el ) {
		const win = el.ownerDocument.defaultView || root;
		el.dispatchEvent( new win.Event( 'change', { bubbles: true } ) );
	}

	// Writes the two ends and sends one `change`, on the first end that moved (one view, one request).
	function commit( ends, from, to ) {
		const moved = [];
		if ( ends.from.value !== from ) {
			ends.from.value = from;
			moved.push( ends.from );
		}
		if ( ends.to.value !== to ) {
			ends.to.value = to;
			moved.push( ends.to );
		}
		if ( moved.length ) {
			changed( moved[ 0 ] );
		}
		return moved.length > 0;
	}

	const isRtl = ( el ) => 'rtl' === ( el.closest( '[dir]' ) || el.ownerDocument.documentElement ).getAttribute( 'dir' );
	const langOf = ( el ) => ( el.closest( '[lang]' ) || el.ownerDocument.documentElement ).getAttribute( 'lang' ) || undefined;
	function dateFormat( lang, opts ) {
		try {
			return new Intl.DateTimeFormat( lang, Object.assign( { timeZone: 'UTC' }, opts ) );
		} catch ( e ) {
			return new Intl.DateTimeFormat( undefined, Object.assign( { timeZone: 'UTC' }, opts ) );
		}
	}

	/**
	 * The calendar: a button that shows the range ("1–30 Nov 2026", or the filter's "any" words) and opens a popover
	 * (the browser's top layer where it has one) of the presets, two months as grids, and the range's two date fields
	 * as the typing fields at its foot. A preset, or a start then an end, writes the two dates, sends `change` and
	 * closes. The grid: the arrow keys by day and week, Home and End to the week's ends, Page Up and Down by month (with
	 * Shift by year), Enter or Space picks; Escape closes and the focus goes back to the button.
	 *
	 * @param {Element} box The control (`[data-ra-fc="calendar"]`).
	 * @return {Object|null} {kind, box, open(), close( back ), sync()}.
	 */
	function calendar( box ) {
		const doc = box.ownerDocument;
		const win = doc.defaultView || root;
		const conf = Object.assign( { today: '', week: 1, presets: [], words: {} }, json( box, 'data-ra-fc-conf' ) );
		const words = Object.assign(
			{ any: 'Any', from: 'from %s', to: 'to %s', begin: 'Choose the start date.', start: 'Start %s. Now choose the end date.', first: '%s, start of the range', last: '%s, end of the range' },
			conf.words
		);
		const ends = endsOf( box );
		const button = box.querySelector( '[aria-controls][aria-haspopup]' );
		const pop = box.querySelector( '[data-ra-fc-pop]' );
		const side = box.querySelector( '[data-ra-fc-presets]' );
		const grids = box.querySelector( '[data-ra-fc-months]' );
		const clearer = box.querySelector( '[data-ra-fc-clear]' );
		const text = box.querySelector( '[data-ra-fc-text]' );
		const said = box.querySelector( '[data-ra-fc-said]' );
		if ( ! ends.from || ! ends.to || ! button || ! pop || ! grids ) {
			return null;
		}
		const week = Math.max( 0, Math.min( 6, parseInt( conf.week, 10 ) || 0 ) );
		const lang = langOf( box );
		const rtl = isRtl( box );
		const short = dateFormat( lang, { day: 'numeric', month: 'short', year: 'numeric' } );
		const full = dateFormat( lang, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' } );
		const title = dateFormat( lang, { month: 'long', year: 'numeric' } );
		const number = dateFormat( lang, { day: 'numeric' } );
		const weekday = dateFormat( lang, { weekday: 'short' } );
		const weekdayLong = dateFormat( lang, { weekday: 'long' } );
		const popover = typeof pop.showPopover === 'function';
		const state = { view: null, focus: null, anchor: null, hover: null };
		const today = () => parse( conf.today ) || parse( new Date().toISOString().slice( 0, 10 ) );

		// The range in words.
		const rangeWords = ( from, to ) => {
			const a = parse( from );
			const b = parse( to );
			if ( a && b ) {
				const lo = a <= b ? a : b;
				const hi = a <= b ? b : a;
				if ( iso( lo ) === iso( hi ) ) {
					return short.format( lo );
				}
				return short.formatRange ? short.formatRange( lo, hi ) : short.format( lo ) + ' – ' + short.format( hi );
			}
			if ( a ) {
				return fill( words.from, [ short.format( a ) ] );
			}
			return b ? fill( words.to, [ short.format( b ) ] ) : words.any;
		};
		const say = ( message ) => {
			if ( said ) {
				said.textContent = message;
			}
		};
		// The button's words and the presets' pressed state: the preset whose dates are the range, else Custom.
		const sync = () => {
			if ( text ) {
				text.textContent = rangeWords( ends.from.value, ends.to.value );
			}
			let on = ends.from.value || ends.to.value ? 'custom' : '';
			( conf.presets || [] ).forEach( ( key ) => {
				const r = presetRange( key, conf.today, false );
				if ( on === 'custom' && r && r.from === ends.from.value && r.to === ends.to.value ) {
					on = key;
				}
			} );
			box.querySelectorAll( '[data-ra-fc-preset]' ).forEach( ( b ) => b.setAttribute( 'aria-pressed', String( b.getAttribute( 'data-ra-fc-preset' ) === on ) ) );
			if ( isOpen() && ! state.anchor ) {
				paint();
			}
		};

		// The two months: the grids drawn for the view, then painted for the range and the focus.
		const month = ( start, i ) => {
			const wrap = doc.createElement( 'div' );
			wrap.className = 'rooster-admin-fc__month';
			const head = doc.createElement( 'div' );
			head.className = 'rooster-admin-fc__title';
			head.id = pop.id + '-m' + i;
			head.textContent = title.format( start );
			const table = doc.createElement( 'table' );
			table.className = 'rooster-admin-fc__grid';
			table.setAttribute( 'role', 'grid' );
			table.setAttribute( 'aria-labelledby', head.id );
			const thead = table.createTHead().insertRow();
			for ( let k = 0; k < 7; k++ ) {
				const th = doc.createElement( 'th' );
				const name = day( 2023, 0, 1 + ( ( week + k ) % 7 ) ); // 1 January 2023 was a Sunday
				th.scope = 'col';
				th.setAttribute( 'abbr', weekdayLong.format( name ) );
				th.textContent = weekday.format( name );
				thead.appendChild( th );
			}
			const body = table.createTBody();
			const y = start.getUTCFullYear();
			const m = start.getUTCMonth();
			const lead = ( start.getUTCDay() - week + 7 ) % 7;
			const cells = Math.ceil( ( lead + length( y, m ) ) / 7 ) * 7;
			let row = null;
			for ( let c = 0; c < cells; c++ ) {
				if ( 0 === c % 7 ) {
					row = body.insertRow();
				}
				const td = row.insertCell();
				const n = c - lead + 1;
				if ( n >= 1 && n <= length( y, m ) ) {
					const d = day( y, m, n );
					const b = doc.createElement( 'button' );
					b.type = 'button';
					b.className = 'rooster-admin-fc__day';
					b.tabIndex = -1;
					b.setAttribute( 'data-ra-fc-day', iso( d ) );
					b.textContent = number.format( d );
					td.appendChild( b );
				}
			}
			wrap.appendChild( head );
			wrap.appendChild( table );
			return wrap;
		};
		const build = () => {
			grids.querySelectorAll( '.rooster-admin-fc__month' ).forEach( ( m ) => m.remove() );
			grids.appendChild( month( state.view, 0 ) );
			grids.appendChild( month( months( state.view, 1 ), 1 ) );
			paint();
		};
		const paint = () => {
			let lo = parse( ends.from.value ) || parse( ends.to.value );
			let hi = parse( ends.to.value ) || lo;
			if ( state.anchor ) {
				const other = state.hover || state.anchor;
				lo = state.anchor <= other ? state.anchor : other;
				hi = state.anchor <= other ? other : state.anchor;
			} else if ( lo && hi && hi < lo ) {
				[ lo, hi ] = [ hi, lo ];
			}
			const at = state.focus ? iso( state.focus ) : '';
			const now = iso( today() );
			grids.querySelectorAll( '[data-ra-fc-day]' ).forEach( ( b ) => {
				const key = b.getAttribute( 'data-ra-fc-day' );
				const d = parse( key );
				const start = !! lo && key === iso( lo );
				const end = !! hi && key === iso( hi );
				const inside = !! lo && !! hi && d >= lo && d <= hi;
				b.classList.toggle( 'is-start', start );
				b.classList.toggle( 'is-end', end );
				b.classList.toggle( 'is-in', inside && ! start && ! end );
				b.classList.toggle( 'is-preview', inside && !! state.anchor );
				b.parentNode.setAttribute( 'aria-selected', String( inside ) );
				b.tabIndex = key === at ? 0 : -1;
				if ( key === now ) {
					b.setAttribute( 'aria-current', 'date' );
				} else {
					b.removeAttribute( 'aria-current' );
				}
				const name = full.format( d );
				b.setAttribute( 'aria-label', start && ! end ? fill( words.first, [ name ] ) : end && ! start ? fill( words.last, [ name ] ) : name );
			} );
		};
		// The focus on a day: the view follows it (the day in the left month going back, in the right one going on).
		const focusOn = ( d, move ) => {
			const left = state.view;
			const right = months( left, 1 );
			let view = left;
			if ( d < left ) {
				view = first( d );
			} else if ( d >= months( right, 1 ) ) {
				view = first( months( d, -1 ) );
			}
			state.focus = d;
			if ( state.anchor ) {
				state.hover = d;
			}
			if ( iso( view ) !== iso( left ) ) {
				state.view = view;
				build();
			} else {
				paint();
			}
			const b = grids.querySelector( '[data-ra-fc-day="' + iso( d ) + '"]' );
			if ( b && false !== move ) {
				b.focus();
			}
		};

		// Open and close: the browser's popover where there is one (its top layer: no card clips it), placed under the
		// button and kept on the screen; else the box shown in place.
		const isOpen = () => ( popover ? pop.matches( ':popover-open' ) : ! pop.hidden );
		const place = () => {
			if ( ! popover || ! isOpen() ) {
				return;
			}
			const at = button.getBoundingClientRect();
			const width = pop.offsetWidth;
			const height = pop.offsetHeight;
			const roomX = doc.documentElement.clientWidth || win.innerWidth;
			const roomY = doc.documentElement.clientHeight || win.innerHeight;
			const left = Math.max( 8, Math.min( rtl ? at.right - width : at.left, roomX - width - 8 ) );
			const below = at.bottom + 4;
			const above = at.top - 4 - height;
			// Under the button; above it when there is no room under it; else as low as the window lets it be.
			const top = below + height <= roomY - 8 ? below : above >= 8 ? above : roomY - height - 8;
			pop.style.margin = '0';
			pop.style.inset = 'auto';
			pop.style.left = Math.round( left ) + 'px';
			pop.style.top = Math.round( Math.max( 8, top ) ) + 'px';
		};
		const outside = ( event ) => {
			if ( isOpen() && ! box.contains( event.target ) ) {
				close( false );
			}
		};
		const open = () => {
			const from = parse( ends.from.value );
			const to = parse( ends.to.value );
			state.anchor = null;
			state.hover = null;
			state.focus = from || to || today();
			state.view = first( state.focus );
			build();
			if ( popover ) {
				pop.showPopover();
			} else {
				pop.hidden = false;
				doc.addEventListener( 'pointerdown', outside, true );
			}
			pop.classList.add( 'is-open' );
			button.setAttribute( 'aria-expanded', 'true' );
			place();
			win.addEventListener( 'scroll', place, true );
			win.addEventListener( 'resize', place );
			focusOn( state.focus );
		};
		const shut = () => {
			pop.classList.remove( 'is-open' );
			button.setAttribute( 'aria-expanded', 'false' );
			state.anchor = null;
			state.hover = null;
			win.removeEventListener( 'scroll', place, true );
			win.removeEventListener( 'resize', place );
			doc.removeEventListener( 'pointerdown', outside, true );
		};
		function close( back ) {
			if ( popover ) {
				if ( pop.matches( ':popover-open' ) ) {
					pop.hidePopover();
				}
			} else {
				pop.hidden = true;
			}
			shut();
			if ( back ) {
				button.focus();
			}
		}

		// A day picked: the first is the start (said, the end previewed as the focus or the pointer moves), the second
		// the end (either order): the range written, `change` sent, the popover closed.
		const pick = ( d ) => {
			if ( ! state.anchor ) {
				state.anchor = d;
				state.hover = d;
				state.focus = d;
				paint();
				say( fill( words.start, [ short.format( d ) ] ) );
				return;
			}
			const lo = state.anchor <= d ? state.anchor : d;
			const hi = state.anchor <= d ? d : state.anchor;
			state.anchor = null;
			commit( ends, iso( lo ), iso( hi ) );
			sync();
			close( true );
		};

		// The control made: the button and the popover's parts shown, the fallback's box a dialog.
		box.classList.add( 'is-ready' );
		button.hidden = false;
		[ side, grids, clearer ].forEach( ( el ) => el && ( el.hidden = false ) );
		pop.setAttribute( 'role', 'dialog' );
		if ( popover ) {
			pop.setAttribute( 'popover', 'auto' );
			pop.addEventListener( 'toggle', ( event ) => {
				if ( 'closed' === event.newState ) {
					shut(); // a click elsewhere (the browser's light dismiss)
				}
			} );
		} else {
			pop.hidden = true;
		}
		sync();

		// The button toggles. The browser closes an open popover as the pointer goes down on the button (light
		// dismiss): a click there then leaves it closed, as a toggle would.
		let wasOpen = false;
		button.addEventListener( 'pointerdown', () => ( wasOpen = isOpen() ) );
		button.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			const was = wasOpen && event.detail > 0; // a key's click has no pointer before it
			wasOpen = false;
			if ( isOpen() || was ) {
				close( false );
				return;
			}
			open();
		} );
		pop.addEventListener( 'click', ( event ) => {
			const t = event.target.closest ? event.target : event.target.parentNode;
			const d = t.closest( '[data-ra-fc-day]' );
			if ( d ) {
				pick( parse( d.getAttribute( 'data-ra-fc-day' ) ) );
				return;
			}
			const nav = t.closest( '[data-ra-fc-nav]' );
			if ( nav ) {
				const dir = parseInt( nav.getAttribute( 'data-ra-fc-nav' ), 10 ) || 0;
				state.view = months( state.view, dir );
				state.focus = months( state.focus || state.view, dir );
				build();
				return;
			}
			const preset = t.closest( '[data-ra-fc-preset]' );
			if ( preset ) {
				const key = preset.getAttribute( 'data-ra-fc-preset' );
				const r = presetRange( key, conf.today, false );
				if ( r ) {
					commit( ends, r.from, r.to );
					sync();
					close( true );
				} else {
					state.anchor = null; // Custom: the grid, from the range's start or today
					focusOn( parse( ends.from.value ) || today() );
					say( words.begin );
				}
				return;
			}
			if ( t.closest( '[data-ra-fc-clear]' ) ) {
				commit( ends, '', '' );
				sync();
				close( true );
			}
		} );
		pop.addEventListener( 'pointerover', ( event ) => {
			const d = state.anchor && event.target.closest && event.target.closest( '[data-ra-fc-day]' );
			if ( d ) {
				state.hover = parse( d.getAttribute( 'data-ra-fc-day' ) );
				paint();
			}
		} );
		pop.addEventListener( 'keydown', ( event ) => {
			if ( 'Escape' === event.key ) {
				event.preventDefault();
				event.stopPropagation();
				close( true );
				return;
			}
			const b = event.target.closest && event.target.closest( '[data-ra-fc-day]' );
			if ( ! b ) {
				return;
			}
			const d = parse( b.getAttribute( 'data-ra-fc-day' ) );
			const back = ( d.getUTCDay() - week + 7 ) % 7;
			const to = {
				ArrowLeft: () => plus( d, rtl ? 1 : -1 ),
				ArrowRight: () => plus( d, rtl ? -1 : 1 ),
				ArrowUp: () => plus( d, -7 ),
				ArrowDown: () => plus( d, 7 ),
				Home: () => plus( d, -back ),
				End: () => plus( d, 6 - back ),
				PageUp: () => months( d, event.shiftKey ? -12 : -1 ),
				PageDown: () => months( d, event.shiftKey ? 12 : 1 ),
			}[ event.key ];
			if ( to ) {
				event.preventDefault();
				focusOn( to() );
			}
		} );
		// Focus gone elsewhere (Tab out of the popover) closes it.
		pop.addEventListener( 'focusout', ( event ) => {
			const next = event.relatedTarget;
			if ( next && isOpen() && ! pop.contains( next ) && next !== button ) {
				close( false );
			}
		} );
		// The two dates moved by something else (typed at the popover's foot, a chip removed, Clear filters).
		box.addEventListener( 'change', ( event ) => event.target !== button && ( event.target === ends.from || event.target === ends.to ) && sync() );
		box.addEventListener( 'input', ( event ) => ( event.target === ends.from || event.target === ends.to ) && sync() );

		return { kind: 'calendar', box, open, close, sync };
	}

	/**
	 * The presets: a segmented choice of Any and the recency presets, shown in place of the two date fields (which
	 * stand in without the script). A preset sets `from` that many days before the site's today and `to` empty; Any
	 * clears both.
	 *
	 * @param {Element} box The control (`[data-ra-fc="presets"]`).
	 * @return {Object|null} {kind, box, sync()}.
	 */
	function presets( box ) {
		const conf = Object.assign( { today: '', presets: [] }, json( box, 'data-ra-fc-conf' ) );
		const ends = endsOf( box );
		const choice = box.querySelector( '[data-ra-fc-choice]' );
		const fallback = box.querySelector( '[data-ra-fc-fallback]' );
		if ( ! ends.from || ! ends.to || ! choice ) {
			return null;
		}
		const sync = () => {
			let on = ends.from.value || ends.to.value ? null : '';
			( conf.presets || [] ).forEach( ( key ) => {
				const r = presetRange( key, conf.today, true );
				if ( r && r.from === ends.from.value && r.to === ends.to.value ) {
					on = key;
				}
			} );
			choice.querySelectorAll( 'input[type="radio"]' ).forEach( ( r ) => ( r.checked = null !== on && r.value === on ) );
		};
		choice.hidden = false;
		if ( fallback ) {
			fallback.hidden = true;
		}
		box.classList.add( 'is-ready' );
		sync();
		box.addEventListener( 'change', ( event ) => {
			const t = event.target;
			if ( t === ends.from || t === ends.to ) {
				sync();
			} else if ( 'radio' === t.type && t.checked && choice.contains( t ) ) {
				const r = '' === t.value ? { from: '', to: '' } : presetRange( t.value, conf.today, true );
				if ( r ) {
					commit( ends, r.from, r.to );
				}
			}
		} );
		return { kind: 'presets', box, sync };
	}

	/**
	 * The slider: two thumbs (role slider) on a track between the two number fields, bound to them. The thumbs and the
	 * fields move each other; the thumbs never cross; a thumb at its end leaves that end open (the field empty); the
	 * arrow keys move by a step, Page Up and Down by ten, Home and End to the end it may reach; the pointer drags on the
	 * track. `change` fires on release (a key's, the pointer's), not on every move: a remote table asks once.
	 *
	 * @param {Element} box The control (`[data-ra-fc="slider"]`).
	 * @return {Object|null} {kind, box, sync(), set( end, value )}.
	 */
	function slider( box ) {
		const conf = Object.assign( { min: 0, max: 100, step: 1, unit: '' }, json( box, 'data-ra-fc-conf' ) );
		const ends = endsOf( box );
		const track = box.querySelector( '[data-ra-fc-track]' );
		const bar = box.querySelector( '[data-ra-fc-fill]' );
		const thumbs = { from: box.querySelector( '[data-ra-fc-thumb="from"]' ), to: box.querySelector( '[data-ra-fc-thumb="to"]' ) };
		const min = Number( conf.min );
		const max = Number( conf.max );
		const step = Number( conf.step ) > 0 ? Number( conf.step ) : 1;
		if ( ! ends.from || ! ends.to || ! track || ! thumbs.from || ! thumbs.to || ! ( max > min ) ) {
			return null;
		}
		const places = ( String( step ).split( '.' )[ 1 ] || '' ).length;
		const rtl = isRtl( box );
		let nf = null;
		try {
			nf = new Intl.NumberFormat( langOf( box ), { maximumFractionDigits: places } );
		} catch ( e ) {
			nf = new Intl.NumberFormat( undefined, { maximumFractionDigits: places } );
		}
		const clamp = ( v, lo, hi ) => Math.min( hi, Math.max( lo, v ) );
		const snap = ( v ) => Number( clamp( Math.round( ( v - min ) / step ) * step + min, min, max ).toFixed( places ) );
		const read = ( end ) => {
			const raw = String( ends[ end ].value ).trim();
			const n = '' === raw ? NaN : Number( raw );
			return Number.isNaN( n ) ? ( 'from' === end ? min : max ) : clamp( n, min, max );
		};
		const at = { from: min, to: max };
		let kept = { from: ends.from.value, to: ends.to.value }; // the ends at the last `change`
		const pct = ( v ) => ( ( v - min ) / ( max - min ) ) * 100;
		const draw = () => {
			[ 'from', 'to' ].forEach( ( end ) => {
				const t = thumbs[ end ];
				t.style.insetInlineStart = pct( at[ end ] ) + '%';
				t.setAttribute( 'aria-valuemin', String( 'from' === end ? min : at.from ) );
				t.setAttribute( 'aria-valuemax', String( 'from' === end ? at.to : max ) );
				t.setAttribute( 'aria-valuenow', String( at[ end ] ) );
				t.setAttribute( 'aria-valuetext', ( nf.format( at[ end ] ) + ' ' + ( conf.unit || '' ) ).trim() );
			} );
			if ( bar ) {
				bar.style.insetInlineStart = pct( at.from ) + '%';
				bar.style.insetInlineEnd = 100 - pct( at.to ) + '%';
			}
		};
		// The fields read: a thumb never crosses the other (a start typed past the end draws both at the end).
		const sync = () => {
			at.from = read( 'from' );
			at.to = Math.max( at.from, read( 'to' ) );
			draw();
		};
		// A thumb moved: its field follows, empty at the track's end (that end open).
		const set = ( end, value ) => {
			const v = clamp( snap( value ), 'from' === end ? min : at.from, 'from' === end ? at.to : max );
			const field = ( 'from' === end ? v <= min : v >= max ) ? '' : String( v );
			if ( v === at[ end ] && field === ends[ end ].value ) {
				return false;
			}
			at[ end ] = v;
			ends[ end ].value = field;
			draw();
			return true;
		};
		const release = () => {
			const moved = [ 'from', 'to' ].filter( ( end ) => ends[ end ].value !== kept[ end ] );
			kept = { from: ends.from.value, to: ends.to.value };
			if ( moved.length ) {
				changed( ends[ moved[ 0 ] ] );
			}
		};

		track.hidden = false;
		box.classList.add( 'is-ready' );
		if ( ! ends.from.placeholder ) {
			ends.from.placeholder = String( min );
		}
		if ( ! ends.to.placeholder ) {
			ends.to.placeholder = String( max );
		}
		sync();

		[ 'from', 'to' ].forEach( ( end ) => {
			const t = thumbs[ end ];
			t.addEventListener( 'keydown', ( event ) => {
				const big = step * 10;
				const by = {
					ArrowRight: rtl ? -step : step,
					ArrowUp: step,
					ArrowLeft: rtl ? step : -step,
					ArrowDown: -step,
					PageUp: big,
					PageDown: -big,
				}[ event.key ];
				let v = null;
				if ( undefined !== by ) {
					v = at[ end ] + by;
				} else if ( 'Home' === event.key ) {
					v = 'from' === end ? min : at.from;
				} else if ( 'End' === event.key ) {
					v = 'from' === end ? at.to : max;
				}
				if ( null !== v ) {
					event.preventDefault();
					set( end, v );
				}
			} );
			t.addEventListener( 'keyup', release );
			t.addEventListener( 'blur', release );
		} );
		// The pointer: the nearer thumb comes to it and follows it while the button is down.
		let held = null;
		const valueAt = ( x ) => {
			const r = track.getBoundingClientRect();
			const f = r.width > 0 ? clamp( ( x - r.left ) / r.width, 0, 1 ) : 0;
			return min + ( rtl ? 1 - f : f ) * ( max - min );
		};
		track.addEventListener( 'pointerdown', ( event ) => {
			if ( event.button ) {
				return;
			}
			const v = valueAt( event.clientX );
			const own = event.target.closest && event.target.closest( '[data-ra-fc-thumb]' );
			held = own ? own.getAttribute( 'data-ra-fc-thumb' ) : v <= at.from ? 'from' : v >= at.to ? 'to' : Math.abs( v - at.from ) <= Math.abs( v - at.to ) ? 'from' : 'to';
			if ( track.setPointerCapture && undefined !== event.pointerId ) {
				try {
					track.setPointerCapture( event.pointerId );
				} catch ( e ) {}
			}
			event.preventDefault();
			thumbs[ held ].focus();
			set( held, v );
		} );
		track.addEventListener( 'pointermove', ( event ) => {
			if ( ! held ) {
				return;
			}
			const v = valueAt( event.clientX );
			if ( at.from === at.to ) {
				held = v > at.to ? 'to' : v < at.from ? 'from' : held; // two thumbs on one place: the one the pointer pulls
			}
			set( held, v );
		} );
		const letGo = () => {
			if ( held ) {
				held = null;
				release();
			}
		};
		track.addEventListener( 'pointerup', letGo );
		track.addEventListener( 'pointercancel', letGo );
		// The fields typed (the thumbs follow as the digits come), or moved by something else (a chip, Clear filters).
		box.addEventListener( 'input', ( event ) => ( event.target === ends.from || event.target === ends.to ) && sync() );
		box.addEventListener( 'change', ( event ) => {
			if ( event.target === ends.from || event.target === ends.to ) {
				kept = { from: ends.from.value, to: ends.to.value };
				sync();
			}
		} );
		return { kind: 'slider', box, sync, set };
	}

	/**
	 * The buckets: a segmented choice (or a select past four) of Any and the buckets, posted as `<name>[bucket]` without
	 * the script; with it a bucket writes its ends into the two hidden inputs the glue reads (`N+` leaves `to` open). A
	 * bucket in the address (a GET form's) is rewritten as the two ends it stands for, so the next view and a reload
	 * agree.
	 *
	 * @param {Element} box The control (`[data-ra-fc="buckets"]`).
	 * @return {Object|null} {kind, box, sync()}.
	 */
	function buckets( box ) {
		const doc = box.ownerDocument;
		const win = doc.defaultView || root;
		const conf = Object.assign( { buckets: {} }, json( box, 'data-ra-fc-conf' ) );
		const ends = endsOf( box );
		const choices = Array.from( box.querySelectorAll( 'input[type="radio"], select' ) );
		if ( ! ends.from || ! ends.to || ! choices.length ) {
			return null;
		}
		const list = conf.buckets || {};
		const sync = () => {
			let on = ends.from.value || ends.to.value ? null : '';
			Object.keys( list ).forEach( ( key ) => {
				if ( list[ key ][ 0 ] === ends.from.value && ( list[ key ][ 1 ] || '' ) === ends.to.value ) {
					on = key;
				}
			} );
			choices.forEach( ( el ) => {
				if ( 'radio' === el.type ) {
					el.checked = null !== on && el.value === on;
				} else if ( null !== on && el.value !== on ) {
					el.value = on;
					changed( el ); // the combobox shows it
				}
			} );
		};
		box.classList.add( 'is-ready' );
		sync();
		box.addEventListener( 'change', ( event ) => {
			const t = event.target;
			if ( t === ends.from || t === ends.to ) {
				sync();
				return;
			}
			if ( choices.indexOf( t ) < 0 || ( 'radio' === t.type && ! t.checked ) ) {
				return;
			}
			const r = '' === t.value ? [ '', '' ] : list[ t.value ];
			if ( r ) {
				commit( ends, String( r[ 0 ] ), String( r[ 1 ] || '' ) );
			}
		} );
		// The GET form's bucket in the address, rewritten as its two ends.
		const name = choices[ 0 ].getAttribute( 'name' ) || '';
		if ( /\[bucket\]$/.test( name ) && win.history && win.history.replaceState && win.location ) {
			const url = new URL( win.location.href );
			if ( url.searchParams.has( name ) ) {
				const base = name.slice( 0, -'[bucket]'.length );
				url.searchParams.delete( name );
				[ 'from', 'to' ].forEach( ( end ) => {
					url.searchParams.delete( base + '[' + end + ']' );
					if ( ends[ end ].value ) {
						url.searchParams.set( base + '[' + end + ']', ends[ end ].value );
					}
				} );
				win.history.replaceState( win.history.state, '', url.toString() );
			}
		}
		return { kind: 'buckets', box, sync };
	}

	const kinds = { calendar, presets, slider, buckets };
	const bound = new WeakMap();

	/**
	 * Wires the controls in a scope (the document by default) once each; a control inside `[data-ra-fc-static]` stays
	 * the server's GET form.
	 *
	 * @param {Document|Element} scope Where to look.
	 * @return {Array<Object>} The handles of the controls wired now.
	 */
	function enhance( scope ) {
		const at = scope && scope.querySelectorAll ? scope : root.document;
		const out = [];
		if ( ! at ) {
			return out;
		}
		at.querySelectorAll( '[data-ra-fc]' ).forEach( ( box ) => {
			if ( bound.has( box ) || box.closest( '[data-ra-fc-static]' ) ) {
				return;
			}
			const make = kinds[ box.getAttribute( 'data-ra-fc' ) ];
			const handle = make ? make( box ) : null;
			if ( handle ) {
				bound.set( box, handle );
				out.push( handle );
			}
		} );
		return out;
	}

	return { enhance, presetRange, parse, iso, handle: ( box ) => bound.get( box ) || null };
} );
