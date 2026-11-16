/**
 * The table's script twin (0.74.0, TABLES-PLAN 1e; CONTRACT §8.2 "The table twin"): Ui::table() and Ui::rows() for a
 * script that draws a data table in the browser (the LMS's React tables, Rooster One's scanner result), so every data
 * table is the library's (T1) with the engine's wiring (roosterAdminTable.enhance( element ) after the insert). It
 * joins the kit's twins (assets/chrome.js, roosterAdmin.ui): `classes.table()` and `classes.cell()` give the class
 * strings and `names` the fixed names of the tree (a React component's JSX), `table()` and `rows()` build the markup
 * Ui.php prints for the same case (tests/js/ui.test.mjs compares them with ScriptTwinsTest's fixture). Its own script
 * (rooster-admin-table-twin, Library::table_assets( array( 'twin' ) )), after the chrome's: a screen without a script
 * that draws tables pays nothing for it. The words come from the chrome's labels (Chrome::script_data()'s `ui`), else
 * English. 0.74.1: the narrow pieces of TABLES-PLAN 1b to 1d as Ui::table() prints them: a column's `priority` (the
 * frame's data-ra-drop, by the chooser's places), a column's `group` (the row of group headings over the heads), the
 * table's `cards` (is-cards, each cell's column name, the heads' "Sort by").
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API from the kit's twins.
 */
( function ( root, factory ) {
	const node = typeof module === 'object' && module.exports; // Node (the tests): the kit's twins are required beside it
	const ui = root.roosterAdminUi || ( node ? require( './chrome.js' ) : null );
	if ( ! ui || ui.table ) {
		return;
	}
	const api = factory( root, ui );
	Object.assign( ui.classes, api.classes );
	ui.names = api.names;
	ui.table = api.table;
	ui.rows = api.rows;
	if ( node ) {
		module.exports = api;
	}
} )( typeof window !== 'undefined' ? window : this, function ( root, ui ) {
	const TONES = [ 'primary', 'success', 'warning', 'destructive', 'info', 'mono' ];
	const NAMELESS = [ 'image', 'boolean', 'progress', 'check', 'actions', 'radio' ]; // the columns that never name a row (Ui::row_name())
	const HIDE_MAX = 32; // Guidance::HIDE_MAX: a column past it cannot be hidden by its place
	const B = 'rooster-admin-table';
	// The fixed names of the tree, for a React component with its own JSX: the contract's names, never its own.
	const names = {
		frame: B,
		scroll: B + '__scroll',
		table: B + '__table',
		caption: 'screen-reader-text',
		th: B + '__th',
		td: B + '__td',
		row: B + '__row',
		empty: B + '__empty',
		emptyIn: B + '__empty-in',
		sort: B + '__sort',
		title: B + '__title',
		sub: B + '__sub',
		person: B + '__person',
		avatar: B + '__avatar',
		icon: B + '__icon',
		code: B + '__code',
		bool: B + '__bool',
		actions: B + '__actions',
		buttons: B + '__buttons',
		groups: B + '__groups', // the row of group headings (0.72.0, 1c)
		groupHead: 'is-grouphead',
		groupGap: 'is-groupgap',
		detail: B + '__detail', // 0.74.2 (the LMS's request): a row across the table (a note: is-span; a section label: is-span is-label), a row's details (is-panel), a tree's group row (is-group, is-depth-<n>)
		span: 'is-span',
		label: 'is-label',
		panel: 'is-panel',
		group: 'is-group',
		depth: 'is-depth-',
		reason: 'rooster-admin-reason is-essential',
		first: 'is-first',
		selected: 'is-selected',
		on: 'is-on',
		yes: 'is-yes',
		no: 'is-no',
	};
	const words = ( ...parts ) => parts.filter( Boolean ).join( ' ' );
	const str = ( v ) => ( v === null || v === undefined ? '' : String( v ) );
	const has = ( obj, key ) => obj[ key ] !== undefined && obj[ key ] !== null; // PHP's isset()
	const isNode = ( v ) => !! v && 'number' === typeof v.nodeType;
	const isObj = ( v ) => !! v && 'object' === typeof v && ! isNode( v ) && ! Array.isArray( v ); // a cell's array, as Ui.php takes one
	const tone = ( t ) => ( TONES.includes( t ) ? t : 'mono' );
	const word = ( key, english ) => ui.labels[ key ] || english; // the chrome's words in the site's language, else English
	const typeOf = ( col ) => str( col.type ) || 'text';
	const docOf = ( o ) => ( o && o.doc ) || root.document;
	let unique = 0;

	function el( tag, cls, o ) {
		const n = docOf( o ).createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		return n;
	}
	function attrs( n, map ) {
		Object.keys( map || {} ).forEach( ( k ) => {
			const v = map[ k ];
			if ( v !== false && v !== null && v !== undefined ) {
				n.setAttribute( k, v === true ? '' : String( v ) );
			}
		} );
		return n;
	}
	function text( tag, cls, s, o ) {
		const n = el( tag, cls, o );
		n.textContent = s;
		return n;
	}
	function txt( parent, s, o ) {
		if ( '' !== s ) {
			parent.appendChild( docOf( o ).createTextNode( s ) );
		}
	}
	// Escaped HTML as Ui.php takes it: a node, a list of nodes, or a string of escaped HTML.
	function put( parent, content ) {
		const list = isNode( content ) || 'string' === typeof content ? [ content ] : Array.from( content || [] );
		list.forEach( ( part ) => {
			if ( isNode( part ) ) {
				parent.appendChild( part );
			} else if ( str( part ) ) {
				parent.insertAdjacentHTML( 'beforeend', str( part ) );
			}
		} );
	}
	// Icons::ui(): a chrome symbol by its name, with its classes.
	const uiIcon = ( name, lucide, size, o ) => ui.icon( lucide, size, 'rooster-admin-icon rooster-admin-icon--' + name, o );
	// The text of escaped HTML (Ui::row_name(): wp_strip_all_tags(), the entities decoded).
	function plain( v, o ) {
		if ( isNode( v ) ) {
			return v.textContent;
		}
		const t = el( 'div', '', o );
		t.innerHTML = str( v );
		return t.textContent;
	}

	// Ui::col_classes() (0.63.1): a column's width and alignment.
	const colClasses = ( col ) => words( 'min' === col.width ? 'is-min' : [ 'xs', 'sm', 'md', 'lg' ].includes( col.width ) && 'is-w-' + col.width, [ 'start', 'center', 'end' ].includes( col.align ) && 'is-' + col.align );
	// Ui::sort_type(): the sort link's type for the engine.
	const sortType = ( col ) => ( [ 'number', 'date', 'text' ].includes( col.sortType ) ? col.sortType : { num: 'number', date: 'date' }[ typeOf( col ) ] || 'text' );

	const classes = {
		// The frame's classes: striped, dense, sticky (the head stays), stickyFirst (the first column stays), cards (0.73.0:
		// a card per row under 40 rem), class.
		table: ( o = {} ) => words( B, o.striped && 'is-striped', o.dense && 'is-dense', o.sticky && 'is-sticky', o.stickyFirst && 'is-sticky-first', o.cards && 'is-cards', o.class ),
		// A cell's classes by its column's type: head (a th), first, width (min, xs, sm, md, lg), align (start, center,
		// end), tone (the cell's own; an unknown one is mono, as Ui.php's).
		cell: ( type, o = {} ) => words( o.head ? names.th : names.td, 'is-' + ( str( type ) || 'text' ), o.first && names.first, colClasses( o ), str( o.tone ) && 'is-tone-' + tone( str( o.tone ) ) ),
	};

	// Ui::row_name(): `_name`, else the first cell that says something.
	function rowName( row, columns, o ) {
		if ( str( row._name ) ) {
			return str( row._name );
		}
		for ( const col of columns ) {
			if ( NAMELESS.includes( typeOf( col ) ) ) {
				continue;
			}
			let cell = row[ str( col.key ) ];
			let html = 'html' === typeOf( col );
			if ( isObj( cell ) ) {
				html = has( cell, 'html' ) && ! has( cell, 'title' );
				cell = has( cell, 'title' ) ? cell.title : cell.html;
			}
			const name = ( html ? plain( cell, o ) : str( cell ) ).trim();
			if ( name ) {
				return name;
			}
		}
		return '';
	}

	// Guidance::row_buttons(): the row's buttons in its actions column, each named with the row, the destructive last.
	function rowButtons( items, row, o ) {
		const list = items.filter( ( it ) => isObj( it ) && str( it.label ) );
		const kind = ( it ) => ( it.destructive ? 1 : 0 );
		list.sort( ( a, b ) => kind( a ) - kind( b ) ); // stable: the given order within each kind
		if ( ! list.length ) {
			return null;
		}
		const wrap = el( 'span', names.buttons, o );
		list.forEach( ( it ) => {
			const given = { ...( isObj( it.attrs ) ? it.attrs : {} ) };
			delete given.class; // Ui::button(): the class is the builder's
			const a = Object.assign( row ? { 'aria-label': str( it.label ) + ' ' + row } : {}, given ); // the given win
			const about = str( it.description );
			if ( about ) {
				[ 'data-ra-tip', 'aria-description' ].forEach( ( k ) => {
					if ( ! ( k in a ) ) {
						a[ k ] = about;
					}
				} );
			}
			const reason = str( it.reason ); // why it cannot act now, visible after it (FR7); disables it
			let rid = '';
			if ( reason ) {
				rid = ( str( a.id ) || 'rooster-admin-button-' + ++unique ) + '-reason';
				a[ 'aria-describedby' ] = ( str( a[ 'aria-describedby' ] ) + ' ' + rid ).trim();
			}
			wrap.appendChild( ui.button( str( it.label ), { size: 'sm', class: it.destructive ? 'is-destructive' : '', icon: str( it.icon ), href: str( it.url ), disabled: !! it.disabled || '' !== reason, attrs: a, doc: o.doc } ) );
			if ( reason ) {
				wrap.appendChild( attrs( text( 'span', names.reason, reason, o ), { id: rid } ) );
			}
		} );
		return wrap;
	}

	// Ui::cell(): one cell's content by its column's type, into its td.
	function cell( type, value, td, o ) {
		const obj = isObj( value );
		if ( obj && has( value, 'html' ) ) {
			put( td, value.html ); // the caller's escaped HTML in a typed column, its alignment kept
			return;
		}
		switch ( type ) {
			case 'status': {
				const label = obj ? str( value.label ) : str( value );
				if ( label ) {
					td.appendChild( ui.badge( label, obj ? str( value.tone ) || 'mono' : 'mono', { dot: true, doc: o.doc } ) );
				}
				return;
			}
			case 'progress': {
				const v = Math.max( 0, Math.min( Number( obj ? value.value : value ) || 0, 100 ) );
				const label = obj ? str( value.label ) : '';
				const wrap = el( 'span', 'rooster-admin-progress is-primary', o );
				if ( label ) {
					wrap.appendChild( text( 'span', 'rooster-admin-progress__label', label, o ) );
				}
				wrap.appendChild( attrs( text( 'progress', 'rooster-admin-progress__bar', Math.round( v ) + '%', o ), { value: v, max: 100, 'aria-label': label || word( 'progress', 'Progress' ) } ) );
				td.appendChild( wrap );
				return;
			}
			case 'num':
			case 'date':
				txt( td, obj ? str( has( value, 'title' ) ? value.title : value.value ) : str( value ), o );
				return;
			case 'code': {
				const s = obj ? str( has( value, 'title' ) ? value.title : value.value ) : str( value );
				if ( s ) {
					td.appendChild( text( 'code', names.code, s, o ) );
				}
				return;
			}
			case 'boolean': {
				let v = obj ? value.value : value;
				if ( v === null || v === undefined || v === '' ) {
					return; // unknown: empty
				}
				if ( 'string' === typeof v ) {
					v = v.trim().toLowerCase();
				}
				const yes = ! [ false, 0, '0', 'no', 'off', 'false' ].includes( v );
				const wrap = el( 'span', words( names.bool, yes ? names.yes : names.no ), o );
				wrap.appendChild( uiIcon( yes ? 'check' : 'minus', yes ? 'check' : 'minus', 14, o ) );
				wrap.appendChild( text( 'span', 'screen-reader-text', ( obj && str( value.label ) ) || word( yes ? 'yes' : 'no', yes ? 'Yes' : 'No' ), o ) );
				td.appendChild( wrap );
				return;
			}
			case 'html':
			case 'actions':
				put( td, value );
				return;
			default: {
				if ( ! obj ) {
					txt( td, str( value ), o );
					return;
				}
				const url = str( value.url );
				const holder = url ? attrs( el( 'a', names.title, o ), { href: url } ) : el( 'span', names.title, o );
				if ( str( value.icon ) ) {
					holder.appendChild( ui.icon( str( value.icon ), 15, names.icon, o ) );
				}
				txt( holder, str( value.title ), o );
				const sub = str( value.sub ) ? text( 'span', names.sub, str( value.sub ), o ) : null;
				let into = td;
				if ( str( value.avatar ) ) { // initials in a disc before the title (a person)
					const person = el( 'span', names.person, o );
					person.appendChild( attrs( text( 'span', names.avatar, str( value.avatar ), o ), { 'aria-hidden': 'true' } ) );
					into = el( 'span', '', o );
					person.appendChild( into );
					td.appendChild( person );
				}
				into.appendChild( holder );
				if ( sub ) {
					into.appendChild( sub );
				}
			}
		}
	}

	// Ui::row_attrs() (0.61.2, `_attrs`): the row's own data-* attributes, a list or a map as JSON.
	function rowAttrs( tr, given ) {
		if ( ! isObj( given ) ) {
			return;
		}
		Object.keys( given ).forEach( ( k ) => {
			const name = k.toLowerCase();
			const v = given[ k ];
			if ( 'data-ra-row' === name || ! /^data-[a-z0-9][a-z0-9_.-]*$/.test( name ) || v === null || v === undefined || v === false ) {
				return;
			}
			tr.setAttribute( name, v === true ? '' : 'object' === typeof v ? JSON.stringify( v ) : String( v ) );
		} );
	}

	// One row as Ui::table() prints it: its cells by their columns, the row actions in the first cell.
	function row( columns, r, o ) {
		const tr = el( 'tr', words( names.row, r._selected && names.selected, str( r._tone ) && 'is-' + tone( str( r._tone ) ) ), o );
		attrs( tr, { 'data-ra-row': str( r._id ) || null } );
		rowAttrs( tr, r._attrs );
		let first = true;
		let covered = 0; // the columns a cell's colspan covers print nothing in this row
		columns.forEach( ( col ) => {
			if ( covered > 0 ) {
				covered--;
				return;
			}
			const type = typeOf( col );
			const value = has( r, str( col.key ) ) ? r[ str( col.key ) ] : '';
			const obj = isObj( value );
			const span = obj && Number( value.colspan ) > 1 ? Math.floor( Number( value.colspan ) ) : 1;
			covered = span - 1;
			// 0.73.0 (1d), as cards: every cell but the first and the actions carries its column's name, the card line's label.
			const td = attrs( el( 'td', words( names.td, 'is-' + type, first && names.first, colClasses( col ), obj && 'status' !== type && str( value.tone ) && 'is-tone-' + tone( str( value.tone ) ) ), o ), { 'data-ra-label': o.cards && ! first && 'actions' !== type ? str( col.label ) : null, colspan: span > 1 ? span : null } );
			if ( 'actions' === type && Array.isArray( value ) && value.length && ! isNode( value[ 0 ] ) ) {
				const buttons = rowButtons( value, rowName( r, columns, o ), o ); // the row's buttons (FR17)
				if ( buttons ) {
					td.appendChild( buttons );
				}
			} else {
				cell( type, value, td, o );
			}
			if ( first && r._actions ) { // the row actions: Ui::row_actions()'s own wrapper as is, bare links get one
				const given = r._actions;
				const own = isNode( given ) && given.matches && given.matches( 'div.' + names.actions );
				if ( own || ( 'string' === typeof given && given.startsWith( '<div class="' + names.actions + '">' ) ) ) {
					put( td, given );
				} else {
					const box = el( 'div', names.actions, o );
					put( box, given );
					td.appendChild( box );
				}
			}
			tr.appendChild( td );
			first = false;
		} );
		return tr;
	}

	const columnsOf = ( columns ) => ( columns || [] ).filter( isObj );

	/**
	 * Ui::rows(): the rows alone, for an app that redraws them.
	 *
	 * @param {Object[]} columns Ui::table()'s columns.
	 * @param {Object[]} list    The rows.
	 * @param {Object}   o       cards (0.74.1: the rows of a list as cards carry their columns' names, as
	 *                           Ui::rows( …, array( 'cards' => true ) ) prints them), doc (the tests).
	 * @return {DocumentFragment} The `<tr>`s.
	 */
	function rows( columns, list, o = {} ) {
		const frag = docOf( o ).createDocumentFragment();
		const cols = columnsOf( columns );
		( list || [] ).forEach( ( r ) => {
			if ( isObj( r ) && ! has( r, '_span' ) && ! has( r, '_group' ) ) { // a note across the table and a group row are Ui.php's alone
				frag.appendChild( row( cols, r, o ) );
			}
		} );
		return frag;
	}

	// Ui::group_row() (0.72.0, 1c): a heading cell (scope colgroup) over each run of columns that share a `group`, a blank
	// cell (a td) over every other column; the first column never groups and keeps a blank of its own, which sticks with
	// stickyFirst. Each cell says its places (data-ra-places) for table.js; nothing is hidden at a script's first paint
	// (the twin has no chooser), so each span is its run.
	function groupRow( cols, o ) {
		const tr = el( 'tr', names.groups, o );
		let place = 0;
		for ( let i = 0; i < cols.length; i++ ) {
			const group = str( cols[ i ].group );
			if ( '' === group || 0 === i ) {
				tr.appendChild( attrs( el( 'td', words( names.th, names.groupGap, o.stickyFirst && 0 === i && names.first ), o ), { 'data-ra-places': ++place } ) );
				continue;
			}
			const places = [];
			let j = i;
			while ( j < cols.length && group === str( cols[ j ].group ) ) {
				places.push( ++place );
				j++;
			}
			tr.appendChild( attrs( text( 'th', words( names.th, names.groupHead ), group, o ), { scope: 'colgroup', colspan: places.length, 'data-ra-places': places.join( ',' ) } ) );
			i = j - 1;
		}
		return tr;
	}

	/**
	 * Ui::table(): the frame, its scroll region, the head and the rows, or the empty row.
	 *
	 * @param {Object[]} columns {key, label, type (text, num, date, status, boolean, code, html, progress, actions),
	 *                           sort ('asc', 'desc', 'none' or ''), sortUrl, sortType (number, date, text), width (min,
	 *                           xs, sm, md, lg), align (start, center, end); 0.74.1: priority ('low': the column may go
	 *                           on a narrow table, its place in the frame's data-ra-drop; never the first column, never
	 *                           one with always), group (a heading over the run of columns that share it; never the
	 *                           first column's); 0.96.0: srLabel (an empty label's name: screen-reader text in the
	 *                           head, in the sort link)}.
	 * @param {Object[]} list    The rows: key => cell per column (a string; {title, sub, url, icon, avatar}; {html};
	 *                           {label, tone}; a boolean or {value, label}; {value} or {title}; a list of action
	 *                           items), `_id`, `_tone`, `_selected`, `_name`, `_attrs`, `_actions` (nodes).
	 * @param {Object}   o       id, caption, striped, dense, sticky, stickyFirst, scroll (true, or the region's name;
	 *                           false for none), regionLabel (0.96.0: the region's own name; by default "Scrollable
	 *                           table: <caption>", the chrome's word `region`), empty (a node, or words), class, attrs (the frame's own), doc; 0.74.1:
	 *                           cards (a card per row under 40 rem: is-cards, each cell's column name, the heads' row
	 *                           named "Sort by" when a column sorts by a link).
	 * @return {Element} The frame.
	 */
	function table( columns, list, o = {} ) {
		const cols = columnsOf( columns );
		const drop = []; // 0.71.0 (1b): the columns that may go on a narrow table, by their place (the chooser's places), for table.js
		cols.forEach( ( col, i ) => {
			if ( i > 0 && 'low' === str( col.priority ) && ! col.always && i + 1 <= HIDE_MAX ) {
				drop.push( i + 1 );
			}
		} );
		const frame = attrs( el( 'div', classes.table( o ), o ), { id: str( o.id ) || null, 'data-ra-drop': drop.length ? drop.join( ',' ) : null } );
		attrs( frame, o.attrs );
		const caption = str( o.caption );
		const region = o.scroll === undefined || o.scroll === null ? !! o.stickyFirst : o.scroll;
		const scroll = el( 'div', names.scroll, o );
		// 0.96.0: the region's own name, never the caption alone (Ui::table()'s region_label); table.js reads it from
		// data-ra-region-name for a region it adds while the table overflows.
		const name = str( o.regionLabel ) || ( 'string' === typeof region && region ) || ( caption && word( 'region', 'Scrollable table: %s' ).replace( '%s', caption ) );
		if ( region ) { // the region takes the keyboard's focus and a name (FR17)
			attrs( scroll, { tabindex: '0', role: 'region', 'aria-label': name || word( 'table', 'Table' ), 'data-ra-region': true } );
		} else if ( name ) {
			attrs( scroll, { 'data-ra-region-name': name } );
		}
		const tbl = el( 'table', names.table, o );
		if ( caption ) {
			tbl.appendChild( text( 'caption', names.caption, caption, o ) );
		}
		// 0.73.0 (1d): as cards, the head is a row of the sort links after "Sort by" (when a column sorts by a link).
		const head = attrs( el( 'tr', '', o ), { 'data-ra-sort-label': o.cards && cols.some( ( col ) => has( col, 'sort' ) && str( col.sortUrl ) ) ? word( 'sortBy', 'Sort by' ) : null } );
		cols.forEach( ( col, i ) => {
			const sort = str( col.sort );
			const on = '' !== sort && 'none' !== sort;
			const sr = str( col.label ) ? '' : str( col.srLabel ); // 0.96.0: said, not shown (Ui::table()'s sr_label)
			const said = ( node ) => ( sr ? node.appendChild( text( 'span', 'screen-reader-text', sr, o ) ) : txt( node, str( col.label ), o ) );
			const th = attrs( el( 'th', words( names.th, 'is-' + typeOf( col ), o.stickyFirst && 0 === i && names.first, colClasses( col ) ), o ), { scope: 'col', 'aria-sort': on ? ( 'asc' === sort ? 'ascending' : 'descending' ) : null } );
			if ( has( col, 'sort' ) && str( col.sortUrl ) ) {
				const a = attrs( el( 'a', words( names.sort, on && names.on ), o ), { href: str( col.sortUrl ), 'data-ra-sort': str( col.key ), 'data-ra-sort-type': sortType( col ) } );
				said( a );
				a.appendChild( uiIcon( 'caret', 'chevron-down', 12, o ) );
				th.appendChild( a );
			} else if ( 'actions' === typeOf( col ) ) { // 0.80.2: said, not shown (Ui::table())
				th.appendChild( text( 'span', 'screen-reader-text', str( col.label ) || word( 'actions', 'Actions' ), o ) );
			} else {
				said( th );
			}
			head.appendChild( th );
		} );
		const thead = el( 'thead', '', o );
		if ( cols.some( ( col ) => str( col.group ) ) ) {
			thead.appendChild( groupRow( cols, o ) ); // 0.72.0 (1c): the group headings, the first row of the head
		}
		thead.appendChild( head );
		tbl.appendChild( thead );
		const tbody = el( 'tbody', '', o );
		if ( ! list || ! list.length ) {
			const tr = el( 'tr', '', o );
			const td = attrs( el( 'td', names.empty, o ), { colspan: cols.length } );
			const inner = el( 'div', names.emptyIn, o );
			if ( isNode( o.empty ) ) {
				inner.appendChild( o.empty );
			} else {
				inner.textContent = str( o.empty ) || word( 'nothing', 'Nothing here yet.' );
			}
			td.appendChild( inner );
			tr.appendChild( td );
			tbody.appendChild( tr );
		}
		tbody.appendChild( rows( cols, list, o ) );
		tbl.appendChild( tbody );
		scroll.appendChild( tbl );
		frame.appendChild( scroll );
		return frame;
	}

	return { classes, names, table, rows };
} );
