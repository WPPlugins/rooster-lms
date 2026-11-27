/**
 * Rooster LMS data table, progressive behaviour (A2-PLAN 4.3): vanilla JS, event delegation on document. Modes
 * (data-rl-mode): rest = R64 fragments via wp.apiFetch + history.replaceState (search never in the URL); router =
 * "live" refresh: the page is fetched again in the background (GET; POST with the search when it travels by POST)
 * and the parts of the host ([data-rl-live]) are swapped in place, through the Interactivity router (table-router.js)
 * when they carry directives; local = client sort; none = plain links. A block can be a live host itself
 * ([data-rl-live-host], e.g. org-progress: its filters, chips, counts and search refresh with the table). Every
 * filter, chip, sort, page or page-size change applies at once; the search runs as the visitor types (200 ms, at
 * least 2 characters; an empty field resets); the latest request wins (a sort, page or filter aborts the one in
 * flight; a typed search waits for it and sends the latest term when it settles, Track B P3: the server cannot stop an
 * aborted request); the parts keep their height while loading (no layout shift) and the summary is the polite live
 * region. With table-search.js (lists whose rows carry data-rl-text) a list that is whole on the page is filtered
 * there without a request, and a frame's R64 answers are remembered by state and term (Track B P1, P4). A mode-none
 * frame with data-rl-search-live routes only its typed search through R64 (Track B P5). Column choice and density:
 * localStorage `rooster-lms-table:{id}` (A2-D09). Ported from Rooster One 11.1.7 aieo-table.js (Oxford Metadata,
 * GPL-3.0; our own earlier code).
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	root.roosterLmsTable = api;
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	if ( root.document ) {
		if ( root.document.readyState === 'loading' ) {
			root.document.addEventListener( 'DOMContentLoaded', () =>
				api.init( root.document )
			);
		} else {
			api.init( root.document );
		}
		api.listen( root.document );
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const FRAME = '.rooster-lms-table-frame';
	// The footer's summary line: ours, or on a chrome screen the admin chrome kit's footer's first piece.
	const SUMMARY = '.rooster-lms-table__summary, [data-rl-table-summary]';
	const PREFIX = 'rooster-lms-table:';
	// The admin chrome kit's markup for scripts (rooster-admin 0.54.0) on a chrome screen; absent elsewhere (the front
	// end), where our own markup stays. Asked when it is needed: the chrome's script may run after this one.
	const kitUi = () => ( root.roosterAdmin && root.roosterAdmin.ui ) || null;
	const SEARCH_MIN = 2;
	const SEARCH_DELAY = 200;
	let sequence = 0;
	let lastInput = 0;
	let pending = [];
	let clicked = null;
	const timers = new WeakMap();
	const searches = new WeakMap();
	const controllers = new WeakMap();
	const queued = new WeakMap();
	// table-search.js (instant search of a list that is whole on the page, the memo of answers), when loaded.
	const search = () => root.roosterLmsTableSearch;
	// A mode-none frame whose typed search goes through R64 (data-rl-search-live, Track B P5).
	const liveSearch = ( host ) =>
		host.matches( FRAME ) && host.hasAttribute( 'data-rl-search-live' );

	// The live refresh of a host (table-live.js, enqueued with router-mode tables): opts.url (null = a search from
	// the current address), opts.submitter, opts.focus, opts.sort. Without it the browser loads the page.
	function live( host, opts ) {
		const engine = root.roosterLmsTableLive;
		if ( engine && engine.navigate ) {
			return engine.navigate( host, opts );
		}
		if ( opts.url ) {
			root.location.assign( opts.url );
		} else if ( opts.form ) {
			opts.form.submit();
		}
		return undefined;
	}

	const collator =
		typeof Intl !== 'undefined' && Intl.Collator
			? new Intl.Collator(
					( root.document && root.document.documentElement.lang ) ||
						undefined,
					{ numeric: true, sensitivity: 'base' }
			  )
			: null;

	// Compares two cell values: numbers numerically, blanks last, text with the collator.
	function compare( a, b ) {
		const na = parseFloat( a );
		const nb = parseFloat( b );
		const aNum = a !== '' && ! isNaN( na ) && isFinite( a );
		const bNum = b !== '' && ! isNaN( nb ) && isFinite( b );
		if ( aNum && bNum ) {
			return na - nb;
		}
		if ( a === '' && b !== '' ) {
			return 1;
		}
		if ( a !== '' && b === '' ) {
			return -1;
		}
		return collator
			? collator.compare( a, b )
			: String( a ).localeCompare( String( b ) );
	}

	// The JSON of a data attribute, or a fallback.
	function json( el, name, fallback ) {
		try {
			const raw = el.getAttribute( name );
			return raw ? JSON.parse( raw ) : fallback;
		} catch ( e ) {
			return fallback;
		}
	}

	function stateOf( frame ) {
		return json( frame, 'data-rl-state', {} );
	}

	function i18n( frame, key ) {
		return json( frame, 'data-rl-i18n', {} )[ key ] || '';
	}

	// The viewer's stored choices of a table: { hide: [column keys], compact: bool }.
	function prefs( id ) {
		try {
			const raw = root.localStorage.getItem( PREFIX + id );
			const value = raw ? JSON.parse( raw ) : {};
			return value && typeof value === 'object' ? value : {};
		} catch ( e ) {
			return {};
		}
	}

	function savePrefs( id, value ) {
		try {
			root.localStorage.setItem( PREFIX + id, JSON.stringify( value ) );
		} catch ( e ) {}
	}

	// The 1-based column indexes to hide for a list of hidden column keys.
	function hiddenIndexes( columns, hide ) {
		return ( columns || [] )
			.filter( ( c ) => c.hideable && hide.indexOf( c.key ) > -1 )
			.map( ( c ) => c.index )
			.join( ' ' );
	}

	// The table state named by a URL: page, per_page, orderby, order, after, filters (in the definition's argument names, state.args).
	function stateFromUrl( state, href ) {
		const url = new URL(
			href,
			root.location ? root.location.href : 'http://localhost/'
		);
		const p = url.searchParams;
		const args = state.args || {};
		const defaults = state.defaults || {};
		const filters = {};
		Object.keys( args.filters || {} ).forEach( ( key ) => {
			const name = args.filters[ key ];
			// A multi filter: name[]=a&name[]=b (a form), or name[0]=a&name[1]=b (a link built by PHP).
			const many = p.getAll( name + '[]' );
			p.forEach( ( value, arg ) => {
				if (
					/^\[\d+\]$/.test( arg.slice( name.length ) ) &&
					arg.indexOf( name ) === 0
				) {
					many.push( value );
				}
			} );
			if ( many.length ) {
				filters[ key ] = many;
			} else if ( p.get( name ) ) {
				filters[ key ] = p.get( name );
			}
		} );
		return {
			page: parseInt( p.get( args.page ) || '1', 10 ) || 1,
			per_page:
				parseInt( p.get( args.per_page ) || '', 10 ) ||
				defaults.per_page ||
				50,
			orderby: p.has( args.orderby )
				? p.get( args.orderby )
				: defaults.orderby || '',
			order: p.has( args.order )
				? p.get( args.order )
				: defaults.order || 'asc',
			after: p.get( args.after ) || '',
			filters,
		};
	}

	// The URL a toolbar form submits to (GET), without the search when it travels apart.
	function formUrl( form, state, dropSearch ) {
		const url = new URL(
			form.getAttribute( 'action' ) || '',
			root.location ? root.location.href : 'http://localhost/'
		);
		url.search = '';
		const data = new root.FormData( form );
		// A select left on its first option "0" ("All courses", "Any job role") stays out of the address.
		// form.elements: also the page size of the footer, owned through its form attribute.
		const any = Array.from( form.elements || [] )
			.filter(
				( s ) =>
					s.tagName === 'SELECT' &&
					s.name &&
					s.selectedIndex === 0 &&
					s.value === '0'
			)
			.map( ( s ) => s.name );
		data.forEach( ( value, name ) => {
			if ( value === '' || any.indexOf( name ) > -1 ) {
				return;
			}
			if ( dropSearch && state.args && name === state.args.search ) {
				return;
			}
			url.searchParams.append( name, value );
		} );
		return url.toString();
	}

	function searchInput( frame ) {
		return frame.querySelector( '[data-rl-search="get"]' );
	}

	// Shows the JavaScript-only tools and applies the stored column choice and density.
	function initFrame( frame ) {
		const state = stateOf( frame );
		const table = frame.querySelector( 'table' );
		const pref = prefs( state.id );
		frame.querySelectorAll( '[data-rl-js]' ).forEach( ( el ) => {
			el.hidden = false;
		} );
		if ( table && Array.isArray( pref.hide ) ) {
			table.setAttribute(
				'data-rl-hide',
				hiddenIndexes( state.columns, pref.hide )
			);
			frame.querySelectorAll( '[data-rl-column]' ).forEach( ( box ) => {
				box.checked =
					pref.hide.indexOf( box.getAttribute( 'data-rl-column' ) ) <
					0;
			} );
			columnsLabel( frame );
		}
		const density = frame.querySelector( '[data-rl-density]' );
		if ( table && density ) {
			const compact = !! pref.compact;
			table.classList.toggle( 'rooster-lms-table--compact', compact );
			density.setAttribute( 'aria-pressed', compact ? 'true' : 'false' );
		}
		const summary = frame.querySelector( SUMMARY );
		if ( summary ) {
			summary.setAttribute( 'tabindex', '-1' );
		}
		// A box ticked before the script ran (or kept by the browser on a reload) shows the bar.
		updateBulk( frame, true );
		// The page as loaded (a view link, a reload, a no-JS submit): the admin bar's language links drop rl_lang and
		// the header switch keeps the sort, filters and page shown.
		if ( state.lang && root.URL ) {
			relinkLanguages( new URL( root.location.href ) );
		}
		frame.setAttribute( 'data-rl-ready', '1' );
		frame.setAttribute( 'data-ready', '' );
	}

	function init( doc ) {
		( doc || root.document ).querySelectorAll( FRAME ).forEach( initFrame );
	}

	// Replaces the parts of a frame with an R64 fragment.
	function apply( frame, res ) {
		const table = frame.querySelector( 'table' );
		if ( table ) {
			table.tHead.innerHTML = res.thead;
			table.tBodies[ 0 ].innerHTML = res.tbody;
		}
		// The whole list for the local filters (library 0.48.0): the answer's, or none.
		const old = frame.querySelector( 'template[data-ra-rows]' );
		if ( old ) {
			old.remove();
		}
		const scroll = table && table.parentNode;
		if ( res.whole && scroll ) {
			scroll.insertAdjacentHTML( 'afterend', res.whole );
		}
		const pager = frame.querySelector( '.rooster-lms-table__pager-slot' );
		if ( pager ) {
			pager.innerHTML = res.pager;
		}
		const chips = frame.querySelector( '.rooster-lms-table__chips-slot' );
		if ( chips ) {
			chips.innerHTML = res.chips;
		}
		const summary = frame.querySelector( SUMMARY );
		if ( summary ) {
			summary.textContent = res.summary;
		}
		frame.setAttribute( 'data-rl-state', JSON.stringify( res.state ) );
		const select = frame.querySelector( '[data-rl-state-key="per_page"]' );
		if ( select ) {
			select.value = String( res.state.per_page );
		}
		frame.querySelectorAll( '[data-rl-select-all]' ).forEach( ( box ) => {
			box.checked = false;
		} );
		const input = searchInput( frame );
		// The views' filter (data-rl-views) is not one "Clear filters" clears.
		const views = frame.getAttribute( 'data-rl-views' ) || '';
		const filtered =
			Object.keys( res.state.filters || {} ).filter(
				( k ) => k !== views
			).length > 0 || !! ( input && input.value.trim() );
		frame
			.querySelectorAll( '[data-rl-clear]' )
			.forEach( ( a ) => setOff( a, ! filtered ) );
		updateBulk( frame, true );
		if ( search() ) {
			// New rows: the client search reads them again and re-applies a term typed meanwhile.
			search().refresh( frame );
			const typed = searchInput( frame );
			if (
				typed &&
				typed.value.trim() &&
				! search().filter( frame, typed ) &&
				typed.value.trim() !== ( res.state.search || '' )
			) {
				// Typed while this answer was on its way (filtered on the client then), but the list is no longer
				// whole on the page: the server searches the latest term.
				const host = liveHost( typed );
				if ( host ) {
					scheduleSearch( host, typed );
				}
			}
		}
	}

	// Shows or hides a Clear control: the table's own link (no reserved place: hidden), or a report's Clear button
	// in its reserved place (data-rl-off).
	function setOff( el, off ) {
		if ( ! el.classList.contains( 'rooster-lms-button' ) ) {
			el.hidden = off;
			return;
		}
		if ( off ) {
			el.setAttribute( 'data-rl-off', '1' );
			el.setAttribute( 'aria-hidden', 'true' );
			el.setAttribute( 'tabindex', '-1' );
		} else {
			el.removeAttribute( 'data-rl-off' );
			el.removeAttribute( 'aria-hidden' );
			el.removeAttribute( 'tabindex' );
		}
	}

	function showError( frame ) {
		const summary = frame.querySelector( SUMMARY );
		if ( ! summary ) {
			return;
		}
		summary.textContent = '';
		const kit = kitUi();
		if ( kit && summary.hasAttribute( 'data-rl-table-summary' ) ) {
			// The kit's inline notice in the footer's summary (the next answer's summary replaces it).
			summary.appendChild(
				kit.notice( i18n( frame, 'error' ), 'destructive', {
					inline: true,
				} )
			);
			return;
		}
		const note = root.document.createElement( 'span' );
		note.className = 'rooster-lms-notice rooster-lms-notice--destructive';
		note.setAttribute( 'role', 'alert' );
		note.textContent = i18n( frame, 'error' );
		summary.appendChild( note );
	}

	// Fetches the page named by a URL (rest mode) and swaps it in. Stale answers are dropped. opts.search: a typed
	// search (Track B P3, P4): while a request is in flight it waits and the latest term goes when that one settles
	// (the server cannot stop an aborted request), and a remembered answer is applied without a request; any other
	// navigation aborts the one in flight, drops a waiting search and clears the memo.
	function fetchInto( frame, href, opts ) {
		opts = opts || {};
		const engine = search();
		if ( opts.search ) {
			if ( controllers.has( frame ) ) {
				queued.set( frame, href );
				return Promise.resolve();
			}
		} else {
			queued.delete( frame );
			if ( engine ) {
				engine.forget( frame );
			}
		}
		const state = stateOf( frame );
		const next = stateFromUrl( state, href );
		const input = searchInput( frame );
		const term = input ? input.value : searches.get( frame ) || '';
		next.search = term;
		next.hash = state.hash || '';
		searches.set( frame, term.trim() );
		const hit = opts.search && engine ? engine.recall( frame, next ) : null;
		if ( hit ) {
			apply( frame, hit );
			return Promise.resolve();
		}
		const seq = ++sequence;
		frame.setAttribute( 'data-rl-seq', String( seq ) );
		frame.setAttribute( 'aria-busy', 'true' );
		const apiFetch = root.wp && root.wp.apiFetch;
		if ( ! apiFetch ) {
			root.location.assign( href );
			return Promise.resolve();
		}
		const previous = controllers.get( frame );
		if ( previous ) {
			previous.abort();
		}
		const controller =
			typeof root.AbortController === 'function'
				? new root.AbortController()
				: null;
		controllers.set( frame, controller );
		const parts = Object.values( partsOf( frame ) );
		lock( parts );
		const request = {
			path: '/rooster-lms/v1/tables/' + encodeURIComponent( state.id ),
			method: 'POST',
			data: {
				state: next,
				context: state.context || {},
				known_total:
					typeof state.total === 'number' ? state.total : null,
			},
		};
		// A chrome screen asks for the admin chrome kit's markup (the head, the pager), as its first paint printed it.
		if (
			root.document.body &&
			root.document.body.classList.contains( 'rooster-admin-has-chrome' )
		) {
			request.data.kit = 1;
		}
		// The language the page showed its names and titles in (the viewer's): the next pages keep it.
		if ( state.lang ) {
			request.data.lang = state.lang;
		}
		if ( controller ) {
			request.signal = controller.signal;
		}
		return apiFetch( request )
			.then( ( res ) => {
				if ( frame.getAttribute( 'data-rl-seq' ) !== String( seq ) ) {
					return;
				}
				if ( engine ) {
					engine.remember( frame, next, res );
				}
				apply( frame, res );
				settle( parts );
				if ( root.history && root.history.replaceState ) {
					const url = new URL( href, root.location.href );
					if ( state.args && state.args.search ) {
						url.searchParams.delete( state.args.search );
					}
					// A page past the last comes back as the last: the address names it.
					if ( res.state.page < next.page ) {
						url.searchParams.set( state.args.page, res.state.page );
					}
					root.history.replaceState(
						root.history.state,
						'',
						url.toString()
					);
					relinkLanguages( url );
				}
				focusAfter( frame, opts || {} );
			} )
			.catch( () => {
				if ( frame.getAttribute( 'data-rl-seq' ) === String( seq ) ) {
					parts.forEach( ( el ) => {
						el.style.minHeight = '';
					} );
					showError( frame );
				}
			} )
			.finally( () => {
				if ( frame.getAttribute( 'data-rl-seq' ) === String( seq ) ) {
					frame.removeAttribute( 'aria-busy' );
				}
				if ( controllers.get( frame ) === controller ) {
					controllers.delete( frame );
					const later = queued.get( frame );
					if ( later ) {
						queued.delete( frame );
						fetchInto( frame, later, { search: true } );
					}
				}
			} );
	}

	// The admin bar's language links (WPML, Polylang) follow the view shown in place, as Blocks\LanguageUrls does; the
	// header card's language switch too (its rl_lang kept), so switching keeps the sort, filters and page shown.
	function relinkLanguages( url ) {
		root.document
			.querySelectorAll( '.rooster-lms-lang-bar a[data-lang]' )
			.forEach( ( a ) => {
				const link = new URL( a.href, url );
				// Only a switch of the same screen (wp-admin's page argument).
				if (
					link.pathname !== url.pathname ||
					link.searchParams.get( 'page' ) !==
						url.searchParams.get( 'page' )
				) {
					return;
				}
				const next = new URL( url );
				next.searchParams.set(
					'rl_lang',
					a.getAttribute( 'data-lang' )
				);
				a.href = next;
			} );
		root.document
			.querySelectorAll(
				'#wp-admin-bar-WPML_ALS a, #wp-admin-bar-languages a'
			)
			.forEach( ( a ) => {
				const link = new URL( a.href, url );
				const lang = link.searchParams.get( 'lang' );
				if ( lang && link.pathname === url.pathname ) {
					const next = new URL( url );
					next.searchParams.delete( 'rl_lang' );
					next.searchParams.set( 'lang', lang );
					if ( link.searchParams.has( 'admin_bar' ) ) {
						next.searchParams.set( 'admin_bar', 1 );
					}
					a.href = next;
				}
			} );
	}

	function focusAfter( frame, opts ) {
		if ( opts.sort ) {
			const link = frame.querySelector(
				'[data-rl-sort="' + opts.sort + '"]'
			);
			if ( link ) {
				link.focus();
			}
		} else if ( opts.focus === 'summary' ) {
			const summary = frame.querySelector( SUMMARY );
			if ( summary ) {
				summary.focus();
			}
		}
	}

	// Moves a frame to the state of a URL, by its mode.
	function navigate( frame, href, opts ) {
		const mode = frame.getAttribute( 'data-rl-mode' );
		if ( mode === 'rest' ) {
			return fetchInto( frame, href, opts );
		}
		if ( mode === 'router' ) {
			return live( liveHost( frame ) || frame, {
				url: href,
				...( opts || {} ),
			} );
		}
		root.location.assign( href );
		return undefined;
	}

	// ── Live refresh (filters, chips, search, sort, pages: in place, never a page load) ─────────────────────────

	// The live host of an element: the outermost [data-rl-live-host] (a block whose parts around the table refresh
	// together, e.g. org-progress), else its frame.
	function liveHost( el ) {
		let host =
			el && el.closest ? el.closest( '[data-rl-live-host]' ) : null;
		while ( host && host.parentElement ) {
			const up = host.parentElement.closest( '[data-rl-live-host]' );
			if ( ! up ) {
				break;
			}
			host = up;
		}
		return host || ( el && el.closest ? el.closest( FRAME ) : null );
	}

	// How a host refreshes: rest (R64 fragments), html (the page fetched again, its parts swapped), local, none.
	function modeOf( host ) {
		if ( ! host ) {
			return 'none';
		}
		if ( ! host.matches( FRAME ) ) {
			return 'html';
		}
		const mode = host.getAttribute( 'data-rl-mode' );
		return mode === 'router' ? 'html' : mode;
	}

	function framesOf( host ) {
		return host.matches( FRAME )
			? [ host ]
			: Array.from( host.querySelectorAll( FRAME ) );
	}

	// The parts of a host that a refresh swaps ([data-rl-live], the outermost ones), by key.
	function partsOf( host ) {
		const out = {};
		host.querySelectorAll( '[data-rl-live]' ).forEach( ( el ) => {
			const up =
				el.parentElement &&
				el.parentElement.closest( '[data-rl-live]' );
			if ( ! up || ! host.contains( up ) ) {
				out[ el.getAttribute( 'data-rl-live' ) ] = el;
			}
		} );
		return out;
	}

	// Keeps the parts at their height while new rows load, so nothing above or below moves.
	function lock( els ) {
		els.forEach( ( el ) => {
			const h = el.offsetHeight;
			if ( h > 0 ) {
				el.style.minHeight = h + 'px';
			}
		} );
	}

	// Releases the height of swapped parts: at once right after the visitor's own input (a shift then is expected
	// and not counted), else at the next pointer or key press.
	function settle( els ) {
		if ( Date.now() - lastInput < 450 ) {
			els.forEach( ( el ) => {
				el.style.minHeight = '';
			} );
			return;
		}
		pending = pending.concat( els );
	}

	function onUserInput() {
		lastInput = Date.now();
		if ( pending.length ) {
			const els = pending;
			pending = [];
			els.forEach( ( el ) => {
				el.style.minHeight = '';
			} );
		}
	}

	function setBusy( host, on ) {
		[ host ].concat( framesOf( host ) ).forEach( ( el ) => {
			if ( on ) {
				el.setAttribute( 'aria-busy', 'true' );
			} else {
				el.removeAttribute( 'aria-busy' );
			}
		} );
	}

	// Sends a search typed into a field of a host (debounced; at least two characters, an empty field resets).
	function scheduleSearch( host, input ) {
		root.clearTimeout( timers.get( host ) );
		const term = input.value.trim();
		if ( term.length > 0 && term.length < SEARCH_MIN ) {
			return;
		}
		timers.set(
			host,
			root.setTimeout( () => {
				if ( searches.get( host ) === term ) {
					return;
				}
				searches.set( host, term );
				const mode = modeOf( host );
				if ( mode === 'rest' || liveSearch( host ) ) {
					fetchInto(
						host,
						formUrl( input.form, stateOf( host ), true ),
						{ search: true }
					);
				} else if ( mode === 'html' ) {
					live( host, {
						url:
							input.getAttribute( 'data-rl-search' ) === 'post'
								? null
								: formUrl( input.form, {}, false ),
						form: input.form,
						search: true,
					} );
				}
			}, SEARCH_DELAY )
		);
	}

	// Client sort of a local table on a column (data-sort-value or the cell text).
	function sortLocal( frame, th ) {
		const table = frame.querySelector( 'table' );
		const body = table && table.tBodies[ 0 ];
		if ( ! body ) {
			return;
		}
		const index = Array.prototype.indexOf.call(
			th.parentNode.children,
			th
		);
		const dir = th.getAttribute( 'aria-sort' ) === 'ascending' ? -1 : 1;
		th.parentNode.querySelectorAll( '[aria-sort]' ).forEach( ( other ) => {
			other.setAttribute( 'aria-sort', 'none' );
		} );
		th.setAttribute( 'aria-sort', dir === 1 ? 'ascending' : 'descending' );
		const value = ( tr ) => {
			const cell = tr.children[ index ];
			if ( ! cell ) {
				return '';
			}
			const v = cell.getAttribute( 'data-sort-value' );
			return ( v !== null ? v : cell.textContent ).trim();
		};
		const rows = Array.prototype.filter.call(
			body.rows,
			( tr ) => ! tr.classList.contains( 'rooster-lms-table__empty' )
		);
		// Blanks stay last in both directions.
		rows.sort( ( a, b ) => {
			const x = value( a );
			const y = value( b );
			return x === '' || y === ''
				? compare( x, y )
				: dir * compare( x, y );
		} );
		rows.forEach( ( tr ) => body.appendChild( tr ) );
	}

	/**
	 * UI wave 2 (the owner: "homogenize it"): the Columns button says "Columns 7 of 8", as the library's chooser does:
	 * the columns always shown and the boxes ticked, of them all (UI\DataTable::columns_tool()'s words and count).
	 *
	 * @param {Element} scope The frame or tree holding the Columns tool.
	 */
	function columnsLabel( scope ) {
		const button = scope.querySelector( '[data-rl-columns-words]' );
		if ( ! button ) {
			return;
		}
		const boxes = scope.querySelectorAll( '[data-rl-column]' );
		const fixed =
			parseInt( button.getAttribute( 'data-rl-columns-fixed' ), 10 ) || 0;
		const shown =
			fixed +
			Array.prototype.filter.call( boxes, ( box ) => box.checked ).length;
		const node = button.lastChild;
		if ( node && node.nodeType === 3 ) {
			node.nodeValue = button
				.getAttribute( 'data-rl-columns-words' )
				.replace( '%1$s', String( shown ) )
				.replace( '%2$s', String( fixed + boxes.length ) );
		}
	}

	function savedHide( frame ) {
		const hide = [];
		frame.querySelectorAll( '[data-rl-column]' ).forEach( ( box ) => {
			if ( ! box.checked ) {
				hide.push( box.getAttribute( 'data-rl-column' ) );
			}
		} );
		return hide;
	}

	// The bulk bar in the table head (ADMIN-CARDS-CONTRACT 15.6): shown over the head row while rows are selected
	// (the head keeps its height), the select-all box checked or mixed, the sort links out of the tab order, the count
	// announced. reset: a new head or new rows came in (nothing announced).
	function updateBulk( frame, reset ) {
		const bar = frame.querySelector( '.rooster-lms-table__bulk' );
		if ( ! bar ) {
			return;
		}
		const boxes = frame.querySelectorAll( 'input[name="rl_ids[]"]' );
		const n = frame.querySelectorAll(
			'input[name="rl_ids[]"]:checked'
		).length;
		const all = frame.querySelector( '[data-rl-select-all]' );
		if ( all ) {
			all.checked = n > 0 && n === boxes.length;
			all.indeterminate = n > 0 && n < boxes.length;
		}
		const doc = root.document;
		if ( n === 0 && bar.contains( doc.activeElement ) && all ) {
			all.focus();
		}
		bar.hidden = n === 0;
		const row = bar.closest( 'tr' );
		if ( row ) {
			row.classList.toggle( 'is-bulk', n > 0 );
			row.querySelectorAll( 'a[data-rl-sort]' ).forEach(
				( link ) => {
					if ( n > 0 ) {
						link.setAttribute( 'tabindex', '-1' );
					} else {
						link.removeAttribute( 'tabindex' );
					}
				}
			);
		}
		const text = ( i18n( frame, 'selected' ) || '%s' ).replace(
			'%s',
			String( n )
		);
		const count = bar.querySelector( '.rooster-lms-table__bulk-count' );
		if ( count ) {
			count.textContent = text;
		}
		const status = frame.querySelector( '.rooster-lms-table__bulk-status' );
		const before = parseInt(
			frame.getAttribute( 'data-rl-bulk-n' ) || '0',
			10
		);
		frame.setAttribute( 'data-rl-bulk-n', String( n ) );
		if ( status ) {
			if ( reset ) {
				status.textContent = '';
			} else if ( n > 0 ) {
				status.textContent = text;
			} else if ( before > 0 ) {
				status.textContent = i18n( frame, 'cleared' );
			}
		}
	}

	// "Clear selection" and Escape in the bulk bar: every box unticked, the bar hidden, the focus on select-all.
	function clearSelection( frame ) {
		frame
			.querySelectorAll( 'input[name="rl_ids[]"]:checked' )
			.forEach( ( box ) => {
				box.checked = false;
			} );
		updateBulk( frame );
		const all = frame.querySelector( '[data-rl-select-all]' );
		if ( all ) {
			all.focus();
		}
	}

	// A confirmation in a dialog: the admin chrome kit's on a chrome screen (its Confirm in red for a destructive
	// action), else a rooster-lms-dialog; resolves true on Confirm.
	function confirmDialog( frame, message, destructive ) {
		const doc = root.document;
		const kit = kitUi();
		const dialog = doc.createElement( 'dialog' );
		dialog.className = kit
			? 'rooster-admin-dialog rooster-admin-dialog--kit' +
			  ( destructive ? ' is-destructive' : '' )
			: 'rooster-lms rooster-lms-dialog';
		const form = doc.createElement( 'form' );
		form.method = 'dialog';
		const body = doc.createElement( 'div' );
		body.className = kit
			? 'rooster-admin-dialog__body'
			: 'rooster-lms-dialog__body';
		const text = doc.createElement( 'p' );
		text.textContent = message;
		body.appendChild( text );
		const foot = doc.createElement( 'div' );
		foot.className = kit
			? 'rooster-admin-dialog__footer'
			: 'rooster-lms-dialog__footer';
		let cancel;
		let ok;
		if ( kit ) {
			cancel = kit.button( i18n( frame, 'cancel' ), {
				type: 'submit',
				attrs: { value: 'cancel' },
			} );
			ok = kit.button( i18n( frame, 'confirm' ), {
				variant: destructive ? 'destructive' : 'primary',
				type: 'submit',
				attrs: { value: 'confirm' },
			} );
		} else {
			cancel = doc.createElement( 'button' );
			cancel.value = 'cancel';
			cancel.className = 'rooster-lms-button rooster-lms-button--outline';
			cancel.textContent = i18n( frame, 'cancel' );
			ok = doc.createElement( 'button' );
			ok.value = 'confirm';
			ok.className = 'rooster-lms-button rooster-lms-button--primary';
			ok.textContent = i18n( frame, 'confirm' );
		}
		foot.appendChild( cancel );
		foot.appendChild( ok );
		form.appendChild( body );
		form.appendChild( foot );
		dialog.appendChild( form );
		// On a chrome screen inside the page's chrome wrapper, where the kit's dialogs are printed.
		const host = ( kit && frame.closest( '.rooster-admin' ) ) || doc.body;
		dialog.setAttribute( 'data-rooster-ui', 'rooster-lms/table/confirm' ); // Contract C12.
		host.appendChild( dialog );
		const opener = doc.activeElement;
		return new Promise( ( resolve ) => {
			dialog.addEventListener( 'close', () => {
				const yes = dialog.returnValue === 'confirm';
				dialog.remove();
				if ( opener && opener.focus ) {
					opener.focus();
				}
				resolve( yes );
			} );
			dialog.showModal(); // Every supported browser has it: never the browser's own dialog (FB10).
			ok.focus();
		} );
	}

	function exportFile( frame, button ) {
		const state = stateOf( frame );
		const map = json( button, 'data-rl-map', {} );
		const data = {
			format: button.getAttribute( 'data-rl-format' ),
		};
		if ( state.orderby ) {
			data.orderby = state.orderby;
			data.order = state.order;
		}
		const input = searchInput( frame );
		const search = input ? input.value : searches.get( frame ) || '';
		if ( search ) {
			data.search = search;
		}
		Object.keys( state.filters || {} ).forEach( ( key ) => {
			data[ map[ key ] || key ] = state.filters[ key ];
		} );
		const apiFetch = root.wp && root.wp.apiFetch;
		if ( ! apiFetch ) {
			return Promise.resolve();
		}
		button.setAttribute( 'aria-busy', 'true' );
		return apiFetch( {
			path:
				'/rooster-lms/v1/' +
				button.getAttribute( 'data-rl-export' ).replace( /^\/+/, '' ),
			method: 'POST',
			data,
		} )
			.then( ( res ) => {
				if ( res && res.url ) {
					root.location.assign( res.url );
				}
			} )
			.catch( () => showError( frame ) )
			.finally( () => button.removeAttribute( 'aria-busy' ) );
	}

	// An export link's filters, sort and search set to the table's current ones (the academy's Admissions export, 6 Nov
	// 2026): the filters and the sort from the address (rest mode keeps it current, replaceState), the search from its
	// box (never in the address). A filter left empty leaves the link.
	function refreshExportLink( frame, link ) {
		const args = stateOf( frame ).args;
		if ( ! args || ! root.URL ) {
			return;
		}
		try {
			const url = new URL( link.href, root.location.href );
			const here = new URL( root.location.href ).searchParams;
			Object.keys( args.filters || {} )
				.map( ( key ) => args.filters[ key ] )
				.concat( [ args.orderby, args.order ] )
				.filter( Boolean )
				.forEach( ( name ) => {
					[ name, name + '[]' ].forEach( ( n ) => {
						url.searchParams.delete( n );
						here.getAll( n ).forEach( ( v ) =>
							url.searchParams.append( n, v )
						);
					} );
				} );
			if ( args.search ) {
				const input = searchInput( frame );
				const typed = input ? input.value : searches.get( frame ) || '';
				url.searchParams.delete( args.search );
				if ( typed ) {
					url.searchParams.set( args.search, typed );
				}
			}
			link.href = url.toString();
		} catch ( e ) {}
	}

	function closeMenus( except ) {
		root.document
			.querySelectorAll( '[data-rl-columns][aria-expanded="true"]' )
			.forEach( ( button ) => {
				if ( button !== except ) {
					button.setAttribute( 'aria-expanded', 'false' );
					const menu = root.document.getElementById(
						button.getAttribute( 'aria-controls' )
					);
					if ( menu ) {
						menu.hidden = true;
					}
				}
			} );
	}

	function onClick( event ) {
		const target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}
		if ( ! target.closest( '.rooster-lms-table__columns' ) ) {
			closeMenus( null );
		}
		// The submit button of a search pager (browsers without SubmitEvent.submitter).
		clicked = target.closest( 'button[type="submit"][name]' );
		const frame = target.closest( FRAME );
		if ( ! frame ) {
			onLink( event );
			return;
		}
		const columns = target.closest( '[data-rl-columns]' );
		if ( columns ) {
			const open = columns.getAttribute( 'aria-expanded' ) !== 'true';
			closeMenus( columns );
			columns.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			const menu = root.document.getElementById(
				columns.getAttribute( 'aria-controls' )
			);
			if ( menu ) {
				menu.hidden = ! open;
				const first = open && menu.querySelector( 'input' );
				if ( first ) {
					first.focus();
				}
			}
			return;
		}
		const density = target.closest( '[data-rl-density]' );
		if ( density ) {
			const table = frame.querySelector( 'table' );
			const compact = density.getAttribute( 'aria-pressed' ) !== 'true';
			density.setAttribute( 'aria-pressed', compact ? 'true' : 'false' );
			if ( table ) {
				table.classList.toggle( 'rooster-lms-table--compact', compact );
			}
			const state = stateOf( frame );
			const pref = prefs( state.id );
			pref.compact = compact;
			savePrefs( state.id, pref );
			return;
		}
		if ( target.closest( '[data-rl-bulk-clear]' ) ) {
			event.preventDefault();
			clearSelection( frame );
			return;
		}
		// An export link (ExportLink::URL) names the filters of the page it was drawn on; R64 redraws the rows and
		// never the toolbar, so the file followed the old filters. They go on the link from the address now.
		const exportLink = target.closest( 'a[data-rl-export-url]' );
		if ( exportLink ) {
			refreshExportLink( frame, exportLink );
		}
		// The library's export (0.76.0, columns => visible): a link naming the request's columns argument
		// (data-rl-export-columns) gets the shown columns' keys, in their order, before it is followed.
		const columnsLink = target.closest( 'a[data-rl-export-columns]' );
		if ( columnsLink ) {
			const state = stateOf( frame );
			const hide = prefs( state.id ).hide;
			const shown = (
				Array.isArray( state.columns ) ? state.columns : []
			)
				.filter( ( column ) => {
					if ( ! column || ! column.key ) {
						return false;
					}
					if ( Array.isArray( hide ) ) {
						return ! (
							column.hideable && hide.indexOf( column.key ) > -1
						);
					}
					return false !== column.visible;
				} )
				.map( ( column ) => column.key );
			try {
				const url = new URL( columnsLink.href, root.location.href );
				url.searchParams.set(
					columnsLink.getAttribute( 'data-rl-export-columns' ),
					shown.join( ',' )
				);
				columnsLink.href = url.toString();
			} catch ( e ) {}
			return;
		}
		const exporter = target.closest( '[data-rl-export]' );
		if ( exporter ) {
			event.preventDefault();
			exportFile( frame, exporter );
			return;
		}
		const confirmer = target.closest(
			'button[name="rl_bulk"][data-rl-confirm]'
		);
		if ( confirmer && ! confirmer.hasAttribute( 'data-rl-confirmed' ) ) {
			event.preventDefault();
			confirmDialog(
				frame,
				confirmer.getAttribute( 'data-rl-confirm' ),
				/--destructive\b/.test( confirmer.className )
			).then( ( yes ) => {
				if ( yes && confirmer.form ) {
					confirmer.setAttribute( 'data-rl-confirmed', '1' );
					if ( confirmer.form.requestSubmit ) {
						confirmer.form.requestSubmit( confirmer );
					} else {
						confirmer.click();
					}
					confirmer.removeAttribute( 'data-rl-confirmed' );
				}
			} );
			return;
		}
		onLink( event );
	}

	// A sort head, page link, chip or Clear button: applied in place (rest and live hosts), sorted on the client
	// (local), or followed (none).
	function onLink( event ) {
		const target = event.target;
		const link = target.closest(
			'a[data-rl-sort], .rooster-lms-table__pager a, .rooster-admin-pager a, a.rooster-lms-table__chip, a[data-rl-clear]'
		);
		if ( ! link || event.defaultPrevented || event.button > 0 ) {
			return;
		}
		if (
			event.metaKey ||
			event.ctrlKey ||
			event.shiftKey ||
			event.altKey
		) {
			return;
		}
		const frame = link.closest( FRAME );
		const host = liveHost( link );
		const mode = modeOf( host );
		if (
			mode === 'local' &&
			frame &&
			link.hasAttribute( 'data-rl-sort' )
		) {
			event.preventDefault();
			sortLocal( frame, link.closest( 'th' ) );
			return;
		}
		// The whole list in the frame's template (the kit's local table): a page or an order it answers, no request.
		if ( frame && search() && search().localView && stateOf( frame ).local ) {
			const state = stateOf( frame );
			const key = link.getAttribute( 'data-rl-sort' );
			let change = null;
			if ( key ) {
				change = {
					orderby: key,
					order: state.orderby === key && state.order === 'asc' ? 'desc' : 'asc',
					page: 1,
				};
			} else if ( link.closest( '.rooster-lms-table__pager, .rooster-admin-pager' ) ) {
				const url = new URL( link.href, root.location.href );
				const page =
					parseInt( link.getAttribute( 'data-ra-page' ), 10 ) ||
					parseInt( url.searchParams.get( ( state.args || {} ).page ) || '1', 10 ) ||
					1;
				change = { page };
			}
			if ( change && search().localView( frame, change ) ) {
				event.preventDefault();
				const summary = frame.querySelector( SUMMARY );
				if ( summary && change.page && ! key ) {
					summary.focus( { preventScroll: true } ); // the link went away: the summary takes the focus
				}
				return;
			}
		}
		if ( mode !== 'rest' && mode !== 'html' ) {
			return;
		}
		event.preventDefault();
		const clear = link.getAttribute( 'data-rl-clear' );
		if ( clear ) {
			if ( clear !== 'filters' ) {
				host.querySelectorAll( '[data-rl-search]' ).forEach(
					( input ) => {
						input.value = '';
						searches.set( host, '' );
					}
				);
			}
			if ( mode === 'rest' ) {
				host.querySelectorAll( '[data-rl-filter]' ).forEach(
					( control ) => {
						if ( control.type === 'checkbox' ) {
							control.checked = false;
						} else if ( control.multiple ) {
							Array.prototype.forEach.call(
								control.options,
								( o ) => {
									o.selected = false;
								}
							);
						} else {
							control.value = '';
						}
					}
				);
			}
		}
		const sort = link.getAttribute( 'data-rl-sort' );
		const opts = sort ? { sort } : {};
		if ( clear || link.closest( '.rooster-lms-table__pager, .rooster-admin-pager' ) ) {
			// The link goes away (another page) or out of the tab order (Clear): the summary takes the focus.
			opts.focus = 'summary';
		}
		if ( mode === 'rest' ) {
			navigate( host, link.href, sort ? { sort } : { focus: 'summary' } );
			return;
		}
		live( host, { url: link.href, ...opts } );
	}

	// Whether a changed control is a filter of a toolbar (selects, boxes; never the search field).
	function isFilterControl( target ) {
		return (
			!! target.name &&
			! target.hasAttribute( 'data-rl-search' ) &&
			( target.tagName === 'SELECT' ||
				target.type === 'checkbox' ||
				target.type === 'radio' )
		);
	}

	function onChange( event ) {
		const target = event.target;
		const frame = target && target.closest && target.closest( FRAME );
		if ( ! frame ) {
			if ( target && target.closest ) {
				onFilter( target );
			}
			return;
		}
		if ( target.hasAttribute( 'data-rl-column' ) ) {
			const state = stateOf( frame );
			const hide = savedHide( frame );
			const table = frame.querySelector( 'table' );
			if ( table ) {
				table.setAttribute(
					'data-rl-hide',
					hiddenIndexes( state.columns, hide )
				);
			}
			const pref = prefs( state.id );
			pref.hide = hide;
			savePrefs( state.id, pref );
			columnsLabel( frame );
			return;
		}
		if ( target.hasAttribute( 'data-rl-select-all' ) ) {
			frame
				.querySelectorAll( 'input[name="rl_ids[]"]' )
				.forEach( ( box ) => {
					box.checked = target.checked;
				} );
			updateBulk( frame );
			return;
		}
		if ( target.name === 'rl_ids[]' ) {
			updateBulk( frame );
			return;
		}
		onFilter( target );
	}

	// A filter, chip box or page size changed: the table refreshes at once, in place.
	function onFilter( target ) {
		const form = target.form;
		if (
			! form ||
			! (
				form.hasAttribute( 'data-rl-toolbar' ) ||
				form.hasAttribute( 'data-rl-live-form' )
			) ||
			! isFilterControl( target )
		) {
			return;
		}
		const host = liveHost( form );
		const mode = modeOf( host );
		if ( mode === 'rest' ) {
			// The kit's local table (library 0.48.0): a filter the rows on the page answer, with no request.
			if ( search() && search().localFilter && search().localFilter( host, form, target ) ) {
				return;
			}
			navigate( host, formUrl( form, stateOf( host ), true ), {} );
		} else if ( mode === 'html' ) {
			// A live table with its whole list on the page (a portal's members): the rows there answer, with no request.
			const frame = form.closest( FRAME );
			if (
				frame &&
				search() &&
				search().localFilter &&
				search().localFilter( frame, form, target )
			) {
				return;
			}
			live( host, { url: formUrl( form, {}, false ) } );
		} else {
			// Local and plain tables: the filters need the server (the Apply button is shown only without JavaScript).
			form.submit();
		}
	}

	function onInput( event ) {
		const target = event.target;
		if (
			! target ||
			! target.matches ||
			! target.matches( '[data-rl-search]' )
		) {
			return;
		}
		const host = liveHost( target );
		const mode = modeOf( host );
		if (
			! host ||
			( mode !== 'html' &&
				! (
					( mode === 'rest' || liveSearch( host ) ) &&
					target.matches( '[data-rl-search="get"]' )
				) )
		) {
			return;
		}
		if ( ! searches.has( host ) ) {
			searches.set( host, target.defaultValue.trim() );
		}
		// The whole list is on the page: filtered here at once, no request (table-search.js).
		if (
			search() &&
			host.matches( FRAME ) &&
			search().filter( host, target )
		) {
			root.clearTimeout( timers.get( host ) );
			return;
		}
		scheduleSearch( host, target );
	}

	function onSubmit( event ) {
		const form = event.target;
		const host = form && form.closest ? liveHost( form ) : null;
		if ( ! host ) {
			return;
		}
		const mode = modeOf( host );
		if ( mode !== 'rest' && mode !== 'html' ) {
			return;
		}
		const input = form.querySelector( '[data-rl-search]' );
		const submitter =
			event.submitter ||
			( clicked && clicked.form === form ? clicked : null );
		clicked = null;
		if (
			form.hasAttribute( 'data-rl-toolbar' ) ||
			form.hasAttribute( 'data-rl-live-form' )
		) {
			event.preventDefault();
			root.clearTimeout( timers.get( host ) );
			if ( input ) {
				searches.set( host, input.value.trim() );
			}
			if ( mode === 'rest' ) {
				navigate( host, formUrl( form, stateOf( host ), true ), {} );
			} else {
				live( host, { url: formUrl( form, {}, false ) } );
			}
			return;
		}
		if (
			mode === 'html' &&
			input &&
			input.matches( '[data-rl-search="post"]' )
		) {
			// The POST search (Enter, the search button, or a page button of the search pager).
			event.preventDefault();
			root.clearTimeout( timers.get( host ) );
			searches.set( host, input.value.trim() );
			const paging = !! ( submitter && submitter.name );
			live( host, {
				url: null,
				form,
				submitter,
				focus: paging ? 'summary' : '',
			} );
		}
	}

	function onKeydown( event ) {
		const target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}
		if ( event.key === 'Escape' ) {
			const bulk = target.closest( '.rooster-lms-table__bulk' );
			if ( bulk && ! bulk.hidden ) {
				const frame = bulk.closest( FRAME );
				if ( frame ) {
					clearSelection( frame );
				}
				return;
			}
			const box = target.closest( '.rooster-lms-table__columns' );
			if ( box ) {
				const button = box.querySelector( '[data-rl-columns]' );
				closeMenus( null );
				if ( button ) {
					button.focus();
				}
			}
			return;
		}
		// Chips are links with role="button": Space activates them like buttons.
		if (
			event.key === ' ' &&
			target.matches &&
			target.matches( 'a.rooster-lms-table__chip' )
		) {
			event.preventDefault();
			target.click();
		}
	}

	function onDialogInput( event ) {
		const target = event.target;
		if (
			! target ||
			! target.matches ||
			! target.matches( '[data-rl-confirm-input]' )
		) {
			return;
		}
		const dialog = target.closest( '[data-rl-confirm-text]' );
		const button = dialog && dialog.querySelector( '[data-rl-confirm]' );
		if ( button ) {
			button.disabled =
				target.value.trim() !==
				dialog.getAttribute( 'data-rl-confirm-text' );
		}
	}

	function listen( doc ) {
		if ( doc.__roosterLmsTable ) {
			return;
		}
		doc.__roosterLmsTable = true;
		doc.addEventListener( 'click', onClick );
		doc.addEventListener( 'change', onChange );
		doc.addEventListener( 'input', onInput );
		doc.addEventListener( 'input', onDialogInput );
		doc.addEventListener( 'submit', onSubmit );
		doc.addEventListener( 'keydown', onKeydown );
		doc.addEventListener( 'pointerdown', onUserInput, true );
		doc.addEventListener( 'keydown', onUserInput, true );
		doc.addEventListener( 'rooster-lms-table:updated', () => init( doc ) );
	}

	return {
		compare,
		hiddenIndexes,
		stateFromUrl,
		formUrl,
		prefs,
		init,
		initFrame,
		listen,
		navigate,
		liveHost,
		partsOf,
		framesOf,
		stateOf,
		showError,
		lock,
		settle,
		setBusy,
		setOff,
		sortLocal,
		updateBulk,
	};
} );
