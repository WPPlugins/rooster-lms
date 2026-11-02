/**
 * Pure helpers of the Assessments tab (M4C-PLAN 10): the override form ⇄ the policy's REST shape (null = inherit),
 * organisation-time dates ⇄ UTC (the window's dates are entered in the organisation's time zone, P7; DST-safe through
 * Intl), and the texts of a save's warnings. No DOM: unit-tested with jest (assessments-helpers.test.js).
 */

/**
 * The organisation fields of a policy the tab edits (PolicyValues::ORG_FIELDS).
 */
export const ORG_FIELDS = [
	'allow_back',
	'timed',
	'time_factor',
	'disclosure',
	'review',
	'max_attempts',
	'retake_after_pass',
	'window',
	'sealed_progress',
];

/**
 * The offset of a time zone from UTC at an instant, in minutes (positive east of UTC).
 *
 * @param {number} instant Milliseconds since the epoch (UTC).
 * @param {string} zone    IANA zone.
 * @return {number} Minutes.
 */
export function zoneOffset( instant, zone ) {
	const parts = {};
	const format = new Intl.DateTimeFormat( 'en-US', {
		timeZone: zone || 'UTC',
		hourCycle: 'h23',
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
		hour: '2-digit',
		minute: '2-digit',
		second: '2-digit',
	} );
	for ( const part of format.formatToParts( new Date( instant ) ) ) {
		parts[ part.type ] = part.value;
	}
	const asUtc = Date.UTC(
		Number( parts.year ),
		Number( parts.month ) - 1,
		Number( parts.day ),
		Number( parts.hour ) % 24,
		Number( parts.minute ),
		Number( parts.second )
	);
	return Math.round( ( asUtc - instant ) / 60000 );
}

/**
 * Two digits.
 *
 * @param {number} n Number.
 * @return {string} Text.
 */
function pad( n ) {
	return String( n ).padStart( 2, '0' );
}

/**
 * An organisation-time "YYYY-MM-DDTHH:MM" (a datetime-local field; a space works too) as UTC "YYYY-MM-DD HH:MM:SS";
 * '' when it is not a date. A wall time skipped by a spring-forward change moves forward by the gap; a repeated autumn
 * hour is its first occurrence (as the server's cohort dates).
 *
 * @param {string} local Organisation time.
 * @param {string} zone  IANA zone.
 * @return {string} UTC time.
 */
export function localToUtc( local, zone ) {
	const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/.exec(
		String( local || '' ).trim()
	);
	if ( ! m ) {
		return '';
	}
	const wall = Date.UTC(
		Number( m[ 1 ] ),
		Number( m[ 2 ] ) - 1,
		Number( m[ 3 ] ),
		Number( m[ 4 ] ),
		Number( m[ 5 ] ),
		Number( m[ 6 ] || 0 )
	);
	// The offset before the wall time: the first occurrence of a repeated hour, and a skipped time moved forward.
	const before = zoneOffset( wall - 86400000, zone );
	let instant = wall - before * 60000;
	const after = zoneOffset( instant, zone );
	if ( after !== before ) {
		const second = wall - after * 60000;
		instant = zoneOffset( second, zone ) === after ? second : instant;
	}
	const d = new Date( instant );
	return `${ d.getUTCFullYear() }-${ pad( d.getUTCMonth() + 1 ) }-${ pad(
		d.getUTCDate()
	) } ${ pad( d.getUTCHours() ) }:${ pad( d.getUTCMinutes() ) }:${ pad(
		d.getUTCSeconds()
	) }`;
}

/**
 * A UTC "YYYY-MM-DD HH:MM:SS" as organisation time "YYYY-MM-DDTHH:MM" (a datetime-local value); '' for none.
 *
 * @param {string|null} utc  UTC time.
 * @param {string}      zone IANA zone.
 * @return {string} Local time.
 */
export function utcToLocal( utc, zone ) {
	const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/.exec(
		String( utc || '' ).trim()
	);
	if ( ! m ) {
		return '';
	}
	const instant = Date.UTC(
		Number( m[ 1 ] ),
		Number( m[ 2 ] ) - 1,
		Number( m[ 3 ] ),
		Number( m[ 4 ] ),
		Number( m[ 5 ] ),
		Number( m[ 6 ] || 0 )
	);
	const d = new Date( instant + zoneOffset( instant, zone ) * 60000 );
	return `${ d.getUTCFullYear() }-${ pad( d.getUTCMonth() + 1 ) }-${ pad(
		d.getUTCDate()
	) }T${ pad( d.getUTCHours() ) }:${ pad( d.getUTCMinutes() ) }`;
}

/**
 * A whole number of a field, or null.
 *
 * @param {*} value Value.
 * @return {number|null} Number.
 */
function whole( value ) {
	const text = String( value === undefined || value === null ? '' : value );
	return /^\d{1,6}$/.test( text.trim() ) ? parseInt( text, 10 ) : null;
}

/**
 * The policy of the override form ({field: value | null}; null = inherit) from its values by name: selects of
 * booleans ('' | 'true' | 'false'), enums (slugs), the time factor, the attempts (number, 0 = unlimited), and the
 * window (none, dates in the organisation's zone, or days after an event).
 *
 * @param {Object<string, string>} values Field name => value.
 * @param {string}                 zone   The organisation's IANA zone.
 * @return {Object} Policy (every ORG_FIELDS key).
 */
export function policyFromForm( values, zone ) {
	const v = values || {};
	const bool = ( name ) => {
		if ( v[ name ] === 'true' ) {
			return true;
		}
		return v[ name ] === 'false' ? false : null;
	};
	const slug = ( name ) => ( v[ name ] ? String( v[ name ] ) : null );
	const out = {
		allow_back: bool( 'allow_back' ),
		timed: bool( 'timed' ),
		time_factor: v.time_factor === '' ? null : whole( v.time_factor ),
		disclosure: slug( 'disclosure' ),
		review: slug( 'review' ),
		max_attempts: whole( v.max_attempts ),
		retake_after_pass: bool( 'retake_after_pass' ),
		window: null,
		sealed_progress: slug( 'sealed_progress' ),
	};
	if ( v.window === 'none' ) {
		out.window = { kind: 'none' };
	} else if ( v.window === 'dates' ) {
		out.window = {
			kind: 'dates',
			opens_at: localToUtc( v.window_opens, zone ) || null,
			closes_at: localToUtc( v.window_closes, zone ) || null,
		};
	} else if ( v.window === 'relative' ) {
		out.window = {
			kind: 'relative',
			anchor: v.window_anchor || 'chapter_available',
			open_days: whole( v.window_open_days ) || 0,
			close_days: whole( v.window_close_days ),
		};
	}
	return out;
}

/**
 * The override form's values by name from a policy level's values (R73 layer / R75 values; null = inherit).
 *
 * @param {Object} policy Values by field.
 * @param {string} zone   The organisation's IANA zone.
 * @return {Object<string, string>} Field name => value.
 */
export function formFromPolicy( policy, zone ) {
	const p = policy || {};
	const bool = ( value ) => {
		if ( value === true ) {
			return 'true';
		}
		return value === false ? 'false' : '';
	};
	const text = ( value ) =>
		value === null || value === undefined ? '' : String( value );
	const out = {
		allow_back: bool( p.allow_back ),
		timed: bool( p.timed ),
		time_factor: text( p.time_factor ),
		disclosure: text( p.disclosure ),
		review: text( p.review ),
		max_attempts: text( p.max_attempts ),
		retake_after_pass: bool( p.retake_after_pass ),
		sealed_progress: text( p.sealed_progress ),
		window: '',
		window_opens: '',
		window_closes: '',
		window_anchor: 'chapter_available',
		window_open_days: '',
		window_close_days: '',
	};
	const w = p.window;
	if ( w && typeof w === 'object' ) {
		out.window = text( w.kind ) || '';
		if ( w.kind === 'dates' ) {
			out.window_opens = utcToLocal( w.opens_at, zone );
			out.window_closes = utcToLocal( w.closes_at, zone );
		} else if ( w.kind === 'relative' ) {
			out.window_anchor = w.anchor || 'chapter_available';
			out.window_open_days = text( w.open_days );
			out.window_close_days = text( w.close_days );
		}
	}
	return out;
}

/**
 * Whether a policy inherits every field (an empty override: the row can go).
 *
 * @param {Object} policy policyFromForm().
 * @return {boolean} Whether it does.
 */
export function inheritsAll( policy ) {
	return ORG_FIELDS.every(
		( field ) => ! policy || policy[ field ] === null
	);
}

/**
 * The texts of a save's warnings (PolicyChange: release_falls_back, per_learner_release, retake_reveals_keys) and of
 * moved release dates.
 *
 * @param {Object} data     R74/R75 answer ({warnings, sealed_repinned}).
 * @param {Object} messages Block messages (warning_<code>, repinned).
 * @return {string[]} Lines.
 */
export function changeNotes( data, messages ) {
	const out = [];
	const m = messages || {};
	for ( const code of ( data &&
		Array.isArray( data.warnings ) &&
		data.warnings ) ||
		[] ) {
		const text = m[ `warning_${ code }` ];
		if ( text && ! out.includes( text ) ) {
			out.push( text );
		}
	}
	if ( data && Number( data.sealed_repinned ) > 0 && m.repinned ) {
		out.push( m.repinned );
	}
	return out;
}

/**
 * The REST path and method of a scope's policy: the organisation-wide rows (R75: item 0, with or without a cohort)
 * or a placement's (R73/R74).
 *
 * @param {number} org    Organisation.
 * @param {number} item   Item (0 = every quiz).
 * @param {number} cohort Cohort (0 = none).
 * @return {{read: string, write: string, method: string, body: Object}} Request parts.
 */
export function policyRoute( org, item, cohort ) {
	const o = Number( org ) || 0;
	const i = Number( item ) || 0;
	const c = Number( cohort ) || 0;
	if ( i > 0 ) {
		return {
			read: `items/${ i }/policy?org=${ o }&cohort=${ c }`,
			write: `items/${ i }/policy`,
			method: 'PUT',
			body: { org: o, cohort: c },
		};
	}
	return {
		read: `orgs/${ o }/assessment-policy?cohort=${ c }`,
		write: `orgs/${ o }/assessment-policy`,
		method: 'PUT',
		body: { cohort: c },
	};
}

/**
 * The values and locks of the level a scope edits, from R73 (layers) or R75 (values).
 *
 * @param {Object} data   The answer.
 * @param {number} item   Item (0 = organisation-wide).
 * @param {number} cohort Cohort.
 * @return {{values: Object, locks: string[]}} Level.
 */
export function levelOf( data, item, cohort ) {
	if ( ! data ) {
		return { values: {}, locks: [] };
	}
	if ( ! ( Number( item ) > 0 ) ) {
		return { values: data.values || {}, locks: [] };
	}
	const want = Number( cohort ) > 0 ? 'cohort' : 'org';
	const layers = Array.isArray( data.layers ) ? data.layers : [];
	const layer = layers.find( ( l ) => l && l.level === want ) || {};
	const placement =
		layers.find( ( l ) => l && l.level === 'placement' ) || {};
	return {
		values: layer.values || {},
		locks: Array.isArray( placement.locks ) ? placement.locks : [],
	};
}
