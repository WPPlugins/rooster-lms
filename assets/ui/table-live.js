/**
 * Rooster LMS data table, live refresh (A2-PLAN 4.3, router mode and live hosts): a filter, chip, sort, page or
 * page-size change and the type-ahead search refresh the parts of the host ([data-rl-live]) in place: the controls
 * stay, with their focus and caret; the Interactivity router (table-router.js) renders parts that carry directives.
 * A host with a light refresh (data-rl-rest, TR-PLAN) asks R64L (`POST rooster-lms/v1/tables/{id}/live`, JSON with
 * the REST nonce; the search term only in the body) for its markup without the theme, with the page's count token
 * (data-rl-token), so a page turn or a sort reads only the rows; when that route is not available (an error, an
 * expired nonce, another organisation's options) the page is fetched again (GET; POST with the search when it
 * travels by POST, so a name never reaches an address), as for hosts without one. The latest request wins (the
 * others are aborted; a typed search instead waits for the one in flight and goes with the latest term when it
 * settles, Track B P3: the server cannot stop an aborted request); the parts keep their height while loading; the
 * address is replaced (never another tab, never the search). Needs table.js (window.roosterLmsTable).
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	root.roosterLmsTableLive = api;
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const FRAME = '.rooster-lms-table-frame';
	// The footer's summary line: ours, or on a chrome screen the admin chrome kit's footer's first piece.
	const SUMMARY = '.rooster-lms-table__summary, [data-rl-table-summary]';
	const FOCUSABLE = 'a[href], button, input, select, textarea, [tabindex]';
	const controllers = new WeakMap();
	const queued = new WeakMap();
	let sequence = 0;
	const core = () => root.roosterLmsTable;
	const stateOf = ( el ) => core().stateOf( el );
	const initFrame = ( el ) => core().initFrame( el );
	const showError = ( el ) => core().showError( el );
	const partsOf = ( el ) => core().partsOf( el );
	const framesOf = ( el ) => core().framesOf( el );
	const lock = ( els ) => core().lock( els );
	const settle = ( els ) => core().settle( els );
	const setBusy = ( el, on ) => core().setBusy( el, on );

	// SB-AR: the headers of the portal's apparent root (data-rl-ar on the portal), so its REST answers hide what lies
	// above it; {} elsewhere.
	function apparentRoot( host ) {
		const portal = host.closest ? host.closest( '[data-rl-ar]' ) : null;
		const token = portal ? portal.getAttribute( 'data-rl-ar' ) : '';
		return token ? { 'X-Rooster-Apparent-Root': token } : {};
	}

	// The hosts of the same kind and key as a host in a document (frames by table ID, blocks by host key).
	function hostsLike( scope, host ) {
		const isFrame = host.matches( FRAME );
		const attr = isFrame ? 'data-rl-table' : 'data-rl-live-host';
		const key = host.getAttribute( attr );
		return Array.from(
			scope.querySelectorAll(
				( isFrame ? FRAME : '[data-rl-live-host]' ) + '[' + attr + ']'
			)
		).filter( ( el ) => el.getAttribute( attr ) === key );
	}

	// The same host in a fetched document (in document order), or the first one of a fragment (R64L answers one).
	function counterpart( doc, host, fragment ) {
		const index = fragment
			? 0
			: hostsLike( root.document, host ).indexOf( host );
		return hostsLike( doc, host )[ Math.max( 0, index ) ] || null;
	}

	// The light refresh configuration of a host (data-rl-rest: url, nonce, lang, context, attrs), or null.
	function restOf( host ) {
		if ( ! host || host.hasAttribute( 'data-rl-rest-off' ) ) {
			return null;
		}
		try {
			const conf = JSON.parse(
				host.getAttribute( 'data-rl-rest' ) || 'null'
			);
			return conf && typeof conf.url === 'string' && conf.url
				? conf
				: null;
		} catch ( e ) {
			return null;
		}
	}

	// The names of the table arguments that a new filter or search resets (page, cursor) and that never go into an
	// address (the search).
	function argNames( host ) {
		const out = { reset: [], search: [] };
		framesOf( host ).forEach( ( frame ) => {
			const args = stateOf( frame ).args || {};
			[ args.page, args.after ].forEach(
				( n ) => n && out.reset.push( n )
			);
			if ( args.search ) {
				out.search.push( args.search );
			}
		} );
		if ( ! host.matches( FRAME ) ) {
			out.reset.push( 'rl_page' );
			out.search.push( 'rl_search' );
		}
		return out;
	}

	// The current address without the page, cursor and search: where a new search starts.
	function searchBase( host ) {
		const url = new URL( root.location.href );
		const names = argNames( host );
		names.reset
			.concat( names.search )
			.forEach( ( n ) => url.searchParams.delete( n ) );
		url.hash = '';
		return url.toString();
	}

	// The POST body of a search that travels by POST (nonce and term; never in a URL), or null.
	function postBody( host, opts ) {
		const input = host.querySelector( '[data-rl-search="post"]' );
		if ( ! input || ! input.form || input.value.trim() === '' ) {
			return null;
		}
		const data = new root.FormData( input.form );
		if ( opts.submitter && opts.submitter.name ) {
			data.append( opts.submitter.name, opts.submitter.value );
		}
		return data;
	}

	// Whether a part's markup carries Interactivity directives besides its namespace and region (they must be
	// hydrated: the router renders such parts).
	function hasDirectives( el ) {
		return /\sdata-wp-(?!interactive|router-region|context)[a-z]/.test(
			el.outerHTML
		);
	}

	// The current page with the host's parts replaced by fresh ones: what the Interactivity router needs to render a
	// fragment of R64L (it takes a whole document: its styles, its server data, every router region).
	function pageWith( host, fresh ) {
		const clone = root.document.documentElement.cloneNode( true );
		const twin = hostsLike( clone, host )[
			Math.max( 0, hostsLike( root.document, host ).indexOf( host ) )
		];
		if ( twin ) {
			const parts = partsOf( twin );
			Object.keys( parts ).forEach( ( key ) => {
				if ( fresh[ key ] ) {
					parts[ key ].replaceWith( fresh[ key ].cloneNode( true ) );
				}
			} );
		}
		return '<!DOCTYPE html>' + clone.outerHTML;
	}

	// Renders the router regions among the parts through the Interactivity router (table-router.js) when one of them
	// needs hydration. Resolves true when every region now carries the new stamp (the other parts are swapped here).
	// html: the fetched page, or a function that builds one (R64L fragments).
	function viaRouter( host, url, html, fresh ) {
		const keys = Object.keys( fresh ).filter( ( k ) =>
			fresh[ k ].hasAttribute( 'data-wp-router-region' )
		);
		if ( ! keys.some( ( k ) => hasDirectives( fresh[ k ] ) ) ) {
			return Promise.resolve( false );
		}
		const detail = {
			url,
			html: typeof html === 'function' ? html() : html,
			frame: host,
			replace: true,
			promise: null,
		};
		const event = new root.CustomEvent( 'rooster-lms-table:navigate', {
			bubbles: true,
			cancelable: true,
			detail,
		} );
		if ( host.dispatchEvent( event ) || ! detail.promise ) {
			return Promise.resolve( false );
		}
		return Promise.resolve( detail.promise )
			.then( () => {
				const now = partsOf( host );
				return keys.every(
					( k ) =>
						now[ k ] &&
						now[ k ].getAttribute( 'data-rl-stamp' ) ===
							fresh[ k ].getAttribute( 'data-rl-stamp' )
				);
			} )
			.catch( () => false );
	}

	// The position of the focused element among the focusable elements of a part (restored after the swap).
	function focusIndex( part ) {
		const active = root.document.activeElement;
		if ( ! active || ! part.contains( active ) ) {
			return -1;
		}
		return Array.prototype.indexOf.call(
			part.querySelectorAll( FOCUSABLE ),
			active
		);
	}

	// Brings the controls the refresh did not swap in step with the new page: hidden arguments, the options and
	// choice of each select (its combobox follows through select.js), the Clear button. Search fields and the
	// focused control are left as the visitor has them.
	function syncForms( host, fresh ) {
		const forms = ( scope ) =>
			Array.from(
				scope.querySelectorAll(
					'form[data-rl-toolbar], form[data-rl-live-form]'
				)
			);
		const mine = forms( host );
		const theirs = forms( fresh );
		mine.forEach( ( form, i ) => {
			const other = theirs[ i ];
			if ( ! other ) {
				return;
			}
			form.querySelectorAll( 'input[type="hidden"]' ).forEach( ( el ) =>
				el.remove()
			);
			other
				.querySelectorAll( 'input[type="hidden"]' )
				.forEach( ( el ) =>
					form.insertBefore(
						root.document.importNode( el, true ),
						form.firstChild
					)
				);
			// form.elements: also the page size of the footer (owned through its form attribute).
			Array.from( form.elements || [] ).forEach( ( select ) => {
				if ( select.tagName !== 'SELECT' || ! select.name ) {
					return;
				}
				const twin = Array.from( other.elements || [] ).find(
					( el ) => el.tagName === 'SELECT' && el.name === select.name
				);
				if ( ! twin ) {
					return;
				}
				if ( twin.hasAttribute( 'data-rl-value' ) ) {
					// A light refresh sends only the choice of a select whose options load once with the page (a
					// multiple select: its values, comma-separated; none chosen = "any").
					const want = twin.getAttribute( 'data-rl-value' );
					const wanted = select.multiple
						? want.split( ',' ).filter( ( v ) => v !== '' )
						: null;
					let at = Array.from( select.options ).findIndex(
						( o ) => o.value === want
					);
					at = at < 0 ? 0 : at;
					Array.from( select.options ).forEach( ( o, n ) => {
						const on = wanted
							? o.value !== '' && wanted.indexOf( o.value ) > -1
							: n === at;
						if (
							o.selected !== on ||
							o.hasAttribute( 'selected' ) !== on
						) {
							o.selected = on;
							o.toggleAttribute( 'selected', on );
						}
					} );
					return;
				}
				const sig = ( s ) =>
					Array.from( s.options )
						.map( ( o ) => o.value + '\u0001' + o.textContent )
						.join( '\u0002' );
				if ( sig( select ) !== sig( twin ) ) {
					select.innerHTML = twin.innerHTML;
				}
				Array.from( select.options ).forEach( ( o, n ) => {
					const on = !! (
						twin.options[ n ] && twin.options[ n ].selected
					);
					if (
						o.selected !== on ||
						o.hasAttribute( 'selected' ) !== on
					) {
						o.selected = on;
						o.toggleAttribute( 'selected', on );
					}
				} );
				// Unselecting an option whose selected attribute was still there may reset a single select to it.
				if ( ! select.multiple && select.value !== twin.value ) {
					select.value = twin.value;
				}
			} );
			form.querySelectorAll( '[data-rl-clear]' ).forEach( ( a, n ) => {
				const twin = other.querySelectorAll( '[data-rl-clear]' )[ n ];
				if ( twin ) {
					[
						'href',
						'hidden',
						'data-rl-off',
						'aria-hidden',
						'tabindex',
					].forEach( ( name ) => {
						if ( twin.hasAttribute( name ) ) {
							a.setAttribute( name, twin.getAttribute( name ) );
						} else {
							a.removeAttribute( name );
						}
					} );
				}
			} );
		} );
	}

	// After a swap: each frame's state and summary (the live region announces it), the controls, the stored column
	// choice and density, the address (replaceState, the search left out), the focus.
	function afterSwap( host, freshHost, opts, focus ) {
		const twins = framesOf( freshHost );
		if ( freshHost.hasAttribute( 'data-rl-token' ) ) {
			host.setAttribute(
				'data-rl-token',
				freshHost.getAttribute( 'data-rl-token' )
			);
		}
		framesOf( host ).forEach( ( frame, n ) => {
			const twin = twins[ n ];
			if ( ! twin ) {
				return;
			}
			frame.setAttribute(
				'data-rl-state',
				twin.getAttribute( 'data-rl-state' ) || '{}'
			);
			const summary = frame.querySelector( SUMMARY );
			const text = twin.querySelector( SUMMARY );
			if ( summary && text && summary.textContent !== text.textContent ) {
				summary.textContent = text.textContent;
			}
			initFrame( frame );
		} );
		syncForms( host, freshHost );
		if ( root.history && root.history.replaceState ) {
			const url = new URL( opts.url, root.location.href );
			argNames( host ).search.forEach( ( n ) =>
				url.searchParams.delete( n )
			);
			root.history.replaceState( root.history.state, '', url.toString() );
		}
		const parts = partsOf( host );
		if ( opts.focus === 'summary' ) {
			const summary = host.querySelector( SUMMARY );
			if ( summary ) {
				summary.focus();
			}
		} else if ( opts.sort ) {
			const link = host.querySelector(
				'[data-rl-sort="' + opts.sort + '"]'
			);
			if ( link ) {
				link.focus();
			}
		} else if ( focus && parts[ focus.key ] ) {
			const target =
				parts[ focus.key ].querySelectorAll( FOCUSABLE )[ focus.index ];
			if ( target ) {
				target.focus();
			}
		}
		root.document.dispatchEvent(
			new root.CustomEvent( 'rooster-lms-table:updated', {
				detail: { host },
			} )
		);
	}

	// Swaps the parts of a host with those of a fetched page (or of an R64L fragment).
	function swap( host, opts, html, seq, fragment ) {
		const doc = new root.DOMParser().parseFromString( html, 'text/html' );
		const freshHost = counterpart( doc, host, fragment );
		if ( ! freshHost ) {
			return Promise.reject( new Error( 'host' ) );
		}
		const fresh = partsOf( freshHost );
		const old = partsOf( host );
		const heights = {};
		let focus = null;
		Object.keys( old ).forEach( ( key ) => {
			heights[ key ] = old[ key ].style.minHeight;
			const index = focusIndex( old[ key ] );
			if ( index > -1 ) {
				focus = { key, index };
			}
		} );
		const page = fragment ? () => pageWith( host, fresh ) : html;
		return viaRouter( host, opts.url, page, fresh ).then( ( routed ) => {
			if ( String( seq ) !== host.getAttribute( 'data-rl-seq' ) ) {
				return;
			}
			const swapped = [];
			Object.keys( old ).forEach( ( key ) => {
				let el = partsOf( host )[ key ];
				const done =
					routed &&
					fresh[ key ] &&
					fresh[ key ].hasAttribute( 'data-wp-router-region' );
				if ( ! done && fresh[ key ] && el ) {
					const next = root.document.importNode( fresh[ key ], true );
					el.replaceWith( next );
					el = next;
				}
				if ( el ) {
					el.style.minHeight = heights[ key ];
					swapped.push( el );
				}
			} );
			afterSwap( host, freshHost, opts, focus );
			settle( swapped );
		} );
	}

	// Refreshes a live host from the page at a URL (GET; POST with the search when one travels by POST): the page is
	// fetched in the background and its parts swapped in place. The latest request wins (the others are aborted).
	function htmlNavigate( host, options ) {
		const opts = { ...options, url: options.url || searchBase( host ) };
		if ( ! root.fetch || ! root.DOMParser ) {
			root.location.assign( opts.url );
			return Promise.resolve();
		}
		const previous = controllers.get( host );
		if ( previous ) {
			previous.abort();
		}
		const controller =
			typeof root.AbortController === 'function'
				? new root.AbortController()
				: null;
		controllers.set( host, controller );
		const seq = ++sequence;
		host.setAttribute( 'data-rl-seq', String( seq ) );
		const current = () =>
			host.getAttribute( 'data-rl-seq' ) === String( seq );
		const body = postBody( host, opts );
		lock( Object.values( partsOf( host ) ) );
		setBusy( host, true );
		const request = {
			method: body ? 'POST' : 'GET',
			credentials: 'same-origin',
			headers: { 'X-Rooster-LMS-Table': '1' },
		};
		if ( body ) {
			request.body = body;
		}
		if ( controller ) {
			request.signal = controller.signal;
		}
		return root
			.fetch( opts.url, request )
			.then( ( res ) =>
				res.ok ? res.text() : Promise.reject( new Error( 'http' ) )
			)
			.then( ( html ) =>
				current() ? swap( host, opts, html, seq ) : undefined
			)
			.catch( ( error ) => {
				if ( ! current() || ( error && error.name === 'AbortError' ) ) {
					return;
				}
				Object.values( partsOf( host ) ).forEach( ( el ) => {
					el.style.minHeight = '';
				} );
				if ( host.querySelector( SUMMARY ) ) {
					showError( host );
				} else {
					root.location.assign( opts.url );
				}
			} )
			.finally( () => {
				if ( current() ) {
					setBusy( host, false );
				}
				done( host, controller );
			} );
	}

	// A request settled: the search that waited for it (one in flight; the latest term) goes next.
	function done( host, controller ) {
		if ( controllers.get( host ) !== controller ) {
			return;
		}
		controllers.delete( host );
		const later = queued.get( host );
		if ( later ) {
			queued.delete( host );
			navigate( host, later );
		}
	}

	// The body of an R64L request: the page's address with the new view arguments, the search term (body only) and
	// the search pager's page, the count token, the frame's number, the context and the host's attributes.
	function restBody( host, conf, opts ) {
		const input = host.querySelector( '[data-rl-search="post"]' );
		const term = input ? input.value.trim() : '';
		const frame = framesOf( host )[ 0 ];
		const number =
			frame && /^rooster-lms-table-(\d+)$/.exec( frame.id || '' );
		const body = {
			url: new URL( opts.url, root.location.href ).toString(),
			context: conf.context || {},
			attrs: conf.attrs || {},
			token: host.getAttribute( 'data-rl-token' ) || '',
			frame: number ? parseInt( number[ 1 ], 10 ) : 0,
		};
		if ( conf.lang ) {
			body.lang = conf.lang;
		}
		if ( term ) {
			body.search = term;
			if ( opts.submitter && opts.submitter.name === 'rl_page' ) {
				body.search_page = parseInt( opts.submitter.value, 10 ) || 0;
			}
		}
		return body;
	}

	// Refreshes a host through R64L: the host's markup without the theme, its parts swapped in place. Falls back to
	// the page fetch (htmlNavigate) when the route answers with an error (and then for the rest of the visit), asks
	// for a reload (other filter options) or cannot be reached.
	function restNavigate( host, conf, options ) {
		const opts = { ...options, url: options.url || searchBase( host ) };
		const previous = controllers.get( host );
		if ( previous ) {
			previous.abort();
		}
		const controller =
			typeof root.AbortController === 'function'
				? new root.AbortController()
				: null;
		controllers.set( host, controller );
		const seq = ++sequence;
		host.setAttribute( 'data-rl-seq', String( seq ) );
		const current = () =>
			host.getAttribute( 'data-rl-seq' ) === String( seq );
		lock( Object.values( partsOf( host ) ) );
		setBusy( host, true );
		const request = {
			method: 'POST',
			credentials: 'same-origin',
			headers: Object.assign(
				{
					'Content-Type': 'application/json',
					Accept: 'application/json',
					'X-WP-Nonce': conf.nonce || '',
				},
				apparentRoot( host )
			),
			body: JSON.stringify( restBody( host, conf, opts ) ),
		};
		if ( controller ) {
			request.signal = controller.signal;
		}
		const fallback = () => htmlNavigate( host, options );
		return root
			.fetch( conf.url, request )
			.then( ( res ) => {
				if ( ! res.ok ) {
					host.setAttribute( 'data-rl-rest-off', '1' );
					return Promise.reject( new Error( 'http' ) );
				}
				return res.json();
			} )
			.then( ( data ) => {
				if ( ! current() ) {
					return undefined;
				}
				if (
					! data ||
					data.reload ||
					typeof data.html !== 'string' ||
					data.html === ''
				) {
					return fallback();
				}
				return swap( host, opts, data.html, seq, true ).catch( () =>
					current() ? fallback() : undefined
				);
			} )
			.catch( ( error ) => {
				if ( ! current() || ( error && error.name === 'AbortError' ) ) {
					return undefined;
				}
				return fallback();
			} )
			.finally( () => {
				if ( current() ) {
					setBusy( host, false );
				}
				done( host, controller );
			} );
	}

	// Refreshes a live host: through R64L when it has a light refresh, else by fetching the page. options.search: a
	// typed search waits while a request is in flight (the latest term goes when it settles); any other navigation
	// drops a waiting search.
	function navigate( host, options ) {
		if ( options.search && controllers.has( host ) ) {
			queued.set( host, options );
			return Promise.resolve();
		}
		if ( ! options.search ) {
			queued.delete( host );
		}
		const conf = restOf( host );
		if ( conf && root.fetch && root.DOMParser ) {
			return restNavigate( host, conf, options );
		}
		return htmlNavigate( host, options );
	}

	// Parts of a host built in the page (the local table's rows, table-search.js) rendered through the router, so their
	// directives are hydrated as a fetched page's are. Resolves true when the router took them, false to swap them by hand.
	function route( host, url, fresh ) {
		return viaRouter( host, url, () => pageWith( host, fresh ), fresh );
	}

	return { navigate, counterpart, searchBase, restBody, route };
} );
