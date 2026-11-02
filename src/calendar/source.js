/**
 * The event source (design/CALENDAR-CONTRACT.md §6.4): the route GET /rooster-lms/v1/live/calendar, memoised per
 * range, stale requests aborted, the initial range seeded from the server's module data so the first paint never
 * waits on REST. Plain fetch (a script module cannot depend on the classic wp-api-fetch script).
 *
 * H2: the memo is keyed by DAYS (a range's start and end day), so a neighbouring range prefetched while idle answers
 * the calendar's own later request for the same days whatever offset the library writes; the `failed`, `truncated`
 * and `horizon` notices reach the live region through onNotice( key ).
 */
import { eventId, rangeKey } from './contract';
import { eventColours } from './colours';

/** Dates are materialised this far ahead (SessionService: 18 months); a range beyond it is empty by design. */
export const HORIZON_MONTHS = 18;

/**
 * A payload event as FullCalendar's EventInput: id 'o<occurrence>', the title, UTC instants, the surface's url, the
 * colours of the rule (FullCalendar 7's `color` / `contrastColor`, plus the three of colours.eventColours()), and the whole payload event as extendedProps (the content renderer and the dialog read it).
 *
 * @param {Object} event      Payload event (EVENT_KEYS).
 * @param {Object} palette    Module data palette.
 * @param {string} by         Colour rule.
 * @param {string} background Page background.
 * @return {Object} EventInput.
 */
export function toEventInput( event, palette, by, background ) {
	const colours = eventColours( event, palette, by, background );
	const input = {
		id: eventId( event ),
		title: String( event.title || '' ),
		start: event.start,
		end: event.end,
		allDay: !! event.allDay,
		// FullCalendar 7's event UI: `color` (fill and edge) and `contrastColor` (text); `className`. The edge colour
		// of the page's background (colours.edgeOn) is applied in mount()'s eventDidMount.
		color: colours.backgroundColor,
		contrastColor: colours.textColor,
		className: event.cancelled ? 'is-cancelled' : '',
		classNames: event.cancelled ? [ 'is-cancelled' ] : [], // The contract's shape (FullCalendar 6 and the tests).
		extendedProps: event,
		...colours,
	};
	if ( event.url ) {
		input.url = event.url;
	}
	return input;
}

/**
 * The route URL of a range.
 *
 * @param {Object} config Config.
 * @param {Object} data   Module data (rest.url, lang).
 * @param {string} start  ISO start.
 * @param {string} end    ISO end.
 * @return {string} URL.
 */
export function rangeUrl( config, data, start, end ) {
	const params = new URLSearchParams();
	params.set( 'start', start );
	params.set( 'end', end );
	params.set( 'scope', config.scope );
	if ( config.org > 0 ) {
		params.set( 'org', String( config.org ) );
	}
	Object.keys( config.filters || {} ).forEach( ( key ) => {
		const value = config.filters[ key ];
		if ( Array.isArray( value ) ) {
			if ( value.length ) {
				params.set( key, value.join( ',' ) );
			}
		} else if ( 'boolean' === typeof value ) {
			if ( value ) {
				params.set( key, '1' );
			}
		} else if (
			null !== value &&
			undefined !== value &&
			'' !== String( value ) &&
			'0' !== String( value )
		) {
			params.set( key, String( value ) );
		}
	} );
	if ( data.lang ) {
		params.set( 'lang', data.lang );
	}
	const base = String( ( data.rest && data.rest.url ) || '' );
	return base + ( base.includes( '?' ) ? '&' : '?' ) + params.toString();
}

/**
 * The memo key of a range: its start and end DAYS (the first ten characters of the ISO strings).
 *
 * @param {string} start ISO start.
 * @param {string} end   ISO end.
 * @return {string} Key.
 */
export function memoKey( start, end ) {
	return rangeKey(
		String( start ).slice( 0, 10 ),
		String( end ).slice( 0, 10 )
	);
}

/**
 * The memo entry whose days cover a range (the range itself, or a wider one already loaded: a week inside the month
 * grid shown before), with its events cut to the range; null when none covers it.
 *
 * @param {Map}    memo  The memo (keys `start|end` days).
 * @param {string} start ISO start.
 * @param {string} end   ISO end.
 * @return {{events: Object[], truncated: boolean}|null} Entry.
 */
export function covering( memo, start, end ) {
	const exact = memo.get( memoKey( start, end ) );
	if ( exact ) {
		return exact;
	}
	const from = String( start ).slice( 0, 10 );
	const to = String( end ).slice( 0, 10 );
	for ( const [ key, entry ] of memo ) {
		const [ s, e ] = key.split( '|' );
		if ( s <= from && to <= e ) {
			const a = new Date( start ).getTime();
			const b = new Date( end ).getTime();
			const events =
				Number.isNaN( a ) || Number.isNaN( b )
					? entry.events
					: entry.events.filter(
							( ev ) =>
								new Date( ev.end ).getTime() > a &&
								new Date( ev.start ).getTime() < b
					  );
			return { events, truncated: entry.truncated };
		}
	}
	return null;
}

/**
 * Whether a range starts beyond the materialised horizon (18 months after now).
 *
 * @param {string} start ISO start of the range.
 * @param {string} now   ISO now (module data).
 * @return {boolean} Beyond.
 */
export function beyondHorizon( start, now ) {
	const from = new Date( String( now || '' ) );
	const at = new Date( String( start || '' ) );
	if ( Number.isNaN( from.getTime() ) || Number.isNaN( at.getTime() ) ) {
		return false;
	}
	const horizon = new Date( from.getTime() );
	horizon.setUTCMonth( horizon.getUTCMonth() + HORIZON_MONTHS );
	return at.getTime() >= horizon.getTime();
}

/**
 * The source: FullCalendar calls events( info ) with the visible range; the same range is answered from the memo,
 * a newer request aborts the older one still in flight; prefetch( ranges ) warms the memo without aborting anything.
 *
 * @param {Object} config    Config.
 * @param {Object} data      Module data.
 * @param {Object} [options] { fetch: window.fetch, background: '#ffffff', onTruncated( truncated ), onError( e ),
 *                           onNotice( 'failed' | 'truncated' | 'horizon' | '' ) }.
 * @return {{events: Function, prefetch: Function, memo: Map, destroy: Function}} Source.
 */
export function createSource( config, data, options = {} ) {
	const doFetch = options.fetch || ( ( ...args ) => window.fetch( ...args ) );
	const background = options.background || '#ffffff';
	const memo = new Map();
	const pending = new Map();
	let controller = null;
	const notice = ( key ) => {
		if ( options.onNotice ) {
			options.onNotice( key );
		}
	};
	const toInputs = ( events ) =>
		( events || [] ).map( ( e ) =>
			toEventInput( e, data.palette || {}, config.colourBy, background )
		);
	if ( config.range && config.range.start && config.range.end ) {
		memo.set( memoKey( config.range.start, config.range.end ), {
			events: config.events || [],
			truncated: !! config.truncated,
		} );
	}
	const headers = { Accept: 'application/json' };
	if ( data.rest && data.rest.nonce && 'public' !== config.scope ) {
		headers[ 'X-WP-Nonce' ] = data.rest.nonce;
	}
	/**
	 * One request for a range; the body is memoised.
	 *
	 * @param {string}           start  ISO start.
	 * @param {string}           end    ISO end.
	 * @param {AbortSignal|null} signal Abort signal.
	 * @return {Promise<{events: Object[], truncated: boolean}>} The memo entry.
	 */
	const request = ( start, end, signal ) =>
		doFetch( rangeUrl( config, data, start, end ), {
			credentials: 'same-origin',
			headers,
			signal: signal || undefined,
		} )
			.then( ( response ) => {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				return response.json();
			} )
			.then( ( body ) => {
				const entry = {
					events: Array.isArray( body.events ) ? body.events : [],
					truncated: !! body.truncated,
				};
				memo.set( memoKey( start, end ), entry );
				return entry;
			} );
	const settle = ( entry, start ) => {
		if ( options.onTruncated ) {
			options.onTruncated( entry.truncated );
		}
		if ( entry.truncated ) {
			notice( 'truncated' );
		} else if (
			beyondHorizon( start, data.now ) &&
			! entry.events.length
		) {
			notice( 'horizon' );
		} else {
			notice( '' );
		}
		return toInputs( entry.events );
	};
	return {
		memo,
		events( info ) {
			const key = memoKey( info.startStr, info.endStr );
			const known = covering( memo, info.startStr, info.endStr );
			if ( known ) {
				return Promise.resolve( settle( known, info.startStr ) );
			}
			if ( pending.has( key ) ) {
				return pending
					.get( key )
					.then( ( entry ) => settle( entry, info.startStr ) );
			}
			if ( controller ) {
				controller.abort();
			}
			controller =
				'undefined' !== typeof AbortController
					? new AbortController()
					: null;
			return request(
				info.startStr,
				info.endStr,
				controller ? controller.signal : null
			)
				.then( ( entry ) => settle( entry, info.startStr ) )
				.catch( ( error ) => {
					if ( error && 'AbortError' === error.name ) {
						return [];
					}
					if ( options.onError ) {
						options.onError( error );
					}
					notice( 'failed' );
					return [];
				} );
		},
		/**
		 * Warms the memo with ranges not loaded yet (the neighbours of the one shown), quietly: no abort, no notice.
		 *
		 * @param {Array<{start: string, end: string}>} ranges ISO ranges.
		 * @return {Promise<void>} Done.
		 */
		prefetch( ranges ) {
			const jobs = ( ranges || [] )
				.filter( ( r ) => r && r.start && r.end )
				.filter(
					( r ) =>
						! covering( memo, r.start, r.end ) &&
						! pending.has( memoKey( r.start, r.end ) )
				)
				.map( ( r ) => {
					const key = memoKey( r.start, r.end );
					const job = request( r.start, r.end, null )
						.catch( () => ( {
							events: [],
							truncated: false,
							failed: true,
						} ) )
						.then( ( entry ) => {
							pending.delete( key );
							if ( entry.failed ) {
								memo.delete( key );
							}
							return entry;
						} );
					pending.set( key, job );
					return job;
				} );
			return Promise.all( jobs ).then( () => undefined );
		},
		destroy() {
			if ( controller ) {
				controller.abort();
			}
			memo.clear();
			pending.clear();
		},
	};
}
