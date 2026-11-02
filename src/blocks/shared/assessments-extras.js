/**
 * AQ T6r (T6's request 5; AQ-CONTRACTS §9.3): pure helpers of the Assessments tab's extra policy fields (the fields
 * add-ons declare through `rooster_lms_policy_fields`; the server prints their rows in the override dialog with
 * data-field, data-type and data-levels): the level a scope edits, whether a row applies to it, and a field's value ⇄
 * its controls (null = inherit). No DOM: unit-tested with jest (assessments-extras.test.js).
 */

/**
 * The policy level a scope of the dialog edits (PolicyLevel slugs).
 *
 * @param {number} item   Item (0 = every quiz).
 * @param {number} cohort Cohort (0 = none).
 * @return {string} 'org_all', 'org', 'cohort_all' or 'cohort'.
 */
export function scopeLevel( item, cohort ) {
	const quiz = Number( item ) > 0;
	if ( Number( cohort ) > 0 ) {
		return quiz ? 'cohort' : 'cohort_all';
	}
	return quiz ? 'org' : 'org_all';
}

/**
 * Whether a row whose data-levels lists the levels that may set it applies to a level.
 *
 * @param {string} levels Space-separated level slugs.
 * @param {string} level  The level edited.
 * @return {boolean} Whether it does.
 */
export function appliesTo( levels, level ) {
	return String( levels || '' )
		.split( /\s+/ )
		.filter( Boolean )
		.includes( level );
}

/**
 * The controls' state of a field's value: `value` for the select or number ('' = inherit; a set: 'set' or ''),
 * `ticked` for a set's checks.
 *
 * @param {string} type  Descriptor type: bool, int, float, enum, set.
 * @param {*}      value The level's value (null or undefined = inherit).
 * @return {{value: string, ticked: string[]}} State.
 */
export function inputsOf( type, value ) {
	if ( null === value || undefined === value ) {
		return { value: '', ticked: [] };
	}
	if ( 'set' === type ) {
		return {
			value: 'set',
			ticked: Array.isArray( value ) ? value.map( String ) : [],
		};
	}
	if ( 'bool' === type ) {
		return { value: value ? 'true' : 'false', ticked: [] };
	}
	return { value: String( value ), ticked: [] };
}

/**
 * A field's value from its controls (null = inherit): bool 'true' / 'false'; int a whole number; float a number; enum
 * its value; set the ticked values when "Only the ones ticked" is chosen ([] allowed). The server validates again.
 *
 * @param {string}   type   Descriptor type.
 * @param {string}   value  The select's or the number's value.
 * @param {string[]} ticked A set's ticked values.
 * @return {*} Value.
 */
export function valueOf( type, value, ticked ) {
	const v = String( value ?? '' ).trim();
	if ( 'set' === type ) {
		return 'set' === v ? ( ticked || [] ).map( String ) : null;
	}
	if ( '' === v ) {
		return null;
	}
	if ( 'bool' === type ) {
		if ( 'true' === v ) {
			return true;
		}
		return 'false' === v ? false : null;
	}
	if ( 'int' === type ) {
		return /^-?\d+$/.test( v ) ? parseInt( v, 10 ) : v;
	}
	if ( 'float' === type ) {
		const n = Number( v );
		return Number.isFinite( n ) ? n : v;
	}
	return v;
}

/**
 * A policy of nulls for every field named: "Inherit everything" of the shown fields.
 *
 * @param {string[]} fields Field keys.
 * @return {Object<string, null>} Policy.
 */
export function inheritAll( fields ) {
	const out = {};
	for ( const field of fields || [] ) {
		out[ field ] = null;
	}
	return out;
}
