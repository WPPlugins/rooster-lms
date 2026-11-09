/**
 * The page board's moves (0.58.0, includes/Board.php; ui-card-layout-optimization.md §2.5, UI-Final-Review FR8): a card
 * moves within its band's columns, a card across the board moves its band among the bands that are not fixed. By its
 * grip: a drag, the arrow keys, or the Move menu a click opens (touch and screen readers). Each move is announced with
 * where the card went and saved per user, product and board (prefs `boards`; the Home's own `layout`); Reset layout
 * (in the page head, on the board, or the Home's summary) asks first, forgets the arrangement and reloads.
 *
 * Loaded by the first board a screen prints with something to move, after the chrome's script, whose saving and live
 * region it uses (window.roosterAdmin.prefs.save, .announce). Words: roosterAdminChrome.l10n.board.
 *
 * 0.59.0 (R2, Fields::ordered_list() and Fields::media_picker()): the rows of an ordered list move the same way, by
 * their own grip (`[data-ra-item-grip]`, so the card handlers leave it alone) within their list, never past a locked
 * row or out of their zone; each move or change of a row's control sends `rooster-admin:order` on the list, and the
 * list's footer says "Saved" once the product's save settles. Loaded by the first list a screen prints.
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	const api = root.roosterAdmin || {};
	const data = root.roosterAdminChrome || {};
	const words = ( data.l10n && data.l10n.board ) || root.roosterAdminBoardWords || {}; // 0.65.1: a table's own, off the chrome
	if ( ! doc || root.roosterAdminBoardReady ) {
		return;
	}
	root.roosterAdminBoardReady = true;
	// The chrome's live region; on a screen without the chrome (0.65.1: a table whose rows move) a polite one of its own.
	const say =
		api.announce ||
		( ( text ) => {
			let live = doc.getElementById( 'rooster-admin-boardlive' );
			if ( ! live ) {
				live = doc.createElement( 'p' );
				live.id = 'rooster-admin-boardlive';
				live.className = 'screen-reader-text';
				live.setAttribute( 'aria-live', 'polite' );
				doc.body.appendChild( live );
			}
			live.textContent = '';
			root.setTimeout( () => ( live.textContent = text ), 30 );
		} );
	const save = api.prefs && api.prefs.save;
	const rtl = 'rtl' === doc.documentElement.dir;
	const fill = ( text, ...values ) => values.reduce( ( out, value, i ) => out.replace( '%' + ( i + 1 ) + '$s', String( value ) ).replace( '%s', String( value ) ), text || '' );

	/* ── The board's structure (Board::html()) ──────────────────────────── */
	const keyOf = ( card ) => card.getAttribute( 'data-ra-key' );
	const boardOf = ( el ) => el.closest( '[data-ra-board]' );
	const bandOf = ( el ) => el.closest( '[data-ra-band]' );
	const isFull = ( band ) => band.classList.contains( 'is-full' );
	const isRows = ( band ) => band.classList.contains( 'is-rows' );
	const isFlex = ( band ) => band.hasAttribute( 'data-ra-flex' ); // 0.80.0: a row of columns, the person's to lay out
	const cardsIn = ( box ) => Array.from( box.children ).filter( ( child ) => child.hasAttribute( 'data-ra-key' ) );
	const shownIn = ( box ) => cardsIn( box ).filter( ( card ) => ! card.hidden && ! card.querySelector( ':scope > [data-ra-dismissed]' ) ); // a card the person hid keeps its place, out of the moves (0.64.3; 0.83.0: in the form that holds it too)
	const columnsOf = ( band ) => Array.from( band.querySelectorAll( ':scope > .rooster-admin-band__grid > .rooster-admin-band__col' ) );
	const boxesOf = ( band ) => ( isRows( band ) ? [ band.querySelector( ':scope > .rooster-admin-band__grid' ) ] : columnsOf( band ) );
	const movingBands = ( board ) => Array.from( board.querySelectorAll( ':scope > [data-ra-band]:not([data-ra-fixed])' ) );
	const flexBands = ( board ) => movingBands( board ).filter( isFlex );
	// What a move reaches (0.80.0): outside the edit mode a row left empty is hidden, so no card or band moves into it.
	const shown = ( band ) => boardOf( band ).classList.contains( 'is-editing' ) || ! band.classList.contains( 'is-empty' );
	const liveRows = ( board ) => flexBands( board ).filter( shown );
	const liveSlots = ( board ) => movingBands( board ).filter( shown );
	// A card that needs the board's width stays in its row (Board::arrange()).
	const crosses = ( card ) => ! card.hasAttribute( 'data-ra-span' );
	const bandKey = ( band ) => band.getAttribute( 'data-ra-band' );
	const layoutOf = ( band ) => band.getAttribute( 'data-ra-layout' ) || '1';
	const partsOf = ( layout ) => layout.split( ':' ).map( Number );

	// The arrangement as the server reads it (Board::clean()): {o: the moving bands' order, c: each band's columns of
	// card keys; 0.80.0: l: the rows whose layout is not the page's, r: the rows the person added}. The Home's too.
	function layout( board ) {
		const bands = movingBands( board );
		const c = {};
		const l = {};
		const r = [];
		bands.forEach( ( band ) => {
			if ( ! isFull( band ) ) {
				c[ bandKey( band ) ] = boxesOf( band ).map( ( box ) => cardsIn( box ).map( keyOf ) );
			}
			if ( isFlex( band ) && layoutOf( band ) !== ( band.getAttribute( 'data-ra-default-layout' ) || '' ) ) {
				l[ bandKey( band ) ] = layoutOf( band );
			}
			if ( band.hasAttribute( 'data-ra-person' ) ) {
				r.push( bandKey( band ) );
			}
		} );
		const out = { o: bands.map( bandKey ), c };
		if ( Object.keys( l ).length ) {
			out.l = l;
		}
		if ( r.length ) {
			out.r = r;
		}
		return out;
	}

	// One save after another: each sends the whole arrangement, so two in flight could land out of order and the
	// earlier one win (as the theme toggle's saves are chained). The arrangement is read when its turn comes: the last.
	let saving = Promise.resolve();
	function persist( board ) {
		if ( ! save ) {
			return;
		}
		saving = saving.then( () => save( 'boards', layout( board ), { board: board.getAttribute( 'data-ra-board' ) } ) ).catch( () => {} ); // the chrome's script announces a failure
	}

	/* ── The rows of columns (0.80.0): their layouts, the width under which each goes to one column ── */
	const tpl = doc.getElementById( 'rooster-admin-boardgrid' );
	let grid = {};
	try {
		grid = JSON.parse( ( tpl && tpl.getAttribute( 'data-ra-grid' ) ) || '{}' );
	} catch ( e ) {}
	const nameOf = ( layout ) => {
		const item = tpl && tpl.content.querySelector( '[data-ra-layout-choice="' + layout + '"]' );
		return item ? item.getAttribute( 'data-ra-layout-name' ) : layout;
	};
	// Board::threshold(): the narrowest column at the minimum width (the band's, its widest card's, else the layout's).
	function threshold( band ) {
		const layout = layoutOf( band );
		const parts = partsOf( layout );
		if ( parts.length < 2 ) {
			return 0;
		}
		let min = Number( band.getAttribute( 'data-ra-min' ) ) || 0;
		columnsOf( band ).forEach( ( col ) => Array.from( col.children ).forEach( ( card ) => ( min = Math.max( min, Number( card.getAttribute( 'data-ra-min' ) ) || 0 ) ) ) );
		if ( min <= 0 ) {
			// The page's own layout keeps the width it always had; the person's needs its narrowest column grid.m wide.
			if ( grid.d && grid.d[ layout ] && ( band.getAttribute( 'data-ra-default-layout' ) ?? layout ) === layout ) {
				return grid.d[ layout ];
			}
			min = grid.m || 16;
		}
		const need = ( parts.reduce( ( sum, part ) => sum + part, 0 ) / Math.min( ...parts ) ) * min + ( parts.length - 1 ) * ( grid.g || 1.25 );
		const steps = grid.t || [];
		return steps.find( ( at ) => at >= need ) || steps[ steps.length - 1 ] || 0;
	}
	// A row takes a layout: its columns made or folded (a column it no longer has gives its cards to its new last), its
	// classes the board's (Board::html()).
	function setColumns( band, layout ) {
		const n = partsOf( layout ).length;
		const box = band.querySelector( ':scope > .rooster-admin-band__grid' );
		const cols = columnsOf( band );
		for ( let i = cols.length; i < n; i++ ) {
			const col = doc.createElement( 'div' );
			col.className = 'rooster-admin-band__col';
			col.setAttribute( 'data-ra-col', String( i + 1 ) );
			box.appendChild( col );
			cols.push( col );
		}
		cols.slice( n ).forEach( ( col ) => {
			Array.from( col.childNodes ).forEach( ( node ) => cols[ n - 1 ].appendChild( node ) );
			col.remove();
		} );
		band.setAttribute( 'data-ra-layout', layout );
		const parts = partsOf( layout );
		Array.from( band.classList )
			.filter( ( name ) => /^is-(cols-\d|ratio-[\d-]+)$/.test( name ) )
			.forEach( ( name ) => band.classList.remove( name ) );
		if ( n > 1 ) {
			band.classList.add( 'is-cols-' + n );
		}
		if ( parts.some( ( part ) => part !== parts[ 0 ] ) ) {
			band.classList.add( 'is-ratio-' + parts.join( '-' ) );
		}
	}
	// After any change to the rows: each one's width to go to one column, whether it is a row left empty, and in the
	// edit mode its tools' words and states.
	function refresh( board ) {
		const rows = flexBands( board );
		const slots = movingBands( board );
		const editing = board.classList.contains( 'is-editing' );
		rows.forEach( ( band, i ) => {
			if ( grid.t ) {
				// Without the edit mode's template (its widths), a row keeps the widths the server printed.
				Array.from( band.classList )
					.filter( ( name ) => /^is-at-\d+$/.test( name ) )
					.forEach( ( name ) => band.classList.remove( name ) );
				const at = threshold( band );
				if ( at ) {
					band.classList.add( 'is-at-' + at );
				}
			}
			const empty = ! columnsOf( band ).some( ( col ) => col.children.length > 0 );
			band.classList.toggle( 'is-empty', empty && ( band.hasAttribute( 'data-ra-person' ) || band.hasAttribute( 'data-ra-had' ) ) );
			columnsOf( band ).forEach( ( col ) => ( editing ? col.setAttribute( 'data-ra-empty', words.dropHere || '' ) : col.removeAttribute( 'data-ra-empty' ) ) );
			const tools = band.querySelector( ':scope > [data-ra-row-tools]' );
			if ( ! tools ) {
				return;
			}
			const layout = layoutOf( band );
			tools.querySelector( '[data-ra-row-label]' ).textContent = fill( words.row, i + 1, rows.length );
			const open = tools.querySelector( '[data-ra-layout-open]' );
			const pic = tpl.content.querySelector( '[data-ra-layout-choice="' + layout + '"] .rooster-admin-layoutpic' );
			open.querySelector( '[data-ra-layout-pic]' ).replaceChildren( pic ? pic.cloneNode( true ) : '' );
			open.querySelector( '[data-ra-layout-text]' ).textContent = layout;
			open.setAttribute( 'aria-label', fill( words.layoutOf, i + 1, rows.length, nameOf( layout ) ) );
			if ( band.hasAttribute( 'data-ra-layout-fixed' ) ) {
				open.setAttribute( 'aria-disabled', 'true' );
				open.setAttribute( 'data-ra-tip', words.wideRow || '' );
				open.setAttribute( 'aria-label', ( nameOf( layout ) + '. ' + ( words.wideRow || '' ) ).trim() );
			}
			const slot = slots.indexOf( band );
			const state = ( el, off ) => ( off ? el.setAttribute( 'aria-disabled', 'true' ) : el.removeAttribute( 'aria-disabled' ) );
			state( tools.querySelector( '[data-ra-row-move="up"]' ), slot < 1 );
			state( tools.querySelector( '[data-ra-row-move="down"]' ), slot >= slots.length - 1 );
			const remove = tools.querySelector( '[data-ra-row-remove]' );
			remove.hidden = ! band.hasAttribute( 'data-ra-person' );
			state( remove, rows.length < 2 );
		} );
		const add = board.querySelector( ':scope > [data-ra-add-bar] [data-ra-row-add]' );
		if ( add ) {
			const added = rows.filter( ( band ) => band.hasAttribute( 'data-ra-person' ) ).length;
			if ( added >= ( grid.x || 20 ) ) {
				add.setAttribute( 'aria-disabled', 'true' );
			} else {
				add.removeAttribute( 'aria-disabled' );
			}
		}
		grips( board ); // 0.82.0: the one card's grip and Reset layout, where it can go now
	}

	// A band moves among the slots of the bands that move (fixed ones keep theirs): a card across the board by its grip,
	// a row by its tools (0.80.0).
	function moveBand( band, to, dry ) {
		const slots = movingBands( boardOf( band ) );
		const from = slots.indexOf( band );
		if ( to < 0 || to >= slots.length || to === from ) {
			return false;
		}
		if ( ! dry ) {
			const order = slots.slice();
			order.splice( from, 1 );
			order.splice( to, 0, band );
			const marks = slots.map( ( slot ) => {
				const mark = doc.createComment( '' );
				slot.before( mark );
				return mark;
			} );
			marks.forEach( ( mark, i ) => {
				mark.after( order[ i ] );
				mark.remove();
			} );
		}
		return true;
	}
	// A card of a row of columns goes to the row above (the end of the same column, or the row's last) or below (its
	// top): the arrow keys at a column's end, the Move menu, a drag (0.80.0).
	function toRow( card, band, step, dry ) {
		const rows = liveRows( boardOf( band ) );
		const target = rows[ rows.indexOf( band ) + step ];
		if ( ! target || ! crosses( card ) || card.parentElement.parentElement.parentElement !== band ) {
			return false;
		}
		if ( ! dry ) {
			const cols = columnsOf( target );
			const box = cols[ Math.min( Math.max( columnsOf( band ).indexOf( card.parentElement ), 0 ), cols.length - 1 ) ];
			const first = cardsIn( box )[ 0 ];
			if ( step > 0 && first ) {
				box.insertBefore( card, first );
			} else {
				box.appendChild( card );
			}
		}
		return true;
	}

	/* ── One move: up, down, left, right, colN, top. `dry` answers whether it would move, without moving. ── */
	function move( card, dir, dry ) {
		const band = bandOf( card );
		if ( ! band ) {
			return false;
		}
		if ( isFull( band ) ) {
			// A card across the board moves its band among the slots of the bands that move (fixed ones keep theirs).
			const live = liveSlots( boardOf( band ) );
			const from = live.indexOf( band );
			const to = { up: from - 1, down: from + 1, top: 0 }[ dir ];
			return undefined !== to && to >= 0 && to < live.length && moveBand( band, movingBands( boardOf( band ) ).indexOf( live[ to ] ), dry );
		}
		if ( 'rowUp' === dir || 'rowDown' === dir ) {
			return isFlex( band ) && toRow( card, band, 'rowUp' === dir ? -1 : 1, dry );
		}
		const box = card.parentElement;
		const cards = shownIn( box );
		const at = cards.indexOf( card );
		if ( isRows( band ) && ( 'left' === dir || 'right' === dir ) ) {
			dir = ( 'right' === dir ) !== rtl ? 'down' : 'up'; // a row's cards stand side by side: left and right reorder them
		}
		if ( 'up' === dir || 'top' === dir ) {
			if ( at < 1 ) {
				return 'up' === dir && isFlex( band ) && toRow( card, band, -1, dry ); // 0.80.0: on into the row above
			}
			if ( ! dry ) {
				box.insertBefore( card, cards[ 'top' === dir ? 0 : at - 1 ] );
			}
			return true;
		}
		if ( 'down' === dir ) {
			if ( at >= cards.length - 1 ) {
				return isFlex( band ) && toRow( card, band, 1, dry ); // 0.80.0: on into the row below
			}
			if ( ! dry ) {
				cards[ at + 1 ].after( card );
			}
			return true;
		}
		const cols = columnsOf( band );
		const here = cols.indexOf( box );
		let target = null;
		if ( /^col\d$/.test( dir ) ) {
			target = cols[ Number( dir.slice( 3 ) ) - 1 ];
		} else if ( 'left' === dir || 'right' === dir ) {
			target = cols[ here + ( ( 'right' === dir ) !== rtl ? 1 : -1 ) ];
		}
		if ( ! target || target === box || here < 0 ) {
			return false;
		}
		if ( ! dry ) {
			target.appendChild( card );
		}
		return true;
	}

	// Where a moved card went, as the live region says it (FR8).
	function where( card ) {
		const band = bandOf( card );
		if ( isFull( band ) ) {
			const slots = liveSlots( boardOf( band ) );
			return fill( words.band, slots.indexOf( band ) + 1, slots.length );
		}
		const box = card.parentElement;
		const cards = shownIn( box );
		const cols = columnsOf( band );
		const rows = isFlex( band ) ? liveRows( boardOf( band ) ) : [];
		if ( rows.length > 1 ) {
			return fill( words.rowColumn, rows.indexOf( band ) + 1, rows.length, cols.indexOf( box ) + 1, cols.length, cards.indexOf( card ) + 1, cards.length );
		}
		if ( cols.length > 1 && box.classList.contains( 'rooster-admin-band__col' ) ) {
			return fill( words.column, cols.indexOf( box ) + 1, cols.length, cards.indexOf( card ) + 1, cards.length );
		}
		return fill( words.position, cards.indexOf( card ) + 1, cards.length );
	}

	function moved( card, grip ) {
		card.classList.add( 'is-moved' );
		root.setTimeout( () => card.classList.remove( 'is-moved' ), 700 );
		say( where( card ) );
		refresh( boardOf( card ) ); // a row it left may be empty now, the one it reached wider (0.80.0)
		persist( boardOf( card ) );
		if ( grip ) {
			grip.focus();
			if ( grip.scrollIntoView ) {
				grip.scrollIntoView( { block: 'nearest' } );
			}
		}
	}

	/* ── An ordered list's rows (0.59.0): the same moves within their list ── */
	const GRIPS = '[data-ra-grip], [data-ra-item-grip]';
	const rowsIn = ( list ) => Array.from( list.children ).filter( ( li ) => li.hasAttribute( 'data-ra-item' ) );
	const free = ( row ) => ! row.hasAttribute( 'data-ra-locked' );
	const zone = ( row ) => row.getAttribute( 'data-ra-zone' ) || '';
	const horizontal = ( row ) => 'x' === row.parentElement.getAttribute( 'data-ra-axis' );
	const listWords = ( wrap ) => {
		try {
			return JSON.parse( wrap.getAttribute( 'data-ra-words' ) || '{}' );
		} catch ( e ) {
			return {};
		}
	};
	// Whether a row may take another's place: every row from it to there moves, in its zone (a locked row is a fixed
	// point, a zone a fence).
	function reach( row, other ) {
		const rows = rowsIn( row.parentElement );
		const from = rows.indexOf( row );
		const to = rows.indexOf( other );
		if ( ! free( row ) || to < 0 || to === from ) {
			return false;
		}
		return rows.slice( Math.min( from, to ), Math.max( from, to ) + 1 ).every( ( r ) => free( r ) && zone( r ) === zone( row ) );
	}
	// A table row's details row (0.64.0) travels with it (0.65.0): the row after it that is a details row.
	const tailOf = ( row ) => {
		const next = row.nextElementSibling;
		return next && next.classList.contains( 'rooster-admin-table__detail' ) ? next : row;
	};
	// The whole list (0.65.4): a local table's template holds every row, the pages it does not show included.
	const listOf = ( wrap ) => {
		const template = wrap.querySelector( 'template[data-ra-rows]' );
		return template ? template.content : wrap;
	};
	const keysOf = ( wrap ) => Array.from( listOf( wrap ).querySelectorAll( '[data-ra-item]' ) ).map( ( r ) => r.getAttribute( 'data-ra-item' ) );
	// Rows that move in a table (0.65.0, Ui::table()'s `move`): a local table moves only in its own order, so while a
	// sort, a filter or a search is on, its grips say why and nothing moves.
	function blocked( row ) {
		const frame = row.closest( '[data-ra-local]' );
		const engine = root.roosterAdminTable;
		const st = frame && engine && engine.local ? ( engine.local( frame ) || { state: () => null } ).state() : null;
		const on = ( v ) => ( Array.isArray( v ) ? v.length > 0 : v && 'object' === typeof v ? Object.keys( v ).some( ( k ) => '' !== String( v[ k ] || '' ) ) : '' !== String( v || '' ) );
		return !! st && ( !! st.sort || '' !== String( st.typed || '' ).trim() || Object.keys( st.filters || {} ).some( ( k ) => on( st.filters[ k ] ) ) );
	}
	// The list's template (a local table's every row) follows the rows shown: their twins in the new order, where the run
	// of them starts (the table's own order, nothing filtered); a form grid's rows are the page's own.
	function keepTemplate( wrap ) {
		const body = wrap.querySelector( 'tbody' );
		const template = wrap.querySelector( 'template[data-ra-rows]' );
		const engine = root.roosterAdminTable;
		if ( ! body || ! engine || ! engine.forget ) {
			return;
		}
		if ( template ) {
			const list = template.content;
			const all = rowsIn( list );
			const twins = rowsIn( body ).map( ( r ) => all.find( ( t ) => t.getAttribute( 'data-ra-item' ) === r.getAttribute( 'data-ra-item' ) ) );
			if ( twins.some( ( t ) => ! t ) ) {
				return;
			}
			const first = Math.min( ...twins.map( ( t ) => all.indexOf( t ) ) );
			const before = first > 0 ? tailOf( all[ first - 1 ] ) : null;
			const run = doc.createDocumentFragment();
			twins.forEach( ( t ) => {
				const detail = tailOf( t );
				run.appendChild( t );
				if ( detail !== t ) {
					run.appendChild( detail );
				}
			} );
			if ( before ) {
				before.after( run );
			} else {
				list.prepend( run );
			}
		}
		engine.forget( template || body );
	}
	// The rows of a list in an order (an Undo, a refused save): each where its key says, its details row with it.
	function arrange( wrap, keys ) {
		const template = wrap.querySelector( 'template[data-ra-rows]' );
		const engine = root.roosterAdminTable;
		if ( template && engine && engine.local ) {
			// A local table's whole list (0.65.4): the template in that order, then the view drawn from it again.
			const list = template.content;
			const rows = rowsIn( list );
			keys.forEach( ( key ) => {
				const row = rows.find( ( r ) => r.getAttribute( 'data-ra-item' ) === key );
				if ( row ) {
					const detail = tailOf( row );
					list.appendChild( row );
					if ( detail !== row ) {
						list.appendChild( detail );
					}
				}
			} );
			const handle = engine.local( wrap );
			if ( handle ) {
				handle.refresh();
			}
			return;
		}
		const body = wrap.querySelector( 'tbody, ol' );
		const rows = rowsIn( body );
		keys.forEach( ( key ) => {
			const row = rows.find( ( r ) => r.getAttribute( 'data-ra-item' ) === key );
			if ( row ) {
				const detail = tailOf( row );
				body.appendChild( row );
				if ( detail !== row ) {
					body.appendChild( detail );
				}
			}
		} );
		keepTemplate( wrap );
	}
	function shift( row, dir, dry ) {
		const rows = rowsIn( row.parentElement );
		const at = rows.indexOf( row );
		let to = { up: at - 1, down: at + 1 }[ dir ];
		if ( 'top' === dir || 'bottom' === dir ) {
			const step = 'top' === dir ? -1 : 1;
			to = at;
			while ( rows[ to + step ] && reach( row, rows[ to + step ] ) ) {
				to += step;
			}
		}
		const other = rows[ to ];
		if ( ! other || ! reach( row, other ) ) {
			return false;
		}
		if ( ! dry ) {
			const detail = tailOf( row );
			if ( to < at ) {
				other.before( row );
			} else {
				tailOf( other ).after( row );
			}
			if ( detail !== row ) {
				row.after( detail );
			}
		}
		return true;
	}
	// A table's declared save (0.65.0, `move`'s save): the order after the move, the moved row and its places, one move
	// at a time in the order made; a move a refused save left behind is not sent.
	function send( wrap, detail ) {
		let conf = {};
		try {
			conf = JSON.parse( wrap.getAttribute( 'data-ra-order-save' ) || '{}' );
		} catch ( e ) {}
		const zones = {};
		listOf( wrap ).querySelectorAll( '[data-ra-item][data-ra-zone]' ).forEach( ( r ) => ( zones[ r.getAttribute( 'data-ra-zone' ) ] = ( zones[ r.getAttribute( 'data-ra-zone' ) ] || [] ).concat( r.getAttribute( 'data-ra-item' ) ) ) );
		const body = { list: detail.list, order: detail.order, item: detail.item, from: detail.from, to: detail.to, reason: detail.reason };
		if ( Object.keys( zones ).length ) {
			body.zones = zones;
		}
		const epoch = wrap.raEpoch || 0;
		const post = () => {
			if ( epoch !== ( wrap.raEpoch || 0 ) ) {
				return Promise.reject( Object.assign( new Error( '' ), { stale: true } ) );
			}
			return root.fetch( conf.url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-WP-Nonce': conf.nonce || '' }, body: JSON.stringify( body ) } ).then( ( res ) =>
				res.json().then(
					( json ) => ( res.ok ? json : Promise.reject( new Error( ( json && json.message ) || res.statusText ) ) ),
					() => ( res.ok ? {} : Promise.reject( new Error( res.statusText || 'HTTP ' + res.status ) ) )
				)
			);
		};
		const done = ( wrap.raQueue = ( wrap.raQueue || Promise.resolve() ).catch( () => {} ).then( post ) );
		return done;
	}
	// Undo of a table's last move saved (TreeTable's pattern, 0.65.0): the order before it, saved again.
	function offerUndo( wrap, before ) {
		const api = root.roosterAdmin || {};
		const lw = listWords( wrap );
		if ( wrap.raUndo ) {
			wrap.raUndo.remove(); // the last move is the one undone
		}
		const item = api.toast ? api.toast( lw.saved || '', 'success' ) : null;
		if ( ! item ) {
			return;
		}
		const undo = doc.createElement( 'button' );
		undo.type = 'button';
		undo.className = 'rooster-admin-button rooster-admin-button--ghost rooster-admin-button--sm';
		undo.textContent = lw.undo || 'Undo';
		undo.addEventListener( 'click', () => {
			item.remove();
			wrap.raUndo = null;
			arrange( wrap, before );
			changed( wrap, { reason: 'undo' } );
			say( lw.undone || '' );
		} );
		item.insertBefore( undo, item.querySelector( '.rooster-admin-toast__x' ) );
		wrap.raUndo = item;
	}
	// The list's order, sent on the list for the product to save (detail.save( promise ): the footer says the outcome).
	// 0.65.0: a table's declared save sends it itself; a refusal puts the rows back as they were last saved.
	function changed( wrap, extra ) {
		if ( ! wrap ) {
			return;
		}
		let pending = null;
		const detail = Object.assign( { list: wrap.getAttribute( 'data-ra-order' ), order: keysOf( wrap ), item: '', reason: 'move', control: null, save: ( promise ) => ( pending = promise ) }, extra );
		wrap.dispatchEvent( new root.CustomEvent( 'rooster-admin:order', { bubbles: true, detail } ) );
		const declared = ! pending && wrap.hasAttribute( 'data-ra-order-save' ) && 'change' !== detail.reason;
		if ( declared ) {
			if ( ! wrap.raSaved ) {
				wrap.raSaved = detail.was || detail.order; // the order as the server has it
			}
			pending = send( wrap, detail ).then( () => {
				const prev = wrap.raSaved;
				wrap.raSaved = detail.order;
				if ( 'undo' !== detail.reason ) {
					offerUndo( wrap, prev );
				}
			} );
			pending.catch( ( error ) => {
				if ( error && error.stale ) {
					return;
				}
				wrap.raEpoch = ( wrap.raEpoch || 0 ) + 1; // the moves queued behind it are not sent
				arrange( wrap, wrap.raSaved );
			} );
		}
		const out = wrap.querySelector( '[data-ra-order-status]' );
		if ( ! pending || ! out ) {
			return;
		}
		const turn = ( wrap.raTurn = ( wrap.raTurn || 0 ) + 1 );
		const said = ( text, failed ) => {
			if ( turn === wrap.raTurn ) {
				out.classList.toggle( 'is-failed', failed );
				out.textContent = text;
			}
		};
		const lw = listWords( wrap );
		out.textContent = '';
		Promise.resolve( pending ).then(
			() => {
				wrap.raFailed = '';
				said( lw.saved || '', false );
			},
			( error ) => {
				// A move a refusal left behind says the refusal (its own turn cleared the line).
				if ( ! ( error && error.stale ) ) {
					wrap.raFailed = ( fill( lw.failed, error && error.message ? error.message : '' ).replace( /[:\s]+$/, '' ) + ( declared && lw.back ? ' ' + lw.back : '' ) ).trim();
				}
				said( wrap.raFailed || '', true );
			}
		);
	}
	function shifted( row, grip, from, was ) {
		const rows = rowsIn( row.parentElement );
		const wrap = row.closest( '[data-ra-order]' );
		const key = row.getAttribute( 'data-ra-item' );
		row.classList.add( 'is-moved' );
		root.setTimeout( () => row.classList.remove( 'is-moved' ), 700 );
		if ( wrap && row.closest( 'table' ) ) {
			keepTemplate( wrap );
		}
		// The places in the whole list (0.65.4: a paged local table's, its template's), else in the list shown.
		const keys = wrap ? keysOf( wrap ) : [];
		const at = keys.indexOf( key );
		const whole = at > -1 && was && was.indexOf( key ) > -1;
		say( whole ? fill( words.position, at + 1, keys.length ) : fill( words.position, rows.indexOf( row ) + 1, rows.length ) );
		changed( wrap, { item: key, from: whole ? was.indexOf( key ) + 1 : from + 1, to: whole ? at + 1 : rows.indexOf( row ) + 1, was } );
		if ( grip ) {
			grip.focus();
		}
	}
	// What a move needs before it: the list's order as it stands (a declared save puts it back on a refusal), and a
	// table's own order (a sorted or filtered local table says why it does not move).
	function ready( row ) {
		if ( row.closest( 'table' ) && blocked( row ) ) {
			say( listWords( row.closest( '[data-ra-order]' ) ).off || '' );
			return null;
		}
		const wrap = row.closest( '[data-ra-order]' );
		return { from: rowsIn( row.parentElement ).indexOf( row ), was: wrap ? keysOf( wrap ) : [] };
	}
	root.roosterAdminOrder = { changed };
	// A local table's grips off while a sort, a filter or a search is on (0.65.0): each grip says why in its tip; the
	// check again after every view the table draws (its rows are drawn anew).
	function syncOff( frame ) {
		const any = frame.querySelector( 'tbody [data-ra-item]' );
		const off = !! any && blocked( any );
		frame.classList.toggle( 'is-order-off', off );
		frame.querySelectorAll( 'tbody [data-ra-item-grip]' ).forEach( ( grip ) => {
			if ( ! grip.hasAttribute( 'data-ra-tip-on' ) ) {
				grip.setAttribute( 'data-ra-tip-on', grip.getAttribute( 'data-ra-tip' ) || '' );
			}
			grip.setAttribute( 'data-ra-tip', off ? listWords( frame ).off || '' : grip.getAttribute( 'data-ra-tip-on' ) );
			if ( off ) {
				grip.setAttribute( 'aria-disabled', 'true' );
			} else {
				grip.removeAttribute( 'aria-disabled' );
			}
		} );
	}
	doc.addEventListener( 'rooster-admin:table-view', ( event ) => event.target.matches && event.target.matches( '[data-ra-order][data-ra-local]' ) && syncOff( event.target ) );
	const offAll = () => doc.querySelectorAll( '[data-ra-order][data-ra-local]' ).forEach( syncOff );
	if ( 'loading' === doc.readyState ) {
		doc.addEventListener( 'DOMContentLoaded', offAll ); // after the deferred scripts: the local tables are wired
	} else {
		offAll();
	}
	doc.addEventListener( 'change', ( event ) => {
		const row = event.target.closest && event.target.closest( '[data-ra-item]' );
		if ( row && 'hidden' !== event.target.type && ! row.closest( 'table' ) ) { // a table row's controls save themselves (0.65.0)
			changed( row.closest( '[data-ra-order]' ), { item: row.getAttribute( 'data-ra-item' ), reason: 'change', control: event.target } );
		}
	} );
	// Reset to default, once its dialog is confirmed: the rows in their default order, then sent as a change.
	doc.addEventListener( 'rooster-admin:confirm', ( event ) => {
		const wrap = event.target.getAttribute && doc.getElementById( event.target.getAttribute( 'data-ra-order-reset' ) || '' );
		const list = wrap && wrap.querySelector( 'ol, tbody' );
		if ( ! list ) {
			return;
		}
		const was = keysOf( wrap );
		let keys = [];
		try {
			keys = JSON.parse( wrap.getAttribute( 'data-ra-default' ) || '[]' );
		} catch ( e ) {}
		const rows = rowsIn( 'TBODY' === list.tagName ? listOf( wrap ) : list ); // a paged local table: every row (0.65.4)
		const rank = new Map( rows.map( ( r, i ) => [ r, keys.indexOf( r.getAttribute( 'data-ra-item' ) ) + 1 || keys.length + 1 + i ] ) );
		rows.sort( ( a, b ) => rank.get( a ) - rank.get( b ) );
		if ( 'TBODY' === list.tagName ) {
			arrange( wrap, rows.map( ( r ) => r.getAttribute( 'data-ra-item' ) ) ); // a table's: each row's details with it
		} else {
			rows.forEach( ( r ) => list.appendChild( r ) );
			Array.from( list.children ).filter( ( li ) => ! li.hasAttribute( 'data-ra-item' ) ).forEach( ( li ) => list.appendChild( li ) );
		}
		changed( wrap, { reason: 'reset', was } );
	} );

	/* ── The arrow keys on a grip move at once ───────────────────────────── */
	const KEYS = { ArrowUp: 'up', ArrowDown: 'down', ArrowLeft: 'left', ArrowRight: 'right' };
	doc.addEventListener( 'keydown', ( event ) => {
		const grip = event.target.closest && event.target.closest( GRIPS );
		if ( ! grip || ! KEYS[ event.key ] || event.altKey || event.ctrlKey || event.metaKey ) {
			return;
		}
		const row = grip.hasAttribute( 'data-ra-item-grip' ) && grip.closest( '[data-ra-item]' );
		if ( row ) {
			// A list's row: up and down; along a list of thumbnails, left and right too.
			let dir = { ArrowUp: 'up', ArrowDown: 'down' }[ event.key ];
			if ( ! dir && horizontal( row ) ) {
				dir = ( 'ArrowRight' === event.key ) !== rtl ? 'down' : 'up';
			}
			if ( dir ) {
				event.preventDefault();
				const before = ready( row );
				if ( before && shift( row, dir ) ) {
					shifted( row, grip, before.from, before.was );
				}
			}
			return;
		}
		event.preventDefault();
		const card = grip.closest( '[data-ra-key]' );
		if ( card && move( card, KEYS[ event.key ] ) ) {
			moved( card, grip );
		}
	} );

	/* ── The Move menu: a click on the grip (not a drag) opens it ────────── */
	// A menu under its control, its start edge on the control's, or above it where the room below is short and above is
	// more (0.80.0: the layout menu is tall); inside the window either way (the sheet caps its height to the window's).
	function place( panel, control ) {
		const at = control.getBoundingClientRect();
		const width = panel.offsetWidth;
		const height = panel.offsetHeight;
		const room = doc.documentElement.clientWidth || root.innerWidth;
		const tall = doc.documentElement.clientHeight || root.innerHeight;
		const left = rtl ? at.right - width : at.left;
		panel.style.left = Math.max( 8, Math.min( left, room - width - 8 ) ) + 'px';
		const below = tall - at.bottom - 12;
		const top = height > below && at.top - 12 > below ? at.top - 4 - height : at.bottom + 4;
		panel.style.top = Math.round( Math.max( 8, Math.min( top, tall - height - 8 ) ) ) + 'px';
	}
	let menu = null;
	let menuFor = null;
	function closeMenu( focus ) {
		if ( menu && menu.matches( ':popover-open' ) ) {
			menu.hidePopover();
		}
		if ( focus && menuFor ) {
			menuFor.focus();
		}
	}
	function ensureMenu() {
		if ( menu ) {
			return menu;
		}
		menu = doc.createElement( 'div' );
		menu.className = 'rooster-admin-movemenu';
		menu.id = 'rooster-admin-movemenu';
		menu.setAttribute( 'role', 'menu' );
		menu.setAttribute( 'popover', 'auto' );
		doc.body.appendChild( menu );
		menu.addEventListener( 'toggle', ( event ) => {
			if ( 'closed' === event.newState && menuFor && ! menu.matches( ':popover-open' ) ) {
				menuFor.setAttribute( 'aria-expanded', 'false' );
			}
		} );
		menu.addEventListener( 'keydown', ( event ) => {
			const items = Array.from( menu.querySelectorAll( '[role="menuitem"]' ) );
			const at = items.indexOf( doc.activeElement );
			const go = { ArrowDown: at + 1, ArrowUp: at - 1, Home: 0, End: items.length - 1 }[ event.key ];
			if ( undefined !== go ) {
				event.preventDefault();
				items[ ( go + items.length ) % items.length ].focus();
			} else if ( 'Escape' === event.key ) {
				event.preventDefault();
				closeMenu( true );
			} else if ( 'Tab' === event.key ) {
				closeMenu( false );
			}
		} );
		return menu;
	}
	function openMenu( grip ) {
		const row = grip.hasAttribute( 'data-ra-item-grip' ) && grip.closest( '[data-ra-item]' );
		const card = ! row && grip.closest( '[data-ra-key]' );
		const band = card && bandOf( card );
		if ( ! band && ! row ) {
			return;
		}
		const inTable = row && row.closest( 'table' );
		if ( inTable && blocked( row ) ) {
			say( listWords( row.closest( '[data-ra-order]' ) ).off || '' ); // a sorted or filtered local table (0.65.0)
			return;
		}
		const panel = ensureMenu();
		const title = row ? row.querySelector( '.rooster-admin-olist__label, .rooster-admin-media__title' ) : card.querySelector( '.rooster-admin-card__title' );
		panel.setAttribute( 'aria-label', fill( words.menu, inTable ? row.getAttribute( 'data-ra-name' ) || '' : title ? title.textContent.trim() : '' ) );
		panel.textContent = '';
		const choices = [];
		const go = row ? ( dir, dry ) => shift( row, dir, dry ) : ( dir, dry ) => move( card, dir, dry );
		if ( row ) {
			// Along a list of thumbnails the moves read left and right (mirrored right to left).
			const x = horizontal( row );
			choices.push( [ 'up', x ? words[ rtl ? 'right' : 'left' ] : words.up ], [ 'down', x ? words[ rtl ? 'left' : 'right' ] : words.down ], [ 'top', ( x && listWords( row.closest( '[data-ra-order]' ) ).start ) || words.top ] );
			if ( inTable ) {
				choices.push( [ 'bottom', listWords( row.closest( '[data-ra-order]' ) ).bottom ] ); // 0.65.0: a table's rows
			}
		} else if ( isFull( band ) ) {
			choices.push( [ 'up', words.up ], [ 'down', words.down ], [ 'top', words.first ] );
		} else if ( isRows( band ) ) {
			choices.push( [ 'up', words.left ], [ 'down', words.right ], [ 'top', words.top ] );
		} else {
			choices.push( [ 'up', words.up ], [ 'down', words.down ] );
			const cols = columnsOf( band );
			if ( cols.length > 1 ) {
				cols.forEach( ( col, i ) => choices.push( [ 'col' + ( i + 1 ), fill( words.toColumn, i + 1 ) ] ) );
			}
			if ( isFlex( band ) && crosses( card ) && liveRows( boardOf( band ) ).length > 1 ) {
				choices.push( [ 'rowUp', words.rowAbove ], [ 'rowDown', words.rowBelow ] ); // 0.80.0
			}
			choices.push( [ 'top', words.top ] );
		}
		choices.forEach( ( [ dir, label ] ) => {
			const item = doc.createElement( 'button' );
			item.type = 'button';
			item.className = 'rooster-admin-movemenu__item';
			item.setAttribute( 'role', 'menuitem' );
			item.textContent = label || dir;
			if ( ! go( dir, true ) ) {
				item.setAttribute( 'aria-disabled', 'true' ); // focusable still: the arrow keys reach it and it says why
			}
			item.addEventListener( 'click', () => {
				closeMenu( false );
				const before = row ? ready( row ) : null;
				if ( row && ! before ) {
					grip.focus();
					return;
				}
				if ( go( dir ) ) {
					if ( row ) {
						shifted( row, grip, before.from, before.was );
					} else {
						moved( card, grip );
					}
				} else {
					grip.focus();
					say( words.already || '' );
				}
			} );
			panel.appendChild( item );
		} );
		if ( panel.matches( ':popover-open' ) ) {
			panel.hidePopover();
		}
		if ( menuFor && menuFor !== grip ) {
			menuFor.setAttribute( 'aria-expanded', 'false' );
		}
		menuFor = grip;
		panel.showPopover();
		grip.setAttribute( 'aria-expanded', 'true' );
		place( panel, grip );
		const first = panel.querySelector( '[role="menuitem"]:not([aria-disabled])' ) || panel.querySelector( '[role="menuitem"]' );
		if ( first ) {
			first.focus();
		}
	}
	// The browser closes an open menu as the pointer goes down on its grip (light dismiss): a click on that grip then
	// leaves it closed, as a toggle would, instead of opening it again.
	let wasOpen = null;
	doc.addEventListener(
		'pointerdown',
		( event ) => {
			const grip = event.target.closest && event.target.closest( GRIPS );
			wasOpen = grip && menu && menuFor === grip && menu.matches( ':popover-open' ) ? grip : null;
		},
		true
	);
	doc.addEventListener( 'click', ( event ) => {
		const grip = event.target.closest && event.target.closest( GRIPS );
		if ( ! grip || ! root.HTMLElement.prototype.showPopover ) {
			return; // without the popover, the keys and the drag still move the card
		}
		event.preventDefault();
		if ( wasOpen === grip || ( menu && menuFor === grip && menu.matches( ':popover-open' ) ) ) {
			wasOpen = null;
			closeMenu( true );
			return;
		}
		openMenu( grip );
	} );

	/* ── A drag, armed from the grip only (the Home's since 0.10) ────────── */
	let dragged = null;
	doc.addEventListener( 'pointerdown', ( event ) => {
		const grip = event.target.closest && event.target.closest( '[data-ra-grip]' );
		const card = grip && grip.closest( '[data-ra-key]' );
		if ( card && ! isFull( bandOf( card ) ) ) {
			card.draggable = true; // a card across the board moves by its keys and its menu
		}
	} );
	doc.addEventListener( 'pointerup', ( event ) => {
		const card = event.target.closest && event.target.closest( '[data-ra-key]' );
		if ( card && ! dragged ) {
			card.draggable = false;
		}
	} );
	doc.addEventListener( 'dragstart', ( event ) => {
		const card = event.target.closest && event.target.closest( '[data-ra-key]' );
		if ( ! card || ! card.draggable ) {
			return;
		}
		closeMenu( false );
		dragged = card;
		card.classList.add( 'is-dragging' );
		event.dataTransfer.effectAllowed = 'move';
		event.dataTransfer.setData( 'text/plain', keyOf( card ) );
	} );
	doc.addEventListener( 'dragover', ( event ) => {
		if ( ! dragged ) {
			return;
		}
		const band = bandOf( dragged );
		const box = event.target.closest && event.target.closest( '.rooster-admin-band__col, .rooster-admin-band.is-rows > .rooster-admin-band__grid' );
		const over = box && bandOf( box );
		// A card stays in its band, but for a row of columns' card, which goes into any such row of its board (0.80.0).
		if ( ! box || ( over !== band && ! ( isFlex( band ) && isFlex( over ) && crosses( dragged ) && boardOf( over ) === boardOf( band ) ) ) ) {
			return;
		}
		event.preventDefault();
		boardOf( band )
			.querySelectorAll( '.rooster-admin-band__col' )
			.forEach( ( col ) => col.classList.toggle( 'is-drop', col === box ) );
		const across = isRows( band );
		const after = cardsIn( box )
			.filter( ( card ) => card !== dragged )
			.find( ( card ) => {
				const r = card.getBoundingClientRect();
				return across ? event.clientY < r.bottom && ( rtl ? event.clientX > r.left + r.width / 2 : event.clientX < r.left + r.width / 2 ) : event.clientY < r.top + r.height / 2;
			} );
		if ( after ) {
			box.insertBefore( dragged, after );
		} else {
			box.appendChild( dragged );
		}
	} );
	doc.addEventListener( 'drop', ( event ) => {
		if ( dragged ) {
			event.preventDefault();
		}
	} );
	doc.addEventListener( 'dragend', () => {
		if ( ! dragged ) {
			return;
		}
		const card = dragged;
		dragged = null;
		card.classList.remove( 'is-dragging' );
		card.draggable = false;
		doc.querySelectorAll( '.rooster-admin-band__col.is-drop' ).forEach( ( col ) => col.classList.remove( 'is-drop' ) );
		moved( card, null );
	} );

	/* ── A list's row dragged within its list (0.59.0), armed from its grip; never past a locked row or out of its zone ── */
	let draggedRow = null;
	let draggedFrom = -1;
	let draggedWas = [];
	doc.addEventListener( 'pointerdown', ( event ) => {
		const grip = event.target.closest && event.target.closest( '[data-ra-item-grip]' );
		const row = grip && grip.closest( '[data-ra-item]' );
		if ( row && ! ( row.closest( 'table' ) && blocked( row ) ) ) {
			row.draggable = true; // a sorted or filtered local table's rows stay (its grip's click says why)
		}
	} );
	doc.addEventListener( 'pointerup', ( event ) => {
		const row = event.target.closest && event.target.closest( '[data-ra-item]' );
		if ( row && ! draggedRow ) {
			row.draggable = false;
		}
	} );
	doc.addEventListener( 'dragstart', ( event ) => {
		const row = event.target.closest && event.target.closest( '[data-ra-item]' );
		if ( ! row || ! row.draggable ) {
			return;
		}
		closeMenu( false );
		draggedRow = row;
		draggedFrom = rowsIn( row.parentElement ).indexOf( row );
		draggedWas = keysOf( row.closest( '[data-ra-order]' ) || row.parentElement );
		row.classList.add( 'is-dragging' );
		event.dataTransfer.effectAllowed = 'move';
		event.dataTransfer.setData( 'text/plain', row.getAttribute( 'data-ra-item' ) );
	} );
	doc.addEventListener( 'dragover', ( event ) => {
		const over = draggedRow && event.target.closest && event.target.closest( '[data-ra-item]' );
		if ( ! over || over.parentElement !== draggedRow.parentElement ) {
			return; // a row stays in its list
		}
		event.preventDefault();
		if ( over === draggedRow || ! reach( draggedRow, over ) ) {
			return;
		}
		const r = over.getBoundingClientRect();
		const before = horizontal( over ) ? ( event.clientX < r.left + r.width / 2 ) !== rtl : event.clientY < r.top + r.height / 2;
		const detail = tailOf( draggedRow );
		if ( before ) {
			over.before( draggedRow );
		} else {
			tailOf( over ).after( draggedRow );
		}
		if ( detail !== draggedRow ) {
			draggedRow.after( detail ); // a table row's details travel with it (0.65.0)
		}
	} );
	doc.addEventListener( 'drop', ( event ) => {
		if ( draggedRow ) {
			event.preventDefault();
		}
	} );
	doc.addEventListener( 'dragend', () => {
		const row = draggedRow;
		if ( ! row ) {
			return;
		}
		draggedRow = null;
		row.classList.remove( 'is-dragging' );
		row.draggable = false;
		if ( rowsIn( row.parentElement ).indexOf( row ) !== draggedFrom ) {
			shifted( row, null, draggedFrom, draggedWas );
		}
	} );

	/* ── Reset layout: shown only where something can move (FR8); asks first, keeps the pins ── */
	// 0.82.0: the one card of the rows of columns (Board::html() prints its grip hidden) shows its grip where it can go
	// somewhere (another column of its row, another row), and always in the edit mode, where a row the person adds is
	// a place to go; Reset layout shows while a grip does. Run when the script starts and after every change (refresh()).
	const DIRS = [ 'up', 'down', 'rowUp', 'rowDown', 'col1', 'col2', 'col3', 'col4' ];
	function grips( board ) {
		const flex = board.querySelectorAll( '[data-ra-flex] [data-ra-grip]' );
		if ( 1 === flex.length ) {
			const card = flex[ 0 ].closest( '[data-ra-key]' );
			flex[ 0 ].hidden = ! ( board.classList.contains( 'is-editing' ) || DIRS.some( ( dir ) => move( card, dir, true ) ) );
		}
		const shown = !! board.querySelector( '[data-ra-grip]:not([hidden])' );
		doc.querySelectorAll( '[data-ra-board-reset]' ).forEach( ( button ) => button.getAttribute( 'data-ra-board-reset' ) === board.getAttribute( 'data-ra-board' ) && ( button.hidden = ! shown ) );
	}
	// 0.86.2: a page head's button the stylesheet showed from the first paint on its board's word (data-ra-pending) is the
	// script's from here: hidden or shown as below, in this same task, so nothing is painted in between.
	doc.querySelectorAll( '[data-ra-board-reset]' ).forEach( ( button ) => {
		button.hidden = true; // a board not on the page: hidden
		button.removeAttribute( 'data-ra-pending' );
	} );
	doc.querySelectorAll( '[data-ra-board]' ).forEach( grips );
	const dialog = doc.getElementById( 'rooster-admin-reset-dialog' );
	let resetting = null;
	doc.addEventListener( 'click', ( event ) => {
		const button = event.target.closest && event.target.closest( '[data-ra-board-reset], [data-ra-reset]' );
		if ( ! button || ! dialog || ! dialog.showModal ) {
			return;
		}
		resetting = button.hasAttribute( 'data-ra-reset' )
			? doc.querySelector( '[data-ra-board="home"]' ) // the Home's summary (0.80.0: its board is a board as any)
			: doc.querySelector( '[data-ra-board="' + root.CSS.escape( button.getAttribute( 'data-ra-board-reset' ) ) + '"]' );
		if ( resetting ) {
			dialog.showModal();
		}
	} );
	if ( dialog ) {
		dialog.addEventListener( 'close', () => {
			const board = resetting;
			resetting = null;
			if ( 'reset' !== dialog.returnValue || ! board || ! save ) {
				return;
			}
			const key = board.getAttribute( 'data-ra-board' );
			save( 'boards', null, { board: key } )
				.then( () => ( 'home' === key ? save( 'layout', null ) : null ) ) // the Home's columns saved before 0.80.0 go too
				.then( () => ( api.cards ? api.cards.restore() : null ) ) // the cards the person hid on this page come back (0.64.3)
				.then( () => root.location.reload() )
				.catch( () => {} );
		} );
	}

	/* ── Edit layout (0.80.0): the rows of columns, each with its tools; Add a row at the top; Done leaves it ── */
	const boardFor = ( key ) => doc.querySelector( '[data-ra-board="' + root.CSS.escape( key || '' ) + '"]' );
	const editable = ( board ) => !! tpl && flexBands( board ).length > 0 && board.querySelectorAll( '[data-ra-flex] [data-ra-grip]' ).length > 0; // 0.82.0: one card is enough
	doc.querySelectorAll( '[data-ra-board-edit]' ).forEach( ( button ) => {
		const board = boardFor( button.getAttribute( 'data-ra-board-edit' ) );
		button.hidden = ! ( board && editable( board ) );
		button.removeAttribute( 'data-ra-pending' );
	} );
	function withTools( band ) {
		if ( band.querySelector( ':scope > [data-ra-row-tools]' ) ) {
			return;
		}
		const tools = tpl.content.querySelector( '[data-ra-row-tools]' ).cloneNode( true );
		const head = band.querySelector( ':scope > .rooster-admin-band__head' );
		if ( head ) {
			head.after( tools );
		} else {
			band.prepend( tools );
		}
	}
	function setEditing( board, on ) {
		board.classList.toggle( 'is-editing', on );
		doc.querySelectorAll( '[data-ra-board-edit="' + root.CSS.escape( board.getAttribute( 'data-ra-board' ) ) + '"]' ).forEach( ( button ) => {
			button.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			const text = Array.from( button.childNodes ).filter( ( node ) => 3 === node.nodeType ).pop();
			if ( text ) {
				button.raLabel = button.raLabel || text.textContent;
				text.textContent = on ? words.done || 'Done' : button.raLabel;
			}
		} );
		if ( on ) {
			const bar = tpl.content.querySelector( '[data-ra-add-bar]' ).cloneNode( true );
			const first = board.querySelector( ':scope > [data-ra-band]' );
			if ( first ) {
				first.before( bar );
			} else {
				board.appendChild( bar );
			}
			flexBands( board ).forEach( withTools );
		} else {
			board.querySelectorAll( ':scope > [data-ra-add-bar], :scope > [data-ra-band] > [data-ra-row-tools]' ).forEach( ( el ) => el.remove() );
			closeLayoutMenu( false );
		}
		refresh( board );
		say( on ? words.editing || '' : words.edited || '' );
	}
	const rowName = ( band ) => {
		const rows = flexBands( boardOf( band ) );
		return rows.indexOf( band ) + 1;
	};
	const focusRow = ( band ) => {
		const open = band && band.querySelector( ':scope > [data-ra-row-tools] [data-ra-layout-open]' );
		if ( open ) {
			open.focus();
		}
	};
	function addRow( board ) {
		const added = flexBands( board ).filter( ( band ) => band.hasAttribute( 'data-ra-person' ) );
		if ( added.length >= ( grid.x || 20 ) ) {
			say( words.maxRows || '' );
			return;
		}
		const used = new Set( added.map( bandKey ) );
		let n = 1;
		while ( used.has( 'u.row-' + n ) ) {
			n++;
		}
		const band = doc.createElement( 'div' );
		band.className = 'rooster-admin-band is-person';
		band.setAttribute( 'data-ra-band', 'u.row-' + n );
		band.setAttribute( 'data-ra-flex', '' );
		band.setAttribute( 'data-ra-person', '' );
		band.setAttribute( 'data-ra-default-layout', '' );
		const box = doc.createElement( 'div' );
		box.className = 'rooster-admin-band__grid';
		band.appendChild( box );
		setColumns( band, '1:1' );
		const top = movingBands( board )[ 0 ]; // at the top of what moves (the owner: a new row starts at the top)
		if ( top ) {
			top.before( band );
		} else {
			board.appendChild( band );
		}
		withTools( band );
		refresh( board );
		persist( board );
		say( words.rowAdded || '' );
		focusRow( band );
	}
	function removeRow( band ) {
		const board = boardOf( band );
		const rows = flexBands( board );
		const at = rows.indexOf( band );
		const target = rows[ at - 1 ] || rows[ at + 1 ];
		if ( ! target || ! band.hasAttribute( 'data-ra-person' ) ) {
			return;
		}
		const cols = columnsOf( target );
		columnsOf( band ).forEach( ( col, c ) => Array.from( col.childNodes ).forEach( ( node ) => cols[ Math.min( c, cols.length - 1 ) ].appendChild( node ) ) );
		// The server keeps the added rows' slots before the first band that moves (Board::arrange()): one row fewer is
		// one slot fewer there, so the bands left take the slots after the first, in their order, as a reload draws them.
		const slots = movingBands( board );
		const order = slots.filter( ( slot ) => slot !== band );
		const marks = slots.slice( 1 ).map( ( slot ) => {
			const mark = doc.createComment( '' );
			slot.before( mark );
			return mark;
		} );
		band.remove();
		marks.forEach( ( mark, i ) => {
			mark.after( order[ i ] );
			mark.remove();
		} );
		refresh( board );
		persist( board );
		say( at > 0 ? words.rowRemoved || '' : words.rowFirst || '' );
		focusRow( target );
	}

	/* ── The layout menu: a click on a row's layout button opens it; each choice its picture, ratio and name ── */
	let layoutMenu = null;
	let layoutFor = null;
	function closeLayoutMenu( focus ) {
		if ( layoutMenu && layoutMenu.matches( ':popover-open' ) ) {
			layoutMenu.hidePopover();
		}
		if ( focus && layoutFor ) {
			layoutFor.focus();
		}
	}
	function ensureLayoutMenu() {
		if ( layoutMenu ) {
			return layoutMenu;
		}
		layoutMenu = doc.createElement( 'div' );
		layoutMenu.className = 'rooster-admin-layoutmenu';
		layoutMenu.id = 'rooster-admin-layoutmenu';
		layoutMenu.setAttribute( 'role', 'menu' );
		layoutMenu.setAttribute( 'popover', 'auto' );
		Array.from( tpl.content.querySelector( '[data-ra-layout-items]' ).children ).forEach( ( item ) => layoutMenu.appendChild( item.cloneNode( true ) ) );
		doc.body.appendChild( layoutMenu );
		layoutMenu.addEventListener( 'toggle', ( event ) => {
			if ( 'closed' === event.newState && layoutFor ) {
				layoutFor.setAttribute( 'aria-expanded', 'false' );
			}
		} );
		layoutMenu.addEventListener( 'keydown', ( event ) => {
			const items = Array.from( layoutMenu.querySelectorAll( '[role="menuitemradio"]' ) );
			const at = items.indexOf( doc.activeElement );
			const go = { ArrowDown: at + 1, ArrowUp: at - 1, Home: 0, End: items.length - 1 }[ event.key ];
			if ( undefined !== go ) {
				event.preventDefault();
				items[ ( go + items.length ) % items.length ].focus();
			} else if ( 'Escape' === event.key ) {
				event.preventDefault();
				closeLayoutMenu( true );
			} else if ( 'Tab' === event.key ) {
				closeLayoutMenu( false );
			}
		} );
		layoutMenu.addEventListener( 'click', ( event ) => {
			const item = event.target.closest && event.target.closest( '[data-ra-layout-choice]' );
			const band = layoutFor && bandOf( layoutFor );
			if ( ! item || ! band ) {
				return;
			}
			const layout = item.getAttribute( 'data-ra-layout-choice' );
			closeLayoutMenu( true );
			if ( layout !== layoutOf( band ) ) {
				setColumns( band, layout );
				refresh( boardOf( band ) );
				persist( boardOf( band ) );
			}
			say( fill( words.layoutSet, rowName( band ), nameOf( layout ) ) );
		} );
		return layoutMenu;
	}
	function openLayoutMenu( button ) {
		const band = bandOf( button );
		if ( ! band || ! root.HTMLElement.prototype.showPopover ) {
			return;
		}
		const panel = ensureLayoutMenu();
		panel.setAttribute( 'aria-label', fill( words.layoutMenu, rowName( band ) ) );
		panel.querySelectorAll( '[data-ra-layout-choice]' ).forEach( ( item ) => item.setAttribute( 'aria-checked', item.getAttribute( 'data-ra-layout-choice' ) === layoutOf( band ) ? 'true' : 'false' ) );
		if ( layoutFor && layoutFor !== button ) {
			layoutFor.setAttribute( 'aria-expanded', 'false' );
		}
		layoutFor = button;
		panel.showPopover();
		button.setAttribute( 'aria-expanded', 'true' );
		place( panel, button );
		( panel.querySelector( '[aria-checked="true"]' ) || panel.querySelector( '[role="menuitemradio"]' ) ).focus();
	}
	// A press on the layout button while its menu is open closes it (the light dismiss closed it on the way down).
	let layoutWasOpen = null;
	doc.addEventListener(
		'pointerdown',
		( event ) => {
			const button = event.target.closest && event.target.closest( '[data-ra-layout-open]' );
			layoutWasOpen = button && layoutMenu && layoutFor === button && layoutMenu.matches( ':popover-open' ) ? button : null;
		},
		true
	);
	doc.addEventListener( 'click', ( event ) => {
		const el = event.target.closest && event.target.closest( '[data-ra-board-edit], [data-ra-row-add], [data-ra-row-move], [data-ra-row-remove], [data-ra-layout-open]' );
		if ( ! el || 'true' === el.getAttribute( 'aria-disabled' ) ) {
			return;
		}
		if ( el.hasAttribute( 'data-ra-board-edit' ) ) {
			const board = boardFor( el.getAttribute( 'data-ra-board-edit' ) );
			if ( board && tpl ) {
				setEditing( board, ! board.classList.contains( 'is-editing' ) );
			}
			return;
		}
		const board = boardOf( el );
		if ( ! board ) {
			return;
		}
		if ( el.hasAttribute( 'data-ra-row-add' ) ) {
			addRow( board );
			return;
		}
		const band = bandOf( el );
		if ( el.hasAttribute( 'data-ra-row-remove' ) ) {
			removeRow( band );
		} else if ( el.hasAttribute( 'data-ra-row-move' ) ) {
			const slots = movingBands( board );
			if ( moveBand( band, slots.indexOf( band ) + ( 'up' === el.getAttribute( 'data-ra-row-move' ) ? -1 : 1 ) ) ) {
				refresh( board );
				persist( board );
				say( fill( words.rowMoved, movingBands( board ).indexOf( band ) + 1, slots.length ) );
				el.focus();
			}
		} else if ( el.hasAttribute( 'data-ra-layout-open' ) ) {
			if ( layoutWasOpen === el ) {
				layoutWasOpen = null;
				closeLayoutMenu( true );
				return;
			}
			openLayoutMenu( el );
		}
	} );
} )( typeof window !== 'undefined' ? window : this );
