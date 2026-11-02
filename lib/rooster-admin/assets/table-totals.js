/**
 * A table's totals row kept current (0.65.7, CONTRACT §8.2 "A column's total, its format and its tip"; Ui::table()'s
 * `totals` on a `local` or `remote` table): out of the glue (table-local.js) since 0.65.7, so the hundreds of tables
 * without a totals row pay nothing for it. Ui::table() enqueues it with a live totals row; on the front end
 * rooster_table_engine( …, array( 'local' => true ) ) brings it with the glue, as before.
 * - A local table counts its totals again only when the rows that answer change: a search, a filter (0.65.6, request
 *   36), or their values (the glue's refresh(), the view event's `fresh`); never for a sort, a page or the rows a page.
 *   The server's are its printed view's (the event's `printed`), so a table drawn later is counted right too.
 * - Each cell says it as its column does (the cell's data-ra-figure, Ui::figure()): a sum, nothing ('none', 'given'),
 *   or a ratio of two sums (a percentage); a prefix, a suffix, its decimals, its separators; and its band (0.65.7,
 *   request 34): the tone of the first band the value lies below (or the last), with its words for a screen reader.
 * - A remote table's come with each answer (Ui::answer(): its totals' markup, its bands' tones).
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	root.roosterTableTotals = api;
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	const doc = root && root.document;
	if ( doc && doc.addEventListener ) {
		doc.addEventListener( 'rooster-admin:table-view', ( event ) => api.view( event.target, event.detail || {} ) ); // a table drawn later too
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const doc = root.document;
	const TONES = [ 'primary', 'success', 'warning', 'destructive', 'info', 'mono' ];

	// A JSON data attribute as an object ({} when it is missing or broken).
	function json( el, name ) {
		try {
			const values = JSON.parse( el.getAttribute( name ) || '{}' );
			return values && typeof values === 'object' ? values : {};
		} catch ( e ) {
			return {};
		}
	}

	// A frame => the search and the filters its totals were counted for (as the glue's `printed` says them); before
	// its first count, the server's view.
	const counted = new WeakMap();
	const keyOf = ( state ) => JSON.stringify( [ state.filters, state.typed ] );
	const engineOf = () => root.roosterAdminTable || root.roosterTable;

	/**
	 * A number in a column's figure (Ui::figure()): its prefix and suffix, its decimals, its separators (the page's
	 * language's unless it names them).
	 *
	 * @param {number} n   The number.
	 * @param {number} d   Its decimals.
	 * @param {Object} fig The figure.
	 * @return {string} The words.
	 */
	function say( n, d, fig ) {
		let text;
		if ( fig.point ) {
			const [ whole, part ] = Math.abs( n ).toFixed( d ).split( '.' );
			text = ( n < 0 ? '-' : '' ) + whole.replace( /\B(?=(\d{3})+(?!\d))/g, fig.thousands || '' ) + ( part ? fig.point + part : '' );
		} else {
			text = root.Intl ? new root.Intl.NumberFormat( doc.documentElement.lang || undefined, { minimumFractionDigits: d, maximumFractionDigits: d } ).format( n ) : n.toFixed( d );
		}
		return ( fig.prefix || '' ) + text + ( fig.suffix || '' );
	}

	/**
	 * A value's band (Ui::band()): the first whose `below` it lies under, else the first without one.
	 *
	 * @param {number} n     The value.
	 * @param {Array}  bands {below, tone, label}, in order.
	 * @return {Object|null} The band.
	 */
	function band( n, bands ) {
		return ( bands || [] ).find( ( b ) => undefined === b.below || null === b.below || n < Number( b.below ) ) || null;
	}

	/**
	 * A cell's tone: the band's (a tone class, its words for a screen reader after the value), or none.
	 *
	 * @param {Element}     td   The cell.
	 * @param {Object|null} b    The band ({tone, label}).
	 */
	function tone( td, b ) {
		TONES.forEach( ( t ) => td.classList.remove( 'is-tone-' + t ) );
		if ( b && TONES.indexOf( b.tone ) > -1 ) {
			td.classList.add( 'is-tone-' + b.tone );
		}
		if ( b && b.label ) {
			const words = doc.createElement( 'span' );
			words.className = 'screen-reader-text';
			words.textContent = ', ' + b.label;
			td.appendChild( words );
		}
	}

	/**
	 * The totals made again from the rows that answer: a sum, or a ratio of two sums, in each column's figure.
	 *
	 * @param {Element} frame The table.
	 * @param {Array}   rows  The engine's rows ({sort}).
	 */
	function recount( frame, rows ) {
		const sumOf = ( key ) => {
			const values = rows.map( ( row ) => row.sort[ key ] ).filter( ( v ) => v !== undefined && v !== null && v !== '' && isFinite( Number( v ) ) );
			return { values, sum: values.reduce( ( a, v ) => a + Number( v ), 0 ) };
		};
		frame.querySelectorAll( 'tfoot [data-ra-total]' ).forEach( ( td ) => {
			const fig = json( td, 'data-ra-figure' );
			if ( 'none' === fig.how || 'given' === fig.how ) {
				return; // 'given': the server's (an average over the whole set), never counted again
			}
			let n;
			let d;
			if ( 'ratio' === fig.how ) {
				const a = sumOf( fig.of[ 0 ] );
				const b = sumOf( fig.of[ 1 ] );
				if ( ! a.values.length && rows.length ) {
					return; // the rows carry no value for it: the server's total stays
				}
				if ( ! b.sum ) {
					td.textContent = '–';
					tone( td, null );
					return;
				}
				n = ( a.sum / b.sum ) * ( fig.percent ? 100 : 1 );
				d = undefined !== fig.decimals ? fig.decimals : 2;
			} else {
				const { values, sum } = sumOf( td.getAttribute( 'data-ra-total' ) );
				if ( ! values.length && rows.length ) {
					return; // the rows carry no value for it: the server's total stays
				}
				n = sum;
				d = undefined !== fig.decimals ? fig.decimals : values.every( ( v ) => Number.isInteger( Number( v ) ) ) ? 0 : parseInt( td.getAttribute( 'data-ra-decimals' ) || '2', 10 );
			}
			td.textContent = say( n, d, fig );
			if ( fig.bands ) {
				tone( td, band( n, fig.bands ) );
			}
		} );
	}

	/**
	 * A view drawn (the glue's `rooster-admin:table-view`): a remote answer's totals, or a local table's counted again
	 * when the rows that answer changed.
	 *
	 * @param {Element} frame  The table.
	 * @param {Object}  detail {state, answer, fresh}.
	 */
	function view( frame, detail ) {
		if ( ! frame || ! frame.matches || ! frame.matches( '[data-ra-local]' ) || ! frame.querySelector( 'tfoot [data-ra-total]' ) ) {
			return;
		}
		const answer = detail.answer;
		if ( answer ) {
			Object.keys( answer.totals || {} ).forEach( ( key ) => {
				const td = frame.querySelector( 'tfoot [data-ra-total="' + key.replace( /["\\]/g, '\\$&' ) + '"]' );
				if ( td ) {
					td.innerHTML = String( answer.totals[ key ] ); // the server's own escaped markup, in the column's format
					if ( answer.tones && key in answer.tones ) {
						tone( td, { tone: answer.tones[ key ] } ); // its band's words are in the markup
					}
				}
			} );
			return;
		}
		const conf = json( frame, 'data-ra-local' );
		const engine = engineOf();
		if ( conf.remote || ! engine || ! engine.found || ! detail.state ) {
			return;
		}
		const key = keyOf( detail.state );
		if ( key === ( counted.has( frame ) ? counted.get( frame ) : detail.printed ) && ! detail.fresh ) {
			return; // a sort, a page, the rows a page: the same rows as last counted (or as the server printed)
		}
		counted.set( frame, key );
		const rows = frame.querySelector( 'template[data-ra-rows]' ) || frame.querySelector( 'tbody' ); // a form grid's rows are its tbody
		recount( frame, engine.found( rows, detail.state.filters || {}, detail.state.typed || '', !! conf.words, conf.filters || {} ) );
	}

	return { view, recount, say, band };
} );
