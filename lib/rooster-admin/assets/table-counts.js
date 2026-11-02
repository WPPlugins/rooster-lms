/**
 * A declared filter's counts (0.65.6, CONTRACT §8.2 "Counted choices", Rooster One's request 33; includes/Filters.php's
 * `counts`): how many rows of the view have each choice, "(12)" after its label as Ui::count() says it, kept current.
 * A local table counts its own rows, after each view, over the rows that answer the search and every other filter
 * (its own choice aside, so its other choices say what choosing them would show). A remote table's counts come with
 * its route's choices (`options`: a pair's third item; the glue sends the lists as `rooster-admin:table-choices`).
 * A select's option keeps its plain label (data-ra-label) for the chips and the searchable select, which draws the
 * count apart; a box's or a segment's count is its own span. Loaded only where a filter declares counts (Filters
 * enqueues it; on the front end rooster_table_engine( …, array( 'counts' => true ) ) loads it as
 * `rooster-table-counts`), after the glue, so a table without one pays nothing for it.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	root.roosterTableCounts = api;
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	const doc = root && root.document;
	if ( doc && doc.addEventListener ) {
		doc.addEventListener( 'rooster-admin:table-view', ( event ) => api.view( event.target, event.detail && event.detail.state ) );
		doc.addEventListener( 'rooster-admin:table-choices', ( event ) => api.lists( event.target, event.detail && event.detail.lists ) );
		const wire = () => doc.querySelectorAll( '.rooster-admin-table[data-ra-local]' ).forEach( ( frame ) => api.view( frame, null ) );
		if ( 'loading' === doc.readyState ) {
			doc.addEventListener( 'DOMContentLoaded', wire ); // after the glue's own, which it follows in the page
		} else {
			wire();
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const doc = root.document;

	// A JSON data attribute as an object ({} when it is missing or broken).
	function json( el, name ) {
		try {
			const values = JSON.parse( el.getAttribute( name ) || '{}' );
			return values && typeof values === 'object' ? values : {};
		} catch ( e ) {
			return {};
		}
	}

	// How many, as Ui::count() says it: "(12)" in the page's language.
	const text = ( n ) => '(' + ( root.Intl ? new root.Intl.NumberFormat( doc.documentElement.lang || undefined ).format( n ) : String( n ) ) + ')';

	// A frame's counted filters: key => their controls (a select, or a group's boxes or radios), in the frame or bound
	// to it from outside (data-ra-for, as the glue finds them).
	function counted( frame ) {
		const out = {};
		const hooks = Array.from( frame.querySelectorAll( '[data-ra-counted]' ) );
		if ( frame.id ) {
			doc.querySelectorAll( '[data-ra-for]' ).forEach( ( el ) => el.getAttribute( 'data-ra-for' ) === frame.id && el.matches( '[data-ra-counted]' ) && hooks.push( el ) );
		}
		hooks.forEach( ( el ) => {
			const key = el.getAttribute( 'data-ra-filter' );
			if ( key ) {
				out[ key ] = ( out[ key ] || [] ).concat( el.matches( 'select' ) ? [ el ] : Array.from( el.querySelectorAll( 'input[type="radio"], input[type="checkbox"]' ) ) );
			}
		} );
		return out;
	}

	// Each choice of a filter said with its count (tally: value => rows; a value it lacks has none). A text is written
	// only when it changes: the searchable select draws its list again on each.
	function paint( controls, tally ) {
		controls.forEach( ( el ) => {
			if ( el.matches( 'select' ) ) {
				Array.from( el.options ).forEach( ( o ) => {
					if ( '' === o.value ) {
						return; // "any" counts nothing
					}
					const label = o.getAttribute( 'data-ra-label' ) || o.textContent.trim();
					const said = label + ' ' + text( tally[ o.value ] || 0 );
					o.setAttribute( 'data-ra-label', label );
					o.setAttribute( 'data-ra-count', String( tally[ o.value ] || 0 ) );
					if ( o.textContent !== said ) {
						o.textContent = said;
					}
				} );
				return;
			}
			const span = el.closest( 'label' ) && el.closest( 'label' ).querySelector( 'span' );
			if ( ! span || '' === el.value ) {
				return;
			}
			let tag = span.querySelector( '.rooster-admin-count' );
			if ( ! tag ) {
				tag = doc.createElement( 'span' );
				tag.className = 'rooster-admin-count';
				span.insertBefore( tag, span.querySelector( '.rooster-admin-check__desc' ) );
			}
			if ( tag.textContent !== text( tally[ el.value ] || 0 ) ) {
				tag.setAttribute( 'data-ra-count', String( tally[ el.value ] || 0 ) );
				tag.textContent = text( tally[ el.value ] || 0 );
			}
		} );
	}

	/**
	 * A local table's counts after a view (or at load, from the glue's state): each counted filter's values over the
	 * rows that answer the search and the other filters. A remote table's wait for its choices.
	 *
	 * @param {Element} frame The table.
	 * @param {Object}  state The view's state ({typed, filters}); null: the glue's.
	 */
	function view( frame, state ) {
		const engine = root.roosterAdminTable || root.roosterTable;
		const conf = frame && frame.matches && frame.matches( '[data-ra-local]' ) ? json( frame, 'data-ra-local' ) : null;
		const keys = conf && ! conf.remote ? counted( frame ) : {};
		if ( ! Object.keys( keys ).length || ! engine || ! engine.found ) {
			return;
		}
		const now = state || ( engine.local && engine.local( frame ) ? engine.local( frame ).state() : null );
		const rows = frame.querySelector( 'template[data-ra-rows]' ) || frame.querySelector( 'tbody' ); // a form grid's rows are its tbody
		if ( ! now || ! rows ) {
			return;
		}
		Object.keys( keys ).forEach( ( key ) => {
			const others = Object.assign( {}, now.filters );
			delete others[ key ];
			const tally = {};
			engine.found( rows, others, now.typed || '', !! conf.words, conf.filters || {} ).forEach( ( row ) => {
				const values = row.values ? row.values[ key ] : undefined;
				( Array.isArray( values ) ? values : undefined !== values && null !== values ? [ values ] : [] ).forEach( ( v ) => ( tally[ String( v ) ] = ( tally[ String( v ) ] || 0 ) + 1 ) );
			} );
			paint( keys[ key ], tally );
		} );
	}

	/**
	 * A remote table's counts from its route's choices: a list whose pairs carry a third item ([value, label, rows]).
	 *
	 * @param {Element} frame The table.
	 * @param {Object}  lists key => [[value, label, rows], …].
	 */
	function lists( frame, lists ) {
		const keys = frame && frame.querySelectorAll ? counted( frame ) : {};
		Object.keys( keys ).forEach( ( key ) => {
			const list = lists && lists[ key ];
			if ( ! Array.isArray( list ) || ! list.some( ( pair ) => undefined !== pair[ 2 ] ) ) {
				return;
			}
			const tally = {};
			list.forEach( ( pair ) => ( tally[ String( pair[ 0 ] ) ] = Math.max( 0, parseInt( pair[ 2 ], 10 ) || 0 ) ) );
			paint( keys[ key ], tally );
		} );
	}

	return { view, lists, paint, text };
} );
