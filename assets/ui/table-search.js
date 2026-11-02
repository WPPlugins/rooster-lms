/**
 * Rooster LMS data table, instant search and memo (Track B, ADMIN-UI-FOLLOWUP §3 B; classic, after table.js). A list
 * whose rows carry `data-rl-text` (TableDefinition::search_text(): exactly the fields the server's search matches) and
 * whose state says `client` (the whole list is on the page: offset paging, page 1, no search, total ≤ per_page) is
 * filtered here as the visitor types, with no request and no debounce: the rows are cached from the tbody, the ones
 * that do not match are DETACHED (select-all and the bulk bar see only the visible rows), the summary and "Clear
 * filters" follow, nothing reaches the address. The fold is the server's collation (utf8mb4_unicode_520_ci LIKE):
 * lower case, no marks (NFD), final sigma as sigma; ß and ss do not meet, as on the server. Sort, page size, views and
 * filters keep going to the server with the typed term (table.js). The memo keeps the last 20 R64 answers of a frame
 * by state and term (backspacing to an earlier term costs no request); table.js clears it on every navigation that is
 * not a search.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	root.roosterLmsTableSearch = api;
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const MEMO_MAX = 20;
	const caches = new WeakMap();
	const memos = new WeakMap();
	const core = () => root.roosterLmsTable;

	// The server's LIKE under utf8mb4_unicode_520_ci: lower case, marks stripped after NFD, final sigma as sigma. Never
	// ß → ss. The row text keeps its line breaks (one field per line: a term never spans two fields).
	function fold( text ) {
		let s = String( text || '' ).toLowerCase();
		if ( s.normalize ) {
			s = s.normalize( 'NFD' ).replace( /\p{M}+/gu, '' );
		}
		return s.replace( /ς/g, 'σ' );
	}

	// The term as the server reads it (sanitize_text_field): white space runs as one space, trimmed, then folded.
	function term( value ) {
		return fold(
			String( value || '' )
				.replace( /\s+/g, ' ' )
				.trim()
		);
	}

	// The footer's summary line: ours, or on a chrome screen the admin chrome kit's footer's first piece.
	const SUMMARY = '.rooster-lms-table__summary, [data-rl-table-summary]';

	function i18n( frame, key ) {
		try {
			return (
				JSON.parse( frame.getAttribute( 'data-rl-i18n' ) || '{}' )[
					key
				] || ''
			);
		} catch ( e ) {
			return '';
		}
	}

	// The rows of the frame's tbody with their folded text, cached until a fragment arrives (refresh()).
	function cacheOf( frame ) {
		let cache = caches.get( frame );
		if ( cache ) {
			return cache;
		}
		const table = frame.querySelector( 'table' );
		const tbody = table && table.tBodies[ 0 ];
		if ( ! tbody ) {
			return null;
		}
		const rows = Array.prototype.filter.call(
			tbody.rows,
			( tr ) => ! tr.classList.contains( 'rooster-lms-table__empty' )
		);
		cache = {
			tbody,
			rows,
			folded: rows.map( ( tr ) =>
				fold( tr.getAttribute( 'data-rl-text' ) )
			),
		};
		caches.set( frame, cache );
		return cache;
	}

	// New rows came in (an R64 fragment): the next search reads them again.
	function refresh( frame ) {
		caches.delete( frame );
	}

	// Filters the rows of a frame by the field's term. True when handled here: the state says the whole list is on the
	// page (client); false leaves the search to the server.
	function filter( frame, input ) {
		const api = core();
		if (
			api &&
			api.stateOf( frame ).local &&
			frame.querySelector( 'template[data-ra-rows]' ) &&
			localView( frame, { page: 1 } )
		) {
			return true; // the whole list in the template: the term over every page of it
		}
		if ( ! api || ! api.stateOf( frame ).client ) {
			return false;
		}
		const cache = cacheOf( frame );
		if ( ! cache ) {
			return false;
		}
		const needle = term( input.value );
		const matches = ! needle
			? cache.rows
			: cache.rows.filter(
					( tr, i ) => cache.folded[ i ].indexOf( needle ) > -1
			  );
		const tbody = cache.tbody;
		while ( tbody.firstChild ) {
			tbody.removeChild( tbody.firstChild );
		}
		matches.forEach( ( tr ) => tbody.appendChild( tr ) );
		if ( ! matches.length ) {
			const doc = root.document;
			const tr = doc.createElement( 'tr' );
			tr.className = 'rooster-lms-table__empty';
			const td = doc.createElement( 'td' );
			const head = frame.querySelector( 'thead tr' );
			td.colSpan = head ? head.children.length : 1;
			td.textContent = i18n( frame, 'empty' );
			tr.appendChild( td );
			tbody.appendChild( tr );
		}
		const n = String( matches.length );
		const summary = frame.querySelector( SUMMARY );
		if ( summary ) {
			summary.textContent = matches.length
				? i18n( frame, 'showing' )
						.replace( '%1$s', '1' )
						.replace( '%2$s', n )
						.replace( '%3$s', n )
				: i18n( frame, 'none' );
		}
		// "Clear filters" shows for the term or any filter but the views' (as table.js does after a fragment).
		const views = frame.getAttribute( 'data-rl-views' ) || '';
		const filtered =
			!! needle ||
			Object.keys( api.stateOf( frame ).filters || {} ).some(
				( k ) => k !== views
			);
		frame
			.querySelectorAll( '[data-rl-clear]' )
			.forEach( ( a ) => api.setOff( a, ! filtered ) );
		api.updateBulk( frame, true );
		return true;
	}

	// The toolbar form of a frame (its filters, the search, the page size by its form attribute).
	function formOf( frame ) {
		return frame.querySelector( 'form[data-rl-toolbar]' );
	}

	/**
	 * The address of a state of the frame (the server's arguments: the form's filters and page size, then the page
	 * and the order in the definition's names; defaults left out, the search never in it, as the server's links).
	 *
	 * @param {Element} frame Table frame.
	 * @param {Object}  next  State.
	 * @return {string} Address.
	 */
	function urlOf( frame, next ) {
		const api = core();
		const kit = root.roosterAdminTable;
		const form = formOf( frame );
		const args = next.args || {};
		const defaults = next.defaults || {};
		const base =
			form && api.formUrl
				? api.formUrl( form, next, true )
				: root.location.href;
		const change = {};
		if ( args.page ) {
			change[ args.page ] = next.page > 1 ? next.page : '';
		}
		const own =
			next.orderby === defaults.orderby && next.order === defaults.order;
		if ( args.orderby ) {
			change[ args.orderby ] = own ? '' : next.orderby;
		}
		if ( args.order ) {
			change[ args.order ] = own ? '' : next.order;
		}
		return kit.address( base, change );
	}

	// Whether a row carries Interactivity directives besides its namespace and region (it must be hydrated).
	function directed( tr ) {
		return /\sdata-wp-(?!interactive|router-region|context)[a-z]/.test(
			tr.outerHTML
		);
	}

	let stamps = 0;

	// The sorted header of a local view, in the frame or in the copy of its rows part the router renders.
	function sortHeaders( frame, scope, next ) {
		const doc = root.document;
		scope.querySelectorAll( 'thead a[data-rl-sort]' ).forEach( ( a ) => {
			const k = a.getAttribute( 'data-rl-sort' );
			const on = k === next.orderby;
			const th = a.closest( 'th' );
			if ( th ) {
				th.setAttribute(
					'aria-sort',
					on && next.order === 'desc' ? 'descending' : ( on && 'ascending' ) || 'none'
				);
			}
			if ( a.classList.contains( 'rooster-admin-table__sort' ) ) {
				a.classList.toggle( 'is-on', on );
			}
			a.querySelectorAll( '.screen-reader-text' ).forEach( ( sr ) => sr.remove() );
			if ( on ) {
				const sr = doc.createElement( 'span' );
				sr.className = 'screen-reader-text';
				sr.textContent = i18n( frame, next.order === 'desc' ? 'desc' : 'asc' );
				const icon = a.querySelector( 'svg, .rooster-lms-table__sort-icon' );
				a.insertBefore( sr, icon || null );
			}
			a.href = urlOf(
				frame,
				Object.assign( {}, next, {
					orderby: k,
					order: on && next.order === 'asc' ? 'desc' : 'asc',
					page: 1,
				} )
			);
		} );
	}

	/**
	 * The kit's local table (library 0.48.0 to 0.50.0: the whole engine): with the whole list in the frame's template
	 * (state.local), a local filter, the typed term, a column the definition orders there (state.sorts), the page or
	 * the page size is answered here through the library's view(): the page's rows go into the tbody; the state, the
	 * summary, the pager, the sorted header, "Clear filters", the bulk bar and the address follow. False leaves the
	 * change to the server (no template, the library not loaded, an option the list does not hold, a column it does
	 * not order, a typed term on rows without search text).
	 *
	 * @param {Element} frame  Table frame.
	 * @param {Object}  change What changes: filters, page, per_page, orderby, order (the rest stays).
	 * @return {boolean} Handled.
	 */
	function localView( frame, change ) {
		const api = core();
		const kit = root.roosterAdminTable;
		const state = api ? api.stateOf( frame ) : null;
		const template = frame.querySelector( 'template[data-ra-rows]' );
		if ( ! kit || ! kit.view || ! state || ! state.local || ! template ) {
			return false;
		}
		const next = Object.assign( {}, state, change || {} );
		const filters = Object.assign( {}, next.filters || {} );
		const local = state.local;
		// An option the whole list does not hold ("Former learners"): the server answers.
		const held = Object.keys( local ).every(
			( k ) =>
				! Object.prototype.hasOwnProperty.call( filters, k ) ||
				( local[ k ] || [] ).indexOf( String( filters[ k ] ) ) < 0
		);
		if ( ! held ) {
			return false;
		}
		// A column the template is not in the order of: the definition must order it here (state.sorts).
		const listed = state.listed || { orderby: state.orderby, order: state.order }; // the order the template is in
		const sorts = state.sorts || {};
		let sort = null;
		if (
			next.orderby &&
			( next.orderby !== listed.orderby || next.order !== listed.order )
		) {
			const how = sorts[ next.orderby ];
			if ( ! how ) {
				return false;
			}
			sort = {
				key: next.orderby,
				dir: next.order === 'desc' ? 'desc' : 'asc',
				type: how.type || 'text',
				tie: how.tie || '',
			};
		}
		const input = frame.querySelector( '[data-rl-search]' );
		const typed = input ? input.value.trim() : '';
		const first = template.content && template.content.querySelector( 'tr' );
		if (
			typed &&
			first &&
			! first.getAttribute( 'data-rl-text' ) &&
			! first.getAttribute( 'data-ra-text' )
		) {
			return false;
		}
		// Only the local filters are matched: the template holds the rows the server's filters already allow.
		const asked = {};
		Object.keys( local ).forEach( ( k ) => {
			if ( Object.prototype.hasOwnProperty.call( filters, k ) ) {
				asked[ k ] = filters[ k ];
			}
		} );
		const view = kit.view( template, {
			filters: asked,
			typed,
			sort,
			paged: next.page,
			size: next.per_page,
		} );
		const doc = root.document;
		const table = frame.querySelector( 'table' );
		const part = table.closest( '[data-rl-live]' );
		const live = root.roosterLmsTableLive;
		// Rows with Interactivity directives (a portal's row buttons) in a router region are built on a copy of their part
		// and rendered by the router, which hydrates them as it does a fetched page's; other rows go into the tbody here.
		const routed = !! (
			part &&
			frame.contains( part ) &&
			part.hasAttribute( 'data-wp-router-region' ) &&
			live &&
			live.route &&
			view.rows.some( directed )
		);
		const scope = routed ? part.cloneNode( true ) : frame;
		const tbody = scope.querySelector( 'table' ).tBodies[ 0 ];
		while ( tbody.firstChild ) {
			tbody.removeChild( tbody.firstChild );
		}
		view.rows.forEach( ( tr ) => tbody.appendChild( tr ) );
		if ( ! view.rows.length ) {
			const tr = doc.createElement( 'tr' );
			tr.className = 'rooster-lms-table__empty';
			const td = doc.createElement( 'td' );
			const head = frame.querySelector( 'thead tr' );
			td.colSpan = head ? head.children.length : 1;
			td.textContent = i18n( frame, 'empty' );
			tr.appendChild( td );
			tbody.appendChild( tr );
		}
		// The sorted header: aria-sort, the link's state and words, each link's next order.
		sortHeaders( frame, scope, next );
		next.filters = filters;
		next.page = view.page.page;
		next.total = view.page.total;
		next.client = false; // the template answers the search now
		frame.setAttribute( 'data-rl-state', JSON.stringify( next ) );
		refresh( frame );
		const num = ( n ) =>
			Number( n ).toLocaleString(
				( doc.documentElement && doc.documentElement.lang ) || undefined
			);
		const summary = frame.querySelector( SUMMARY );
		if ( summary ) {
			summary.textContent = view.page.total
				? kit.fill( i18n( frame, 'showing' ), [
						num( view.page.first ),
						num( view.page.last ),
						num( view.page.total ),
				  ] )
				: i18n( frame, 'none' );
		}
		const slot = frame.querySelector( '.rooster-lms-table__pager-slot' );
		if ( slot ) {
			// The engine's markup (escaped labels; the server's escaped icon), Ui::pager()'s.
			slot.innerHTML = kit.pager( view.page.page, view.page.pages, {
				url: ( n ) => urlOf( frame, Object.assign( {}, next, { page: n } ) ),
				label: i18n( frame, 'pages' ),
				prev: i18n( frame, 'prev' ),
				next: i18n( frame, 'next' ),
				page: i18n( frame, 'page' ),
				chevron: i18n( frame, 'chevron' ),
				num,
			} );
		}
		if ( routed ) {
			scope.setAttribute( 'data-rl-stamp', 'local-' + ++stamps );
			const host = ( api.liveHost && api.liveHost( frame ) ) || frame;
			live.route( host, urlOf( frame, next ), {
				[ part.getAttribute( 'data-rl-live' ) ]: scope,
			} ).then( ( done ) => {
				if ( ! done && frame.contains( part ) ) {
					part.replaceWith( scope ); // the router could not load: the rows as they are
				}
				refresh( frame );
				api.updateBulk( frame, true );
			} );
		}
		// The form keeps the order and the page size for the server's next answer.
		const form = formOf( frame );
		const args = next.args || {};
		if ( form ) {
			[ [ args.orderby, next.orderby ], [ args.order, next.order ] ].forEach( ( [ name, value ] ) => {
				const field = name && form.elements[ name ];
				if ( field && field.type === 'hidden' ) {
					field.value = value;
				}
			} );
		}
		const select = frame.querySelector( '[data-rl-state-key="per_page"]' );
		if ( select ) {
			select.value = String( next.per_page );
		}
		frame.querySelectorAll( '[data-rl-select-all]' ).forEach( ( box ) => {
			box.checked = false;
		} );
		const views = frame.getAttribute( 'data-rl-views' ) || '';
		const filtered =
			!! typed || Object.keys( filters ).some( ( k ) => k !== views );
		frame
			.querySelectorAll( '[data-rl-clear]' )
			.forEach( ( a ) => api.setOff( a, ! filtered ) );
		api.updateBulk( frame, true );
		forget( frame );
		if ( root.history && root.history.replaceState ) {
			root.history.replaceState( root.history.state, '', urlOf( frame, next ) );
		}
		return true;
	}

	// The kit's local table: a filter the state lists as local, or the page size, answered by localView().
	function localFilter( frame, form, target ) {
		const api = core();
		const state = api ? api.stateOf( frame ) : null;
		if ( ! state || ! state.local ) {
			return false;
		}
		if ( target.getAttribute( 'data-rl-state-key' ) === 'per_page' ) {
			return localView( frame, {
				per_page: parseInt( target.value, 10 ) || state.per_page,
				page: 1,
			} );
		}
		const names = ( state.args && state.args.filters ) || {};
		const field = String( target.name || '' ).replace( /\[\]$/, '' ); // a filter of several values posts name[]
		const key = Object.keys( names ).find( ( k ) => names[ k ] === field );
		if ( ! key || ! Object.prototype.hasOwnProperty.call( state.local, key ) ) {
			return false;
		}
		let value = target.value;
		if ( target.type === 'checkbox' && ! target.checked ) {
			value = '';
		}
		if ( target.tagName === 'SELECT' && target.multiple ) {
			// Filter::MULTI: every chosen option (any of them matches); its "any" option ('') is never one of them.
			value = Array.from( target.options )
				.filter( ( o ) => o.selected && o.value !== '' )
				.map( ( o ) => o.value );
		}
		if (
			value === '0' &&
			target.tagName === 'SELECT' &&
			target.options[ 0 ] &&
			target.options[ 0 ].value === '0'
		) {
			value = ''; // a first option "0" is "All courses" (formUrl leaves it out of the address); another "0" is a value
		}
		const filters = Object.assign( {}, state.filters || {} );
		if ( value === '' || ( Array.isArray( value ) && ! value.length ) ) {
			delete filters[ key ];
		} else {
			filters[ key ] = value;
		}
		return localView( frame, { filters, page: 1 } );
	}

	// The memo of R64 answers: the state without its hash plus the term.
	function key( next ) {
		return JSON.stringify( [
			next.page,
			next.per_page,
			next.orderby,
			next.order,
			next.after,
			next.filters,
			next.search,
		] );
	}

	function recall( frame, next ) {
		const memo = memos.get( frame );
		return ( memo && memo.get( key( next ) ) ) || null;
	}

	function remember( frame, next, res ) {
		let memo = memos.get( frame );
		if ( ! memo ) {
			memo = new Map();
			memos.set( frame, memo );
		}
		const k = key( next );
		memo.delete( k );
		memo.set( k, res );
		while ( memo.size > MEMO_MAX ) {
			memo.delete( memo.keys().next().value );
		}
	}

	function forget( frame ) {
		memos.delete( frame );
	}

	return {
		fold,
		term,
		filter,
		localFilter,
		localView,
		urlOf,
		refresh,
		recall,
		remember,
		forget,
	};
} );
