/**
 * The kit's local table (0.48.0, the owner: "the KT tables refresh almost instantly"): KTUI's local provider for every
 * product's tables. A table whose whole list is on the page carries all its rows in a `<template data-ra-rows>`, each
 * with its filter values (`data-ra-f`: JSON, filter key => the option values the row answers to), its search text
 * (`data-ra-text`, or a product's own `data-rl-text`) and its sort values (`data-ra-s`: JSON, column key => the value
 * the column orders by); a filter, a search, a sort or a page that changes is answered from them with no request.
 * The matching is the server's own (the product prints the values its query filters on), so the first paint and
 * every local answer agree.
 *
 * 0.49.0 (the owner: "a library to include our filtering, sorting and paging and the result counting needs"): the
 * whole engine, for the products' data tables and tree tables alike: filtering (matches(), select()), sorting
 * (compare(), order()), paging (page(), around()), counting (view(), fill()), the kit's pager (pager(), the markup of
 * Ui::pager()) and the table's state in the address (address(): the filters, the search, orderby, order, paged).
 * A product's engine keeps its rows, its summary's words and its events. Pure functions exported for the unit tests
 * (tests/js/table.test.mjs).
 *
 * 0.64.0 (CONTRACT §8.2, the declared filters): admits() answers a row for every kind a table declares (values,
 * ranges on one field or on an interval, text, boolean); a row's detail rows go with it.
 *
 * 0.62.0 (CONTRACT §8.2, Rooster One's tables pilot): the search can match every word in any order (`words`); found()
 * is exported (the matching rows with their values: a local table's totals); enhance() wires a table printed with
 * `local` when assets/table-local.js is loaded (local(), the glue around the engine).
 *
 * 0.61.0 (CONTRACT §8.5, UI-Final-Review FR17): the page's tables, once the document is read (enhance()): a scroll
 * region that overflows takes the keyboard's focus, is named by its table's caption and shows the scroll cue while more
 * columns sit at its end; a Columns chooser (Guidance::columns()) shows and hides its table's columns and saves the
 * person's choice (the `tables` preference, through the chrome's route).
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	// One object, two names: the admin's, and the front end's neutral one (0.51.0, table-engine.php).
	root.roosterAdminTable = api;
	root.roosterTable = api;
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	const doc = root && root.document;
	if ( doc && ! root.roosterAdminTableEnhanced ) {
		root.roosterAdminTableEnhanced = true;
		// Select all (0.65.4, chrome.js's until then: wired once at load, a table drawn later had a dead one): delegated,
		// so a table inserted later and a table off the chrome have it too. It ticks the rows' own boxes (td.is-check, not
		// a box a cell holds) of the rows shown (not one a filter hides); a row's box marks its row. In the capture phase,
		// so the boxes are ticked before a local table's glue counts them.
		doc.addEventListener(
			'change',
			( event ) => {
				const el = event.target;
				const all = el && el.closest && el.closest( '[data-ra-select-all]' );
				const table = all && all.closest( 'table' );
				if ( table ) {
					table.querySelectorAll( 'tbody > tr:not([hidden]) > td.is-check input[type="checkbox"]' ).forEach( ( box ) => {
						box.checked = all.checked;
						box.closest( 'tr' ).classList.toggle( 'is-selected', all.checked );
					} );
					return;
				}
				const box = el && el.closest && el.closest( 'tbody td.is-check input[type="checkbox"]' );
				if ( box ) {
					box.closest( 'tr' ).classList.toggle( 'is-selected', box.checked );
				}
			},
			true
		);
		// A row's details (0.64.0): its Details button shows or hides the full-width row under it (aria-expanded).
		doc.addEventListener( 'click', ( event ) => {
			const button = event.target && event.target.closest ? event.target.closest( '[data-ra-detail]' ) : null;
			const panel = button && doc.getElementById( button.getAttribute( 'aria-controls' ) || '' );
			if ( panel ) {
				const open = 'true' !== button.getAttribute( 'aria-expanded' );
				button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				panel.hidden = ! open;
			}
		} );
		// A thumbnail's preview (0.62.1): a click on [data-ra-preview] shows the larger image in a dialog (Escape, the
		// close button or a click beside the image closes it; the focus goes back to the thumbnail).
		doc.addEventListener( 'click', ( event ) => {
			const opener = event.target && event.target.closest ? event.target.closest( '[data-ra-preview]' ) : null;
			if ( opener ) {
				event.preventDefault();
				api.preview( opener );
			}
		} );
		// A table's thumbnail that fails to load (0.62.1) shows its box's placeholder, never the browser's broken image:
		// its error does not bubble, so the page listens in the capture phase (rows drawn later included).
		doc.addEventListener(
			'error',
			( event ) => {
				const img = event.target;
				if ( img && img.classList && img.classList.contains( 'rooster-admin-table__img' ) ) {
					img.classList.add( 'is-failed' );
				}
			},
			true
		);
		if ( 'loading' === doc.readyState ) {
			doc.addEventListener( 'DOMContentLoaded', () => api.enhance( doc ) );
		} else {
			api.enhance( doc );
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const rowsCache = new WeakMap();
	const collator =
		typeof Intl !== 'undefined' && Intl.Collator
			? new Intl.Collator( undefined, { sensitivity: 'base' } )
			: null;

	// A database search's folding (utf8mb4_unicode_520_ci LIKE): lower case, the marks stripped after NFD, the final
	// sigma as sigma; never ß → ss.
	function fold( text ) {
		let s = String( text || '' ).toLowerCase();
		if ( s.normalize ) {
			s = s.normalize( 'NFD' ).replace( /\p{M}+/gu, '' );
		}
		return s.replace( /ς/g, 'σ' );
	}

	// A typed term as the server reads it: white space runs as one space, trimmed, folded.
	function term( value ) {
		return fold(
			String( value || '' )
				.replace( /\s+/g, ' ' )
				.trim()
		);
	}

	// A JSON data attribute as an object ({} when it is missing or broken).
	function json( el, name ) {
		try {
			const values = JSON.parse( el.getAttribute( name ) || '{}' );
			return values && typeof values === 'object' ? values : {};
		} catch ( e ) {
			return {};
		}
	}

	// A row's filter values: key => the list of option values it answers to.
	function valuesOf( el ) {
		return json( el, 'data-ra-f' );
	}

	// Whether a row answers to every filter: a filter that is '' or unset is "any"; a list asks for any of its values.
	function matches( values, filters ) {
		return Object.keys( filters || {} ).every( ( key ) => {
			const want = filters[ key ];
			if ( want === '' || want === null || want === undefined ) {
				return true;
			}
			const asked = ( Array.isArray( want ) ? want : [ want ] ).map( String );
			if ( ! asked.length ) {
				return true;
			}
			const has = ( Array.isArray( values[ key ] ) ? values[ key ] : [] ).map( String );
			return asked.some( ( value ) => has.indexOf( value ) > -1 );
		} );
	}

	// A row's value for a field (0.64.0): its sort value (data-ra-s), else its first filter value (data-ra-f).
	function fieldOf( row, key ) {
		const sorted = row.sort && row.sort[ key ];
		if ( sorted !== undefined && sorted !== null && sorted !== '' ) {
			return sorted;
		}
		const values = row.values && row.values[ key ];
		return Array.isArray( values ) ? values[ 0 ] : values;
	}

	// Two ends of a range (0.64.0): numbers by size; dates (ISO text) by the shorter's length, so a day takes in its times
	// (an end "2026-11-30" holds "2026-11-30 13:00"); else the text's order.
	function compareEnds( a, b ) {
		const date = ( v ) => /^\d{4}-\d{2}/.test( String( v ) );
		if ( date( a ) && date( b ) ) {
			const n = Math.min( String( a ).length, String( b ).length );
			const x = String( a ).slice( 0, n );
			const y = String( b ).slice( 0, n );
			if ( x < y ) {
				return -1;
			}
			return x > y ? 1 : 0;
		}
		if ( isFinite( Number( a ) ) && isFinite( Number( b ) ) && String( a ).trim() !== '' && String( b ).trim() !== '' ) {
			return Number( a ) - Number( b );
		}
		if ( String( a ) < String( b ) ) {
			return -1;
		}
		return String( a ) > String( b ) ? 1 : 0;
	}

	// Whether a row lies in a range (0.64.0, a declared `range` filter: {from, to}, either end open, the ends inclusive):
	// on one field, or on two read as an interval (`fields`) that `overlaps` the range (the default: an open end of the
	// row's reaches forever) or lies `within` it. A row without the value is outside every range that is set.
	function inRange( row, key, want, spec ) {
		const none = ( v ) => v === undefined || v === null || v === '';
		const from = none( want.from ) ? null : want.from;
		const to = none( want.to ) ? null : want.to;
		if ( from === null && to === null ) {
			return true;
		}
		const fields = spec && Array.isArray( spec.fields ) && 2 === spec.fields.length ? spec.fields : null;
		if ( ! fields ) {
			const v = fieldOf( row, ( spec && spec.field ) || key );
			return ! none( v ) && ( from === null || compareEnds( v, from ) >= 0 ) && ( to === null || compareEnds( v, to ) <= 0 );
		}
		const a = fieldOf( row, fields[ 0 ] );
		const b = fieldOf( row, fields[ 1 ] );
		if ( none( a ) && none( b ) ) {
			return false;
		}
		if ( spec.match === 'within' ) {
			return ( from === null || ( ! none( a ) && compareEnds( a, from ) >= 0 ) ) && ( to === null || ( ! none( b ) && compareEnds( b, to ) <= 0 ) );
		}
		return ( to === null || none( a ) || compareEnds( a, to ) <= 0 ) && ( from === null || none( b ) || compareEnds( b, from ) >= 0 );
	}

	/**
	 * Whether a row answers every filter (0.64.0, the declared filters' kinds): a values filter as matches() (a boolean is
	 * one: '1' or '0' among the row's values); a range ({from, to}) by inRange(); a text filter (its `kind` text) by the
	 * folded term in the field's value.
	 *
	 * @param {Object} row     A template row as rowsOf() reads it ({values, sort}).
	 * @param {Object} filters key => '' (any), a value, a list, or {from, to}.
	 * @param {Object} specs   key => {kind, field, fields, match}: the declarations (none: values and ranges as given).
	 * @return {boolean} Whether it answers.
	 */
	function admits( row, filters, specs ) {
		const sp = specs || {};
		return Object.keys( filters || {} ).every( ( key ) => {
			const want = filters[ key ];
			if ( want && typeof want === 'object' && ! Array.isArray( want ) ) {
				return inRange( row, key, want, sp[ key ] );
			}
			if ( sp[ key ] && 'text' === sp[ key ].kind ) {
				const needle = term( want );
				return ! needle || fold( fieldOf( row, sp[ key ].field || key ) ).indexOf( needle ) > -1;
			}
			const one = {};
			one[ key ] = want;
			return matches( row.values, one );
		} );
	}

	// Two values of a column: numbers by size, dates (ISO text) in their text's order, text through the collator as
	// the database's utf8mb4_unicode_520_ci orders it (case and marks aside; digits as characters, so "item 10" before
	// "Item 2", 0.50.1: the browser's order must be the server's).
	function compare( a, b, type ) {
		if ( type === 'number' ) {
			return Number( a ) - Number( b );
		}
		if ( type === 'date' ) {
			if ( a < b ) {
				return -1;
			}
			return a > b ? 1 : 0;
		}
		return collator ? collator.compare( String( a ), String( b ) ) : String( a ).localeCompare( String( b ) );
	}

	// Items in a column's order (stable): valueOf( item ) gives the value; an item without one ('' or null) goes last
	// whichever the direction. Equal values: by tieOf( item ) when given (0.50.0: the row's id, as the server's ORDER BY
	// breaks ties), in the order's direction (tie 'dir') or always ascending (tie 'asc'); else in the items' order.
	function order( items, valueOf, dir, type, tieOf, tie ) {
		const sign = dir === 'desc' ? -1 : 1;
		const none = ( v ) => v === null || v === undefined || v === '';
		const tieSign = tie === 'dir' ? sign : 1;
		return items
			.map( ( item, i ) => [ item, valueOf( item ), i, tieOf ? Number( tieOf( item ) ) : 0 ] )
			.sort( ( x, y ) => {
				let by = 0;
				if ( none( x[ 1 ] ) || none( y[ 1 ] ) ) {
					if ( ! ( none( x[ 1 ] ) && none( y[ 1 ] ) ) ) {
						return none( x[ 1 ] ) ? 1 : -1;
					}
				} else {
					by = sign * compare( x[ 1 ], y[ 1 ], type );
				}
				return by || ( tieOf ? tieSign * ( x[ 3 ] - y[ 3 ] ) : 0 ) || x[ 2 ] - y[ 2 ];
			} )
			.map( ( x ) => x[ 0 ] );
	}

	// Page `paged` of `total` items, `size` a page: the page clamped to 1…pages, the slice (start, end) and the
	// 1-based numbers shown (first, last; 0 and 0 for none).
	function page( total, paged, size ) {
		const per = Math.max( 1, parseInt( size, 10 ) || 1 );
		const pages = Math.max( 1, Math.ceil( total / per ) );
		const n = Math.min( Math.max( 1, parseInt( paged, 10 ) || 1 ), pages );
		const start = ( n - 1 ) * per;
		const end = Math.min( total, start + per );
		return { page: n, pages, start, end, first: total ? start + 1 : 0, last: end, total };
	}

	// The page numbers a pager shows (Ui::pager()'s window): the first, the ones beside this one, the last.
	function around( n, pages ) {
		return [ 1, n - 1, n, n + 1, pages ]
			.filter( ( p, i, all ) => p >= 1 && p <= pages && all.indexOf( p ) === i )
			.sort( ( a, b ) => a - b );
	}

	// A translated text's placeholders filled (WordPress's %s and %1$s).
	function fill( template, values ) {
		let next = 0;
		return String( template || '' ).replace( /%(?:(\d+)\$)?[sd]/g, ( all, n ) => {
			const value = n ? values[ Number( n ) - 1 ] : values[ next++ ];
			return value === undefined ? all : String( value );
		} );
	}

	function esc( text ) {
		return String( text ).replace(
			/[&<>"']/g,
			( c ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' } )[ c ]
		);
	}

	/**
	 * The kit's pager for page n of pages, as Ui::pager() prints it ('' for one page): previous, the pages (each named,
	 * the current one aria-current), the gaps, next; each link's address from opts.url( page ) and its page in
	 * data-ra-page, so a product's engine answers the click with no request.
	 *
	 * @param {number} n    The page shown.
	 * @param {number} pages Pages.
	 * @param {Object} opts {url( page ), label, prev, next, page ("Page %s"), chevron (the product's escaped icon
	 *                      markup), num( n ) (the number as the screen writes it), classes (0.51.0: {nav, list, link,
	 *                      gap, current, prev, next}, the kit's by default; a front-end table names its own)}.
	 * @return {string} Escaped markup.
	 */
	function pager( n, pages, opts ) {
		const o = opts || {};
		const num = o.num || String;
		if ( pages <= 1 ) {
			return '';
		}
		const c = Object.assign(
			{
				nav: 'rooster-admin-pager',
				list: 'rooster-admin-pager__list',
				link: 'rooster-admin-pager__link',
				gap: 'rooster-admin-pager__gap',
				current: 'is-current',
				prev: 'is-prev',
				next: 'is-next',
			},
			o.classes || {}
		);
		const link = ( p, inner, cls, name, current ) =>
			'<li><a class="' +
			esc( c.link ) +
			( current ? ' ' + esc( c.current ) : '' ) +
			( cls ? ' ' + esc( cls ) : '' ) +
			'" href="' +
			esc( o.url ? o.url( p ) : '#' ) +
			'" data-ra-page="' +
			p +
			'"' +
			( name ? ' aria-label="' + esc( name ) + '"' : '' ) +
			( current ? ' aria-current="page"' : '' ) +
			'>' +
			inner +
			'</a></li>';
		const sr = ( text ) => '<span class="screen-reader-text">' + esc( text || '' ) + '</span>';
		let html =
			'<nav class="' +
			esc( c.nav ) +
			'" aria-label="' +
			esc( o.label || '' ) +
			'"><ul class="' +
			esc( c.list ) +
			'">';
		if ( n > 1 ) {
			html += link( n - 1, ( o.chevron || '' ) + sr( o.prev ), c.prev );
		}
		let last = 0;
		around( n, pages ).forEach( ( p ) => {
			if ( p - last > 1 ) {
				html += '<li class="' + esc( c.gap ) + '" aria-hidden="true">…</li>';
			}
			html += link( p, esc( num( p ) ), '', fill( o.page || '', [ num( p ) ] ), p === n );
			last = p;
		} );
		if ( n < pages ) {
			html += link( n + 1, sr( o.next ) + ( o.chevron || '' ), c.next );
		}
		return html + '</ul></nav>';
	}

	// An address with a table's state: each key set to its value, removed when the value is '', null, false or
	// undefined (the default: the first page, no search, the table's own order).
	function address( href, state ) {
		const url = new URL( href );
		Object.keys( state || {} ).forEach( ( key ) => {
			const value = state[ key ];
			if ( value === '' || value === null || value === undefined || value === false ) {
				url.searchParams.delete( key );
			} else {
				url.searchParams.set( key, String( value ) );
			}
		} );
		return url.toString();
	}

	// A template row as the engine reads it: its values, folded text and sort values.
	function entry( tr ) {
		return {
			tr,
			values: valuesOf( tr ),
			text: fold( tr.getAttribute( 'data-ra-text' ) || tr.getAttribute( 'data-rl-text' ) || '' ),
			sort: json( tr, 'data-ra-s' ),
			more: [], // 0.64.0: its detail rows, which go where it goes
		};
	}

	// The template's rows, read once per template (the data in memory, as KTUI's local provider keeps it).
	function rowsOf( template ) {
		let rows = rowsCache.get( template );
		if ( ! rows ) {
			const content = template.content || template;
			rows = [];
			Array.prototype.forEach.call( content.querySelectorAll( 'tr' ), ( tr ) => {
				if ( tr.querySelector && tr.querySelector( ':scope > .rooster-admin-table__empty' ) ) {
					return; // the empty state's row (0.64.2: a form grid reads the page's own rows) is no row
				}
				if ( rows.length && tr.classList && tr.classList.contains( 'rooster-admin-table__detail' ) ) {
					rows[ rows.length - 1 ].more.push( tr ); // a detail row (0.64.0) is its row's, never a row of its own
				} else {
					rows.push( entry( tr ) );
				}
			} );
			rowsCache.set( template, rows );
		}
		return rows;
	}

	// The template's rows that answer the filters and contain the term (in the template's order). words (0.62.0): each
	// word of the term, in any order, instead of the phrase. specs (0.64.0): the declared filters' kinds (admits()).
	function found( template, filters, typed, words, specs ) {
		const needle = term( typed );
		const parts = words && needle ? needle.split( ' ' ) : [ needle ];
		return rowsOf( template ).filter(
			( row ) => admits( row, filters, specs ) && ( ! needle || parts.every( ( part ) => row.text.indexOf( part ) > -1 ) )
		);
	}

	// A row's fresh clones for the tbody: the row, then its detail rows (0.64.0).
	const clones = ( row ) => [ row.tr.cloneNode( true ) ].concat( row.more.map( ( tr ) => tr.cloneNode( true ) ) );

	// The rows that answer the filters and contain the term (each word of it, with words), as fresh clones for the tbody.
	function select( template, filters, typed, words, specs ) {
		return found( template, filters, typed, words, specs ).reduce( ( out, row ) => out.concat( clones( row ) ), [] );
	}

	// How many rows of the template answer the filters (a view's count, a total).
	function count( template, filters, specs ) {
		return rowsOf( template ).filter( ( row ) => admits( row, filters, specs ) ).length;
	}

	/**
	 * A table's view of its template: the rows that answer the filters and contain the term, in a column's order
	 * (sort: {key, dir, type, tie}: tie 'dir' or 'asc' breaks equal values by the row's `_id` sort value, as the
	 * server's ORDER BY does; none: the template's order, the server's), one page of them (size 0: every row).
	 *
	 * @param {Element} template The rows (`<template data-ra-rows>`).
	 * @param {Object}  state    {filters, typed, words (0.62.0: every word of the term, in any order), specs (0.64.0: the
	 *                           declared filters' kinds), sort, paged, size}.
	 * @return {{rows: Element[], page: Object}} The page's rows (fresh clones) and page() of the matches.
	 */
	function view( template, state ) {
		const s = state || {};
		let rows = found( template, s.filters, s.typed, s.words, s.specs );
		if ( s.sort && s.sort.key ) {
			const tie = s.sort.tie === 'dir' || s.sort.tie === 'asc' ? s.sort.tie : '';
			rows = order(
				rows,
				( row ) => row.sort[ s.sort.key ],
				s.sort.dir,
				s.sort.type,
				tie ? ( row ) => row.sort._id : null,
				tie
			);
		}
		const at = page( rows.length, s.paged, s.size > 0 ? s.size : rows.length || 1 );
		return { rows: rows.slice( at.start, at.end ).reduce( ( out, row ) => out.concat( clones( row ) ), [] ), page: at };
	}

	// The template's rows are read again at the next use (rows added or removed).
	function forget( template ) {
		rowsCache.delete( template );
	}

	// One template row read again in place (0.52.0: an edited cell changed its values): the rest of the list stays in
	// memory as it was, so an edit costs one row, not the whole list.
	function refresh( template, tr ) {
		const rows = rowsCache.get( template );
		const at = rows ? rows.findIndex( ( row ) => row.tr === tr ) : -1;
		if ( at > -1 ) {
			rows[ at ] = Object.assign( entry( tr ), { more: rows[ at ].more } );
		}
	}

	/* ── The page's tables (0.61.0) ──────────────────────────────────────────────────────────────────────────────── */

	// A scroll region as it stands: `is-more` while columns sit beyond its end (the scroll cue); one the server did not
	// declare (`data-ra-region`) takes the focus and a name while it overflows (0.96.0: the server's data-ra-region-name,
	// "Scrollable table: <caption>", never the caption alone, a titled card's landmark name; else the caption), and gives
	// them back when it no longer does. A code block (`.rooster-admin-code`, 0.98.0) takes the focus alike while it
	// scrolls, the cues and the width being a table's alone.
	function region( el ) {
		const over = el.scrollWidth - el.clientWidth > 1;
		if ( el.classList.contains( 'rooster-admin-table__scroll' ) ) {
			const at = Math.abs( el.scrollLeft );
			el.classList.toggle( 'is-more', over && at + el.clientWidth < el.scrollWidth - 1 );
			// The cue at the start too (0.70.0): columns sit behind it; not over a first column that stays (its hairline says it).
			const frame = el.parentElement;
			el.classList.toggle( 'is-before', over && at > 1 && ! ( frame && frame.classList.contains( 'is-sticky-first' ) ) );
			// Its visible width (0.68.24): an empty or no-results state spans every column, so on a wide table it is drawn
			// at the visible width, held at the region's start, centred on what is in view (it was off to the right).
			el.style.setProperty( '--ra-view', el.clientWidth + 'px' );
		}
		if ( el.hasAttribute( 'data-ra-region' ) ) {
			return;
		}
		if ( over && ! el.hasAttribute( 'tabindex' ) ) {
			const caption = el.querySelector( ':scope > table > caption' );
			const name = el.getAttribute( 'data-ra-region-name' ) || ( caption ? caption.textContent.trim() : '' );
			el.setAttribute( 'tabindex', '0' );
			el.setAttribute( 'data-ra-region-auto', '' );
			if ( name ) {
				el.setAttribute( 'role', 'region' );
				el.setAttribute( 'aria-label', name );
			}
		} else if ( ! over && el.hasAttribute( 'data-ra-region-auto' ) ) {
			[ 'tabindex', 'role', 'aria-label', 'data-ra-region-auto' ].forEach( ( name ) => el.removeAttribute( name ) );
		}
	}

	const bound = new WeakSet(); // what enhance() already wired: a second call (new content) wires only the new

	function regions( scope ) {
		const all = Array.from( scope.querySelectorAll( '.rooster-admin-table__scroll, .rooster-admin-code' ) ).filter( ( el ) => ! bound.has( el ) );
		if ( ! all.length ) {
			return;
		}
		const win = ( scope.ownerDocument || scope ).defaultView || root;
		const watcher =
			win && typeof win.ResizeObserver === 'function'
				? new win.ResizeObserver( ( entries ) => entries.forEach( ( entry ) => region( entry.target.closest( '.rooster-admin-table__scroll, .rooster-admin-code' ) ) ) )
				: null;
		all.forEach( ( el ) => {
			bound.add( el );
			region( el );
			if ( watcher ) {
				watcher.observe( el ); // the region's own width: the window, a docked panel, a board's column
				if ( el.firstElementChild ) {
					watcher.observe( el.firstElementChild ); // the table's: rows drawn, columns shown or hidden
				}
			}
			let queued = false;
			el.addEventListener(
				'scroll',
				() => {
					if ( ! queued ) {
						queued = true;
						( win.requestAnimationFrame || win.setTimeout )( () => {
							queued = false;
							region( el );
						} );
					}
				},
				{ passive: true }
			);
		} );
	}

	// The columns that may go on a narrow table (0.71.0, TABLES-PLAN 1b: a column's `priority` low): the frame says
	// their places (`data-ra-drop`, the selection's cell counted, as the chooser's places); under 40 rem of the frame's
	// own width they are hidden by the chooser's mechanics (`is-hide-<place>`), over it shown again. With a Columns
	// chooser its sync() does it, so the boxes list them as hidden and the person may tick one back for this width.
	const dropped = new WeakMap(); // frame => {places, rem, narrow (null until measured), kept (the places ticked back at this width), taken (the places hidden by the width, without a chooser), sync}

	// The row of group headings (0.72.0, Ui::table()'s `group`): each of its cells says its places (data-ra-places); a
	// heading spans the places shown and goes when none is, a blank goes with its column. Kept right after the chooser
	// or the width hides a column, and measured for a sticky head (--ra-groups-h: the heads row sits under it).
	function regroup( frame ) {
		const row = frame.querySelector( '.rooster-admin-table__scroll > .rooster-admin-table__table > thead > .rooster-admin-table__groups' );
		if ( ! row ) {
			return;
		}
		Array.from( row.children ).forEach( ( cell ) => {
			const places = String( cell.getAttribute( 'data-ra-places' ) || '' )
				.split( ',' )
				.filter( Boolean );
			const shown = places.filter( ( place ) => ! frame.classList.contains( 'is-hide-' + place ) ).length;
			cell.hidden = places.length > 0 && 0 === shown;
			if ( cell.hasAttribute( 'colspan' ) ) {
				cell.setAttribute( 'colspan', String( Math.max( 1, shown ) ) );
			}
		} );
		if ( row.offsetHeight ) {
			frame.style.setProperty( '--ra-groups-h', row.offsetHeight + 'px' );
		}
	}

	// A frame measured anew (the browser's resize, or a script that showed a hidden tab): roosterAdminTable.fit( frame ).
	function fit( frame ) {
		const state = dropped.get( frame );
		const width = frame.clientWidth;
		if ( ! state || ! width ) {
			return; // not a frame that drops, or out of sight (a hidden tab): nothing to decide yet
		}
		const narrow = width < 40 * state.rem;
		if ( narrow === state.narrow ) {
			return;
		}
		state.narrow = narrow;
		if ( ! narrow ) {
			state.kept.clear();
		}
		if ( state.sync ) {
			state.sync();
		} else if ( narrow ) {
			state.places.forEach( ( place ) => {
				if ( ! frame.classList.contains( 'is-hide-' + place ) ) {
					frame.classList.add( 'is-hide-' + place );
					state.taken.add( place ); // what the width took, and only that comes back (a column the person hides stays hidden)
				}
			} );
			regroup( frame );
		} else {
			state.taken.forEach( ( place ) => frame.classList.remove( 'is-hide-' + place ) );
			state.taken.clear();
			regroup( frame );
		}
	}

	function drops( scope ) {
		const doc = scope.ownerDocument || scope;
		const win = doc.defaultView || root;
		const frames = Array.from( scope.querySelectorAll( '.rooster-admin-table[data-ra-drop]' ) );
		if ( scope.matches && scope.matches( '.rooster-admin-table[data-ra-drop]' ) ) {
			frames.push( scope );
		}
		const fresh = frames.filter( ( frame ) => ! dropped.has( frame ) );
		if ( ! fresh.length ) {
			return;
		}
		const rem = parseFloat( win.getComputedStyle( doc.documentElement ).fontSize ) || 16; // the container query's unit
		const watcher = typeof win.ResizeObserver === 'function' ? new win.ResizeObserver( ( entries ) => entries.forEach( ( entry ) => fit( entry.target ) ) ) : null;
		fresh.forEach( ( frame ) => {
			const places = String( frame.getAttribute( 'data-ra-drop' ) || '' )
				.split( ',' )
				.map( Number )
				.filter( ( n ) => n > 0 );
			dropped.set( frame, { places, rem, narrow: null, kept: new Set(), taken: new Set(), sync: null } );
			fit( frame );
			if ( watcher ) {
				watcher.observe( frame );
			}
		} );
	}

	// The Columns choosers (Guidance::columns()): a checkbox shows or hides its column by its place in the row (the
	// table's `is-hide-<place>`), the button's count follows, the choice is saved for the person (a choice equal to the
	// product's set is forgotten); Reset to defaults brings the product's set back. The panel is a popover (the browser
	// closes it on a click outside and on Escape), placed under its button, its end on the button's. 0.76.0: an export
	// pair that follows the choice (Guidance::export()'s `columns`) takes the keys shown into its links, any table.
	function choosers( scope ) {
		const doc = scope.ownerDocument || scope;
		const win = doc.defaultView || root;
		const boxes = Array.from( scope.querySelectorAll( '[data-ra-columns]' ) ).filter( ( box ) => ! bound.has( box ) );
		boxes.forEach( ( box ) => {
			bound.add( box );
			const table = doc.getElementById( box.getAttribute( 'data-ra-columns' ) );
			const checks = Array.from( box.querySelectorAll( 'input[type="checkbox"][data-ra-place]' ) );
			const count = box.querySelector( '[data-ra-columns-count]' );
			const button = box.querySelector( '[popovertarget]' );
			const panel = box.querySelector( '[popover]' );
			if ( ! table || ! checks.length ) {
				return;
			}
			if ( button && panel ) {
				panel.addEventListener( 'toggle', ( event ) => {
					button.setAttribute( 'aria-expanded', 'open' === event.newState ? 'true' : 'false' );
					if ( 'open' !== event.newState ) {
						return;
					}
					const at = button.getBoundingClientRect();
					const room = doc.documentElement.clientWidth || win.innerWidth;
					const rtl = 'rtl' === doc.documentElement.dir;
					const width = panel.offsetWidth;
					const start = rtl ? at.left : at.right - width;
					panel.style.left = Math.round( Math.max( 8, Math.min( start, room - width - 8 ) ) ) + 'px';
					panel.style.top = Math.round( at.bottom + 6 ) + 'px';
				} );
			}
			const state = dropped.get( table ); // 0.71.0: the columns that may go on a narrow table (drops()), by their place
			const place = ( check ) => Number( check.getAttribute( 'data-ra-place' ) );
			const drop = state ? checks.filter( ( check ) => state.places.indexOf( place( check ) ) > -1 ) : [];
			const auto = ( check ) => check.hasAttribute( 'data-ra-auto' ); // unticked by the width, not by the person
			// The person's set: a column the width took is still theirs (a phone never saves or exports a column as hidden).
			const theirs = ( check ) => check.checked || auto( check );
			// 0.76.0 (Guidance::export()'s `columns`): an export pair that follows the Columns choice names its parameter
			// (data-ra-export-columns, `<prefix>columns`); its links carry the person's keys in their order, none while
			// every column is shown. The pair's links in the table, and those outside it that name it (data-ra-for).
			const follow = () => {
				const keys = checks.every( theirs ) ? '' : checks.filter( theirs ).map( ( check ) => check.value ).join( ',' );
				Array.from( table.querySelectorAll( 'a[data-ra-export]' ) )
					.concat( Array.from( doc.querySelectorAll( 'a[data-ra-export][data-ra-for]' ) ).filter( ( a ) => a.getAttribute( 'data-ra-for' ) === table.id ) )
					.forEach( ( a ) => {
						const pair = a.closest( '.rooster-admin-export[data-ra-export-columns]' );
						const name = pair && pair.getAttribute( 'data-ra-export-columns' );
						if ( name && a.getAttribute( 'href' ) ) {
							a.setAttribute( 'href', address( a.href, { [ name ]: keys } ) );
						}
					} );
			};
			const apply = () => {
				checks.forEach( ( check ) => table.classList.toggle( 'is-hide-' + check.getAttribute( 'data-ra-place' ), ! check.checked ) );
				regroup( table ); // 0.72.0: a group heading spans what is shown
				if ( count ) {
					count.textContent = fill( box.getAttribute( 'data-ra-count' ) || '%1$s / %2$s', [ checks.filter( ( check ) => check.checked ).length, checks.length ] );
				}
				follow();
			};
			let saving = Promise.resolve();
			const persist = () => {
				const kit = root.roosterAdmin;
				const save = kit && kit.prefs && kit.prefs.save;
				if ( ! save ) {
					return;
				}
				const usual = checks.every( ( check ) => theirs( check ) === ( '1' === check.getAttribute( 'data-ra-default' ) ) );
				const value = usual ? null : checks.filter( theirs ).map( ( check ) => check.value );
				saving = saving.then( () => save( 'tables', value, { table: table.id } ) ).catch( () => {} ); // one after another; the chrome announces a failure
			};
			// The width changed (0.71.0, fit()): under 40 rem the columns that may go are unticked, unless the person
			// ticked one back at this width; over it the ones the width took come back. The chooser lists them as hidden.
			const sync = () => {
				drop.forEach( ( check ) => {
					if ( state.narrow ) {
						if ( check.checked && ! state.kept.has( place( check ) ) ) {
							check.checked = false;
							check.setAttribute( 'data-ra-auto', '' );
						}
					} else if ( auto( check ) ) {
						check.checked = true;
						check.removeAttribute( 'data-ra-auto' );
					}
				} );
				apply();
			};
			if ( state ) {
				state.sync = sync;
				if ( state.narrow ) {
					sync();
				}
			}
			follow(); // the links as the person's choice stands at the load (the server printed it, a script may not)
			box.addEventListener( 'change', ( event ) => {
				const check = event.target;
				if ( checks.indexOf( check ) > -1 ) {
					check.removeAttribute( 'data-ra-auto' ); // the person's own choice now
					if ( state && state.narrow && drop.indexOf( check ) > -1 ) {
						if ( check.checked ) {
							state.kept.add( place( check ) ); // kept at this width; forgotten once it widens
						} else {
							state.kept.delete( place( check ) );
						}
					}
					apply();
					persist();
				}
			} );
			const reset = box.querySelector( '[data-ra-columns-reset]' );
			if ( reset ) {
				reset.addEventListener( 'click', () => {
					checks.forEach( ( check ) => {
						check.checked = '1' === check.getAttribute( 'data-ra-default' );
						check.removeAttribute( 'data-ra-auto' );
					} );
					if ( state ) {
						state.kept.clear();
						if ( state.narrow ) {
							sync();
						}
					}
					apply();
					persist();
				} );
			}
		} );
	}

	/**
	 * A thumbnail's larger image in a dialog (0.62.1), one dialog for the page, made at the first preview.
	 *
	 * @param {Element} opener The thumbnail's button: data-ra-preview (the URL), data-ra-preview-alt,
	 *                         data-ra-preview-close (the close button's name), aria-label (the dialog's).
	 */
	function preview( opener ) {
		const doc = opener.ownerDocument;
		let dlg = doc.getElementById( 'rooster-admin-preview' );
		if ( ! dlg ) {
			dlg = doc.createElement( 'dialog' );
			dlg.id = 'rooster-admin-preview';
			dlg.className = 'rooster-admin-preview';
			const close = doc.createElement( 'button' );
			close.type = 'button';
			close.className = 'rooster-admin-preview__close';
			close.textContent = '×';
			const img = doc.createElement( 'img' );
			img.className = 'rooster-admin-preview__img';
			img.style.maxWidth = '90vw'; // a page without the chrome's stylesheet (the front end) still fits it
			img.style.maxHeight = '85vh';
			dlg.append( close, img );
			dlg.addEventListener( 'click', ( event ) => {
				if ( event.target === dlg || event.target === close ) {
					dlg.close ? dlg.close() : dlg.removeAttribute( 'open' );
				}
			} );
			dlg.addEventListener( 'close', () => dlg.opener && dlg.opener.focus && dlg.opener.focus() );
			doc.body.appendChild( dlg );
		}
		dlg.opener = opener;
		dlg.setAttribute( 'aria-label', opener.getAttribute( 'aria-label' ) || '' );
		dlg.querySelector( '.rooster-admin-preview__close' ).setAttribute( 'aria-label', opener.getAttribute( 'data-ra-preview-close' ) || 'Close' );
		const img = dlg.querySelector( 'img' );
		img.alt = opener.getAttribute( 'data-ra-preview-alt' ) || '';
		img.src = opener.getAttribute( 'data-ra-preview' ) || '';
		if ( dlg.showModal ) {
			dlg.showModal();
		} else {
			dlg.setAttribute( 'open', '' );
		}
		return dlg;
	}

	/**
	 * The page's tables, once (the wrapper calls it when the document is read; a product that draws a table later calls
	 * it with that table's container).
	 *
	 * @param {Document|Element} scope The document, or the element holding new tables.
	 */
	// The page's sprite takes the icons a table drawn later uses that it lacks (0.63.0: a remote page's; 0.65.1: any
	// table a product's script inserts, Ui::icons_of()'s symbols; on the storefront there is no sprite yet).
	function symbols( markup, scope ) {
		const doc = ( scope && scope.ownerDocument ) || ( scope && scope.nodeType === 9 ? scope : root.document );
		if ( ! markup || ! doc ) {
			return;
		}
		let sprite = doc.querySelector( 'svg.rooster-admin-sprite' );
		if ( ! sprite ) {
			sprite = doc.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
			sprite.setAttribute( 'class', 'rooster-admin-sprite' );
			sprite.setAttribute( 'hidden', '' );
			sprite.setAttribute( 'aria-hidden', 'true' );
			sprite.setAttribute( 'focusable', 'false' );
			doc.body.appendChild( sprite );
		}
		const holder = doc.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
		holder.innerHTML = markup;
		Array.from( holder.children ).forEach( ( symbol ) => symbol.id && ! doc.getElementById( symbol.id ) && sprite.appendChild( symbol ) );
	}

	// A scope's tables wired, the page's at load and any a product's script inserts later (0.65.1: one call, with the
	// icons the inserted markup uses): the scroll regions, the Columns chooser, the thumbnails, a declared save, the
	// local glue, the filter controls. Rows that move need nothing: the board's handlers are delegated.
	function enhance( scope, icons ) {
		if ( ! scope || ! scope.querySelectorAll ) {
			return;
		}
		symbols( icons, scope );
		regions( scope );
		scope.querySelectorAll( '.rooster-admin-table__groups' ).forEach( ( row ) => regroup( row.closest( '.rooster-admin-table' ) ) ); // 0.72.0: the spans as the page stands, and the row's height for a sticky head
		drops( scope ); // 0.71.0: before the choosers, which take over a dropping frame's sync
		choosers( scope );
		scope.querySelectorAll( 'img.rooster-admin-table__img' ).forEach( ( img ) => {
			if ( img.complete && ! img.naturalWidth && img.getAttribute( 'src' ) ) {
				img.classList.add( 'is-failed' ); // failed before the script ran
			}
		} );
		const frames = Array.from( scope.querySelectorAll( '.rooster-admin-table[data-ra-local]' ) );
		if ( scope.matches && scope.matches( '.rooster-admin-table[data-ra-local]' ) ) {
			frames.push( scope );
		}
		const declared = root.roosterTableEdit && root.roosterTableEdit.wire; // 0.63.0: a table that declares its save
		if ( declared ) {
			declared( scope );
		}
		const local = root.roosterAdminTable && root.roosterAdminTable.local; // 0.62.0: assets/table-local.js, when a table asks
		if ( local ) {
			frames.forEach( ( frame ) => local( frame ) );
		}
		const controls = root.roosterTableFilters && root.roosterTableFilters.enhance; // 0.64.4's controls, each once
		if ( controls && scope !== root.document ) {
			controls( scope );
		}
		const kit = root.roosterAdmin && root.roosterAdmin.enhance; // 0.65.5: the kit's parts (its dialogs, forms…), each once
		if ( kit && scope !== root.document ) {
			kit( scope );
		}
		if ( root.roosterTableSize && scope !== root.document ) {
			root.roosterTableSize.enhance( scope ); // 0.68.0: a table's text size, a visitor's from the browser
		}
	}

	return { fold, term, valuesOf, matches, admits, compare, order, page, around, fill, pager, address, found, select, count, view, forget, refresh, enhance, preview, symbols, fit };
} );
