/**
 * The local table (0.62.0, CONTRACT §8.2, Rooster One's tables pilot): the glue around the engine (assets/table.js)
 * that each product wrote for its own markup until now, for a Ui::table() printed with `local`. Loaded only by a screen
 * that prints one (Ui::table() enqueues it, as Ui::editable() enqueues the editor), so a screen without one pays
 * nothing for it. It joins the engine as roosterAdminTable.local (roosterTable.local on the front end) and wires the
 * page's local tables once the document is read; enhance() wires those drawn later.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	const engine = root.roosterTable || root.roosterAdminTable;
	if ( engine ) {
		engine.local = api.local;
	}
	root.roosterTableLocal = api;
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	const doc = root && root.document;
	if ( doc && doc.querySelectorAll ) {
		const wire = () => doc.querySelectorAll( '.rooster-admin-table[data-ra-local]' ).forEach( ( frame ) => api.local( frame ) );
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

	function esc( text ) {
		return String( text ).replace(
			/[&<>"']/g,
			( c ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' } )[ c ]
		);
	}

	const wired = new WeakMap(); // a frame => its local() handle: a second call answers the first's

	/**
	 * A Ui::table() printed with `local` (or with rows_template), wired in the browser (0.62.0, CONTRACT §8.2, Rooster
	 * One's tables pilot): the search box (`[data-ra-search]`, else the toolbar's search input), the filters
	 * (`[data-ra-filter]`, a select, a radio or checkbox, or a box of them; else the toolbar's selects; the key is
	 * data-ra-filter or the control's name), the sort links (`[data-ra-sort]`), the pager and its count, the no-results
	 * state (`<template data-ra-none>`) and Clear filters (`[data-ra-clear]`), the address; the selection
	 * kept by row id across views and pages, the bulk bar's count (`[data-ra-bulk-count]`) and its buttons, disabled
	 * with "Tick rows first" while no row is ticked (FR7; `data-ra-bulk-free` keeps a button out). A control outside
	 * the table joins with data-ra-for="<the table's id>". The first paint stays the server's; each view after it sends
	 * `rooster-admin:table-view` on the frame ({state, page, answer, fresh: after refresh(), printed: the search and
	 * the filters of the server's view, as JSON}). The totals row is
	 * table-totals.js's (0.65.7), a declared filter's counts table-counts.js's (0.65.6): each follows that event.
	 *
	 * 0.63.0: a remote table (Ui::table()'s `remote`) takes each view from the product's route, a page at a time
	 * (Ui::answer(): the rows, their numbers, the totals over every match, the icons they use, the product's extra): a
	 * search waits for a pause in the typing, an older answer that comes late is dropped, the table is aria-busy while
	 * it loads and shows the failed state with Try again when the route fails. Every address name takes the table's
	 * prefix (several tables on one screen); the rows a page (`[data-ra-size]`) go in the address only when changed;
	 * "Select all N" selects every match (a bulk form then posts the search and the filters for the server to resolve);
	 * the filters' choices load from the route's `options` (cascades); the export pair's links follow the view.
	 *
	 * @param {Element} frame The table's `.rooster-admin-table` (its `<template data-ra-rows>` inside, or its `remote`).
	 * @param {Object}  opts  Over the frame's data-ra-local: size, words, tie, sort (the default order), paged, keys
	 *                        (the address's names), prefix, sizes, total, remote ({url, nonce, scope, context,
	 *                        options}), labels, chevron, fetch (a stand-in for window.fetch: tests).
	 * @return {Object|null} {state(), set( change ), refresh(), destroy()}; null without a template or a route.
	 */
	function local( frame, opts ) {
		if ( ! frame || ! frame.querySelector ) {
			return null;
		}
		if ( wired.has( frame ) ) {
			return wired.get( frame );
		}
		const conf = Object.assign( { size: 0, words: false, tie: '', sort: null, paged: 1, keys: {}, labels: {}, chevron: '', close: '', prefix: '', sizes: [], total: 0, remote: null, filters: {} }, json( frame, 'data-ra-local' ), opts || {} );
		const specs = conf.filters || {}; // 0.64.0: the declared filters' kinds (key => {kind, field, fields, match, label, words, unit, list})
		// A day (Y-m-d) as the server's Filters::date_words() says it (0.65.0): the site's date format, the locale's names
		// (conf.dates: format, F, M, l, D); the value as it came when it is not a day.
		const dayWords = ( ymd ) => {
			const d = conf.dates;
			const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec( ymd );
			if ( ! d || ! m ) {
				return ymd;
			}
			const [ y, mo, da ] = [ Number( m[ 1 ] ), Number( m[ 2 ] ), Number( m[ 3 ] ) ];
			const wd = new Date( Date.UTC( y, mo - 1, da ) ).getUTCDay();
			const nth = ( n ) => ( n % 10 === 1 && n !== 11 ? 'st' : n % 10 === 2 && n !== 12 ? 'nd' : n % 10 === 3 && n !== 13 ? 'rd' : 'th' );
			const two = ( n ) => String( n ).padStart( 2, '0' );
			const tokens = { d: two( da ), j: da, S: nth( da ), D: d.D[ wd ], l: d.l[ wd ], N: wd || 7, w: wd, m: m[ 2 ], n: mo, M: d.M[ mo - 1 ], F: d.F[ mo - 1 ], Y: y, y: two( y % 100 ) };
			let out = '';
			for ( let i = 0; i < d.format.length; i++ ) {
				const c = d.format[ i ];
				if ( '\\' === c ) {
					out += d.format[ ++i ] || '';
				} else {
					out += Object.prototype.hasOwnProperty.call( tokens, c ) ? tokens[ c ] : c;
				}
			}
			return out;
		};
		const remote = conf.remote && conf.remote.url ? conf.remote : null;
		const table = frame.querySelector( 'table' );
		const tbody = table && table.tBodies[ 0 ];
		// A form grid (0.64.2): its rows are the page's own, moved and hidden in place, never redrawn, so every row's
		// inputs keep their values and post with the form, and a card's Unsaved sees the same fields.
		const inPlace = !! conf.form && ! remote;
		const template = inPlace ? tbody : frame.querySelector( 'template[data-ra-rows]' );
		if ( ( ! template && ! remote ) || ! tbody ) {
			return null;
		}
		const engine = root.roosterAdminTable || root.roosterTable;
		const { address, fill, forget, found, order, page, pager, view } = engine;
		const doc = frame.ownerDocument;
		const win = doc.defaultView || root;
		const send = conf.fetch || ( win.fetch && win.fetch.bind( win ) );
		const labels = Object.assign(
			{ one: '%s item', many: '%s items', pages: 'Pages', prev: 'Previous page', next: 'Next page', page: 'Page %s', chosen: '%s item selected', selected: '%s items selected', tick: 'Tick rows first', all: 'Select all %s', every: 'All %s selected', loading: 'Loading…', chip: '%1$s: %2$s', remove: 'Remove %s', clear: 'Clear filters', from: 'from %s', to: 'to %s' },
			conf.labels
		);
		const nf = win.Intl && win.Intl.NumberFormat ? new win.Intl.NumberFormat( doc.documentElement.lang || undefined ) : null;
		const num = ( n ) => ( nf ? nf.format( n ) : String( n ) );

		// The controls: the frame's own, and those that name it (data-ra-for).
		const outside = frame.id ? Array.from( doc.querySelectorAll( '[data-ra-for]' ) ).filter( ( el ) => el.getAttribute( 'data-ra-for' ) === frame.id ) : [];
		const toolbar = frame.querySelector( '.rooster-admin-table__toolbar' );
		const pick = ( hook, fallback ) => {
			const own = Array.from( frame.querySelectorAll( hook ) ).concat( outside.filter( ( el ) => el.matches( hook ) ) );
			return own.length || ! toolbar || ! fallback ? own : Array.from( toolbar.querySelectorAll( fallback ) ).filter( ( el ) => ! el.closest( '.rooster-admin-table__bulk, .rooster-admin-table__aside' ) );
		};
		const search = pick( 'input[data-ra-search]', 'input[type="search"]' )[ 0 ] || null; // input: a combobox's server search is data-ra-search too
		const sizer = pick( '[data-ra-size]', '' )[ 0 ] || null;
		const controls = []; // {el, key}: one per select or input
		pick( '[data-ra-filter]', 'select' ).forEach( ( el ) => {
			const key = el.getAttribute( 'data-ra-filter' ) || el.getAttribute( 'name' ) || '';
			const inputs = el.matches( 'select, input' ) ? [ el ] : Array.from( el.querySelectorAll( 'select, input[type="radio"], input[type="checkbox"]' ) );
			inputs.forEach( ( input ) => key && input !== search && input !== sizer && controls.push( { el: input, key } ) );
		} );
		// A filter whose choices say how many rows have each (0.65.6, Filters' `counts`; assets/table-counts.js draws them):
		// the chips say a choice's plain label (an option's data-ra-label, a box's text without its count).
		const counting = controls.some( ( c ) => c.el.closest( '[data-ra-counted]' ) );
		const labelOf = ( o ) => o.getAttribute( 'data-ra-label' ) || o.textContent.trim();
		const plain = ( el ) => {
			const copy = el.cloneNode( true );
			copy.querySelectorAll( '.rooster-admin-count, .rooster-admin-check__desc' ).forEach( ( c ) => c.remove() );
			return copy.textContent.trim();
		};
		const readFilters = () => {
			const out = {};
			controls.forEach( ( { el, key } ) => {
				const end = el.getAttribute( 'data-ra-range' );
				if ( end ) {
					out[ key ] = Object.assign( { from: '', to: '' }, out[ key ] && 'object' === typeof out[ key ] ? out[ key ] : {} );
					out[ key ][ end ] = el.value; // 0.64.0: a range's ends, either open
				} else if ( 'checkbox' === el.type ) {
					out[ key ] = ( Array.isArray( out[ key ] ) ? out[ key ] : [] ).concat( el.checked ? [ el.value ] : [] );
				} else if ( 'radio' === el.type ) {
					if ( el.checked || ! ( key in out ) ) {
						out[ key ] = el.checked ? el.value : '';
					}
				} else {
					out[ key ] = el.multiple ? Array.from( el.selectedOptions, ( o ) => o.value ) : el.value;
				}
			} );
			return out;
		};

		// The address's names (0.63.0: each with the table's prefix, a filter's too, unless its name carries it already).
		const pre = String( conf.prefix || '' );
		const named = ( name ) => ( pre && name.indexOf( pre ) !== 0 ? pre + name : name );
		const keys = Object.assign(
			{ s: named( ( search && search.getAttribute( 'name' ) ) || 's' ), orderby: named( 'orderby' ), order: named( 'order' ), paged: named( 'paged' ), per_page: named( 'per_page' ), all: named( 'all' ), ids: named( 'ids' ) },
			conf.keys
		);
		const filterName = ( el, key ) => named( ( el.getAttribute( 'name' ) || key ).replace( /\[\]$/, '' ) );

		// The state: the server's first paint (the controls, the head's aria-sort, the page and the rows a page in the address).
		const typeOf = ( key ) => {
			const link = frame.querySelector( '[data-ra-sort="' + String( key ).replace( /["\\]/g, '\\$&' ) + '"]' );
			return ( link && link.getAttribute( 'data-ra-sort-type' ) ) || 'text';
		};
		const here = new URL( win.location.href ).searchParams;
		const sorted = frame.querySelector( 'th[aria-sort="ascending"] [data-ra-sort], th[aria-sort="descending"] [data-ra-sort]' );
		const state = {
			typed: search ? search.value : '',
			filters: readFilters(),
			sort: sorted
				? { key: sorted.getAttribute( 'data-ra-sort' ), dir: 'descending' === sorted.closest( 'th' ).getAttribute( 'aria-sort' ) ? 'desc' : 'asc' }
				: conf.sort && conf.sort.key
				? { key: conf.sort.key, dir: conf.sort.dir === 'desc' ? 'desc' : 'asc' }
				: null,
			paged: Math.max( 1, parseInt( here.get( keys.paged ), 10 ) || conf.paged || 1 ),
			size: Math.max( 0, parseInt( here.get( keys.per_page ), 10 ) || ( sizer && parseInt( sizer.value, 10 ) ) || conf.size || 0 ),
		};
		// The body's real rows: the empty state's row and detail rows are none (0.68.24: a table with nothing in it said
		// "1 item", its empty state counted when the server's total was 0).
		const realRows = () => Array.prototype.filter.call( tbody.rows, ( tr ) => ! tr.querySelector( ':scope > .rooster-admin-table__empty' ) && ! tr.classList.contains( 'rooster-admin-table__detail' ) ).length;
		let total = remote ? ( 'number' === typeof conf.total ? conf.total : realRows() ) : 0; // a remote table's matching rows, from its last answer
		// The default order: the declared one, else the server's own (its first paint, when the address named none).
		const usual = conf.sort && conf.sort.key ? { key: conf.sort.key, dir: conf.sort.dir === 'desc' ? 'desc' : 'asc' } : ! here.has( keys.orderby ) && state.sort ? Object.assign( {}, state.sort ) : null;

		// The address: the view's state, a default left out (the first page, no search, any, the default order, the size).
		const params = ( paged ) => {
			const out = {};
			out[ keys.s ] = state.typed.trim();
			controls.forEach( ( { el, key } ) => {
				const value = state.filters[ key ];
				const end = el.getAttribute( 'data-ra-range' );
				if ( end ) {
					out[ named( el.getAttribute( 'name' ) || key + '[' + end + ']' ) ] = ( value && value[ end ] ) || ''; // key[from], key[to]
					return;
				}
				out[ filterName( el, key ) ] = Array.isArray( value ) ? value.join( ',' ) : value;
			} );
			const plain = ! state.sort || ( usual && usual.key === state.sort.key && usual.dir === state.sort.dir );
			out[ keys.orderby ] = plain ? '' : state.sort.key;
			out[ keys.order ] = plain ? '' : state.sort.dir;
			out[ keys.paged ] = paged > 1 ? paged : '';
			out[ keys.per_page ] = state.size && state.size !== conf.size ? state.size : '';
			return out;
		};
		const link = ( paged ) => address( win.location.href, params( paged ) );

		// The selection, by row id, across views and pages; or every match ("Select all N").
		const idOf = ( tr ) => tr.getAttribute( 'data-ra-row' ) || '';
		const boxOf = ( tr ) => tr.querySelector( ':scope > td.is-check input[type="checkbox"]' );
		const chosen = new Set();
		let every = false;
		Array.from( tbody.rows ).forEach( ( tr ) => {
			const box = boxOf( tr );
			if ( box && box.checked && idOf( tr ) ) {
				chosen.add( idOf( tr ) );
			}
		} );
		const all = table.querySelector( '[data-ra-select-all]' );
		const bar = frame.querySelector( '.rooster-admin-table__bulk' );
		let count = bar && bar.querySelector( '[data-ra-bulk-count]' );
		if ( bar && ! count ) {
			count = doc.createElement( 'span' );
			count.className = 'rooster-admin-table__selected';
			count.setAttribute( 'data-ra-bulk-count', '' );
			bar.insertBefore( count, bar.firstChild );
		}
		let widen = null; // "Select all N": every match, past the rows shown
		if ( bar ) {
			widen = doc.createElement( 'button' );
			widen.type = 'button';
			widen.className = 'rooster-admin-table__every';
			widen.setAttribute( 'data-ra-bulk-free', '' );
			widen.setAttribute( 'data-ra-every', '' );
			widen.hidden = true;
			count.insertAdjacentElement( 'afterend', widen );
		}
		const reasonOf = ( button ) =>
			( button.getAttribute( 'aria-describedby' ) || '' )
				.split( /\s+/ )
				.map( ( id ) => id && doc.getElementById( id ) )
				.find( ( el ) => el && el.classList.contains( 'rooster-admin-reason' ) ) || null;
		// A button disabled by the server for a reason of its own (Pro, a job running) keeps it.
		const actions = bar
			? Array.from( bar.querySelectorAll( 'button, input[type="submit"]' ) ).filter(
					( b ) => ! b.hasAttribute( 'data-ra-bulk-free' ) && ! ( b.disabled && reasonOf( b ) && reasonOf( b ).textContent.trim() !== labels.tick )
			  )
			: [];
		// A bulk form posts the rows ticked on every page (0.62.1): those not on screen go with it as hidden inputs, under
		// the row checkboxes' name; every match (0.63.0) goes as `all` with the search and the filters, for the server to
		// resolve. The search form never submits (the view is already its answer) unless a bulk button of the bar sends it.
		const firstBox = ( template && ( template.content || template ).querySelector( 'td.is-check input[type="checkbox"]' ) ) || tbody.querySelector( 'td.is-check input[type="checkbox"]' );
		const boxName = ( firstBox && firstBox.name ) || 'ids[]';
		const hidden = ( form, name, value ) => {
			const input = doc.createElement( 'input' );
			input.type = 'hidden';
			input.name = name;
			input.value = value;
			input.setAttribute( 'data-ra-carried', '' );
			form.appendChild( input );
		};
		const carry = ( form ) => {
			form.querySelectorAll( 'input[data-ra-carried]' ).forEach( ( input ) => input.remove() );
			if ( every && remote ) {
				hidden( form, keys.all, '1' );
				const p = params( 1 );
				Object.keys( p ).forEach( ( name ) => p[ name ] !== '' && p[ name ] !== undefined && name !== keys.paged && name !== keys.per_page && hidden( form, name, String( p[ name ] ) ) );
				Object.keys( remote.scope || {} ).forEach( ( name ) => hidden( form, name, String( remote.scope[ name ] ) ) );
				return;
			}
			const shown = new Set( Array.from( tbody.rows, idOf ) );
			chosen.forEach( ( id ) => ! shown.has( id ) && hidden( form, boxName, id ) );
		};
		let made = 0;
		const shownBoxes = () =>
			Array.from( tbody.rows )
				.filter( ( tr ) => ! tr.hidden )
				.map( boxOf )
				.filter( Boolean );
		const matching = () => ( remote ? total : found( template, state.filters, state.typed, conf.words, specs ).length );
		const bulk = () => {
			const n = every && remote ? total : chosen.size;
			if ( count ) {
				count.textContent = fill( every ? labels.every : 1 === n ? labels.chosen : labels.selected, [ num( n ) ] ); // 0.88.1: one and many differ (WPML)
			}
			// A bulk confirmation's count (0.63.0): "Submit requests from 1,240 lines?" says what the action will touch.
			if ( frame.id ) {
				doc.querySelectorAll( '[data-ra-bulk-n]' ).forEach( ( el ) => el.getAttribute( 'data-ra-bulk-n' ) === frame.id && ( el.textContent = num( n ) ) );
			}
			if ( widen ) {
				const boxes = shownBoxes();
				const whole = matching();
				widen.hidden = every || ! boxes.length || boxes.some( ( box ) => ! box.checked ) || whole <= boxes.length;
				widen.textContent = fill( labels.all, [ num( whole ) ] );
			}
			actions.forEach( ( b ) => {
				let reason = reasonOf( b );
				if ( ! reason && ! n ) {
					reason = doc.createElement( 'span' );
					reason.className = 'rooster-admin-reason is-essential';
					reason.id = ( b.id || frame.id || 'rooster-admin-table' ) + '-tick-' + ++made;
					reason.textContent = labels.tick;
					b.insertAdjacentElement( 'afterend', reason );
					b.setAttribute( 'aria-describedby', ( ( b.getAttribute( 'aria-describedby' ) || '' ) + ' ' + reason.id ).trim() );
				}
				b.disabled = ! n;
				if ( reason ) {
					reason.hidden = !! n;
				}
			} );
			exports();
		};
		const syncAll = () => {
			const boxes = shownBoxes();
			const ticked = boxes.filter( ( box ) => box.checked ).length;
			if ( all ) {
				all.checked = boxes.length > 0 && ticked === boxes.length;
				all.indeterminate = ticked > 0 && ticked < boxes.length;
			}
			bulk();
		};

		// One view: the rows, the pager and its count, the totals, the address, the export links.
		const columns = () => ( table.tHead && table.tHead.rows[ 0 ] ? table.tHead.rows[ 0 ].cells.length : 1 );
		const footer = ( at ) => {
			let foot = frame.querySelector( ':scope > .rooster-admin-table__footer' );
			const words = '<span class="rooster-admin-pager__count">' + esc( fill( 1 === at.total ? labels.one : labels.many, [ num( at.total ) ] ) ) + '</span>';
			const html =
				pager( at.page, at.pages, { url: link, label: labels.pages, prev: labels.prev, next: labels.next, page: labels.page, chevron: conf.chevron, num } ).replace( /^(<nav[^>]*>)/, '$1' + words ) ||
				'<nav class="rooster-admin-pager" aria-label="' + esc( labels.pages ) + '">' + words + '<ul class="rooster-admin-pager__list"></ul></nav>';
			const old = foot && foot.querySelector( '.rooster-admin-pager' );
			if ( old ) {
				old.insertAdjacentHTML( 'afterend', html );
				old.remove();
				return;
			}
			if ( ! foot ) {
				foot = doc.createElement( 'div' );
				foot.className = 'rooster-admin-table__footer';
				frame.appendChild( foot );
			}
			foot.insertAdjacentHTML( 'beforeend', html );
		};
		// The export pair follows the view, and the selection (0.63.0): rows ticked go as `ids` (a comma list; a long one is
		// posted on the click), every match as `all` with the search and the filters, nothing ticked as the view; the
		// pair's words say which (its tip and its description). 0.76.0 (Guidance::export()'s `views`): the XLSX of a pair
		// whose views go as sheets (data-ra-export-views, the parameter's name) asks for every view, unless rows are
		// ticked (they are this view's rows); its own words ("Every view, one sheet each") go with it. The keys shown
		// (`columns`) are table.js's, kept in the address, also when the ids are posted.
		const exports = () => {
			const p = params( 1 );
			delete p[ keys.paged ];
			delete p[ keys.per_page ];
			const picked = ! every && chosen.size ? Array.from( chosen ) : null;
			p[ keys.ids ] = picked ? picked.join( ',' ) : '';
			p[ keys.all ] = every ? '1' : '';
			const long = picked && p[ keys.ids ].length > 1800;
			Array.from( frame.querySelectorAll( 'a[data-ra-export]' ) )
				.concat( outside.filter( ( el ) => el.matches( 'a[data-ra-export]' ) ) )
				.forEach( ( a ) => {
					if ( ! a.getAttribute( 'href' ) ) {
						return;
					}
					const pair = a.closest( '.rooster-admin-export' );
					const sheets = pair && 'xlsx' === a.getAttribute( 'data-ra-export' ) ? pair.getAttribute( 'data-ra-export-views' ) : '';
					const q = Object.assign( {}, p, sheets ? { [ sheets ]: picked ? '' : '1' } : {} );
					a.setAttribute( 'href', address( a.href, long ? Object.assign( q, { [ keys.ids ]: '' } ) : q ) );
					if ( long ) {
						a.setAttribute( 'data-ra-export-post', p[ keys.ids ] );
					} else {
						a.removeAttribute( 'data-ra-export-post' );
					}
				} );
			Array.from( frame.querySelectorAll( '.rooster-admin-export[data-ra-picked]' ) )
				.concat( outside.filter( ( el ) => el.matches( '.rooster-admin-export[data-ra-picked]' ) ) )
				.forEach( ( pair ) => {
					const words = picked ? fill( pair.getAttribute( 'data-ra-picked' ), [ num( picked.length ) ] ) : pair.getAttribute( 'data-ra-scope' ) || '';
					const sheets = picked ? '' : pair.getAttribute( 'data-ra-sheets' ) || '';
					const line = pair.getAttribute( 'data-ra-scope-id' ) && doc.getElementById( pair.getAttribute( 'data-ra-scope-id' ) );
					const note = pair.getAttribute( 'data-ra-sheets-id' ) && doc.getElementById( pair.getAttribute( 'data-ra-sheets-id' ) );
					if ( line ) {
						line.textContent = words;
					}
					if ( note ) {
						note.textContent = sheets; // the XLSX's description: every view only while it holds every view
					}
					pair.querySelectorAll( '[data-ra-export]' ).forEach( ( b ) => {
						const tip = ( words + ( sheets && 'xlsx' === b.getAttribute( 'data-ra-export' ) ? ' ' + sheets : '' ) ).trim();
						if ( tip ) {
							b.setAttribute( 'data-ra-tip', tip );
						}
					} );
				} );
		};
		const stateRow = ( kind, text ) => {
			const tr = doc.createElement( 'tr' );
			const td = doc.createElement( 'td' );
			const source = frame.querySelector( 'template[data-ra-' + kind + ']' );
			const inner = doc.createElement( 'div' );
			td.className = 'rooster-admin-table__empty';
			td.colSpan = columns();
			inner.className = 'rooster-admin-table__empty-in'; // held in view on a wide table (0.68.24)
			if ( source ) {
				inner.appendChild( source.content.cloneNode( true ) );
				const line = text && inner.querySelector( '.rooster-admin-empty__text' );
				if ( line ) {
					line.textContent = text;
				}
			}
			td.appendChild( inner );
			tr.appendChild( td );
			return tr;
		};
		const fillBody = ( rows ) => {
			const list = doc.createDocumentFragment();
			rows.forEach( ( tr ) => {
				const box = boxOf( tr );
				if ( box ) {
					box.checked = every || chosen.has( idOf( tr ) );
					tr.classList.toggle( 'is-selected', box.checked );
				}
				list.appendChild( tr );
			} );
			if ( ! rows.length ) {
				list.appendChild( stateRow( 'none' ) );
			}
			while ( tbody.firstChild ) {
				tbody.removeChild( tbody.firstChild );
			}
			tbody.appendChild( list );
		};
		let fresh = false;
		const printed = JSON.stringify( [ state.filters, state.typed ] ); // the view the server printed (table-totals.js)
		const done = ( at, answer ) => {
			syncAll();
			chips();
			footer( at );
			if ( win.history && win.history.replaceState ) {
				win.history.replaceState( win.history.state, '', link( state.paged ) );
			}
			exports();
			frame.dispatchEvent(
				new win.CustomEvent( 'rooster-admin:table-view', {
					bubbles: true,
					detail: {
						state: { typed: state.typed, filters: Object.assign( {}, state.filters ), sort: state.sort && { key: state.sort.key, dir: state.sort.dir }, paged: state.paged, size: state.size },
						page: at,
						answer: answer || null,
						fresh,
						printed,
					},
				} )
			);
			fresh = false;
		};

		// The active filters as chips (0.64.0): each removable (its value, or the whole filter), and Clear filters; the
		// words are the declaration's, else the control's own (a select's option, a box's label).
		const chipRow = frame.querySelector( '[data-ra-chips]' );
		const wordOf = ( key, value ) => {
			const words = ( specs[ key ] && specs[ key ].words ) || {};
			if ( words[ value ] !== undefined ) {
				return String( words[ value ] );
			}
			const hit = controls.find( ( c ) => c.key === key && ( c.el.matches( 'select' ) ? Array.from( c.el.options ).some( ( o ) => o.value === value ) : c.el.value === value ) );
			if ( hit && hit.el.matches( 'select' ) ) {
				return labelOf( Array.from( hit.el.options ).find( ( o ) => o.value === value ) );
			}
			const label = hit && ( hit.el.closest( 'label' ) || ( hit.el.id && doc.querySelector( 'label[for="' + hit.el.id + '"]' ) ) );
			return label ? plain( label ) : String( value );
		};
		const chips = () => {
			if ( ! chipRow ) {
				return;
			}
			let html = '';
			const chip = ( key, text, value ) => {
				const said = fill( labels.chip, [ ( specs[ key ] && specs[ key ].label ) || key, text ] );
				html +=
					'<span class="rooster-admin-chip is-mono">' +
					esc( said ) +
					'<a class="rooster-admin-chip__remove" href="' +
					esc( link( 1 ) ) +
					'" aria-label="' +
					esc( fill( labels.remove, [ said ] ) ) +
					'" data-ra-chip="' +
					esc( key ) +
					'"' +
					( value !== null ? ' data-ra-chip-value="' + esc( value ) + '"' : '' ) +
					'>' +
					( conf.close || '×' ) +
					'</a></span>';
			};
			Object.keys( state.filters ).forEach( ( key ) => {
				const value = state.filters[ key ];
				const unit = specs[ key ] && specs[ key ].unit ? ' ' + specs[ key ].unit : '';
				if ( Array.isArray( value ) ) {
					value.forEach( ( v ) => chip( key, wordOf( key, v ), v ) );
				} else if ( value && 'object' === typeof value ) {
					const said = specs[ key ] && specs[ key ].date ? dayWords : ( v ) => v; // 0.65.0: a date range in the site's format
					if ( value.from && value.to ) {
						chip( key, said( value.from ) + ' – ' + said( value.to ) + unit, null );
					} else if ( value.from || value.to ) {
						chip( key, value.from ? fill( labels.from, [ said( value.from ) + unit ] ) : fill( labels.to, [ said( value.to ) + unit ] ), null );
					}
				} else if ( value !== '' && value !== null && value !== undefined ) {
					chip( key, specs[ key ] && 'text' === specs[ key ].kind ? '“' + value + '”' : wordOf( key, value ), null );
				}
			} );
			chipRow.innerHTML = html ? html + '<a class="rooster-admin-table__clear" href="' + esc( link( 1 ) ) + '" data-ra-clear="">' + esc( labels.clear ) + '</a>' : '';
		};
		// A chip's remove: its value out of the list, or the whole filter.
		const unset = ( key, value ) => {
			controls
				.filter( ( c ) => c.key === key )
				.forEach( ( { el } ) => {
					if ( value !== null && ( 'checkbox' === el.type || 'radio' === el.type ) ) {
						if ( el.value === value ) {
							el.checked = false;
						}
					} else if ( value !== null && el.multiple ) {
						Array.from( el.options ).forEach( ( o ) => o.value === value && ( o.selected = false ) );
					} else {
						reset( el );
					}
					el.dispatchEvent( new win.Event( 'change', { bubbles: true } ) ); // the combobox shows it
				} );
		};

		// The page's sprite takes the icons a remote page uses that it lacks (the engine's, 0.65.1).
		const icons = ( markup ) => engine.symbols && engine.symbols( markup, frame );

		// The request a remote table sends: its scope, its context, the page, the rows a page, the order, the search and
		// the filters (`params[key]`, a list as `params[key][]`), with the product's nonce.
		const request = ( url, withView ) => {
			const u = new URL( url, win.location.href );
			const scope = remote.scope || {};
			Object.keys( scope ).forEach( ( name ) => u.searchParams.set( name, scope[ name ] ) );
			u.searchParams.set( 'context', remote.context || 'admin' );
			if ( remote.nonce ) {
				u.searchParams.set( '_wpnonce', remote.nonce ); // admin-ajax reads the nonce from the request; REST reads it too
			}
			if ( withView ) {
				u.searchParams.set( 'page', String( state.paged ) );
				u.searchParams.set( 'per_page', String( state.size || 20 ) );
				if ( state.sort ) {
					u.searchParams.set( 'orderby', state.sort.key );
					u.searchParams.set( 'order', state.sort.dir );
				}
			}
			if ( state.typed.trim() ) {
				u.searchParams.set( 'search', state.typed.trim() ); // 0.65.6: the choices' request too (their counts follow it)
			}
			Object.keys( state.filters ).forEach( ( key ) => {
				const value = state.filters[ key ];
				if ( Array.isArray( value ) ) {
					value.forEach( ( v ) => u.searchParams.append( 'params[' + key + '][]', v ) );
				} else if ( value && 'object' === typeof value ) {
					// a range (0.63.0's shape, the declared filters' in 0.64.0): params[key][from], params[key][to], an end left open
					Object.keys( value ).forEach( ( end ) => value[ end ] !== '' && value[ end ] !== null && value[ end ] !== undefined && u.searchParams.set( 'params[' + key + '][' + end + ']', value[ end ] ) );
				} else if ( value !== '' && value !== null && value !== undefined ) {
					u.searchParams.set( 'params[' + key + ']', value );
				}
			} );
			return u.toString();
		};
		const ask = ( url, signal ) =>
			send( url, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-WP-Nonce': remote.nonce || '' }, signal } ).then( ( res ) =>
				res.json().then(
					( body ) => ( res.ok ? body : Promise.reject( new Error( ( body && body.message ) || res.statusText || 'HTTP ' + res.status ) ) ),
					() => Promise.reject( new Error( res.statusText || 'HTTP ' + res.status ) )
				)
			);

		let seq = 0;
		let ctrl = null;
		let destroyed = false;
		const busy = ( on ) => {
			frame.classList.toggle( 'is-loading', on );
			if ( on ) {
				table.setAttribute( 'aria-busy', 'true' );
			} else {
				table.removeAttribute( 'aria-busy' );
			}
		};
		const load = () => {
			const mine = ++seq;
			if ( ctrl ) {
				ctrl.abort();
			}
			ctrl = win.AbortController ? new win.AbortController() : null;
			busy( true );
			return ask( request( remote.url, true ), ctrl ? ctrl.signal : undefined )
				.then( ( answer ) => {
					if ( mine !== seq || destroyed ) {
						return; // an older answer, come late
					}
					const meta = ( answer && answer.meta ) || {};
					icons( answer.icons );
					const holder = doc.createElement( 'template' );
					holder.innerHTML = String( answer.rows || '' );
					total = Math.max( 0, parseInt( meta.filtered !== undefined ? meta.filtered : meta.total, 10 ) || 0 );
					state.paged = Math.max( 1, parseInt( meta.page, 10 ) || state.paged );
					fillBody( Array.from( holder.content.querySelectorAll( 'tr' ) ) );
					busy( false );
					const size = state.size || parseInt( meta.per_page, 10 ) || 20;
					const pages = Math.max( 1, parseInt( meta.pages, 10 ) || Math.ceil( total / size ) );
					const first = total ? ( state.paged - 1 ) * size + 1 : 0;
					done( { page: state.paged, pages, total, first, last: Math.min( total, state.paged * size ), start: first ? first - 1 : 0, end: Math.min( total, state.paged * size ) }, answer );
				} )
				.catch( ( error ) => {
					if ( mine !== seq || destroyed || ( error && 'AbortError' === error.name ) ) {
						return;
					}
					busy( false );
					while ( tbody.firstChild ) {
						tbody.removeChild( tbody.firstChild );
					}
					tbody.appendChild( stateRow( 'failed', error && error.message ) );
				} );
		};
		// The filters' choices from the route (cascades): a select's list follows the other filters; a choice that is
		// gone falls back to "any".
		//
		// 0.104.0, a lazy remote table (`remote.lazy`): the server printed only the chosen values of its filters (a
		// storefront table's long vocabularies over the first view's budget, C7: Rooster One's fast finder printed 250
		// choices). Their lists come from the route at the first opening of a filter's select (the searchable select's
		// `rooster-admin:select-open`), cascaded over the view as it is then, and again at the next opening once the view
		// has changed; never at load. A multiple choice's list is filled too, every chosen value kept chosen.
		const lazy = !! ( remote && remote.options && remote.lazy );
		let stale = true;
		const choices = () => {
			if ( lazy ) {
				stale = true; // asked again at the next opening
				return Promise.resolve();
			}
			return fetchChoices();
		};
		const onOpen = ( event ) => {
			if ( ! lazy || ! stale || ! controls.some( ( c ) => c.el === event.target ) ) {
				return;
			}
			stale = false;
			fetchChoices( true );
		};
		const fillChoices = ( el, list ) => {
			const chosen = Array.from( el.selectedOptions, ( o ) => o.value );
			const labels = new Map( Array.from( el.options, ( o ) => [ o.value, o.textContent ] ) );
			const any = Array.from( el.options ).find( ( o ) => '' === o.value );
			while ( el.options.length ) {
				el.remove( 0 );
			}
			if ( any ) {
				el.add( any );
			}
			const seen = new Set();
			list.forEach( ( pair ) => {
				const value = String( pair[ 0 ] );
				seen.add( value );
				el.add( new win.Option( String( pair[ 1 ] ), value, false, chosen.indexOf( value ) > -1 ) );
			} );
			// A chosen value the view no longer offers stays chosen (the visitor takes it out; the table never does).
			chosen.forEach( ( value ) => '' !== value && ! seen.has( value ) && el.add( new win.Option( labels.get( value ) || value, value, false, true ) ) );
			quiet = true;
			el.dispatchEvent( new win.Event( 'change', { bubbles: true } ) ); // the combobox shows the new list
			quiet = false;
		};
		const fetchChoices = ( opening ) => {
			if ( ! remote || ! remote.options ) {
				return Promise.resolve();
			}
			return ask( request( remote.options, false ) )
				.then( ( lists ) => {
					let moved = false;
					controls.forEach( ( { el, key } ) => {
						const list = lists && lists[ key ];
						if ( ! Array.isArray( list ) || ! el.matches( 'select' ) ) {
							return;
						}
						if ( el.multiple ) {
							if ( lazy ) {
								fillChoices( el, list );
							}
							return;
						}
						const before = el.value;
						const any = Array.from( el.options ).find( ( o ) => '' === o.value );
						while ( el.options.length ) {
							el.remove( 0 );
						}
						if ( any ) {
							el.add( any );
						}
						list.forEach( ( pair ) => el.add( new win.Option( String( pair[ 1 ] ), String( pair[ 0 ] ) ) ) );
						el.value = list.some( ( pair ) => String( pair[ 0 ] ) === before ) ? before : '';
						moved = moved || el.value !== before;
						quiet = true;
						el.dispatchEvent( new win.Event( 'change', { bubbles: true } ) ); // the combobox shows the new list
						quiet = false;
					} );
					// 0.65.6: the lists, for the counts (a pair's third item: table-counts.js).
					frame.dispatchEvent( new win.CustomEvent( 'rooster-admin:table-choices', { bubbles: true, detail: { lists } } ) );
					if ( moved ) {
						state.filters = readFilters();
						update();
					}
				} )
				.catch( () => {
					if ( opening ) {
						stale = true; // the next opening asks again
					}
				} );
		};

		// A form grid's view (0.64.2): the shown rows in the view's order first, every other row after them, hidden; a
		// row's details follow it (shown when its button says so); the empty state's row only when nothing shows.
		const place = () => {
			const sort = state.sort ? { key: state.sort.key, dir: state.sort.dir, type: typeOf( state.sort.key ), tie: conf.tie } : null;
			const matched = found( template, state.filters, state.typed, conf.words, specs );
			const ordered = sort ? order( matched, ( row ) => row.sort[ sort.key ], sort.dir, sort.type, sort.tie ? ( row ) => row.sort._id : null, sort.tie ) : matched;
			const at = page( ordered.length, state.paged, state.size > 0 ? state.size : ordered.length || 1 );
			state.paged = at.page;
			const shown = ordered.slice( at.start, at.end );
			const on = new Set( shown );
			const none = tbody.querySelector( ':scope > tr.is-none' );
			shown.concat( found( template, {}, '', false ).filter( ( row ) => ! on.has( row ) ) ).forEach( ( row ) => {
				const visible = on.has( row );
				row.tr.hidden = ! visible;
				tbody.appendChild( row.tr );
				row.more.forEach( ( tr ) => {
					const button = row.tr.querySelector( '[data-ra-detail]' );
					tr.hidden = ! visible || ! button || 'true' !== button.getAttribute( 'aria-expanded' );
					tbody.appendChild( tr );
				} );
			} );
			if ( ! shown.length && ! none ) {
				const tr = stateRow( 'none' );
				tr.classList.add( 'is-none' );
				tbody.appendChild( tr );
			} else if ( shown.length && none ) {
				none.remove();
			}
			done( at, null );
		};
		const render = () => {
			if ( remote ) {
				return load();
			}
			if ( inPlace ) {
				return place();
			}
			const sort = state.sort ? { key: state.sort.key, dir: state.sort.dir, type: typeOf( state.sort.key ), tie: conf.tie } : null;
			const v = view( template, { filters: state.filters, typed: state.typed, words: conf.words, specs, sort, paged: state.paged, size: state.size } );
			state.paged = v.page.page;
			fillBody( v.rows );
			done( v.page, null );
		};
		let timer = 0;
		const update = ( typing ) => {
			win.clearTimeout( timer );
			if ( remote && typing ) {
				timer = win.setTimeout( () => {
					render();
					if ( counting ) {
						choices(); // 0.65.6: the counts follow the search
					}
				}, 250 ); // a pause in the typing, not every key
				return;
			}
			render();
		};
		const heads = () => {
			frame.querySelectorAll( '[data-ra-sort]' ).forEach( ( a ) => {
				const on = !! state.sort && a.getAttribute( 'data-ra-sort' ) === state.sort.key;
				const th = a.closest( 'th' );
				a.classList.toggle( 'is-on', on );
				if ( th ) {
					if ( on ) {
						th.setAttribute( 'aria-sort', 'desc' === state.sort.dir ? 'descending' : 'ascending' );
					} else {
						th.removeAttribute( 'aria-sort' );
					}
				}
			} );
		};
		// A control back to "any": a box unticked (a radio: its "any"), a list emptied, a field empty, a select's "any".
		function reset( el ) {
			if ( 'checkbox' === el.type || 'radio' === el.type ) {
				el.checked = 'radio' === el.type && '' === el.value;
			} else if ( el.multiple ) {
				Array.from( el.options ).forEach( ( o ) => ( o.selected = false ) );
			} else if ( el.options ) {
				el.value = Array.from( el.options ).some( ( o ) => '' === o.value ) ? '' : ( el.options[ 0 ] || {} ).value;
			} else {
				el.value = '';
			}
		}
		const clear = () => {
			if ( search ) {
				search.value = '';
			}
			controls.forEach( ( { el } ) => {
				reset( el );
				el.dispatchEvent( new win.Event( 'change', { bubbles: true } ) ); // the combobox shows the cleared value
			} );
			state.typed = '';
			state.filters = readFilters();
			state.paged = 1;
			every = false;
		};

		// The events.
		let quiet = false;
		// Enter in the search box sends no form (0.62.1): the view is already its answer, and in a form shared with the bulk
		// bar the browser's implicit submission would press its first button (a bulk action).
		const onKey = ( event ) => {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
			}
		};
		const onSearch = () => {
			state.typed = search.value;
			state.paged = 1;
			every = false;
			update( true );
		};
		const onFilter = () => {
			if ( quiet ) {
				return;
			}
			state.filters = readFilters();
			state.paged = 1;
			every = false;
			update();
			choices();
		};
		const onSize = () => {
			state.size = Math.max( 0, parseInt( sizer.value, 10 ) || 0 );
			state.paged = 1;
			update();
		};
		const onSubmit = ( event ) => {
			const form = event.currentTarget;
			const by = event.submitter;
			if ( searching.has( form ) && ! ( by && ( ( bar && bar.contains( by ) ) || actions.indexOf( by ) > -1 ) ) ) {
				event.preventDefault(); // Enter in the search box: the view is already the form's answer
				return;
			}
			carry( form );
		};
		const onClick = ( event ) => {
			const target = event.target;
			if ( ! target || ! target.closest ) {
				return;
			}
			const sort = target.closest( '[data-ra-sort]' );
			if ( sort && frame.contains( sort ) ) {
				event.preventDefault();
				const key = sort.getAttribute( 'data-ra-sort' );
				state.sort = { key, dir: state.sort && state.sort.key === key && 'asc' === state.sort.dir ? 'desc' : 'asc' };
				state.paged = 1;
				heads();
				update();
				return;
			}
			const to = target.closest( '[data-ra-page]' );
			if ( to && frame.contains( to ) ) {
				event.preventDefault();
				state.paged = parseInt( to.getAttribute( 'data-ra-page' ), 10 ) || 1;
				const moved = render();
				const focus = () => {
					const current = frame.querySelector( '.rooster-admin-pager [aria-current="page"]' );
					if ( current ) {
						current.focus( { preventScroll: true } );
					}
				};
				if ( moved && moved.then ) {
					moved.then( focus );
				} else {
					focus();
				}
				return;
			}
			if ( target.closest( '[data-ra-every]' ) === widen && widen ) {
				every = true;
				if ( ! remote ) {
					found( template, state.filters, state.typed, conf.words, specs ).forEach( ( row ) => idOf( row.tr ) && chosen.add( idOf( row.tr ) ) );
				}
				bulk();
				return;
			}
			const out = target.closest( 'a[data-ra-export-post]' );
			if ( out ) {
				event.preventDefault();
				const form = doc.createElement( 'form' );
				form.method = 'post';
				form.action = out.href;
				form.hidden = true;
				hidden( form, keys.ids, out.getAttribute( 'data-ra-export-post' ) );
				doc.body.appendChild( form );
				form.submit();
				form.remove();
				return;
			}
			if ( target.closest( '[data-ra-retry]' ) && frame.contains( target ) ) {
				event.preventDefault();
				render();
				return;
			}
			const gone = target.closest( '[data-ra-chip]' );
			if ( gone && frame.contains( gone ) ) {
				event.preventDefault();
				quiet = true;
				unset( gone.getAttribute( 'data-ra-chip' ), gone.hasAttribute( 'data-ra-chip-value' ) ? gone.getAttribute( 'data-ra-chip-value' ) : null );
				quiet = false;
				state.filters = readFilters();
				state.paged = 1;
				every = false;
				update();
				choices();
				const next = ( chipRow && chipRow.querySelector( '[data-ra-chip], [data-ra-clear]' ) ) || search;
				if ( next ) {
					next.focus(); // the focus stays in the row of chips, else goes to the search
				}
				return;
			}
			const clearer = target.closest( '[data-ra-clear]' );
			if ( clearer && ( frame.contains( clearer ) || outside.indexOf( clearer ) > -1 ) ) {
				event.preventDefault();
				quiet = true;
				clear();
				quiet = false;
				render();
				choices();
				if ( search ) {
					search.focus();
				}
			}
		};
		const onTick = ( event ) => {
			const box = event.target;
			if ( box === all ) {
				if ( ! box.checked ) {
					every = false;
				}
				shownBoxes().forEach( ( b ) => ( b.checked ? chosen.add( idOf( b.closest( 'tr' ) ) ) : chosen.delete( idOf( b.closest( 'tr' ) ) ) ) );
				syncAll();
				return;
			}
			const tr = box.closest && box.closest( 'tr' );
			if ( tr && tbody.contains( tr ) && box === boxOf( tr ) && idOf( tr ) ) {
				if ( box.checked ) {
					chosen.add( idOf( tr ) );
				} else {
					chosen.delete( idOf( tr ) );
					every = false;
				}
				syncAll();
			}
		};
		const searching = new Set( [ search, ...controls.map( ( c ) => c.el ) ].filter( ( el ) => el && el.form && ( 'search' === el.form.getAttribute( 'role' ) || el.form.closest( '.rooster-admin-table__toolbar' ) ) ).map( ( el ) => el.form ) );
		const forms = new Set( [ ...searching, table.closest( 'form' ), ...actions.map( ( b ) => b.form ) ].filter( Boolean ) );
		if ( search ) {
			search.addEventListener( 'input', onSearch );
			search.addEventListener( 'keydown', onKey );
		}
		if ( sizer ) {
			sizer.addEventListener( 'change', onSize );
		}
		controls.forEach( ( { el } ) => el.addEventListener( 'change', onFilter ) );
		// A text filter (0.64.0) answers as it is typed, as the search does; a range's ends on change.
		const typedFilters = controls.filter( ( { el } ) => el.matches( 'input' ) && ! el.hasAttribute( 'data-ra-range' ) && [ 'text', 'search' ].indexOf( el.type ) > -1 ).map( ( c ) => c.el );
		const onTyped = () => {
			state.filters = readFilters();
			state.paged = 1;
			every = false;
			update( true );
		};
		typedFilters.forEach( ( el ) => {
			el.addEventListener( 'input', onTyped );
			el.addEventListener( 'keydown', onKey );
		} );
		// The filter bar's Apply is for a page without the script: here every change answers at once.
		Array.from( frame.querySelectorAll( '[data-ra-apply]' ) )
			.concat( outside.filter( ( el ) => el.matches( '[data-ra-apply]' ) ) )
			.forEach( ( el ) => ( el.hidden = true ) );
		forms.forEach( ( form ) => form.addEventListener( 'submit', onSubmit ) );
		frame.addEventListener( 'click', onClick );
		outside.forEach( ( el ) => el.addEventListener( 'click', onClick ) );
		frame.addEventListener( 'change', onTick );
		frame.addEventListener( 'rooster-admin:select-open', onOpen );

		// The server's first paint stays; the pager's count (a missing pager with it) and the bulk bar are filled in.
		if ( ! frame.querySelector( '.rooster-admin-pager__count' ) ) {
			if ( remote ) {
				const size = state.size || realRows() || 1;
				footer( { page: state.paged, pages: Math.max( 1, Math.ceil( total / size ) ), total } );
			} else {
				const sort = state.sort ? { key: state.sort.key, dir: state.sort.dir, type: typeOf( state.sort.key ), tie: conf.tie } : null;
				footer( view( template, { filters: state.filters, typed: state.typed, words: conf.words, specs, sort, paged: state.paged, size: state.size } ).page );
			}
		}
		syncAll();
		if ( inPlace ) {
			place(); // a form grid's server prints every row (they all post): the page, the filters and the order are the glue's
		}
		if ( remote && remote.options && ! remote.current ) {
			win.setTimeout( choices, 0 ); // the filters' choices, after the first paint (0.65.6: unless the server printed this view's)
		}
		// A choice made before the script ran (0.89.4: a storefront's scripts wait for the visitor's first input, which
		// may be that choice; the Apply that served such a page is gone from it): answered now, through the handler a
		// change has. A control as the server printed it holds its default; one that differs was changed on the page.
		const changed = ( el ) => {
			if ( el.matches( 'select' ) ) {
				// With no option marked selected, a single select's default is its first option (the browser's choice).
				const opts = Array.from( el.options );
				const marked = opts.some( ( o ) => o.defaultSelected );
				return opts.some( ( o, i ) => o.selected !== ( marked ? o.defaultSelected : ! el.multiple && 0 === i ) );
			}
			return 'checkbox' === el.type || 'radio' === el.type ? el.checked !== el.defaultChecked : el.value !== el.defaultValue;
		};
		const early = controls.map( ( c ) => c.el ).find( changed );
		if ( early ) {
			early.dispatchEvent( new win.Event( typedFilters.indexOf( early ) > -1 ? 'input' : 'change', { bubbles: true } ) );
		} else if ( search && search.value !== search.defaultValue ) {
			search.dispatchEvent( new win.Event( 'input', { bubbles: true } ) );
		}

		const handle = {
			state: () => ( {
				typed: state.typed,
				filters: Object.assign( {}, state.filters ),
				sort: state.sort && Object.assign( {}, state.sort ),
				paged: state.paged,
				size: state.size,
				selected: Array.from( chosen ),
				every,
			} ),
			set( change ) {
				Object.assign( state, change || {} );
				heads();
				return render();
			},
			refresh() {
				if ( template ) {
					const none = inPlace && tbody.querySelector( ':scope > tr.is-none' );
					if ( none ) {
						none.remove(); // the empty state's row is never read as a row
					}
					forget( template );
				}
				fresh = true; // the rows' values may have changed: the totals follow (table-totals.js)
				return render();
			},
			destroy() {
				destroyed = true;
				win.clearTimeout( timer );
				if ( ctrl ) {
					ctrl.abort();
				}
				if ( search ) {
					search.removeEventListener( 'input', onSearch );
					search.removeEventListener( 'keydown', onKey );
				}
				if ( sizer ) {
					sizer.removeEventListener( 'change', onSize );
				}
				controls.forEach( ( { el } ) => el.removeEventListener( 'change', onFilter ) );
				typedFilters.forEach( ( el ) => {
					el.removeEventListener( 'input', onTyped );
					el.removeEventListener( 'keydown', onKey );
				} );
				forms.forEach( ( form ) => form.removeEventListener( 'submit', onSubmit ) );
				frame.removeEventListener( 'click', onClick );
				outside.forEach( ( el ) => el.removeEventListener( 'click', onClick ) );
				frame.removeEventListener( 'change', onTick );
				frame.removeEventListener( 'rooster-admin:select-open', onOpen );
				wired.delete( frame );
			},
		};
		wired.set( frame, handle );
		return handle;
	}

	return { local };
} );
