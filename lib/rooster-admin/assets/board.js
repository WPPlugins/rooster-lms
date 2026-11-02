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
			let live = doc.getElementById( 'rooster-admin-board-live' );
			if ( ! live ) {
				live = doc.createElement( 'p' );
				live.id = 'rooster-admin-board-live';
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
	const isHome = ( board ) => 'layout' === board.getAttribute( 'data-ra-board-store' );
	const cardsIn = ( box ) => Array.from( box.children ).filter( ( child ) => child.hasAttribute( 'data-ra-key' ) );
	const shownIn = ( box ) => cardsIn( box ).filter( ( card ) => ! card.hidden ); // a card the person hid keeps its place, out of the moves (0.64.3)
	const columnsOf = ( band ) => Array.from( band.querySelectorAll( ':scope > .rooster-admin-band__grid > .rooster-admin-band__col' ) );
	const boxesOf = ( band ) => ( isRows( band ) ? [ band.querySelector( ':scope > .rooster-admin-band__grid' ) ] : columnsOf( band ) );
	const movingBands = ( board ) => Array.from( board.querySelectorAll( ':scope > [data-ra-band]:not([data-ra-fixed])' ) );

	// The arrangement as the server reads it: the Home's columns of section keys, or {o: the moving bands' order, c:
	// each band's columns of card keys} (Board::clean()).
	function layout( board ) {
		if ( isHome( board ) ) {
			const band = board.querySelector( '[data-ra-band]' );
			return band ? columnsOf( band ).map( ( col ) => cardsIn( col ).map( keyOf ) ) : [];
		}
		const bands = movingBands( board );
		const c = {};
		bands.forEach( ( band ) => {
			if ( ! isFull( band ) ) {
				c[ band.getAttribute( 'data-ra-band' ) ] = boxesOf( band ).map( ( box ) => cardsIn( box ).map( keyOf ) );
			}
		} );
		return { o: bands.map( ( band ) => band.getAttribute( 'data-ra-band' ) ), c };
	}

	// One save after another: each sends the whole arrangement, so two in flight could land out of order and the
	// earlier one win (as the theme toggle's saves are chained). The arrangement is read when its turn comes: the last.
	let saving = Promise.resolve();
	function persist( board ) {
		if ( ! save ) {
			return;
		}
		saving = saving
			.then( () => ( isHome( board ) ? save( 'layout', layout( board ) ) : save( 'boards', layout( board ), { board: board.getAttribute( 'data-ra-board' ) } ) ) )
			.catch( () => {} ); // the chrome's script announces a failure
	}

	/* ── One move: up, down, left, right, colN, top. `dry` answers whether it would move, without moving. ── */
	function move( card, dir, dry ) {
		const band = bandOf( card );
		if ( ! band ) {
			return false;
		}
		if ( isFull( band ) ) {
			// A card across the board moves its band among the slots of the bands that move (fixed ones keep theirs).
			const slots = movingBands( boardOf( band ) );
			const from = slots.indexOf( band );
			const to = { up: from - 1, down: from + 1, top: 0 }[ dir ];
			if ( undefined === to || to < 0 || to >= slots.length || to === from ) {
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
		const box = card.parentElement;
		const cards = shownIn( box );
		const at = cards.indexOf( card );
		if ( isRows( band ) && ( 'left' === dir || 'right' === dir ) ) {
			dir = ( 'right' === dir ) !== rtl ? 'down' : 'up'; // a row's cards stand side by side: left and right reorder them
		}
		if ( 'up' === dir || 'top' === dir ) {
			if ( at < 1 ) {
				return false;
			}
			if ( ! dry ) {
				box.insertBefore( card, cards[ 'top' === dir ? 0 : at - 1 ] );
			}
			return true;
		}
		if ( 'down' === dir ) {
			if ( at >= cards.length - 1 ) {
				return false;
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
			const slots = movingBands( boardOf( band ) );
			return fill( words.band, slots.indexOf( band ) + 1, slots.length );
		}
		const box = card.parentElement;
		const cards = shownIn( box );
		const cols = columnsOf( band );
		if ( cols.length > 1 && box.classList.contains( 'rooster-admin-band__col' ) ) {
			return fill( words.column, cols.indexOf( box ) + 1, cols.length, cards.indexOf( card ) + 1, cards.length );
		}
		return fill( words.position, cards.indexOf( card ) + 1, cards.length );
	}

	function moved( card, grip ) {
		card.classList.add( 'is-moved' );
		root.setTimeout( () => card.classList.remove( 'is-moved' ), 700 );
		say( where( card ) );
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
		const at = grip.getBoundingClientRect();
		const width = panel.offsetWidth;
		const room = doc.documentElement.clientWidth || root.innerWidth;
		const left = rtl ? at.right - width : at.left;
		panel.style.left = Math.max( 8, Math.min( left, room - width - 8 ) ) + 'px';
		panel.style.top = Math.round( at.bottom + 4 ) + 'px';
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
		if ( ! box || bandOf( box ) !== band ) {
			return; // a card stays in its band
		}
		event.preventDefault();
		columnsOf( band ).forEach( ( col ) => col.classList.toggle( 'is-drop', col === box ) );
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
	doc.querySelectorAll( '[data-ra-board-reset]' ).forEach( ( button ) => {
		const board = doc.querySelector( '[data-ra-board="' + root.CSS.escape( button.getAttribute( 'data-ra-board-reset' ) ) + '"]' );
		button.hidden = ! ( board && board.querySelector( '[data-ra-grip]' ) );
	} );
	const dialog = doc.getElementById( 'rooster-admin-reset-dialog' );
	let resetting = null;
	doc.addEventListener( 'click', ( event ) => {
		const button = event.target.closest && event.target.closest( '[data-ra-board-reset], [data-ra-reset]' );
		if ( ! button || ! dialog || ! dialog.showModal ) {
			return;
		}
		resetting = button.hasAttribute( 'data-ra-reset' )
			? doc.querySelector( '[data-ra-board-store="layout"]' )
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
			( isHome( board ) ? save( 'layout', null ) : save( 'boards', null, { board: board.getAttribute( 'data-ra-board' ) } ) )
				.then( () => ( api.cards ? api.cards.restore() : null ) ) // the cards the person hid on this page come back (0.64.3)
				.then( () => root.location.reload() )
				.catch( () => {} );
		} );
	}
} )( typeof window !== 'undefined' ? window : this );
