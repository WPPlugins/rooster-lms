/**
 * Pure helpers of the upcoming events showcase (LS2-D19): the editor's ID lists, the time in the visitor's own zone
 * and the month calendar's arrow keys. No DOM here, so Jest tests them directly.
 */

/**
 * Positive IDs of a comma or space separated list, in order, without duplicates (at most 50).
 *
 * @param {string|undefined} value Raw value.
 * @return {number[]} IDs.
 */
export function parseIds( value ) {
	const out = [];
	String( value || '' )
		.split( /[\s,]+/ )
		.forEach( ( part ) => {
			const id = /^\d+$/.test( part ) ? parseInt( part, 10 ) : 0;
			if ( id > 0 && ! out.includes( id ) && out.length < 50 ) {
				out.push( id );
			}
		} );
	return out;
}

/**
 * The attribute form of an ID list ("3,1,7").
 *
 * @param {string|undefined} value Raw value.
 * @return {string} Normalised list.
 */
export function normaliseIds( value ) {
	return parseIds( value ).join( ',' );
}

/**
 * The visitor's IANA zone ('' when the browser does not say).
 *
 * @param {Object} [intl] Intl (tests pass a stub).
 * @return {string} Zone.
 */
export function viewerZone( intl = window.Intl ) {
	try {
		return intl.DateTimeFormat().resolvedOptions().timeZone || '';
	} catch ( e ) {
		return '';
	}
}

/**
 * The city of an IANA zone ("Europe/Athens" → "Athens").
 *
 * @param {string} zone Zone.
 * @return {string} City.
 */
export function city( zone ) {
	const parts = String( zone || '' ).split( '/' );
	return parts[ parts.length - 1 ].replace( /_/g, ' ' );
}

/**
 * Formats an instant in a zone: the day and time ("Thu, 5 Nov, 17:00"), or the time only ("17:00").
 *
 * @param {Date}    date   Instant.
 * @param {string}  zone   IANA zone.
 * @param {string}  locale BCP 47 locale ('' = the browser's).
 * @param {boolean} short  Time only.
 * @return {string} Text ('' when the zone is unknown to the browser).
 */
export function format( date, zone, locale, short ) {
	const options = short
		? { hour: '2-digit', minute: '2-digit', timeZone: zone }
		: {
				weekday: 'short',
				day: 'numeric',
				month: 'short',
				hour: '2-digit',
				minute: '2-digit',
				timeZone: zone,
		  };
	try {
		return new Intl.DateTimeFormat( locale || undefined, options ).format(
			date
		);
	} catch ( e ) {
		return '';
	}
}

/**
 * What a server-rendered time becomes for the visitor: { text, note } or null to keep the server's text (the session's
 * zone said explicitly). The text is the instant in the visitor's zone; the note says it is their time and, when the
 * session's zone shows another wall time, that time with the session's city ("18:00 in Athens").
 *
 * @param {string}  iso         UTC instant (datetime attribute).
 * @param {string}  sessionZone The session's IANA zone.
 * @param {string}  visitorZone The visitor's IANA zone ('' = unknown).
 * @param {Object}  labels      { yours: 'Your time', at: '%1$s in %2$s' }.
 * @param {string}  locale      Locale.
 * @param {boolean} short       Time only (the calendar).
 * @return {{text: string, note: string}|null} The rewrite.
 */
export function localTime(
	iso,
	sessionZone,
	visitorZone,
	labels,
	locale,
	short
) {
	const date = new Date( iso );
	if ( Number.isNaN( date.getTime() ) || ! visitorZone ) {
		return null;
	}
	const text = format( date, visitorZone, locale, short );
	if ( ! text ) {
		return null;
	}
	// The same wall time in both zones (e.g. Athens and Bucharest): the server's text is right for the visitor too.
	if (
		visitorZone === sessionZone ||
		format( date, sessionZone, locale, short ) === text
	) {
		return null;
	}
	const there = format( date, sessionZone, locale, true );
	const at = ( labels.at || '%1$s in %2$s' )
		.replace( '%1$s', there )
		.replace( '%2$s', city( sessionZone ) );
	return {
		text,
		note: short ? at : ( labels.yours || 'Your time' ) + ' · ' + at,
	};
}

/**
 * A timetable cell's time in the visitor's zone (Prospectus's timetable, 20 Nov 2026): the day ("Thu, 19 Nov") or the
 * time from start to end ("18:00 to 19:00", the words from the block's range label). Null keeps the server's text: an
 * unknown zone, or the same wall time in the session's zone.
 *
 * @param {string} iso         UTC start (datetime attribute).
 * @param {string} endIso      UTC end (data-end; the range only).
 * @param {string} sessionZone The session's IANA zone.
 * @param {string} visitorZone The visitor's IANA zone ('' = unknown).
 * @param {string} kind        'day' or 'range'.
 * @param {string} locale      Locale.
 * @param {string} range       The range's words ('%1$s to %2$s').
 * @return {{text: string, there: string}|null} The visitor's text and the session's own.
 */
export function cellTime(
	iso,
	endIso,
	sessionZone,
	visitorZone,
	kind,
	locale,
	range
) {
	const start = new Date( iso );
	const end = new Date( endIso || iso );
	if (
		Number.isNaN( start.getTime() ) ||
		Number.isNaN( end.getTime() ) ||
		! visitorZone
	) {
		return null;
	}
	const words = range || '%1$s to %2$s';
	const write = ( zone ) => {
		try {
			if ( 'day' === kind ) {
				return new Intl.DateTimeFormat( locale || undefined, {
					weekday: 'short',
					day: 'numeric',
					month: 'short',
					timeZone: zone,
				} ).format( start );
			}
			// The row's line of facts: the day's name alone («Tuesday»).
			if ( 'weekday' === kind ) {
				return new Intl.DateTimeFormat( locale || undefined, {
					weekday: 'long',
					timeZone: zone,
				} ).format( start );
			}
			const time = new Intl.DateTimeFormat( locale || undefined, {
				hour: 'numeric',
				minute: '2-digit',
				timeZone: zone,
			} );
			return words
				.replace( '%1$s', time.format( start ) )
				.replace( '%2$s', time.format( end ) );
		} catch ( e ) {
			return '';
		}
	};
	const text = write( visitorZone );
	if ( ! text || visitorZone === sessionZone ) {
		return null;
	}
	const there = write( sessionZone );
	return there === text ? null : { text, there };
}

/**
 * The calendar's arrow keys: the next day cell's index, or -1 to stay.
 *
 * @param {number} index   Current cell (0-based, among the day cells).
 * @param {string} key     KeyboardEvent.key.
 * @param {number} total   Day cells.
 * @param {number} columns Days a week (7).
 * @return {number} Next index or -1.
 */
export function moveIndex( index, key, total, columns = 7 ) {
	const steps = {
		ArrowLeft: -1,
		ArrowRight: 1,
		ArrowUp: -columns,
		ArrowDown: columns,
	};
	if ( key === 'Home' ) {
		return 0;
	}
	if ( key === 'End' ) {
		return total - 1;
	}
	if ( ! ( key in steps ) ) {
		return -1;
	}
	const next = index + steps[ key ];
	return next >= 0 && next < total ? next : -1;
}

/** The calendar layout's views (Track H, K7): the author picks which are offered; the list is always offered. */
export const CALENDAR_VIEWS = [ 'month', 'week', 'day', 'list' ];

/**
 * The views after a checkbox change: in the canonical order, unknown keys dropped, the list always kept.
 *
 * @param {string[]} views   Current views.
 * @param {string}   view    The view toggled.
 * @param {boolean}  checked Whether it is now offered.
 * @return {string[]} Views.
 */
export function toggleView( views, view, checked ) {
	const set = new Set( Array.isArray( views ) ? views : [] );
	if ( checked ) {
		set.add( view );
	} else {
		set.delete( view );
	}
	set.add( 'list' );
	return CALENDAR_VIEWS.filter( ( v ) => set.has( v ) );
}

/**
 * The default view kept valid: the chosen one when offered, else the first offered.
 *
 * @param {string}   view  Chosen default.
 * @param {string[]} views Offered views.
 * @return {string} View.
 */
export function defaultView( view, views ) {
	return views.includes( view ) ? view : views[ 0 ] || 'list';
}

/**
 * Whether a card matches the chosen filters (2 Nov 2026, the cards that filter in the browser): every filter with a
 * value names one of the card's values (a card's category list holds its categories' and their ancestors' terms, its
 * trainer list the course's staff); a filter without a value matches every card.
 *
 * @param {Object<string, string>}        chosen Filter key => value ('' = any).
 * @param {Object<string, Array<string>>} card   Filter key => the card's values.
 * @return {boolean} Whether the card shows.
 */
export function matches( chosen, card ) {
	return Object.keys( chosen ).every(
		( key ) =>
			'' === chosen[ key ] ||
			( card[ key ] || [] ).includes( String( chosen[ key ] ) )
	);
}

/**
 * The count's words: the one form for 1, the other with the number.
 *
 * @param {number} n    How many.
 * @param {string} one  "1 live lesson".
 * @param {string} many "%d live lessons".
 * @return {string} Words.
 */
export function countWords( n, one, many ) {
	return 1 === n ? one : String( many ).replace( '%d', String( n ) );
}
