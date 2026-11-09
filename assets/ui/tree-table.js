/**
 * Rooster LMS tree table (W2 cl0; CONTENT-LISTS-PLAN §3.1): the behaviour of UI\TreeTable::render() — a
 * `role="treegrid"` table of rows with a level, a parent and a kind. Plain script, no library, one global
 * (`window.roosterLmsTreeTable`) and CommonJS for the tests. docs/developer.md, "Tree table (W2 cl0)".
 *
 * - Expand / collapse one row (its toggle, →/←) or all ("Expand all" opens the rows whose children are loaded).
 * - Search: every word, accents and case folded (Greek tonos, final sigma); matches open their ancestors.
 * - Child counts (badges), the toolbar count, sticky first columns (offsets measured), aria-level / -setsize /
 *   -posinset / -expanded kept true after every change; one tab stop (roving tabindex on the rows).
 * - Reordering: the drag handle (Pointer Events: mouse after 4 px, touch at once; before / inside / after zones; a
 *   collapsed row opens after 700 ms of hovering; Escape cancels), Alt+↑ / Alt+↓ and "Move to…" in the row menu.
 *   Drop rules per kind (config.rules: {kind: {parents: [kinds, '' = top level], across: bool}}; a kind without a
 *   rule only changes places among its siblings), plus the consumer's own check (options.canDrop / the cancelable
 *   `rl-tree:beforemove` event). A polite live region says where the row went.
 * - Instant save: each move or edit is applied at once and saved through the consumer's saver (options.save, a
 *   listener's `rl-tree:save` respondWith(), or POST to config.save with the REST nonce), one request at a time;
 *   then an Undo toast (6 s, kept while hovered or focused; Ctrl+Z in the tree undoes the last step). A failed save
 *   puts the row back and says why.
 * - The row menu (⋯, Shift+F10 or the context-menu key): the consumer's actions (links, or `rl-tree:action`
 *   events), Rename, Move up, Move down, Move to….
 * - Inline edit of the safe text fields a row lists in data-edit (F2 or double-click; Enter saves, Escape cancels,
 *   leaving the field saves).
 * - Lazy children: a row with data-lazy loads its children when first opened (options.loadChildren or GET
 *   config.children with {id} and {kind} filled), answer { rows: [...] } (TreeTable::rows_json()).
 * - Bulk selection: check boxes, "select all rows shown", the count, the consumer's bulk buttons, `rl-tree:select`.
 * - Columns (W2 tr): the data table's Columns tool (UI\DataTable::columns_tool()) — the viewer's hidden columns in
 *   localStorage `rooster-lms-table:{id}` (`hide`, as table.js), applied as the table's `data-rl-hide` (1-based cell
 *   indexes; tree-table.css hides them, so lazy and new rows follow); TreeTable::PREFS_JS applies them before paint.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}
	root.roosterLmsTreeTable = api;
	if ( root.document ) {
		if ( root.document.readyState === 'loading' ) {
			root.document.addEventListener( 'DOMContentLoaded', () =>
				api.init( root.document )
			);
		} else {
			api.init( root.document );
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const B = 'rooster-lms-tree';
	const instances = new WeakMap();
	/** Pixels a mouse moves before a drag starts. */
	const MOUSE_SLOP = 4;
	/** Hover time (ms) before a collapsed row opens under a drag. */
	const EXPAND_AFTER = 700;
	/** How long a toast stays (ms). */
	const TOAST_FOR = 6000;
	/** Undo steps kept. */
	const MAX_UNDO = 20;
	const SVG = ( body, size ) =>
		`<svg viewBox="0 0 16 16" width="${ size }" height="${ size }" aria-hidden="true" focusable="false">${ body }</svg>`;
	const DOT = ( x, y, r ) =>
		`<circle cx="${ x }" cy="${ y }" r="${ r }" fill="currentColor"/>`;
	const GRIP = SVG(
		[ 4, 8, 12 ]
			.map( ( y ) => DOT( 6, y, 1.2 ) + DOT( 10, y, 1.2 ) )
			.join( '' ),
		14
	);
	const DOTS = SVG(
		DOT( 3.5, 8, 1.3 ) + DOT( 8, 8, 1.3 ) + DOT( 12.5, 8, 1.3 ),
		16
	);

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

	/**
	 * The chevron of an expand toggle (TreeTable::chevron(); the access matrix's too).
	 *
	 * @param {string} cls Class.
	 * @return {string} SVG markup.
	 */
	function chevron( cls ) {
		return `<svg class="${ cls }" viewBox="0 0 16 16" width="14" height="14" aria-hidden="true" focusable="false"><path d="M6 3.5 10.5 8 6 12.5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
	}

	/**
	 * Text folded for search: lower case, no accents (Greek tonos included), final sigma as sigma, spaces collapsed.
	 *
	 * @param {string} text Text.
	 * @return {string} Folded text.
	 */
	function fold( text ) {
		return String( text || '' )
			.normalize( 'NFD' )
			.replace( /[̀-ͯ]/g, '' )
			.toLowerCase()
			.replace( /ς/g, 'σ' )
			.replace( /\s+/g, ' ' )
			.trim();
	}

	/**
	 * Whether every word of a folded query occurs in a folded text.
	 *
	 * @param {string} query    Folded query.
	 * @param {string} haystack Folded text.
	 * @return {boolean} Match.
	 */
	function matches( query, haystack ) {
		return (
			! query ||
			query
				.split( ' ' )
				.every( ( word ) => haystack.indexOf( word ) !== -1 )
		);
	}

	/**
	 * Fills %s / %d / %1$s placeholders.
	 *
	 * @param {string} template Template.
	 * @param {Array}  values   Values.
	 * @return {string} Text.
	 */
	function fill( template, values ) {
		let next = 0;
		return String( template || '' ).replace(
			/%(?:(\d+)\$)?[sd]/g,
			( all, n ) => {
				const value = n ? values[ Number( n ) - 1 ] : values[ next++ ];
				return value === undefined ? all : String( value );
			}
		);
	}

	/**
	 * Reads a JSON data attribute.
	 *
	 * @param {Element} el   Element.
	 * @param {string}  name Attribute.
	 * @return {*} Value ({} when missing or broken).
	 */
	function json( el, name ) {
		try {
			return JSON.parse( el.getAttribute( name ) || '{}' ) || {};
		} catch ( e ) {
			return {};
		}
	}

	/** W2 tr: the data table's per-table storage of the viewer's choices (table.js `rooster-lms-table:{id}`). */
	const PREFIX = 'rooster-lms-table:';

	/**
	 * The viewer's stored choices of a table: { hide: [column keys], … } (shared with the data tables).
	 *
	 * @param {string} id Table ID.
	 * @return {Object} Choices.
	 */
	function prefs( id ) {
		try {
			const raw = root.localStorage.getItem( PREFIX + id );
			const value = raw ? JSON.parse( raw ) : {};
			return value && typeof value === 'object' ? value : {};
		} catch ( e ) {
			return {};
		}
	}

	/**
	 * Stores the viewer's choices of a table.
	 *
	 * @param {string} id    Table ID.
	 * @param {Object} value Choices.
	 */
	function savePrefs( id, value ) {
		try {
			root.localStorage.setItem( PREFIX + id, JSON.stringify( value ) );
		} catch ( e ) {}
	}

	/**
	 * The 1-based cell indexes to hide for a list of hidden column keys (the table's `data-rl-hide`).
	 *
	 * @param {Array<Object>} cols Columns {key, hideable, index}.
	 * @param {Array<string>} hide Hidden keys.
	 * @return {string} Indexes, space separated.
	 */
	function hiddenIndexes( cols, hide ) {
		return ( cols || [] )
			.filter( ( c ) => c.hideable && hide.indexOf( c.key ) > -1 )
			.map( ( c ) => c.index )
			.join( ' ' );
	}

	/**
	 * The tree model (pure, no DOM): nodes by ID and the ordered children of each parent ('' = top level).
	 *
	 * @param {Array<Object>} rows Rows {id, parent, kind, title, movable, lazy, count, …}, parents before children.
	 * @return {Object} Tree.
	 */
	function createTree( rows ) {
		const nodes = new Map();
		const kids = new Map( [ [ '', [] ] ] );
		const list = ( id ) => {
			if ( ! kids.has( id ) ) {
				kids.set( id, [] );
			}
			return kids.get( id );
		};
		const tree = {
			nodes,
			get: ( id ) => nodes.get( String( id ) ) || null,
			children: ( id ) => kids.get( String( id ) ) || [],
			parentOf: ( id ) => {
				const n = nodes.get( String( id ) );
				return n ? n.parent : '';
			},
			indexOf: ( id ) =>
				tree.children( tree.parentOf( id ) ).indexOf( String( id ) ),

			/**
			 * Adds rows (a missing or unknown parent = `parent`, default the top level). Known IDs are skipped.
			 *
			 * @param {Array<Object>} more   Rows.
			 * @param {string}        parent Default parent.
			 * @return {Array<string>} IDs added.
			 */
			add( more, parent = '' ) {
				const added = [];
				( more || [] ).forEach( ( row ) => {
					const id = String( row.id );
					if ( id === '' || nodes.has( id ) ) {
						return;
					}
					let p =
						row.parent === undefined || row.parent === null
							? String( parent )
							: String( row.parent );
					if ( p !== '' && ! nodes.has( p ) ) {
						p = String( parent );
					}
					nodes.set(
						id,
						Object.assign( {}, row, { id, parent: p } )
					);
					list( p ).push( id );
					added.push( id );
				} );
				return added;
			},

			/**
			 * Removes a row and its descendants.
			 *
			 * @param {string} id Row.
			 * @return {Array<string>} IDs removed.
			 */
			remove( id ) {
				const gone = [ String( id ) ].concat( tree.descendants( id ) );
				const p = tree.parentOf( id );
				const sibs = list( p );
				const at = sibs.indexOf( String( id ) );
				if ( at !== -1 ) {
					sibs.splice( at, 1 );
				}
				gone.forEach( ( g ) => {
					nodes.delete( g );
					kids.delete( g );
				} );
				return gone;
			},
			ancestors( id ) {
				const out = [];
				let at = tree.parentOf( id );
				while (
					at !== '' &&
					nodes.has( at ) &&
					out.indexOf( at ) === -1
				) {
					out.push( at );
					at = tree.parentOf( at );
				}
				return out;
			},
			descendants( id ) {
				const out = [];
				const walk = ( p ) =>
					tree.children( p ).forEach( ( c ) => {
						out.push( c );
						walk( c );
					} );
				walk( String( id ) );
				return out;
			},
			level: ( id ) => tree.ancestors( id ).length + 1,

			/**
			 * Every row in display (pre-)order.
			 *
			 * @return {Array<string>} IDs.
			 */
			order() {
				const out = [];
				const walk = ( p ) =>
					tree.children( p ).forEach( ( c ) => {
						out.push( c );
						walk( c );
					} );
				walk( '' );
				return out;
			},

			/**
			 * Moves a row (index among the new siblings, the row itself not counted).
			 *
			 * @param {string} id     Row.
			 * @param {string} parent New parent.
			 * @param {number} index  New index.
			 * @return {{parent: string, position: number}} Where it was.
			 */
			move( id, parent, index ) {
				id = String( id );
				parent = String( parent );
				const from = {
					parent: tree.parentOf( id ),
					position: tree.indexOf( id ),
				};
				const old = list( from.parent );
				old.splice( from.position, 1 );
				const sibs = list( parent );
				sibs.splice(
					Math.max( 0, Math.min( index, sibs.length ) ),
					0,
					id
				);
				nodes.get( id ).parent = parent;
				return from;
			},
		};
		tree.add( rows );
		return tree;
	}

	/**
	 * Why a row cannot go to a place, or '' when it can (pure).
	 *
	 * @param {Object} tree   Tree.
	 * @param {Object} rules  Drop rules by kind.
	 * @param {string} id     Row.
	 * @param {string} parent New parent ('' = top level).
	 * @param {number} index  New index (row not counted).
	 * @return {string} '' | locked | missing | cycle | parent | kind | unloaded | position.
	 */
	function checkDrop( tree, rules, id, parent, index ) {
		const node = tree.get( id );
		parent = String( parent );
		if ( ! node || ! node.movable ) {
			return 'locked';
		}
		const target = parent === '' ? null : tree.get( parent );
		if ( parent !== '' && ! target ) {
			return 'missing';
		}
		if (
			parent === node.id ||
			tree.ancestors( parent ).indexOf( node.id ) !== -1
		) {
			return 'cycle';
		}
		const rule = ( rules || {} )[ node.kind ];
		if ( parent !== node.parent ) {
			if ( ! rule || ! rule.across ) {
				return 'parent';
			}
			const kind = target ? target.kind : '';
			const allowed = Array.isArray( rule.parents ) ? rule.parents : [];
			if ( allowed.indexOf( kind ) === -1 ) {
				return 'kind';
			}
			if ( target && target.lazy && ! target.loaded ) {
				return 'unloaded';
			}
		}
		const size = tree
			.children( parent )
			.filter( ( c ) => c !== node.id ).length;
		if ( ! ( index >= 0 && index <= size ) ) {
			return 'position';
		}
		return '';
	}

	/**
	 * The place a drop zone on a row means (pure): before it, after it (or first inside it when it is open with
	 * children), or last inside it.
	 *
	 * @param {Object}  tree   Tree.
	 * @param {string}  dragId Row dragged.
	 * @param {string}  target Row under the pointer.
	 * @param {string}  zone   before | inside | after.
	 * @param {boolean} isOpen Whether the target row is open.
	 * @return {{parent: string, index: number}} Place.
	 */
	function dropPlace( tree, dragId, target, zone, isOpen ) {
		const others = ( p ) =>
			tree.children( p ).filter( ( c ) => c !== String( dragId ) );
		if ( zone === 'inside' ) {
			return { parent: String( target ), index: others( target ).length };
		}
		if ( zone === 'after' && isOpen && others( target ).length > 0 ) {
			return { parent: String( target ), index: 0 };
		}
		const parent = tree.parentOf( target );
		const at = others( parent ).indexOf( String( target ) );
		return { parent, index: zone === 'before' ? at : at + 1 };
	}

	/**
	 * The zone of a pointer over a row: top quarter before, bottom quarter after, the middle inside.
	 *
	 * @param {number} y    Pointer Y.
	 * @param {Object} rect The row's {top, height}.
	 * @return {string} before | inside | after.
	 */
	function zoneOf( y, rect ) {
		const f = ( y - rect.top ) / Math.max( 1, rect.height );
		if ( f < 0.25 ) {
			return 'before';
		}
		return f > 0.75 ? 'after' : 'inside';
	}

	/**
	 * Wires one tree table.
	 *
	 * @param {Element} el      The [data-rl-tree] root.
	 * @param {Object}  options {save(op): Promise, loadChildren(node): Promise<rows>, canDrop(op): string}.
	 * @return {Object} Controller.
	 */
	function create( el, options ) {
		const opts = options || {};
		const doc = el.ownerDocument;
		const win = doc.defaultView || root;
		const config = Object.assign(
			{},
			json( el, 'data-rl-tree-config' ),
			opts.config || {}
		);
		const l10n = config.l10n || {};
		// The kit's badge on a kit render (config.kit), else the tree's own.
		const badgeClass = config.kit
			? 'rooster-admin-badge is-mono is-sm'
			: 'rooster-lms-badge rooster-lms-badge--sm';
		const columns = config.columns || [ { key: 'title', search: true } ];
		const rules = config.rules || {};
		const kinds = config.kinds || {};
		const lang =
			( doc.documentElement && doc.documentElement.lang ) || undefined;
		const num = ( n ) => Number( n ).toLocaleString( lang );
		const $ = ( selector ) => el.querySelector( selector );
		const table = $( `.${ B }__table` );
		const tbody = table ? table.tBodies[ 0 ] : null;
		const search = $( '[data-rl-tree-search]' );
		const countEl = $( '[data-rl-tree-count]' );
		const empty = $( '[data-rl-tree-empty]' );
		/**
		 * The words of the empty state. On the kit (TreeTable: the library's empty state, G2 of 7 Nov 2026) the first
		 * sentence is its title and the rest its text; a bare paragraph takes them whole.
		 *
		 * @param {string} words The words.
		 */
		const emptyWords = ( words ) => {
			const title = empty.querySelector( '.rooster-admin-empty__title' );
			if ( ! title ) {
				empty.textContent = words;
				return;
			}
			const at = words.search( /[.!?]\s/ );
			let text = empty.querySelector( '.rooster-admin-empty__text' );
			if ( ! text && at >= 0 ) {
				text = doc.createElement( 'p' );
				text.className = 'rooster-admin-empty__text';
				title.after( text );
			}
			title.textContent = at < 0 ? words : words.slice( 0, at + 1 );
			if ( text ) {
				text.textContent = at < 0 ? '' : words.slice( at + 2 );
				text.hidden = at < 0;
			}
		};
		const live = $( '[data-rl-tree-live]' );
		const toasts = $( '[data-rl-tree-toasts]' );
		const bulk = $( '[data-rl-tree-bulk]' );
		const selectedEl = $( '[data-rl-tree-selected]' );
		const checkAll = $( '[data-rl-tree-check-all]' );
		const pagerEl = $( '[data-rl-tree-pager]' );
		const rowsEl = new Map();
		const open = new Set();
		const selected = new Set();
		let undoStack = [];
		let query = '';
		let shown = null; // Set of IDs shown by the search and the filters, or null.
		let forced = new Set(); // Ancestors the search and the filters open.
		// The filters answered here (the kit's local table): key => value; a row answers through its data-ra-f, the
		// page's own filter values (config.facets: the first paint is already filtered).
		let facets = Object.assign( {}, config.facets || {} );
		// The kit's local table pages too (owner 2026-10-26: the whole list in the page, one page of it shown): config.pages.size rows of the
		// counted kind per page, each with the rows above and under it; the kit's pager in [data-rl-tree-pager].
		const pages = config.pages || {};
		const pageSize = Math.max( 0, parseInt( pages.size, 10 ) || 0 );
		let pageNo = Math.max( 1, parseInt( pages.paged, 10 ) || 1 );
		let matched = 0; // counted rows the search and the filters let through, on every page
		const engine = () => root.roosterAdminTable || null; // the library's local table (rooster-admin 0.49.0)
		// The admin chrome kit's markup for scripts (rooster-admin 0.54.0) on a chrome screen; absent elsewhere, where
		// the tree's own markup stays. Asked when needed: the chrome's script may run after this one.
		const kitUi = () => ( win.roosterAdmin && win.roosterAdmin.ui ) || null;
		let chain = Promise.resolve();
		let pending = 0;
		let saver = typeof opts.save === 'function' ? opts.save : null;
		let menu = null;
		let dialog = null;
		let drag = null;
		let expanding = false; // Expand all is loading rows.
		let runs = 0; // Expand all / Collapse all presses (a newer press stops an older Expand all).
		const opening = new Set(); // Rows asked open whose entries are still loading.
		const asked = new Set(); // Lazy rows already prefetched (CS-0c).
		let prefetchTimer = 0;
		let carry = 0; // Sub-pixel left over by the last keepPlace().
		let sortBy = null; // { key, dir } while a column sorts the rows.
		let manual = null; // Map parent → children in the order before the sort.
		const collator =
			typeof Intl !== 'undefined' && Intl.Collator
				? new Intl.Collator( lang, {
						numeric: true,
						sensitivity: 'base',
				  } )
				: null;

		const fire = ( name, detail, cancelable ) => {
			const event = new win.CustomEvent( 'rl-tree:' + name, {
				bubbles: true,
				cancelable: Boolean( cancelable ),
				detail: Object.assign( { tree: api }, detail || {} ),
			} );
			el.dispatchEvent( event );
			return event;
		};
		const rowOf = ( node ) =>
			node && node.closest
				? node.closest( 'tr[data-rl-tree-row]' )
				: null;
		const idOf = ( tr ) =>
			tr ? String( tr.getAttribute( 'data-id' ) ) : '';
		const titleOf = ( id ) => {
			const n = tree.get( id );
			return n ? n.title : '';
		};
		const say = ( text ) => {
			if ( live && text ) {
				live.textContent = '';
				live.textContent = text;
			}
		};

		/**
		 * The node data of a row element.
		 *
		 * @param {Element} tr Row.
		 * @return {Object} Node.
		 */
		function readRow( tr ) {
			const label = tr.querySelector( '[data-rl-tree-label]' );
			const extra = [];
			columns.forEach( ( c, i ) => {
				if ( i > 0 && c.search ) {
					const cell = tr.querySelector( `[data-col="${ c.key }"]` );
					if ( cell ) {
						extra.push( cell.textContent );
					}
				}
			} );
			const lazy = tr.getAttribute( 'data-lazy' ) === '1';
			const actions = tr.hasAttribute( 'data-actions' )
				? json( tr, 'data-actions' )
				: [];
			return {
				id: idOf( tr ),
				parent: tr.getAttribute( 'data-parent' ) || '',
				kind: tr.getAttribute( 'data-kind' ) || 'row',
				title: label ? label.textContent.trim() : '',
				movable: tr.getAttribute( 'data-movable' ) === '1',
				lazy,
				loaded: ! lazy,
				count: Number( tr.getAttribute( 'data-count' ) ) || 0,
				edit: ( tr.getAttribute( 'data-edit' ) || '' )
					.split( ',' )
					.filter( Boolean ),
				actions: Array.isArray( actions ) ? actions : [],
				search: [ tr.getAttribute( 'data-search' ) || '' ]
					.concat( extra )
					.join( ' ' ),
				href: tr.getAttribute( 'data-href' ) || '',
			};
		}

		/**
		 * W2 review C-13: in a grid with editable cells, the cells of a row that cannot be edited say so
		 * (aria-readonly), as TreeTable::row() prints them.
		 *
		 * @param {Element}       tr     Row.
		 * @param {Array<string>} fields The row's editable fields.
		 */
		function markReadonly( tr, fields ) {
			Array.from( tr.children ).forEach( ( c ) => {
				const col = c.getAttribute( 'data-col' );
				if ( ! col ) {
					return;
				}
				if ( fields.indexOf( col ) === -1 ) {
					c.setAttribute( 'aria-readonly', 'true' );
				} else {
					c.removeAttribute( 'aria-readonly' );
				}
			} );
		}

		/**
		 * W2 review C-13: a row with editable fields makes a read-only grid editable (lazy rows can bring the first);
		 * then every row's other cells carry aria-readonly.
		 *
		 * @param {Element}       tr     The new row.
		 * @param {Array<string>} fields Its editable fields.
		 */
		function gridReadonly( tr, fields ) {
			if ( ! table ) {
				return;
			}
			if (
				fields.length &&
				table.getAttribute( 'aria-readonly' ) === 'true'
			) {
				table.removeAttribute( 'aria-readonly' );
				rowsEl.forEach( ( other ) =>
					markReadonly(
						other,
						( other.getAttribute( 'data-edit' ) || '' )
							.split( ',' )
							.filter( Boolean )
					)
				);
			}
			if ( table.getAttribute( 'aria-readonly' ) !== 'true' ) {
				markReadonly( tr, fields );
			}
		}

		/**
		 * A row element from row JSON (TreeTable::rows_json()), the same markup as TreeTable::row().
		 *
		 * @param {Object} row Row.
		 * @return {Element} tr.
		 */
		function buildRow( row ) {
			const tr = doc.createElement( 'tr' );
			const editable = Array.isArray( row.edit )
				? row.edit
				: columns.filter( ( c ) => c.edit ).map( ( c ) => c.key );
			tr.className = `${ B }__row is-${ row.kind || 'row' }${
				row.class ? ' ' + row.class : ''
			}`;
			tr.setAttribute( 'data-rl-tree-row', '' );
			tr.setAttribute( 'data-id', String( row.id ) );
			tr.setAttribute( 'data-kind', row.kind || 'row' );
			if ( row.movable ) {
				tr.setAttribute( 'data-movable', '1' );
			}
			if ( row.lazy ) {
				tr.setAttribute( 'data-lazy', '1' );
			}
			if ( row.count > 0 ) {
				tr.setAttribute( 'data-count', String( row.count ) );
			}
			if ( editable.length ) {
				tr.setAttribute( 'data-edit', editable.join( ',' ) );
			}
			if ( row.actions && row.actions.length ) {
				tr.setAttribute(
					'data-actions',
					JSON.stringify( row.actions )
				);
			}
			if ( row.search ) {
				tr.setAttribute( 'data-search', row.search );
			}
			if ( row.href ) {
				tr.setAttribute( 'data-href', row.href );
			}
			Object.keys( row.data || {} ).forEach( ( k ) =>
				tr.setAttribute( 'data-x-' + k, String( row.data[ k ] ) )
			);
			if ( row.facets && Object.keys( row.facets ).length ) {
				tr.setAttribute( 'data-ra-f', JSON.stringify( row.facets ) );
			}
			if ( row.sort && Object.keys( row.sort ).length ) {
				tr.setAttribute( 'data-ra-s', JSON.stringify( row.sort ) );
			}
			tr.tabIndex = -1;
			const title = String( row.title || '' );
			const sticky = table
				? Array.from( table.tHead.rows[ 0 ].cells ).map( ( th ) =>
						Array.from( th.classList )
							.filter( ( c ) => c.indexOf( 'is-sticky' ) === 0 )
							.join( ' ' )
				  )
				: [];
			let at = 0;
			const cell = ( tag, cls ) => {
				const node = doc.createElement( tag );
				node.className = [ cls, sticky[ at++ ] ]
					.filter( Boolean )
					.join( ' ' );
				tr.appendChild( node );
				return node;
			};
			if ( config.select ) {
				const td = cell( 'td', `${ B }__select` );
				if ( row.selectable !== false ) {
					const box = doc.createElement( 'input' );
					box.type = 'checkbox';
					box.className = `${ B }__check`;
					box.setAttribute( 'data-rl-tree-check', '' );
					box.tabIndex = -1;
					box.setAttribute(
						'aria-label',
						fill( l10n.select, [ title ] )
					);
					td.appendChild( box );
					tr.setAttribute( 'aria-selected', 'false' );
				}
			}
			columns.forEach( ( c, i ) => {
				const cls = `${ B }__${ i === 0 ? 'title' : 'cell' }${
					c.class ? ' ' + c.class : ''
				}`;
				if ( i === 0 ) {
					const th = cell( 'th', cls );
					th.scope = 'row';
					th.setAttribute( 'data-col', c.key );
					const inner = doc.createElement( 'span' );
					inner.className = `${ B }__in`;
					inner.innerHTML = row.movable
						? `<button type="button" class="${ B }__grip" data-rl-tree-grip tabindex="-1">${ GRIP }</button>`
						: `<span class="${ B }__grip-space" aria-hidden="true"></span>`;
					if ( row.movable ) {
						inner.firstChild.setAttribute(
							'aria-label',
							fill( l10n.grip, [ title ] )
						);
					}
					const space = doc.createElement( 'span' );
					space.className = `${ B }__toggle-space`;
					space.setAttribute( 'aria-hidden', 'true' );
					inner.appendChild( space );
					// The coloured kind icon before the title (TreeTable `icon`: the server's escaped SVG of
					// UI\KindIcon, owner 2026-10-20).
					if ( row.icon && row.icon.kind ) {
						const icon = doc.createElement( 'span' );
						icon.className = `rooster-lms-kind rooster-lms-kind--${ row.icon.kind }`;
						icon.innerHTML = row.icon.html || '';
						inner.appendChild( icon );
					}
					const label = doc.createElement( 'span' );
					label.className = `${ B }__label`;
					label.setAttribute( 'data-rl-tree-label', '' );
					label.setAttribute( 'data-field', c.key );
					if ( row.href ) {
						const a = doc.createElement( 'a' );
						a.href = row.href;
						a.tabIndex = -1;
						a.textContent = title;
						label.appendChild( a );
					} else {
						label.textContent = title;
					}
					inner.appendChild( label );
					// The title in another language than the screen's: its code after it (TreeTable `lang`).
					if ( row.lang ) {
						label.lang = row.lang.code;
						const tag = doc.createElement( 'span' );
						const code = row.lang.code.split( '-' )[ 0 ].toUpperCase();
						tag.className = `${ badgeClass } ${ B }__badge`;
						if ( config.kit ) {
							// The chrome's tip and words for screen readers, never the browser's title.
							tag.setAttribute( 'data-ra-tip', row.lang.tip || '' );
							const shown = doc.createElement( 'span' );
							shown.setAttribute( 'aria-hidden', 'true' );
							shown.textContent = code;
							const said = doc.createElement( 'span' );
							said.className = 'screen-reader-text';
							said.textContent = row.lang.tip || '';
							tag.appendChild( shown );
							tag.appendChild( said );
						} else {
							tag.title = row.lang.tip || '';
							tag.textContent = code;
						}
						inner.appendChild( tag );
					}
					th.appendChild( inner );
					return;
				}
				const td = cell( 'td', cls );
				td.setAttribute( 'data-col', c.key );
				const value = ( row.cells || {} )[ c.key ];
				if (
					value &&
					typeof value === 'object' &&
					value.sort !== undefined
				) {
					td.setAttribute( 'data-sort', String( value.sort ) );
				}
				if ( value && typeof value === 'object' ) {
					td.innerHTML = String( value.html || '' ); // Escaped by the server (TreeTable::rows_json()).
				} else if ( editable.indexOf( c.key ) !== -1 ) {
					const span = doc.createElement( 'span' );
					span.className = `${ B }__text`;
					span.setAttribute( 'data-rl-tree-text', '' );
					span.setAttribute( 'data-field', c.key );
					span.textContent =
						value === undefined || value === null
							? ''
							: String( value );
					td.appendChild( span );
				} else {
					td.textContent =
						value === undefined || value === null
							? ''
							: String( value );
				}
			} );
			if ( config.menu !== false ) {
				const td = cell( 'td', `${ B }__actions` );
				td.className = `${ B }__actions`;
				td.innerHTML = `<button type="button" class="${ B }__menu-button" data-rl-tree-menu tabindex="-1" aria-haspopup="menu" aria-expanded="false">${ DOTS }</button>`;
				td.firstChild.setAttribute(
					'aria-label',
					fill( l10n.actionsFor, [ title ] )
				);
			}
			gridReadonly( tr, editable );
			return tr;
		}

		const tree = createTree( [] );
		if ( tbody ) {
			tbody
				.querySelectorAll( 'tr[data-rl-tree-row]' )
				.forEach( ( tr ) => {
					const node = readRow( tr );
					if ( rowsEl.has( node.id ) ) {
						// A row printed twice: the first one is the row (the model keeps the first too).
						tr.remove();
						return;
					}
					tree.add( [ node ] );
					rowsEl.set( node.id, tr );
					if ( tr.getAttribute( 'aria-expanded' ) === 'true' ) {
						open.add( node.id );
					}
				} );
			// Owner 2026-10-20 (an arrow that led to nothing): a row that announces entries (data-count) but has none
			// here loads them when it opens, even without data-lazy.
			tree.nodes.forEach( ( node ) => {
				if ( node.count > 0 && tree.children( node.id ).length === 0 ) {
					node.lazy = true;
					node.loaded = false;
				}
			} );
		}

		const hay = ( id ) => {
			const n = tree.get( id );
			if ( n && n.hay === undefined ) {
				n.hay = fold( n.title + ' ' + ( n.search || '' ) );
			}
			return n ? n.hay : '';
		};
		/*
		 * The chevron rule (owner 2026-10-20: "we have arrows even if we do not have more than one children"): a row
		 * gets a chevron only when it has at least one child to show — rows under it here, or entries announced by the
		 * server (count > 0) and not loaded yet. Every other row (a category without subcategories or courses, a course
		 * without entries, an empty section such as "New section", a lesson) gets a spacer of the chevron's width, so
		 * titles stay aligned; syncParts() swaps them as rows come and go, and a row whose loaded entries turn out
		 * empty loses its chevron.
		 */
		const hasKids = ( id ) => {
			const n = tree.get( id );
			return (
				Boolean( n ) &&
				( tree.children( id ).length > 0 ||
					( n.lazy && ! n.loaded && n.count > 0 ) )
			);
		};
		const isOpen = ( id ) =>
			open.has( id ) || ( shown !== null && forced.has( id ) );
		const visible = ( id ) => {
			if ( shown !== null && ! shown.has( id ) ) {
				return false;
			}
			return tree.ancestors( id ).every( ( a ) => isOpen( a ) );
		};

		/**
		 * The toggle button or its placeholder, the badge: kept in line with whether the row has children.
		 *
		 * @param {string}  id Row.
		 * @param {Element} tr Row element.
		 */
		function syncParts( id, tr ) {
			const inner = tr.querySelector( `.${ B }__in` );
			if ( ! inner ) {
				return;
			}
			const kids = hasKids( id );
			const toggleBtn = inner.querySelector( '[data-rl-tree-toggle]' );
			const space = inner.querySelector( `.${ B }__toggle-space` );
			if ( kids && ! toggleBtn && space ) {
				const button = doc.createElement( 'button' );
				button.type = 'button';
				button.className = `${ B }__toggle`;
				button.setAttribute( 'data-rl-tree-toggle', '' );
				button.tabIndex = -1;
				button.setAttribute(
					'aria-label',
					fill( l10n.rowsUnder, [ titleOf( id ) ] )
				);
				button.innerHTML = chevron( `${ B }__chevron` );
				inner.replaceChild( button, space );
			} else if ( ! kids && toggleBtn ) {
				const span = doc.createElement( 'span' );
				span.className = `${ B }__toggle-space`;
				span.setAttribute( 'aria-hidden', 'true' );
				inner.replaceChild( span, toggleBtn );
			}
			const node = tree.get( id );
			const noun = ( kinds[ node.kind ] || {} ).count;
			let badge = inner.querySelector( '[data-rl-tree-badge]' );
			const n =
				node.lazy && ! node.loaded
					? node.count
					: tree.children( id ).length;
			if ( ! noun || n === 0 ) {
				if ( badge ) {
					badge.remove();
				}
				return;
			}
			if ( ! badge ) {
				badge = doc.createElement( 'span' );
				badge.className = `${ badgeClass } ${ B }__badge`;
				badge.setAttribute( 'data-rl-tree-badge', '' );
				inner.appendChild( badge );
			}
			badge.textContent = fill( n === 1 ? noun[ 0 ] : noun[ 1 ], [
				num( n ),
			] );
		}

		/**
		 * Puts the rows in tree order and brings every treegrid attribute, `hidden` and the counts up to date.
		 */
		function sync() {
			if ( ! tbody ) {
				return;
			}
			if ( sortBy ) {
				applySort();
			}
			const active = doc.activeElement;
			const order = tree.order();
			// Owner 2026-10-20 ("when I click to expand something I end up at the last child"): the rows are put in
			// order IN PLACE. A row already where it belongs is never touched, so expanding inserts only the children
			// after their row: the table never empties (which collapsed the page and lost the scroll position) and the
			// focused toggle stays in the document. Rows no longer in the tree leave.
			const wanted = new Set( order.map( ( id ) => rowsEl.get( id ) ) );
			Array.from( tbody.children ).forEach( ( tr ) => {
				if ( ! wanted.has( tr ) ) {
					tr.remove();
				}
			} );
			let cursor = tbody.firstChild;
			order.forEach( ( id ) => {
				const tr = rowsEl.get( id );
				if ( tr === cursor ) {
					cursor = cursor.nextSibling;
				} else {
					tbody.insertBefore( tr, cursor );
				}
			} );
			let tabStop = null;
			let any = false;
			order.forEach( ( id ) => {
				const tr = rowsEl.get( id );
				const node = tree.get( id );
				const sibs = tree.children( node.parent );
				const level = tree.level( id );
				tr.setAttribute( 'data-parent', node.parent );
				tr.setAttribute( 'aria-level', String( level ) );
				tr.setAttribute( 'aria-setsize', String( sibs.length ) );
				tr.setAttribute(
					'aria-posinset',
					String( sibs.indexOf( id ) + 1 )
				);
				const inner = tr.querySelector( `.${ B }__in` );
				if ( inner ) {
					inner.className = `${ B }__in is-level-${ Math.min(
						8,
						level
					) }`;
				}
				if ( hasKids( id ) ) {
					tr.setAttribute(
						'aria-expanded',
						isOpen( id ) ? 'true' : 'false'
					);
				} else {
					tr.removeAttribute( 'aria-expanded' );
				}
				syncParts( id, tr );
				const show = visible( id );
				tr.hidden = ! show;
				tr.classList.toggle(
					'is-match',
					shown !== null &&
						Boolean( query ) &&
						matches( query, hay( id ) )
				);
				if ( show ) {
					any = true;
					if ( tr.tabIndex === 0 && ! tabStop ) {
						tabStop = tr;
					}
				}
				if ( tr.tabIndex === 0 && ( ! show || tabStop !== tr ) ) {
					tr.tabIndex = -1;
				}
			} );
			if ( ! tabStop ) {
				const first = order.find( ( id ) => ! rowsEl.get( id ).hidden );
				if ( first ) {
					rowsEl.get( first ).tabIndex = 0;
				}
			}
			if ( empty ) {
				empty.hidden = any;
				emptyWords(
					order.length === 0 ? l10n.empty || '' : l10n.noMatch || ''
				);
			}
			syncCount();
			syncSelection();
			if (
				active &&
				active !== doc.activeElement &&
				el.contains( active ) &&
				! rowOf( active )?.hidden
			) {
				active.focus( { preventScroll: true } );
			}
		}

		/**
		 * The table's own frame (`__scroll`) when it scrolls, else null (the window scrolls).
		 *
		 * @return {Element|null} Frame.
		 */
		function frame() {
			const box = $( `.${ B }__scroll` );
			const style =
				box && win.getComputedStyle
					? win.getComputedStyle( box )
					: null;
			return box &&
				box.scrollHeight > box.clientHeight &&
				style &&
				/(auto|scroll)/.test( style.overflowY )
				? box
				: null;
		}

		/**
		 * Keeps a row on the same line of the screen while the rows around it change. Owner 2026-10-20: "the children
		 * claim their space in the frame and push the parent 5 lines higher … the thing is not to expand the space of
		 * the frame": the frame keeps its size, the children open below their row, and the frame's scrollTop (the
		 * window's, when the frame does not scroll) is put back so the row stays where it was, for expand, collapse
		 * and Expand all. Measure and restore in the same task: right before the rows change (for children from the
		 * server, when the answer arrives: the view may have moved while it loaded) and right after. The frame has
		 * `overflow-anchor: none`, so only this moves it.
		 *
		 * @param {string} id     Row.
		 * @param {string} [then] The row to put on that line afterwards (Collapse all: the row's top-level row).
		 * @return {Function} Restores the row's place.
		 */
		function keepPlace( id, then ) {
			const tr = rowsEl.get( String( then || id ) );
			const from = rowsEl.get( String( id ) );
			if ( ! tr || ! from ) {
				return () => {};
			}
			const top = from.getBoundingClientRect().top;
			return () => {
				if ( ! tr.isConnected || tr.hidden ) {
					return;
				}
				// The part of a pixel the last scroll could not take (scroll positions snap) joins this one, so
				// many loads in a row (Expand all) never add up to a drift.
				const delta = tr.getBoundingClientRect().top - top + carry;
				const box = delta ? frame() : null;
				const at = box ? box.scrollTop : win.scrollY;
				if ( box ) {
					box.scrollTop = at + delta;
				} else if ( delta && typeof win.scrollBy === 'function' ) {
					win.scrollBy( 0, delta );
				}
				carry = delta - ( ( box ? box.scrollTop : win.scrollY ) - at );
				carry = Math.abs( carry ) < 1 ? carry : 0;
			};
		}

		// The counted kinds (config.count: a kind or a list; none: every row).
		const countKinds = [].concat( config.count || [] );
		function counted() {
			return tree
				.order()
				.filter(
					( id ) =>
						! countKinds.length ||
						countKinds.indexOf( tree.get( id ).kind ) !== -1
				);
		}

		function syncCount() {
			if ( ! countEl ) {
				return;
			}
			const all = counted();
			const any = faceted();
			const narrowed = shown !== null && ( Boolean( query ) || any );
			let found = all.length;
			if ( narrowed ) {
				found = pageSize
					? matched
					: all.filter(
							( id ) =>
								shown.has( id ) &&
								matches( query, hay( id ) ) &&
								( ! any || facetOk( id ) )
					  ).length;
			}
			countEl.textContent = ! narrowed
					? fill( all.length === 1 ? l10n.countOne : l10n.countMany, [
							num( all.length ),
					  ] )
					: fill( l10n.countSome, [
							num( found ),
							num( all.length ),
					  ] );
		}

		/**
		 * Sticky first columns: each one's inline-start offset is the width of those before it.
		 */
		function stickOffsets() {
			if ( ! table || ! table.tHead ) {
				return;
			}
			let offset = 0;
			Array.from( table.tHead.rows[ 0 ].cells ).forEach( ( th ) => {
				const m = /\bis-sticky-(\d+)\b/.exec( th.className );
				if ( m ) {
					table.style.setProperty(
						`--tt-s${ m[ 1 ] }`,
						offset + 'px'
					);
					offset += th.getBoundingClientRect().width;
				}
			} );
		}

		// ── Focus ─────────────────────────────────────────────────────────────────

		function focusRow( id ) {
			const tr = rowsEl.get( String( id ) );
			if ( ! tr || tr.hidden ) {
				return;
			}
			rowsEl.forEach( ( other ) => {
				if ( other !== tr && other.tabIndex === 0 ) {
					other.tabIndex = -1;
				}
			} );
			tr.tabIndex = 0;
			tr.focus();
		}

		const visibleOrder = () =>
			tree.order().filter( ( id ) => ! rowsEl.get( id ).hidden );

		// ── Expand, collapse, lazy children ───────────────────────────────────────

		function load( id ) {
			const node = tree.get( id );
			if ( ! node || node.loaded || node.loading ) {
				return Promise.resolve();
			}
			const tr = rowsEl.get( id );
			node.loading = true;
			tr.setAttribute( 'aria-busy', 'true' );
			say( l10n.loading );
			let request;
			if ( typeof opts.loadChildren === 'function' ) {
				request = Promise.resolve( opts.loadChildren( node ) );
			} else if ( config.children ) {
				const url = String( config.children )
					.replace( '{id}', encodeURIComponent( id ) )
					.replace( '{kind}', encodeURIComponent( node.kind ) );
				request = win
					.fetch( url, {
						credentials: 'same-origin',
						headers: {
							Accept: 'application/json',
							'X-WP-Nonce': config.nonce || '',
						},
					} )
					.then( answer );
			} else {
				request = Promise.resolve( [] );
			}
			// The row keeps its line (Expand all: the first row on screen), measured when the answer arrives.
			const anchor = () => ( expanding ? firstOnScreen() : id );
			return request
				.then( ( body ) => {
					const rows = Array.isArray( body )
						? body
						: ( body && body.rows ) || [];
					const restore = keepPlace( anchor() );
					addRows( rows, id );
					restore();
					node.loaded = true;
					tr.removeAttribute( 'data-lazy' );
					// The whole answer too (W2 review C-11: the Courses page keeps the curriculum rev it carries).
					fire( 'children', { id, rows, answer: body } );
				} )
				.catch( ( error ) => {
					open.delete( id );
					toast(
						fill( l10n.loadFailed, [
							node.title,
							reason( error ),
						] ),
						{ tone: 'error', retry: () => toggle( id, true ) }
					);
				} )
				.then( () => {
					const restore = keepPlace( anchor() );
					node.loading = false;
					tr.removeAttribute( 'aria-busy' );
					if ( opening.delete( id ) && node.loaded ) {
						land( id );
					}
					sync();
					restore();
				} );
		}

		/**
		 * A row asked open whose rows have landed opens (Expand all: with every row under it).
		 *
		 * @param {string} id Row.
		 */
		function land( id ) {
			open.add( id );
			if ( expanding ) {
				tree.order().forEach( ( other ) => {
					if (
						tree.children( other ).length > 0 &&
						tree.ancestors( other ).indexOf( id ) !== -1
					) {
						open.add( other );
					}
				} );
			}
			fire( 'toggle', { id, open: true } );
		}

		/**
		 * Opens or closes a row. Owner 2026-10-20 (binding: "the arrow goes immediately downwards but it may take 2
		 * seconds for the children to load … a nice loader in the arrow until the children land"): a row whose entries
		 * are not loaded yet stays closed while they load: its arrow becomes a spinner in the same box (aria-busy on
		 * the row, aria-expanded still false), and it opens when the rows land; on an error the arrow is back to closed
		 * and a notice offers Try again. A second press while it loads cancels the opening.
		 *
		 * @param {string}  id     Row.
		 * @param {boolean} [want] Open (true) or close; toggles without it.
		 * @return {Promise} Done (the rows landed, for a lazy row).
		 */
		function toggle( id, want ) {
			id = String( id );
			if ( ! hasKids( id ) ) {
				return Promise.resolve();
			}
			const node = tree.get( id );
			const next =
				want === undefined
					? ! ( isOpen( id ) || opening.has( id ) )
					: Boolean( want );
			if ( next && node.lazy && ! node.loaded ) {
				opening.add( id );
				rowsEl.get( id ).setAttribute( 'aria-busy', 'true' );
				return load( id );
			}
			if ( ! next && opening.delete( id ) ) {
				rowsEl.get( id ).removeAttribute( 'aria-busy' );
			}
			const restore = keepPlace( id );
			if ( next ) {
				open.add( id );
			} else {
				open.delete( id );
				forced.delete( id );
			}
			sync();
			restore();
			fire( 'toggle', { id, open: next } );
			schedulePrefetch();
			return Promise.resolve();
		}

		/**
		 * Expand all / Collapse all. Owner 2026-10-20 ("it does not expand all the children to max level"): Expand all
		 * opens every row at every level, the lazy ones included: their children load in rounds (a round per level),
		 * in batches of up to 25 rows per request through config.childrenMany (else up to 4 rows' own requests at a
		 * time), and the rows they bring open in their turn, until no row is left to load. The table is busy while it
		 * loads; the first row on screen keeps its place (bug 3). Collapse all closes everything.
		 *
		 * @param {boolean} on Expand (true) or collapse.
		 * @return {Promise} Done.
		 */
		function expandAll( on ) {
			const mine = ++runs;
			const button = $( '[data-rl-tree-expand="1"]' );
			if ( ! on ) {
				expanding = false;
				opening.clear();
				el.classList.remove( 'is-loading' );
				[ table, button ].forEach(
					( node ) => node && node.removeAttribute( 'aria-busy' )
				);
				// The first row on screen folds into its top-level row, which takes its line.
				const first = firstOnScreen();
				const restore = keepPlace(
					first,
					first ? tree.ancestors( first ).pop() : ''
				);
				open.clear();
				forced = new Set();
				sync();
				restore();
				return Promise.resolve();
			}
			const tried = new Set();
			const openLoaded = () => {
				const restore = keepPlace( firstOnScreen() );
				tree.order().forEach( ( id ) => {
					if ( tree.children( id ).length > 0 ) {
						open.add( id );
					}
				} );
				sync();
				restore();
			};
			openLoaded();
			const round = () => {
				const lazy = tree.order().filter( ( id ) => {
					const n = tree.get( id );
					return (
						n.lazy &&
						! n.loaded &&
						! n.loading &&
						n.count > 0 &&
						! tried.has( id )
					);
				} );
				if ( ! lazy.length ) {
					return Promise.resolve();
				}
				// Each one opens when its rows land (load() / loadBatch()), its arrow a spinner meanwhile; so does a row
				// whose rows a prefetch is bringing.
				tree.order().forEach( ( id ) => {
					if ( tree.get( id ).loading ) {
						opening.add( id );
					}
				} );
				lazy.forEach( ( id ) => {
					tried.add( id );
					opening.add( id );
				} );
				return loadMany( lazy ).then( () => {
					if ( mine !== runs ) {
						return null;
					}
					openLoaded();
					return round();
				} );
			};
			expanding = true;
			el.classList.add( 'is-loading' );
			[ table, button ].forEach(
				( node ) => node && node.setAttribute( 'aria-busy', 'true' )
			);
			return round().then( () => {
				if ( mine !== runs ) {
					return;
				}
				expanding = false;
				el.classList.remove( 'is-loading' );
				[ table, button ].forEach(
					( node ) => node && node.removeAttribute( 'aria-busy' )
				);
				openLoaded();
			} );
		}

		/**
		 * The first row shown on screen (the anchor of Expand all / Collapse all), else the first shown row.
		 *
		 * @return {string} Row ID ('' without rows).
		 */
		function firstOnScreen() {
			const shownRows = visibleOrder();
			const top = screenBand()[ 0 ];
			const onScreen = shownRows.find(
				( id ) => rowsEl.get( id ).getBoundingClientRect().bottom > top
			);
			return onScreen || shownRows[ 0 ] || '';
		}

		/**
		 * The band of the screen where rows show: the frame below its sticky head row, else the window.
		 *
		 * @return {Array<number>} [top, bottom].
		 */
		function screenBand() {
			const box = frame();
			if ( ! box ) {
				return [ 0, win.innerHeight || 0 ];
			}
			const r = box.getBoundingClientRect();
			const head =
				table && table.tHead
					? table.tHead.getBoundingClientRect().height
					: 0;
			return [ r.top + head, r.bottom ];
		}

		/**
		 * Owner 2026-10-20 (an expand waited 2.4 s for its entries): after the first paint, when the view stops
		 * scrolling and after a row opens, the entries of the lazy rows on screen load in ONE quiet batch
		 * (config.childrenMany, up to 25 rows), never a request per row; expanding one of them is then instant. A row
		 * is asked once; one the answer leaves out loads on its own when opened.
		 */
		function schedulePrefetch() {
			if ( ! config.childrenMany ) {
				return;
			}
			win.clearTimeout( prefetchTimer );
			prefetchTimer = win.setTimeout( () => {
				if ( expanding || drag ) {
					return;
				}
				const [ top, bottom ] = screenBand();
				const ids = visibleOrder()
					.filter( ( id ) => {
						const n = tree.get( id );
						if (
							! n.lazy ||
							n.loaded ||
							n.loading ||
							! ( n.count > 0 ) ||
							asked.has( id )
						) {
							return false;
						}
						const r = rowsEl.get( id ).getBoundingClientRect();
						return r.bottom > top && r.top < bottom;
					} )
					.slice( 0, 25 );
				ids.forEach( ( id ) => asked.add( id ) );
				if ( ids.length ) {
					loadBatch( ids, true );
				}
			}, 250 );
		}

		/**
		 * Loads the children of several lazy rows: batches of 25 through config.childrenMany, up to 3 batches at a
		 * time; without it, the rows' own requests, 4 at a time. A failed batch leaves its rows unloaded.
		 *
		 * @param {Array<string>} ids Rows.
		 * @return {Promise} Done.
		 */
		function loadMany( ids ) {
			const groups = [];
			const size = config.childrenMany ? 25 : 4;
			for ( let i = 0; i < ids.length; i += size ) {
				groups.push( ids.slice( i, i + size ) );
			}
			say( l10n.loading );
			let next = 0;
			const worker = () => {
				if ( next >= groups.length ) {
					return Promise.resolve();
				}
				const group = groups[ next++ ];
				return (
					config.childrenMany
						? loadBatch( group )
						: Promise.all( group.map( ( id ) => load( id ) ) )
				).then( worker );
			};
			const lanes = Math.min(
				config.childrenMany ? 3 : 1,
				groups.length
			);
			const all = [];
			for ( let i = 0; i < lanes; i++ ) {
				all.push( worker() );
			}
			return Promise.all( all );
		}

		/**
		 * One batch request (config.childrenMany with `rows=`): the answer's rows (each with its `parent`) join the
		 * tree; the rows it covers (`loaded`, else the keys of `curricula`: the Courses page's revs) are loaded, and
		 * `children` fires for each with its curriculum. A row it leaves out (no right to it) loads on its own when
		 * opened.
		 *
		 * @param {Array<string>} ids     Rows (≤ 25).
		 * @param {boolean}       [quiet] A prefetch: no busy arrows, no message; a row opened meanwhile that did not
		 *                                load then loads on its own.
		 * @return {Promise} Done.
		 */
		function loadBatch( ids, quiet ) {
			const url =
				String( config.childrenMany ) +
				( String( config.childrenMany ).indexOf( '?' ) === -1
					? '?'
					: '&' ) +
				'rows=' +
				ids.map( ( id ) => encodeURIComponent( id ) ).join( ',' );
			ids.forEach( ( id ) => {
				tree.get( id ).loading = true;
				if ( ! quiet ) {
					rowsEl.get( id ).setAttribute( 'aria-busy', 'true' );
				}
			} );
			return win
				.fetch( url, {
					credentials: 'same-origin',
					headers: {
						Accept: 'application/json',
						'X-WP-Nonce': config.nonce || '',
					},
				} )
				.then( answer )
				.then( ( body ) => {
					const rows = ( body && body.rows ) || [];
					const curricula = ( body && body.curricula ) || {};
					const covered = Array.isArray( body && body.loaded )
						? body.loaded.map( String )
						: Object.keys( curricula );
					const restore = keepPlace( firstOnScreen() );
					addRows( rows );
					restore();
					ids.filter( ( id ) => covered.includes( id ) ).forEach(
						( id ) => {
							tree.get( id ).loaded = true;
							rowsEl.get( id ).removeAttribute( 'data-lazy' );
							fire( 'children', {
								id,
								rows: rows.filter(
									( r ) => String( r.parent || '' ) === id
								),
								answer: { curriculum: curricula[ id ] },
							} );
						}
					);
				} )
				.catch( ( error ) => {
					if ( ! quiet ) {
						toast(
							fill( l10n.loadFailed, [
								tree.get( ids[ 0 ] ).title,
								reason( error ),
							] ),
							{ tone: 'error', retry: () => expandAll( true ) }
						);
					}
				} )
				.then( () => {
					const restore = keepPlace( firstOnScreen() );
					const again = [];
					ids.forEach( ( id ) => {
						tree.get( id ).loading = false;
						rowsEl.get( id ).removeAttribute( 'aria-busy' );
						if ( ! opening.has( id ) ) {
							return;
						}
						if ( tree.get( id ).loaded ) {
							opening.delete( id );
							land( id );
						} else if ( quiet ) {
							again.push( id ); // Opened while the prefetch failed: its own request.
						} else {
							opening.delete( id );
						}
					} );
					sync();
					restore();
					again.forEach( ( id ) => {
						rowsEl.get( id ).setAttribute( 'aria-busy', 'true' );
						load( id );
					} );
				} );
		}

		// ── Search ────────────────────────────────────────────────────────────────

		// Whether any filter is set ('' and an empty list are "any").
		function faceted() {
			return Object.keys( facets ).some( ( k ) => {
				const v = facets[ k ];
				return ! ( v === '' || v === null || v === undefined || ( Array.isArray( v ) && ! v.length ) );
			} );
		}

		// Whether a row answers every filter: its data-ra-f lists the value (a list filter: any of its values). A row
		// without values (a category, a placement) answers none: it shows as a match's ancestor or descendant.
		function facetOk( id ) {
			const tr = rowsEl.get( id );
			if ( ! tr || ! tr.hasAttribute( 'data-ra-f' ) ) {
				return false;
			}
			let values = {};
			try {
				values = JSON.parse( tr.getAttribute( 'data-ra-f' ) ) || {};
			} catch ( e ) {
				values = {};
			}
			return Object.keys( facets ).every( ( k ) => {
				const v = facets[ k ];
				if ( v === '' || v === null || v === undefined ) {
					return true;
				}
				const asked = ( Array.isArray( v ) ? v : [ v ] ).map( String );
				const has = ( Array.isArray( values[ k ] ) ? values[ k ] : [] ).map( String );
				return ! asked.length || asked.some( ( x ) => has.indexOf( x ) > -1 );
			} );
		}

		// The rows shown: those that contain the term and answer the filters, their ancestors (opened) and, for the
		// filters alone, their descendants (a lesson's placements stay reachable).
		function recompute() {
			const any = faceted();
			if ( ! query && ! any && ! pageSize ) {
				shown = null;
				forced = new Set();
				return;
			}
			shown = new Set();
			forced = new Set();
			tree.order().forEach( ( id ) => {
				if ( ! query && ! any ) {
					shown.add( id ); // nothing narrows: the page is taken from every row
					return;
				}
				if ( ( query && ! matches( query, hay( id ) ) ) || ( any && ! facetOk( id ) ) ) {
					return;
				}
				shown.add( id );
				tree.ancestors( id ).forEach( ( a ) => {
					shown.add( a );
					forced.add( a );
				} );
				if ( any && ! query ) {
					const stack = tree.children( id ).slice();
					while ( stack.length ) {
						const c = stack.pop();
						shown.add( c );
						stack.push( ...tree.children( c ) );
					}
				}
			} );
			if ( pageSize ) {
				paginate();
				syncPager();
			}
		}

		// One page of the counted rows let through: those rows, the rows under them and the rows above them (opened only
		// by a search or a filter, as before).
		function paginate() {
			const items = counted().filter( ( id ) => shown.has( id ) );
			matched = items.length;
			const kit = engine();
			const at = kit
				? kit.page( matched, pageNo, pageSize )
				: {
						page: Math.min(
							Math.max( 1, pageNo ),
							Math.max( 1, Math.ceil( matched / pageSize ) )
						),
				  };
			pageNo = at.page;
			const keep = new Set(
				items.slice( ( pageNo - 1 ) * pageSize, pageNo * pageSize )
			);
			const next = new Set();
			shown.forEach( ( id ) => {
				if (
					keep.has( id ) ||
					tree.ancestors( id ).some( ( a ) => keep.has( a ) )
				) {
					next.add( id );
				}
			} );
			keep.forEach( ( id ) =>
				tree.ancestors( id ).forEach( ( a ) => next.add( a ) )
			);
			shown = next;
		}

		// A page's address: this one with `paged` (none for the first page), as the server's pager links.
		function pageUrl( n ) {
			const kit = engine();
			return kit
				? kit.address( win.location.href, { paged: n > 1 ? n : '' } )
				: win.location.href;
		}

		/**
		 * The pager under the tree (UI\Pager::with_summary()'s markup: the summary, then the kit's pager from the
		 * library's engine, pager(); on a kit render the kit's table footer around them, else our box). None when
		 * everything fits on one page or without the engine (the server's stays).
		 */
		function syncPager() {
			const kit = engine();
			if ( ! pagerEl || ! kit ) {
				return;
			}
			const t = pages.l10n || {};
			const at = kit.page( matched, pageNo, pageSize );
			pagerEl.textContent = '';
			if ( at.pages <= 1 ) {
				return;
			}
			const box = doc.createElement( 'div' );
			const summary = doc.createElement( config.kit ? 'div' : 'p' );
			if ( config.kit ) {
				box.className = 'rooster-admin-table__footer';
				summary.setAttribute( 'data-rl-table-summary', '1' );
			} else {
				box.className = 'rooster-lms rooster-lms-list-pages';
				summary.className = 'rooster-lms-table__summary';
			}
			summary.setAttribute( 'role', 'status' );
			summary.textContent = kit.fill( t.summary, [
				num( at.first ),
				num( at.last ),
				num( at.total ),
			] );
			box.appendChild( summary );
			// The engine's markup: escaped labels, the server's escaped icon.
			box.insertAdjacentHTML(
				'beforeend',
				kit.pager( at.page, at.pages, {
					url: pageUrl,
					label: t.label,
					prev: t.prev,
					next: t.next,
					page: t.page,
					chevron: pages.chevron || '',
					num,
				} )
			);
			pagerEl.appendChild( box );
		}

		/**
		 * Shows page n of the rows let through: no request; the address keeps the page, the focus stays on the pager and
		 * the tree's top comes into view when it was above it.
		 *
		 * @param {number} n Page.
		 */
		function goToPage( n ) {
			pageNo = Math.max( 1, n );
			recompute();
			sync();
			if ( win.history && win.history.replaceState ) {
				win.history.replaceState( win.history.state, '', pageUrl( pageNo ) );
			}
			const current = pagerEl
				? pagerEl.querySelector( '[aria-current="page"]' )
				: null;
			if ( current ) {
				current.focus( { preventScroll: true } );
			}
			if ( el.getBoundingClientRect().top < 0 && el.scrollIntoView ) {
				el.scrollIntoView( { block: 'start' } );
			}
			say( countEl ? countEl.textContent : '' );
		}

		// The page's filters changed (its filter bar, with no request): the rows shown follow.
		function setFacets( next ) {
			facets = Object.assign( {}, next || {} );
			pageNo = 1;
			recompute();
			sync();
			say( countEl ? countEl.textContent : '' );
			return shown ? shown.size : tree.nodes.size;
		}

		function filter( text ) {
			query = fold( text );
			pageNo = 1;
			recompute();
			sync();
			say( countEl ? countEl.textContent : '' );
			fire( 'search', {
				query: text,
				found: shown ? shown.size : tree.nodes.size,
			} );
			return shown ? shown.size : tree.nodes.size;
		}

		// ── Toasts, saving, undo ──────────────────────────────────────────────────

		/**
		 * A toast (not a live region: say() announces), with Undo when `undo` is given. Stays while hovered or focused.
		 *
		 * @param {string} text   Message.
		 * @param {Object} [more] {tone: info | success | error, undo: Function}.
		 * @return {Element|null} Toast.
		 */
		function toast( text, more ) {
			const o = more || {};
			say( text );
			if ( ! toasts || ! text ) {
				return null;
			}
			const node = doc.createElement( 'div' );
			node.className = `${ B }__toast is-${ o.tone || 'info' }`;
			const p = doc.createElement( 'span' );
			p.className = `${ B }__toast-text`;
			p.textContent = text;
			node.appendChild( p );
			const close = () => {
				win.clearTimeout( node.timer );
				node.remove();
			};
			// Undo, or Try again (a load that failed).
			const act = typeof o.undo === 'function' ? 'undo' : '';
			const run = o.undo || o.retry;
			if ( typeof run === 'function' ) {
				const kit = kitUi();
				const b = doc.createElement( 'button' );
				b.type = 'button';
				// The kit's small outline button on a chrome screen.
				b.className = kit
					? kit.classes.button( 'outline', { size: 'sm' } )
					: 'rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm';
				b.setAttribute(
					act ? 'data-rl-tree-undo' : 'data-rl-tree-retry',
					''
				);
				b.textContent = act
					? l10n.undo || 'Undo'
					: l10n.retry || 'Try again';
				b.addEventListener( 'click', () => {
					close();
					run();
				} );
				node.appendChild( b );
			}
			const x = doc.createElement( 'button' );
			x.type = 'button';
			x.className = `${ B }__toast-close`;
			x.setAttribute( 'aria-label', l10n.close || 'Close' );
			x.textContent = '×';
			x.addEventListener( 'click', close );
			node.appendChild( x );
			const arm = () => {
				win.clearTimeout( node.timer );
				node.timer = win.setTimeout( close, TOAST_FOR );
			};
			const hold = () => win.clearTimeout( node.timer );
			node.addEventListener( 'mouseenter', hold );
			node.addEventListener( 'focusin', hold );
			node.addEventListener( 'mouseleave', arm );
			node.addEventListener( 'focusout', arm );
			while ( toasts.children.length >= 3 ) {
				toasts.firstChild.remove();
			}
			toasts.appendChild( node );
			arm();
			return node;
		}

		function reason( error ) {
			return ( error && error.message ) || l10n.noAnswer || '';
		}

		/**
		 * A fetch answer as JSON, or a thrown Error with the server's message.
		 *
		 * @param {Response} res Response.
		 * @return {Promise<Object>} Body.
		 */
		function answer( res ) {
			return res
				.json()
				.catch( () => ( {} ) )
				.then( ( body ) => {
					if ( ! res.ok ) {
						const e = new Error( ( body && body.message ) || '' );
						e.code = body && body.code;
						e.status = res.status;
						throw e;
					}
					return body;
				} );
		}

		/**
		 * Saves one step: options.save / setSave(), else a `rl-tree:save` listener's respondWith(), else POST to
		 * config.save, else nothing to save (the step stays local).
		 *
		 * @param {Object} op Step.
		 * @return {Promise<Object>} Answer.
		 */
		function send( op ) {
			if ( saver ) {
				return Promise.resolve().then( () => saver( op ) );
			}
			let promise = null;
			fire( 'save', {
				op,
				respondWith: ( p ) => {
					promise = p;
				},
			} );
			if ( promise ) {
				return Promise.resolve( promise );
			}
			if ( config.save ) {
				return win
					.fetch( config.save, {
						method: 'POST',
						credentials: 'same-origin',
						headers: {
							'Content-Type': 'application/json',
							Accept: 'application/json',
							'X-WP-Nonce': config.nonce || '',
						},
						body: JSON.stringify( op ),
					} )
					.then( answer );
			}
			return Promise.resolve( {} );
		}

		/**
		 * Queues a step already applied on screen: one request at a time; on failure `revert` runs and a toast says why.
		 *
		 * @param {Object}   op     Step.
		 * @param {Function} revert Puts the screen back.
		 * @param {Function} done   On success (answer).
		 * @return {Promise<boolean>} Saved.
		 */
		function commit( op, revert, done ) {
			pending++;
			el.classList.add( 'is-saving' );
			const run = chain.then( () =>
				send( op ).then(
					( body ) => {
						done( body || {} );
						fire( op.op === 'move' ? 'move' : 'edit', {
							op,
							answer: body || {},
						} );
						return true;
					},
					( error ) => {
						revert();
						toast(
							fill(
								op.op === 'move'
									? l10n.failedMove
									: l10n.failedEdit,
								[ reason( error ) ]
							),
							{ tone: 'error' }
						);
						fire( 'error', { op, error } );
						return false;
					}
				)
			);
			chain = run.then( () => {
				pending--;
				if ( pending === 0 ) {
					el.classList.remove( 'is-saving' );
				}
			} );
			return run;
		}

		function pushUndo( entry ) {
			undoStack = undoStack.concat( [ entry ] ).slice( -MAX_UNDO );
		}

		/**
		 * Undoes the last step (or a given one): its inverse is applied and saved like any step, without a new Undo.
		 *
		 * @param {Object} [entry] Entry; default the last.
		 * @return {Promise<boolean>} Saved.
		 */
		function undo( entry ) {
			const e = entry || undoStack[ undoStack.length - 1 ];
			if ( ! e ) {
				return Promise.resolve( false );
			}
			undoStack = undoStack.filter( ( x ) => x !== e );
			if ( e.toast ) {
				e.toast.remove();
			}
			const op = e.op;
			fire( 'undo', { op } );
			if ( op.op === 'move' ) {
				return moveTo( op.id, op.from.parent, op.from.position, {
					undo: true,
				} );
			}
			return edit( op.id, op.field, op.previous, { undo: true } );
		}

		// ── Moves ─────────────────────────────────────────────────────────────────

		function refusal( code, id, parent ) {
			return fill( l10n[ code ] || l10n.kind || '', [
				titleOf( code === 'unloaded' ? parent : id ),
			] );
		}

		/**
		 * Why a row cannot go to a place ('' = it can): the drop rules, then the consumer's check.
		 *
		 * @param {string} id     Row.
		 * @param {string} parent New parent.
		 * @param {number} index  New index.
		 * @return {string} Reason text.
		 */
		function why( id, parent, index ) {
			if ( sortBy ) {
				return l10n.sortedNoMove || '';
			}
			const code = checkDrop( tree, rules, id, parent, index );
			if ( code ) {
				return refusal( code, id, parent );
			}
			const op = {
				op: 'move',
				id,
				kind: tree.get( id ).kind,
				parent,
				position: index,
			};
			if ( typeof opts.canDrop === 'function' ) {
				const text = opts.canDrop( op, api );
				if ( text ) {
					return String( text );
				}
			}
			const event = fire( 'beforemove', { op, reason: '' }, true );
			if ( event.defaultPrevented ) {
				return event.detail.reason || refusal( 'kind', id );
			}
			return '';
		}

		function movedText( id ) {
			const parent = tree.parentOf( id );
			const sibs = tree.children( parent );
			const at = sibs.indexOf( id ) + 1;
			return parent === ''
				? fill( l10n.movedTop, [
						titleOf( id ),
						num( at ),
						num( sibs.length ),
				  ] )
				: fill( l10n.moved, [
						titleOf( id ),
						num( at ),
						num( sibs.length ),
						titleOf( parent ),
				  ] );
		}

		/**
		 * Moves a row and saves it (instant save, Undo toast; a failure puts it back).
		 *
		 * @param {string} id     Row.
		 * @param {string} parent New parent ('' = top level).
		 * @param {number} index  New index among the new siblings (the row not counted).
		 * @param {Object} [more] {undo: true when undoing}.
		 * @return {Promise<boolean>} Saved (false: refused or failed).
		 */
		function moveTo( id, parent, index, more ) {
			id = String( id );
			parent = String( parent );
			const m = more || {};
			const text = why( id, parent, index );
			if ( text ) {
				say( text );
				return Promise.resolve( false );
			}
			const node = tree.get( id );
			if ( node.parent === parent && tree.indexOf( id ) === index ) {
				return Promise.resolve( true );
			}
			const from = tree.move( id, parent, index );
			if ( parent !== '' ) {
				open.add( parent );
			}
			sync();
			const sibs = tree.children( parent );
			const op = {
				op: 'move',
				id,
				kind: node.kind,
				parent,
				position: index,
				after: index > 0 ? sibs[ index - 1 ] : null,
				order: sibs.slice(),
				from,
				undo: Boolean( m.undo ),
			};
			say( movedText( id ) );
			return commit(
				op,
				() => {
					if ( tree.get( id ) && tree.parentOf( id ) === parent ) {
						tree.move( id, from.parent, from.position );
						sync();
					}
				},
				() => {
					if ( m.undo ) {
						toast( l10n.undone, { tone: 'success' } );
						return;
					}
					const entry = { op };
					entry.toast = toast( movedText( id ), {
						tone: 'success',
						undo: () => undo( entry ),
					} );
					pushUndo( entry );
				}
			);
		}

		function moveBy( id, delta ) {
			id = String( id );
			const parent = tree.parentOf( id );
			const at = tree.indexOf( id );
			const last = tree.children( parent ).length - 1;
			if ( delta < 0 && at === 0 ) {
				say( refusal( 'first', id ) );
				return Promise.resolve( false );
			}
			if ( delta > 0 && at === last ) {
				say( refusal( 'last', id ) );
				return Promise.resolve( false );
			}
			const done = moveTo( id, parent, at + delta );
			focusRow( id );
			return done;
		}

		// ── Inline edit ───────────────────────────────────────────────────────────

		function fieldEl( id, field ) {
			const tr = rowsEl.get( String( id ) );
			if ( ! tr ) {
				return null;
			}
			return tr.querySelector(
				`[data-rl-tree-label][data-field="${ field }"], [data-rl-tree-text][data-field="${ field }"]`
			);
		}

		function setText( id, field, value ) {
			const target = fieldEl( id, field );
			if ( ! target ) {
				return;
			}
			const a = target.querySelector( 'a' );
			( a || target ).textContent = value;
			const node = tree.get( id );
			if ( target.hasAttribute( 'data-rl-tree-label' ) ) {
				node.title = value;
			}
			node.hay = undefined;
		}

		/**
		 * Saves a new text for a field (instant save, Undo toast; a failure restores the old text).
		 *
		 * @param {string} id     Row.
		 * @param {string} field  Field (a column key the row lists in data-edit).
		 * @param {string} value  New text.
		 * @param {Object} [more] {undo: true when undoing}.
		 * @return {Promise<boolean>} Saved.
		 */
		function edit( id, field, value, more ) {
			id = String( id );
			const m = more || {};
			const node = tree.get( id );
			const target = fieldEl( id, field );
			if ( ! node || ! target || node.edit.indexOf( field ) === -1 ) {
				return Promise.resolve( false );
			}
			const previous = ( target.querySelector( 'a' ) || target )
				.textContent;
			value = String( value ).trim();
			if ( value === '' || value === previous ) {
				return Promise.resolve( false );
			}
			setText( id, field, value );
			const op = {
				op: 'edit',
				id,
				kind: node.kind,
				field,
				value,
				previous,
				undo: Boolean( m.undo ),
			};
			return commit(
				op,
				() => setText( id, field, previous ),
				( body ) => {
					if (
						body &&
						typeof body.value === 'string' &&
						body.value !== value
					) {
						setText( id, field, body.value ); // The server's normalised text.
					}
					if ( m.undo ) {
						toast( l10n.undone, { tone: 'success' } );
						return;
					}
					const entry = { op };
					entry.toast = toast(
						fill( l10n.renamed, [ previous, value ] ),
						{ tone: 'success', undo: () => undo( entry ) }
					);
					pushUndo( entry );
				}
			);
		}

		/**
		 * Opens the inline editor of a field: Enter saves, Escape cancels, leaving the field saves.
		 *
		 * @param {string} id      Row.
		 * @param {string} [field] Field (default: the first the row lists).
		 * @return {Element|null} The input.
		 */
		function startEdit( id, field ) {
			id = String( id );
			const node = tree.get( id );
			if ( ! node || node.edit.length === 0 ) {
				return null;
			}
			const f = field || node.edit[ 0 ];
			const target = fieldEl( id, f );
			if ( ! target || node.edit.indexOf( f ) === -1 || target.hidden ) {
				return null;
			}
			const before = ( target.querySelector( 'a' ) || target )
				.textContent;
			const input = doc.createElement( 'input' );
			input.type = 'text';
			const kit = kitUi();
			// The kit's input on a chrome screen (its __edit class keeps the cell's size).
			input.className = `${
				kit ? kit.classes.input() : 'rooster-lms-input'
			} ${ B }__edit`;
			input.value = before;
			input.setAttribute(
				'aria-label',
				fill( l10n.editLabel, [ before ] )
			);
			target.hidden = true;
			target.parentNode.insertBefore( input, target.nextSibling );
			let finished = false;
			const finish = ( save ) => {
				if ( finished ) {
					return;
				}
				finished = true;
				input.remove();
				target.hidden = false;
				focusRow( id );
				if ( save ) {
					edit( id, f, input.value );
				}
			};
			input.addEventListener( 'keydown', ( event ) => {
				event.stopPropagation();
				if ( event.key === 'Enter' ) {
					event.preventDefault();
					finish( true );
				} else if ( event.key === 'Escape' ) {
					event.preventDefault();
					finish( false );
				}
			} );
			input.addEventListener( 'blur', () => finish( true ) );
			input.addEventListener( 'click', ( event ) =>
				event.stopPropagation()
			);
			input.focus();
			input.select();
			return input;
		}

		// ── Row menu ──────────────────────────────────────────────────────────────

		function closeMenu( refocus ) {
			if ( ! menu ) {
				return;
			}
			const { node, button, id } = menu;
			menu = null;
			node.remove();
			button.setAttribute( 'aria-expanded', 'false' );
			if ( refocus ) {
				focusRow( id );
			}
		}

		/**
		 * The menu items of a row: the kind's actions, the row's own, then Rename, Move up, Move down, Move to….
		 *
		 * @param {string} id Row.
		 * @return {Array<Object>} Items {id, label, href?, danger?, builtin?}.
		 */
		function menuItems( id ) {
			const node = tree.get( id );
			const items = []
				.concat( ( config.actions || {} )[ node.kind ] || [] )
				.concat( node.actions || [] );
			if ( node.edit.length ) {
				items.push( {
					id: 'rename',
					label: l10n.rename,
					builtin: true,
				} );
			}
			if ( node.movable ) {
				const at = tree.indexOf( id );
				const last = tree.children( node.parent ).length - 1;
				if ( at > 0 ) {
					items.push( {
						id: 'move-up',
						label: l10n.moveUp,
						builtin: true,
					} );
				}
				if ( at < last ) {
					items.push( {
						id: 'move-down',
						label: l10n.moveDown,
						builtin: true,
					} );
				}
				items.push( {
					id: 'move-to',
					label: l10n.moveTo,
					builtin: true,
				} );
			}
			return items;
		}

		function runItem( id, item ) {
			closeMenu( item.builtin );
			if ( item.id === 'rename' && item.builtin ) {
				startEdit( id );
			} else if ( item.id === 'move-up' && item.builtin ) {
				moveBy( id, -1 );
			} else if ( item.id === 'move-down' && item.builtin ) {
				moveBy( id, 1 );
			} else if ( item.id === 'move-to' && item.builtin ) {
				openMoveDialog( id );
			} else {
				fire( 'action', {
					action: item.id,
					id,
					row: tree.get( id ),
					element: rowsEl.get( id ),
				} );
			}
		}

		/**
		 * Where a pop-up goes, in viewport coordinates: below its button, or above it when it does not fit below
		 * and fits above (or the room above is larger); scrolling inside when neither side holds it. The rule of the
		 * kit menu (src/admin/kit/menu.js placeMenu(), flipY; owner 2026-10-24: "the existing drop-downs run the risk
		 * of going down in the page ... use the same pattern").
		 *
		 * @param {Element} node The pop-up, in the document and measurable.
		 * @param {DOMRect} r    The button's rect.
		 * @return {number} The pop-up's top, in viewport coordinates.
		 */
		function placeBelowOrAbove( node, r ) {
			const vh = win.innerHeight || 768;
			const height = node.offsetHeight;
			let top = r.bottom + 4;
			node.style.maxHeight = '';
			node.style.overflowY = '';
			if ( top + height > vh - 8 ) {
				const below = vh - 8 - top;
				const above = r.top - 4 - 8;
				if ( height <= above || above > below ) {
					const fit = Math.min( height, above );
					top = r.top - 4 - fit;
					if ( fit < height ) {
						node.style.maxHeight = fit + 'px';
						node.style.overflowY = 'auto';
					}
				} else {
					node.style.maxHeight = below + 'px';
					node.style.overflowY = 'auto';
				}
			}
			return top;
		}

		/**
		 * Opens the row menu (⋯) under its button; arrows move, Enter / Space run, Escape and Tab close.
		 *
		 * @param {string} id Row.
		 * @return {Element|null} Menu.
		 */
		function openMenu( id ) {
			id = String( id );
			closeMenu( false );
			const tr = rowsEl.get( id );
			const button = tr
				? tr.querySelector( '[data-rl-tree-menu]' )
				: null;
			const items = tr ? menuItems( id ) : [];
			if ( ! button || items.length === 0 ) {
				return null;
			}
			const node = doc.createElement( 'div' );
			node.className = `${ B }__menu`;
			node.setAttribute( 'role', 'menu' );
			node.setAttribute(
				'aria-label',
				fill( l10n.actionsFor, [ titleOf( id ) ] )
			);
			items.forEach( ( item ) => {
				const entry = doc.createElement( item.href ? 'a' : 'button' );
				if ( item.href ) {
					entry.href = item.href;
					// "View" opens the site in a new tab (owner 2026-10-26), said to screen readers.
					if ( item.blank ) {
						entry.target = '_blank';
						entry.rel = 'noopener';
					}
				} else {
					entry.type = 'button';
				}
				entry.className = `${ B }__menu-item${
					item.danger ? ' is-danger' : ''
				}`;
				entry.setAttribute( 'role', 'menuitem' );
				entry.setAttribute( 'data-action', item.id );
				entry.tabIndex = -1;
				entry.textContent = item.label;
				if ( item.href && item.blank && l10n.newTab ) {
					const note = doc.createElement( 'span' );
					note.className = 'screen-reader-text';
					note.textContent = ' ' + l10n.newTab;
					entry.appendChild( note );
				}
				entry.addEventListener( 'click', ( event ) => {
					if ( item.href ) {
						closeMenu( false );
						return;
					}
					event.preventDefault();
					runItem( id, item );
				} );
				node.appendChild( entry );
			} );
			node.addEventListener( 'keydown', ( event ) => {
				const list = Array.from(
					node.querySelectorAll( '[role="menuitem"]' )
				);
				const at = list.indexOf( doc.activeElement );
				let next = null;
				if ( event.key === 'ArrowDown' ) {
					next = list[ ( at + 1 ) % list.length ];
				} else if ( event.key === 'ArrowUp' ) {
					next = list[ ( at - 1 + list.length ) % list.length ];
				} else if ( event.key === 'Home' ) {
					next = list[ 0 ];
				} else if ( event.key === 'End' ) {
					next = list[ list.length - 1 ];
				} else if ( event.key === 'Escape' || event.key === 'Tab' ) {
					event.preventDefault();
					closeMenu( true );
					return;
				} else if ( event.key === ' ' && at !== -1 ) {
					event.preventDefault();
					list[ at ].click();
					return;
				} else {
					return;
				}
				event.preventDefault();
				next.focus();
			} );
			el.appendChild( node );
			const box = el.getBoundingClientRect();
			const r = button.getBoundingClientRect();
			node.style.top = placeBelowOrAbove( node, r ) - box.top + 'px';
			node.style.insetInlineEnd =
				Math.max( 0, box.right - r.right ) + 'px';
			button.setAttribute( 'aria-expanded', 'true' );
			menu = { node, button, id };
			node.firstChild.focus();
			return node;
		}

		// ── "Move to…" ────────────────────────────────────────────────────────────

		/**
		 * Where a row may go: the top level and each loaded row the rules allow, in tree order.
		 *
		 * @param {string} id Row.
		 * @return {Array<{parent: string, label: string, size: number}>} Destinations.
		 */
		function destinations( id ) {
			const out = [];
			[ '' ].concat( tree.order() ).forEach( ( p ) => {
				const size = tree
					.children( p )
					.filter( ( c ) => c !== id ).length;
				if ( checkDrop( tree, rules, id, p, size ) === '' ) {
					const depth = p === '' ? 0 : tree.level( p );
					out.push( {
						parent: p,
						label:
							p === ''
								? l10n.topLevel
								: ' '.repeat( depth - 1 ) + titleOf( p ),
						size,
					} );
				}
			} );
			return out;
		}

		function closeDialog() {
			if ( ! dialog ) {
				return;
			}
			const { node, id } = dialog;
			dialog = null;
			if ( typeof node.close === 'function' && node.open ) {
				node.close();
			}
			node.remove();
			focusRow( id );
		}

		/**
		 * The "Move to…" dialog: a destination and a position, then Move.
		 *
		 * @param {string} id Row.
		 * @return {Element|null} Dialog.
		 */
		function openMoveDialog( id ) {
			id = String( id );
			closeDialog();
			const node = tree.get( id );
			if ( ! node || ! node.movable ) {
				return null;
			}
			const places = destinations( id );
			const d = doc.createElement( 'dialog' );
			const uid = `${ el.id || B }-move`;
			d.setAttribute( 'aria-labelledby', uid + '-title' );
			const kit = kitUi();
			if ( kit ) {
				// The admin chrome kit's dialog (Ui::dialog()'s pieces: the header with its close, the body with the
				// stacked field rows, the footer) on a chrome screen; the same hooks.
				d.className = `rooster-admin-dialog rooster-admin-dialog--kit ${ B }__dialog`;
				const row = ( key, hook ) =>
					`<div class="${ kit.classes.field() }"><div class="rooster-admin-field__label"><label for="${ uid }-${ key }"></label></div>` +
					`<div class="rooster-admin-field__control"><select class="${ kit.classes.select() }" id="${ uid }-${ key }" ${ hook }></select></div>` +
					'<div class="rooster-admin-field__pin"></div></div>';
				d.innerHTML =
					`<form method="dialog"><div class="rooster-admin-dialog__header"><h2 id="${ uid }-title"></h2>` +
					'<button type="button" class="rooster-admin-dialog__x" data-ra-dialog-close></button></div>' +
					`<div class="rooster-admin-dialog__body"><div class="${ kit.classes.fields() }">` +
					row( 'parent', 'data-rl-tree-dest' ) +
					row( 'pos', 'data-rl-tree-pos' ) +
					`</div><p class="${ B }__nowhere" hidden></p></div>` +
					`<div class="rooster-admin-dialog__footer"><button type="button" class="${ kit.classes.button(
						'outline'
					) }" data-rl-tree-cancel></button>` +
					`<button type="submit" class="${ kit.classes.button(
						'primary'
					) }" data-rl-tree-go></button></div></form>`;
				const x = d.querySelector( '[data-ra-dialog-close]' );
				x.setAttribute( 'aria-label', l10n.close || 'Close' );
				x.appendChild(
					kit.icon(
						'x',
						16,
						'rooster-admin-icon rooster-admin-icon--close',
						{ doc }
					)
				);
				x.addEventListener( 'click', () => closeDialog() );
			} else {
				d.className = `rooster-lms-dialog ${ B }__dialog`;
				d.innerHTML =
					`<form method="dialog"><div class="rooster-lms-dialog__header"><h2 id="${ uid }-title"></h2></div>` +
					`<div class="rooster-lms-dialog__body"><p class="${ B }__field"><label for="${ uid }-parent"></label><select class="rooster-lms-select" id="${ uid }-parent" data-rl-tree-dest></select></p>` +
					`<p class="${ B }__field"><label for="${ uid }-pos"></label><select class="rooster-lms-select" id="${ uid }-pos" data-rl-tree-pos></select></p>` +
					`<p class="${ B }__nowhere" hidden></p></div>` +
					`<div class="rooster-lms-dialog__footer"><button type="button" class="rooster-lms-button rooster-lms-button--outline" data-rl-tree-cancel></button>` +
					`<button type="submit" class="rooster-lms-button rooster-lms-button--primary" data-rl-tree-go></button></div></form>`;
			}
			d.querySelector( 'h2' ).textContent = fill( l10n.moveTitle, [
				node.title,
			] );
			const labels = d.querySelectorAll( 'label' );
			labels[ 0 ].textContent = l10n.destination;
			labels[ 1 ].textContent = l10n.position;
			d.querySelector( '[data-rl-tree-cancel]' ).textContent =
				l10n.cancel;
			const go = d.querySelector( '[data-rl-tree-go]' );
			go.textContent = l10n.move;
			const dest = d.querySelector( '[data-rl-tree-dest]' );
			const pos = d.querySelector( '[data-rl-tree-pos]' );
			places.forEach( ( p, i ) => {
				const o = doc.createElement( 'option' );
				o.value = String( i );
				o.textContent = p.label;
				o.selected = p.parent === node.parent;
				dest.appendChild( o );
			} );
			const fillPositions = () => {
				const p = places[ Number( dest.value ) ];
				pos.textContent = '';
				if ( ! p ) {
					return;
				}
				for ( let i = 0; i <= p.size; i++ ) {
					const o = doc.createElement( 'option' );
					o.value = String( i );
					o.textContent = num( i + 1 );
					pos.appendChild( o );
				}
				pos.value = String(
					p.parent === node.parent ? tree.indexOf( id ) : p.size
				);
			};
			fillPositions();
			dest.addEventListener( 'change', fillPositions );
			const stuck =
				places.length === 0 ||
				( places.length === 1 &&
					places[ 0 ].parent === node.parent &&
					places[ 0 ].size === 0 );
			if ( stuck ) {
				const p = d.querySelector( `.${ B }__nowhere` );
				p.textContent = l10n.nowhere;
				p.hidden = false;
				go.disabled = true;
			}
			d.querySelector( 'form' ).addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				const p = places[ Number( dest.value ) ];
				const index = Number( pos.value );
				closeDialog();
				if ( p ) {
					moveTo( id, p.parent, index );
				}
			} );
			d.querySelector( '[data-rl-tree-cancel]' ).addEventListener(
				'click',
				closeDialog
			);
			d.addEventListener( 'cancel', ( event ) => {
				event.preventDefault();
				closeDialog();
			} );
			d.addEventListener( 'keydown', ( event ) => {
				event.stopPropagation();
				if ( event.key === 'Escape' ) {
					event.preventDefault();
					closeDialog();
				}
			} );
			el.appendChild( d );
			dialog = { node: d, id };
			if ( typeof d.showModal === 'function' ) {
				d.showModal();
			} else {
				d.setAttribute( 'open', '' );
			}
			dest.focus();
			return d;
		}

		// ── Rows from outside (quick add, delete) ─────────────────────────────────

		/**
		 * Adds rows (built like TreeTable::rows_json()) under a parent, at the end of its children.
		 *
		 * @param {Array<Object>} rows   Rows.
		 * @param {string}        parent Parent of rows without one ('' = top level).
		 * @return {Array<string>} IDs added.
		 */
		function addRows( rows, parent ) {
			const p =
				parent === undefined || parent === null ? '' : String( parent );
			const fresh = ( rows || [] ).map( ( r ) =>
				Object.assign( {}, r, {
					id: String( r.id ),
					kind: r.kind || 'row',
					title: String( r.title || '' ),
					movable: Boolean( r.movable ),
					lazy: Boolean( r.lazy ),
					loaded: ! r.lazy,
					count: Number( r.count ) || 0,
					edit: Array.isArray( r.edit )
						? r.edit
						: columns
								.filter( ( c ) => c.edit )
								.map( ( c ) => c.key ),
					actions: Array.isArray( r.actions ) ? r.actions : [],
					search: [ r.search || '' ]
						.concat(
							columns
								.filter( ( c, i ) => i > 0 && c.search )
								.map( ( c ) => {
									const v = ( r.cells || {} )[ c.key ];
									return v && typeof v === 'object'
										? String( v.html || '' ).replace(
												/<[^>]*>/g,
												' '
										  )
										: String( v || '' );
								} )
						)
						.join( ' ' ),
				} )
			);
			const added = tree.add( fresh, p );
			added.forEach( ( id ) => {
				const row = fresh.find( ( r ) => r.id === id );
				rowsEl.set( id, buildRow( row ) );
				if ( row.open ) {
					open.add( id );
				}
			} );
			if ( p !== '' && tree.get( p ) ) {
				tree.get( p ).loaded = true;
			}
			if ( added.length ) {
				if ( faceted() || pageSize ) {
					recompute(); // children loaded under a filtered row, or a row of the page, join it
				}
				sync();
			}
			return added;
		}

		function removeRow( id ) {
			id = String( id );
			if ( ! tree.get( id ) ) {
				return;
			}
			tree.remove( id ).forEach( ( g ) => {
				rowsEl.delete( g );
				open.delete( g );
				selected.delete( g );
			} );
			undoStack = undoStack.filter( ( e ) => tree.get( e.op.id ) );
			sync();
		}

		// ── Selection ─────────────────────────────────────────────────────────────

		function syncSelection() {
			if ( ! config.select ) {
				return;
			}
			rowsEl.forEach( ( tr, id ) => {
				const box = tr.querySelector( '[data-rl-tree-check]' );
				if ( box ) {
					box.checked = selected.has( id );
					tr.setAttribute(
						'aria-selected',
						selected.has( id ) ? 'true' : 'false'
					);
				}
			} );
			const n = selected.size;
			if ( bulk ) {
				bulk.hidden = n === 0;
			}
			if ( selectedEl ) {
				selectedEl.textContent =
					n === 0
						? ''
						: fill(
								n === 1 ? l10n.selectedOne : l10n.selectedMany,
								[ num( n ) ]
						  );
			}
			if ( checkAll ) {
				const ids = visibleOrder().filter( ( id ) =>
					rowsEl.get( id ).querySelector( '[data-rl-tree-check]' )
				);
				const on = ids.filter( ( id ) => selected.has( id ) ).length;
				checkAll.checked = ids.length > 0 && on === ids.length;
				checkAll.indeterminate = on > 0 && on < ids.length;
			}
		}

		function select( ids, on ) {
			( ids || [] ).forEach( ( id ) => {
				id = String( id );
				const tr = rowsEl.get( id );
				if ( tr && tr.querySelector( '[data-rl-tree-check]' ) ) {
					if ( on === false ) {
						selected.delete( id );
					} else {
						selected.add( id );
					}
				}
			} );
			syncSelection();
			fire( 'select', { ids: Array.from( selected ) } );
		}

		// ── Drag and drop (Pointer Events, no library) ────────────────────────────

		function clearMarks() {
			el.querySelectorAll(
				'.is-drop-before, .is-drop-after, .is-drop-inside, .is-drop-refused'
			).forEach( ( n ) =>
				n.classList.remove(
					'is-drop-before',
					'is-drop-after',
					'is-drop-inside',
					'is-drop-refused'
				)
			);
		}

		function endDrag( drop ) {
			const d = drag;
			drag = null;
			if ( ! d ) {
				return;
			}
			win.clearTimeout( d.hover );
			doc.removeEventListener( 'pointermove', onPointerMove );
			doc.removeEventListener( 'pointerup', onPointerUp );
			doc.removeEventListener( 'pointercancel', onPointerCancel );
			doc.removeEventListener( 'keydown', onDragKey, true );
			el.classList.remove( 'is-dragging' );
			el.querySelectorAll( '.is-dragged' ).forEach( ( n ) =>
				n.classList.remove( 'is-dragged' )
			);
			clearMarks();
			if ( drop && d.started && d.place && ! d.reason ) {
				moveTo( d.id, d.place.parent, d.place.index );
			}
			focusRow( d.id );
		}

		function onPointerMove( event ) {
			const d = drag;
			if ( ! d ) {
				return;
			}
			if ( ! d.started ) {
				if (
					Math.abs( event.clientY - d.y ) < MOUSE_SLOP &&
					Math.abs( event.clientX - d.x ) < MOUSE_SLOP
				) {
					return;
				}
				d.started = true;
				el.classList.add( 'is-dragging' );
				[ d.id ]
					.concat( tree.descendants( d.id ) )
					.forEach( ( id ) =>
						rowsEl.get( id ).classList.add( 'is-dragged' )
					);
			}
			event.preventDefault();
			const under = doc.elementFromPoint
				? doc.elementFromPoint( event.clientX, event.clientY )
				: null;
			const tr = rowOf( under );
			clearMarks();
			if (
				! tr ||
				! el.contains( tr ) ||
				tr.classList.contains( 'is-dragged' )
			) {
				d.place = null;
				return;
			}
			const target = idOf( tr );
			const zone = zoneOf( event.clientY, tr.getBoundingClientRect() );
			d.place = dropPlace( tree, d.id, target, zone, isOpen( target ) );
			const text = why( d.id, d.place.parent, d.place.index );
			tr.classList.add( 'is-drop-' + zone );
			if ( text ) {
				tr.classList.add( 'is-drop-refused' );
				if ( text !== d.reason ) {
					say( text );
				}
			}
			d.reason = text;
			if (
				zone === 'inside' &&
				hasKids( target ) &&
				! isOpen( target )
			) {
				if ( d.hoverOn !== target ) {
					win.clearTimeout( d.hover );
					d.hoverOn = target;
					d.hover = win.setTimeout(
						() => toggle( target, true ),
						EXPAND_AFTER
					);
				}
			} else {
				win.clearTimeout( d.hover );
				d.hoverOn = null;
			}
			const scroll = $( `.${ B }__scroll` );
			if ( scroll ) {
				const r = scroll.getBoundingClientRect();
				if ( event.clientY < r.top + 32 ) {
					scroll.scrollTop -= 12;
				} else if ( event.clientY > r.bottom - 32 ) {
					scroll.scrollTop += 12;
				}
			}
		}

		function onPointerUp() {
			endDrag( true );
		}

		function onPointerCancel() {
			endDrag( false );
		}

		function onDragKey( event ) {
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				event.stopPropagation();
				endDrag( false );
			}
		}

		function onPointerDown( event ) {
			const grip = event.target.closest
				? event.target.closest( '[data-rl-tree-grip]' )
				: null;
			if (
				! grip ||
				! el.contains( grip ) ||
				( event.button !== undefined && event.button > 0 )
			) {
				return;
			}
			const id = idOf( rowOf( grip ) );
			const node = tree.get( id );
			if ( ! node || ! node.movable || drag ) {
				return;
			}
			event.preventDefault();
			drag = {
				id,
				x: event.clientX,
				y: event.clientY,
				started: event.pointerType && event.pointerType !== 'mouse',
				place: null,
				reason: '',
			};
			if ( drag.started ) {
				el.classList.add( 'is-dragging' );
				[ id ]
					.concat( tree.descendants( id ) )
					.forEach( ( d ) =>
						rowsEl.get( d ).classList.add( 'is-dragged' )
					);
			}
			doc.addEventListener( 'pointermove', onPointerMove );
			doc.addEventListener( 'pointerup', onPointerUp );
			doc.addEventListener( 'pointercancel', onPointerCancel );
			doc.addEventListener( 'keydown', onDragKey, true );
		}

		// ── Keyboard and clicks ───────────────────────────────────────────────────

		function onKeyDown( event ) {
			const tr = rowOf( event.target );
			if ( ! tr || event.target !== tr || ! tbody.contains( tr ) ) {
				return;
			}
			const id = idOf( tr );
			const node = tree.get( id );
			const list = visibleOrder();
			const at = list.indexOf( id );
			const rtl =
				( win.getComputedStyle &&
					win.getComputedStyle( el ).direction === 'rtl' ) ||
				false;
			let key = event.key;
			if ( rtl && ( key === 'ArrowLeft' || key === 'ArrowRight' ) ) {
				key = key === 'ArrowLeft' ? 'ArrowRight' : 'ArrowLeft';
			}
			const ctrl = event.ctrlKey || event.metaKey;
			let handled = true;
			if (
				event.altKey &&
				( key === 'ArrowUp' || key === 'ArrowDown' )
			) {
				if ( node.movable ) {
					moveBy( id, key === 'ArrowUp' ? -1 : 1 );
				} else {
					say( refusal( 'locked', id ) );
				}
			} else if (
				event.altKey ||
				( ctrl &&
					! (
						( event.key === 'z' ||
							event.key === 'Z' ||
							event.code === 'KeyZ' ) &&
						! event.shiftKey
					) )
			) {
				handled = false;
			} else if ( ctrl ) {
				undo();
			} else if ( key === 'ArrowDown' ) {
				focusRow( list[ Math.min( list.length - 1, at + 1 ) ] );
			} else if ( key === 'ArrowUp' ) {
				focusRow( list[ Math.max( 0, at - 1 ) ] );
			} else if ( key === 'Home' ) {
				focusRow( list[ 0 ] );
			} else if ( key === 'End' ) {
				focusRow( list[ list.length - 1 ] );
			} else if ( key === 'ArrowRight' ) {
				if ( hasKids( id ) && ! isOpen( id ) ) {
					toggle( id, true );
				} else if ( isOpen( id ) && tree.children( id ).length ) {
					focusRow(
						tree
							.children( id )
							.find( ( c ) => ! rowsEl.get( c ).hidden )
					);
				}
			} else if ( key === 'ArrowLeft' ) {
				if ( isOpen( id ) && hasKids( id ) ) {
					toggle( id, false );
				} else if ( node.parent !== '' ) {
					focusRow( node.parent );
				}
			} else if ( key === 'F2' ) {
				startEdit( id );
			} else if (
				key === 'ContextMenu' ||
				( key === 'F10' && event.shiftKey )
			) {
				openMenu( id );
			} else if ( key === ' ' && config.select ) {
				select( [ id ], ! selected.has( id ) );
			} else if ( key === 'Enter' ) {
				const a = tr.querySelector( '[data-rl-tree-label] a' );
				if ( a ) {
					a.click();
				} else if ( hasKids( id ) ) {
					toggle( id );
				}
			} else {
				handled = false;
			}
			if ( handled ) {
				event.preventDefault();
			}
		}

		function onClick( event ) {
			const target = event.target;
			if (
				menu &&
				! menu.node.contains( target ) &&
				! menu.button.contains( target )
			) {
				closeMenu( false );
			}
			const button = target.closest
				? target.closest( 'button, input, a' )
				: null;
			const tr = rowOf( target );
			if ( columnsOpen() && ! columnsBox.contains( target ) ) {
				columnsMenu( false, false );
			}
			if ( button && button.hasAttribute( 'data-rl-columns' ) ) {
				columnsMenu( ! columnsOpen(), true );
			} else if (
				button &&
				button.hasAttribute( 'data-rl-tree-toggle' )
			) {
				// Owner 2026-10-20: the focus stays on the chevron that was clicked, the view where it was.
				rowsEl.forEach( ( other ) => {
					if ( other !== tr && other.tabIndex === 0 ) {
						other.tabIndex = -1;
					}
				} );
				tr.tabIndex = 0;
				toggle( idOf( tr ) );
				const chevronBtn = tr.querySelector( '[data-rl-tree-toggle]' );
				( chevronBtn || tr ).focus( { preventScroll: true } );
			} else if ( button && button.hasAttribute( 'data-rl-tree-menu' ) ) {
				if ( menu && menu.button === button ) {
					closeMenu( true );
				} else {
					focusRow( idOf( tr ) );
					openMenu( idOf( tr ) );
				}
			} else if (
				button &&
				button.hasAttribute( 'data-rl-tree-expand' )
			) {
				expandAll(
					button.getAttribute( 'data-rl-tree-expand' ) === '1'
				);
			} else if (
				button &&
				button.hasAttribute( 'data-rl-tree-clear' )
			) {
				select( Array.from( selected ), false );
			} else if ( tr && tbody.contains( tr ) && ! button ) {
				focusRow( idOf( tr ) );
			}
		}

		// W2 tr: the Columns tool (the data table's markup and storage; its look in table.css).
		const tableId = String( config.id || el.id || '' );
		const columnsBox = $( '.rooster-lms-table__columns' );

		/**
		 * The column keys the viewer hid (the unticked boxes of the Columns menu).
		 *
		 * @return {Array<string>} Keys.
		 */
		function hiddenColumns() {
			return Array.from( el.querySelectorAll( '[data-rl-column]' ) )
				.filter( ( box ) => ! box.checked )
				.map( ( box ) => box.getAttribute( 'data-rl-column' ) );
		}

		/**
		 * Hides exactly these columns (their boxes, the table's data-rl-hide); stores the choice when asked.
		 *
		 * @param {Array<string>} keys  Column keys.
		 * @param {boolean}       store Whether the choice is the viewer's new one.
		 */
		function setHidden( keys, store ) {
			if ( ! table ) {
				return;
			}
			el.querySelectorAll( '[data-rl-column]' ).forEach( ( box ) => {
				box.checked =
					keys.indexOf( box.getAttribute( 'data-rl-column' ) ) < 0;
			} );
			table.setAttribute(
				'data-rl-hide',
				hiddenIndexes( columns, keys )
			);
			columnsLabel( el );
			if ( store && tableId ) {
				const pref = prefs( tableId );
				pref.hide = keys.slice();
				savePrefs( tableId, pref );
			}
		}

		/**
		 * Opens or closes the Columns menu.
		 *
		 * @param {boolean} show    Whether it opens.
		 * @param {boolean} refocus Whether the focus goes back to the button.
		 */
		function columnsMenu( show, refocus ) {
			if ( ! columnsBox ) {
				return;
			}
			const button = columnsBox.querySelector( '[data-rl-columns]' );
			const list = columnsBox.querySelector(
				'.rooster-lms-table__columns-menu'
			);
			if ( ! button || ! list ) {
				return;
			}
			button.setAttribute( 'aria-expanded', show ? 'true' : 'false' );
			list.hidden = ! show;
			const first = show && list.querySelector( 'input' );
			if ( first ) {
				first.focus();
			} else if ( refocus ) {
				button.focus();
			}
		}

		function columnsOpen() {
			const button =
				columnsBox && columnsBox.querySelector( '[data-rl-columns]' );
			return (
				!! button && button.getAttribute( 'aria-expanded' ) === 'true'
			);
		}

		function onChange( event ) {
			const target = event.target;
			if (
				target.hasAttribute &&
				target.hasAttribute( 'data-rl-column' )
			) {
				setHidden( hiddenColumns(), true );
				return;
			}
			if ( target === checkAll ) {
				const ids = visibleOrder().filter( ( id ) =>
					rowsEl.get( id ).querySelector( '[data-rl-tree-check]' )
				);
				select( ids, target.checked );
			} else if (
				target.hasAttribute &&
				target.hasAttribute( 'data-rl-tree-check' )
			) {
				select( [ idOf( rowOf( target ) ) ], target.checked );
			}
		}

		function onDblClick( event ) {
			const field = event.target.closest
				? event.target.closest(
						'[data-rl-tree-label], [data-rl-tree-text]'
				  )
				: null;
			const tr = rowOf( field );
			if ( field && tr ) {
				event.preventDefault();
				startEdit( idOf( tr ), field.getAttribute( 'data-field' ) );
			}
		}

		// The whole-tree Ctrl+Z when the focus is anywhere in the tree but a text field.
		function onTreeKey( event ) {
			const t = event.target;
			if (
				event.key === 'Escape' &&
				columnsOpen() &&
				columnsBox.contains( t )
			) {
				event.preventDefault();
				columnsMenu( false, true );
				return;
			}
			const field =
				t &&
				( t.isContentEditable ||
					/^(INPUT|TEXTAREA|SELECT)$/.test( t.tagName ) ) &&
				t.type !== 'checkbox';
			if (
				! field &&
				( event.ctrlKey || event.metaKey ) &&
				! event.shiftKey &&
				! event.altKey &&
				( event.key === 'z' ||
					event.key === 'Z' ||
					event.code === 'KeyZ' ) &&
				! rowOf( t )
			) {
				event.preventDefault();
				undo();
			}
		}

		el.addEventListener( 'click', onClick );
		el.addEventListener( 'change', onChange );
		el.addEventListener( 'dblclick', onDblClick );
		el.addEventListener( 'pointerdown', onPointerDown );
		el.addEventListener( 'keydown', onTreeKey );
		if ( tbody ) {
			tbody.addEventListener( 'keydown', onKeyDown );
		}
		doc.addEventListener( 'click', ( event ) => {
			if ( menu && ! el.contains( event.target ) ) {
				closeMenu( false );
			}
			if ( columnsOpen() && ! el.contains( event.target ) ) {
				columnsMenu( false, false );
			}
		} );
		if ( search ) {
			search.addEventListener( 'input', () => filter( search.value ) );
			search.addEventListener( 'keydown', ( event ) => {
				if ( event.key === 'Escape' && search.value !== '' ) {
					event.preventDefault();
					search.value = '';
					filter( '' );
				}
				if ( event.key === 'Enter' ) {
					event.preventDefault(); // Never submits a surrounding form.
				}
			} );
		}
		if ( win.addEventListener ) {
			win.addEventListener( 'resize', stickOffsets );
		}

		/*
		 * Owner 2026-10-19: sortable columns (TreeTable `sort`, client mode). The rows of the kinds that sort
		 * (config.sort.kinds, every kind when empty) are ordered among their own siblings by the column's value: a
		 * cell's data-sort, else its text (the title: its label); rows of other kinds keep their places, rows
		 * without a value go last. Each click: ascending, descending, then the order the rows had before (kept aside
		 * at the first sort; rows added since go after it). While sorted, rows do not move (why()). The choice is
		 * the viewer's (prefs: `sort`).
		 */
		// The column sort of a list loaded whole: in the browser, the address its state (config.sort.address).
		const byAddress = Boolean( config.sort && config.sort.address );

		function sortable( kind ) {
			const list = ( config.sort && config.sort.kinds ) || [];
			return list.length === 0 || list.indexOf( kind ) !== -1;
		}

		function sortValue( id, col ) {
			const tr = rowsEl.get( id );
			// The row's own sort value first (data-ra-s, the kit's local table: the server's rank under its order).
			if ( tr && tr.hasAttribute( 'data-ra-s' ) ) {
				let own = {};
				try {
					own = JSON.parse( tr.getAttribute( 'data-ra-s' ) ) || {};
				} catch ( e ) {
					own = {};
				}
				if ( own[ col.key ] !== undefined && own[ col.key ] !== null && own[ col.key ] !== '' ) {
					return own[ col.key ];
				}
			}
			const host = tr && tr.querySelector( `[data-col="${ col.key }"]` );
			if ( ! host ) {
				return null;
			}
			let raw = host.getAttribute( 'data-sort' );
			if ( raw === null ) {
				const label =
					col.key === columns[ 0 ].key
						? host.querySelector( '[data-rl-tree-label]' )
						: null;
				raw = ( label || host ).textContent.trim();
			}
			if ( raw === '' ) {
				return null;
			}
			if ( col.sort === 'number' ) {
				const n = parseFloat( raw );
				return isNaN( n ) ? null : n;
			}
			return raw;
		}

		function compareValues( a, b, type ) {
			if ( type === 'number' || ( typeof a === 'number' && typeof b === 'number' ) ) {
				return a - b;
			}
			if ( type === 'date' ) {
				if ( a < b ) {
					return -1;
				}
				return a > b ? 1 : 0;
			}
			return collator
				? collator.compare( a, b )
				: String( a ).localeCompare( String( b ) );
		}

		function parentsOf() {
			return [ '' ].concat( Array.from( tree.nodes.keys() ) );
		}

		function applySort() {
			const col = sortBy && columns.find( ( c ) => c.key === sortBy.key );
			if ( ! col ) {
				return;
			}
			if ( ! manual ) {
				manual = new Map();
				parentsOf().forEach( ( p ) =>
					manual.set( p, tree.children( p ).slice() )
				);
			}
			const sign = sortBy.dir === 'desc' ? -1 : 1;
			parentsOf().forEach( ( p ) => {
				const kids = tree.children( p );
				const slots = kids.map( ( k ) =>
					sortable( ( tree.get( k ) || {} ).kind )
				);
				const moving = kids.filter( ( k, i ) => slots[ i ] );
				if ( moving.length < 2 ) {
					return;
				}
				const values = new Map(
					moving.map( ( k ) => [ k, sortValue( k, col ) ] )
				);
				const order = moving
					.map( ( k, i ) => [ k, i ] )
					.sort( ( x, y ) => {
						const a = values.get( x[ 0 ] );
						const b = values.get( y[ 0 ] );
						if ( a === null && b === null ) {
							return x[ 1 ] - y[ 1 ];
						}
						if ( a === null || b === null ) {
							return a === null ? 1 : -1; // No value: last.
						}
						return (
							sign * compareValues( a, b, col.sort ) ||
							x[ 1 ] - y[ 1 ]
						);
					} )
					.map( ( x ) => x[ 0 ] );
				let n = 0;
				const next = kids.map( ( k, i ) =>
					slots[ i ] ? order[ n++ ] : k
				);
				kids.splice( 0, kids.length, ...next );
			} );
		}

		function restoreManual() {
			if ( ! manual ) {
				return;
			}
			parentsOf().forEach( ( p ) => {
				const kids = tree.children( p );
				const before = ( manual.get( p ) || [] ).filter(
					( k ) => kids.indexOf( k ) !== -1
				);
				const fresh = kids.filter(
					( k ) => before.indexOf( k ) === -1
				);
				kids.splice( 0, kids.length, ...before.concat( fresh ) );
			} );
			manual = null;
		}

		function setSort( key, dir, store ) {
			restoreManual();
			sortBy = key && dir ? { key, dir } : null;
			if ( pageSize ) {
				applySort(); // the pages follow the new order
				recompute();
			}
			el.classList.toggle( 'is-sorted', Boolean( sortBy ) );
			el.querySelectorAll( 'thead th[data-col]' ).forEach( ( th ) => {
				if ( ! th.querySelector( '[data-rl-tree-sort]' ) ) {
					return;
				}
				let state = 'none';
				if ( sortBy && th.getAttribute( 'data-col' ) === sortBy.key ) {
					state = sortBy.dir === 'desc' ? 'descending' : 'ascending';
				}
				th.setAttribute( 'aria-sort', state );
			} );
			sync();
			if ( store && tableId ) {
				const pref = prefs( tableId );
				pref.sort = sortBy;
				savePrefs( tableId, pref );
			}
		}

		el.querySelectorAll( '[data-rl-tree-sort]' ).forEach( ( button ) =>
			button.addEventListener( 'click', () => {
				const key = button.getAttribute( 'data-rl-tree-sort' );
				let dir = 'asc';
				if ( sortBy && sortBy.key === key ) {
					dir = sortBy.dir === 'asc' ? 'desc' : '';
				}
				if ( byAddress ) {
					// A list loaded whole sorts here as the server's links would: ascending, then descending, the
					// address keeping orderby and order (a reload, a bookmark: the server's same order).
					dir = 'asc';
					if ( sortBy && sortBy.key === key && sortBy.dir === 'asc' ) {
						dir = 'desc';
					} else if ( sortBy && sortBy.key === key ) {
						dir = config.sort.none ? '' : 'asc'; // the list's own order, where it has one
					}
					pageNo = 1; // a new order starts on its first page
					setSort( dir ? key : '', dir, false );
					const kit = engine();
					if ( kit && win.history && win.history.replaceState ) {
						win.history.replaceState(
							win.history.state,
							'',
							kit.address( win.location.href, {
								orderby: dir ? key : '',
								order: dir,
								paged: '',
							} )
						);
						syncPager();
					}
					el.dispatchEvent(
						new win.CustomEvent( 'rl-tree:address', { bubbles: true } )
					);
				} else {
					setSort( dir ? key : '', dir, true );
				}
				const col = columns.find( ( c ) => c.key === key );
				say(
					sortBy
						? fill( l10n.sortedBy || '', [
								( button.textContent || '' ).trim() ||
									( col && col.key ) ||
									key,
								sortBy.dir === 'desc'
									? l10n.descending || ''
									: l10n.ascending || '',
						  ] )
						: l10n.manualOrder || ''
				);
			} )
		);

		const api = {
			tree,
			sync,
			sort: ( key, dir ) => setSort( key || '', dir || '', true ),
			toggle,
			open: ( id ) => toggle( id, true ),
			close: ( id ) => toggle( id, false ),
			expandAll: () => expandAll( true ),
			collapseAll: () => expandAll( false ),
			filter,
			setFacets,
			facets: () => Object.assign( {}, facets ),
			goToPage,
			page: () => ( { page: pageNo, size: pageSize, matched } ),
			moveTo,
			moveBy,
			edit,
			startEdit,
			setText,
			openMenu,
			closeMenu: () => closeMenu( true ),
			openMoveDialog,
			addRows,
			removeRow,
			load,
			focusRow,
			undo,
			canUndo: () => undoStack.length > 0,
			announce: say,
			toast,
			selected: () => Array.from( selected ),
			select: ( ids ) => select( ids, true ),
			deselect: ( ids ) => select( ids, false ),
			clearSelection: () => select( Array.from( selected ), false ),
			row: ( id ) => rowsEl.get( String( id ) ) || null,
			isOpen,
			whyNot: why,

			/**
			 * The saver of every step from now on (op) => Promise; a rejection with an Error's message is shown.
			 *
			 * @param {Function|null} fn Saver.
			 */
			setSave( fn ) {
				saver = typeof fn === 'function' ? fn : null;
			},
			saving: () => pending > 0,
			settled: () => chain,
			// W2 tr: the Columns menu.
			hiddenColumns,
			hideColumns: ( keys ) => setHidden( keys || [], true ),
		};

		// W2 tr: the viewer's stored column choice (the inline script did it before the first paint where it ran).
		const stored = tableId ? prefs( tableId ).hide : null;
		if ( columnsBox && Array.isArray( stored ) ) {
			setHidden( stored, false );
		}
		const storedSort = tableId && ! byAddress ? prefs( tableId ).sort : null;
		if ( byAddress && config.sort.key ) {
			setSort( config.sort.key, config.sort.dir === 'desc' ? 'desc' : 'asc', false );
		} else if (
			storedSort &&
			storedSort.key &&
			el.querySelector( `[data-rl-tree-sort="${ storedSort.key }"]` )
		) {
			setSort(
				storedSort.key,
				storedSort.dir === 'desc' ? 'desc' : 'asc',
				false
			);
		}
		if ( faceted() || pageSize ) {
			recompute();
		}
		sync();
		stickOffsets();
		if ( pagerEl && pageSize ) {
			pagerEl.addEventListener( 'click', ( event ) => {
				const a =
					event.target && event.target.closest
						? event.target.closest( 'a.rooster-admin-pager__link' )
						: null;
				if ( ! a || ! pagerEl.contains( a ) ) {
					return;
				}
				event.preventDefault();
				// The server's first pager has only the address; the script's links carry the page too.
				const n =
					parseInt( a.getAttribute( 'data-ra-page' ), 10 ) ||
					parseInt(
						new URL( a.href, win.location.href ).searchParams.get(
							'paged'
						),
						10
					) ||
					1;
				goToPage( n );
			} );
		}
		if ( search && search.value ) {
			filter( search.value );
		}
		if ( config.childrenMany ) {
			const box = $( `.${ B }__scroll` );
			[ box, win ].forEach(
				( target ) =>
					target &&
					target.addEventListener( 'scroll', schedulePrefetch, {
						passive: true,
					} )
			);
			schedulePrefetch();
		}
		el.classList.add( 'is-ready' );
		fire( 'ready', {} );
		return api;
	}

	/**
	 * Wires every tree table under a node (once each).
	 *
	 * @param {Document|Element} scope Scope.
	 */
	function init( scope ) {
		if ( ! scope || ! scope.querySelectorAll ) {
			return;
		}
		scope.querySelectorAll( '[data-rl-tree]' ).forEach( ( el ) => {
			if ( ! instances.has( el ) ) {
				instances.set( el, create( el ) );
			}
		} );
		scope
			.querySelectorAll( 'form[data-rl-tree-filters]' )
			.forEach( wireFilters );
	}

	const wired = new WeakSet();

	/**
	 * A page's filter bar that drives a tree (owner 2026-10-26: the Courses, Lessons and Quizzes pages filter as the
	 * data tables do): its Apply button goes; each change applies at once: with the whole list in the tree
	 * (data-rl-local="1") through the tree's filters and search, with no request, the address following (the search
	 * never in it, as the data tables'); else by loading the page with the bar's values.
	 *
	 * @param {HTMLFormElement} form The bar (data-rl-tree-filters: the tree's ID).
	 */
	function wireFilters( form ) {
		if ( wired.has( form ) ) {
			return;
		}
		wired.add( form );
		const doc = form.ownerDocument;
		const win = doc.defaultView || root;
		const local = form.getAttribute( 'data-rl-local' ) === '1';
		const ctl = () =>
			of( doc.getElementById( form.getAttribute( 'data-rl-tree-filters' ) ) );
		const query = form.querySelector( '[data-rl-tree-query]' );
		const clear = form.querySelector( '[data-rl-clear]' );
		form.querySelectorAll( '[data-rl-apply]' ).forEach( ( b ) => {
			b.hidden = true;
		} );
		// A field's value as a filter: a check box off and a select's first option "0" are "any".
		const valueOf = ( f ) => {
			if ( f.type === 'checkbox' ) {
				return f.checked ? f.value : '';
			}
			if (
				f.tagName === 'SELECT' &&
				f.value === '0' &&
				f.options[ 0 ] &&
				f.options[ 0 ].value === '0'
			) {
				return '';
			}
			return f.value;
		};
		const fields = () =>
			Array.from( form.elements ).filter(
				( f ) =>
					f.name &&
					! f.disabled &&
					f !== query &&
					f.type !== 'hidden' &&
					f.type !== 'submit' &&
					f.type !== 'button'
			);
		const facets = () => {
			const out = {};
			fields().forEach( ( f ) => {
				out[ f.name ] = valueOf( f );
			} );
			return out;
		};
		// The page's address with the bar's fields (the sort and the view stay; the page and the search go: the
		// data tables' rule), through the library's engine.
		const state = () => {
			const out = { paged: '' };
			out[ query && query.name ? query.name : 's' ] = '';
			fields().forEach( ( f ) => {
				out[ f.name ] = valueOf( f );
			} );
			return out;
		};
		const address = () => {
			const kit = root.roosterAdminTable;
			return kit ? kit.address( win.location.href, state() ) : win.location.href;
		};
		// The owner, 2 Nov 2026 (phase 1 of the exports): an export link of the bar (data-rl-tree-export) carries the
		// bar's fields and its search on the click, so the file holds what the tree shows.
		form.addEventListener( 'click', ( event ) => {
			const link =
				event.target && event.target.closest
					? event.target.closest( 'a[data-rl-tree-export]' )
					: null;
			if ( ! link || ! form.contains( link ) ) {
				return;
			}
			try {
				const url = new URL( link.href, win.location.href );
				fields().forEach( ( f ) => {
					const v = valueOf( f );
					if ( v ) {
						url.searchParams.set( f.name, v );
					} else {
						url.searchParams.delete( f.name );
					}
				} );
				if ( query && query.name ) {
					const term = query.value.trim();
					if ( term ) {
						url.searchParams.set( query.name, term );
					} else {
						url.searchParams.delete( query.name );
					}
				}
				link.href = url.toString();
			} catch ( e ) {}
		} );
		// The links that carry the list's state (the views above the bar): the bar's fields and the address's sort.
		const relink = () => {
			const kit = root.roosterAdminTable;
			const bar = form.closest( '.rooster-admin-table__toolbar' );
			if ( ! kit || ! bar ) {
				return;
			}
			const here = new URL( win.location.href );
			const keep = Object.assign( state(), {
				orderby: here.searchParams.get( 'orderby' ) || '',
				order: here.searchParams.get( 'order' ) || '',
			} );
			bar.querySelectorAll( 'a[href]' ).forEach( ( a ) => {
				if ( ! form.contains( a ) ) {
					a.href = kit.address( a.href, keep );
				}
			} );
		};
		const treeEl = doc.getElementById( form.getAttribute( 'data-rl-tree-filters' ) );
		if ( treeEl ) {
			treeEl.addEventListener( 'rl-tree:address', relink ); // a column sort changed the address
		}
		const syncClear = () => {
			if ( clear ) {
				const set = Object.values( facets() ).some( ( v ) => v !== '' );
				clear.hidden = ! set && ! ( query && query.value.trim() );
			}
		};
		const apply = () => {
			const c = ctl();
			if ( ! c ) {
				return;
			}
			c.setFacets( facets() );
			if ( win.history && win.history.replaceState ) {
				win.history.replaceState( win.history.state, '', address() );
			}
			relink();
			syncClear();
		};
		form.addEventListener( 'change', ( event ) => {
			const t = event.target;
			if ( ! t || ! t.name || t === query || t.type === 'hidden' ) {
				return;
			}
			if ( local ) {
				apply();
			} else {
				form.submit();
			}
		} );
		if ( query && local && query.value.trim() ) {
			const c = ctl();
			if ( c ) {
				c.filter( query.value ); // the search the address brought
			}
		}
		if ( query && local ) {
			query.addEventListener( 'input', () => {
				const c = ctl();
				if ( c ) {
					c.filter( query.value );
				}
				syncClear();
			} );
		}
		if ( local ) {
			// Enter in the search, or the Apply button without JavaScript's help: answered here.
			form.addEventListener( 'submit', ( event ) => event.preventDefault() );
			if ( clear ) {
				clear.addEventListener( 'click', ( event ) => {
					event.preventDefault();
					fields().forEach( ( f ) => {
						if ( f.type === 'checkbox' ) {
							f.checked = false;
						} else if ( f.tagName === 'SELECT' ) {
							f.selectedIndex = 0;
						} else {
							f.value = '';
						}
						// The kit's combobox redraws its label on its select's change (not bubbling: the bar applies once, below).
						f.dispatchEvent( new win.Event( 'change', { bubbles: false } ) );
					} );
					if ( query ) {
						query.value = '';
						const c = ctl();
						if ( c ) {
							c.filter( '' );
						}
					}
					apply();
				} );
			}
		}
	}

	/**
	 * The controller of the tree table in (or around) an element, wired with options if it is new (a consumer that
	 * renders the markup itself, e.g. the course builder, mounts it this way).
	 *
	 * @param {Element} el        The tree table, anything inside it, or a container.
	 * @param {Object}  [options] create()'s options.
	 * @return {Object|null} Controller.
	 */
	function of( el, options ) {
		if ( ! el ) {
			return null;
		}
		const node =
			( el.matches && el.matches( '[data-rl-tree]' ) && el ) ||
			( el.closest && el.closest( '[data-rl-tree]' ) ) ||
			( el.querySelector && el.querySelector( '[data-rl-tree]' ) );
		if ( ! node ) {
			return null;
		}
		if ( ! instances.has( node ) ) {
			instances.set( node, create( node, options ) );
		}
		return instances.get( node );
	}

	return {
		init,
		of,
		create: ( el, options ) => {
			const ctl = create( el, options );
			instances.set( el, ctl );
			return ctl;
		},
		createTree,
		checkDrop,
		dropPlace,
		zoneOf,
		fold,
		matches,
		fill,
		json,
		chevron,
	};
} );
