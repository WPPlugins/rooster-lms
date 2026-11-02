/**
 * Pure helpers of the plans grid's editor controls (unit-tested).
 */

/**
 * The plan IDs of the "plans" attribute: positive integers, in order, without duplicates, at most 24.
 *
 * @param {string} value Comma- or space-separated IDs.
 * @return {number[]} IDs.
 */
export function parseIds( value ) {
	const out = [];
	String( value || '' )
		.split( /[\s,]+/ )
		.forEach( ( part ) => {
			if ( ! /^\d+$/.test( part ) ) {
				return;
			}
			const id = parseInt( part, 10 );
			if ( id > 0 && ! out.includes( id ) && out.length < 24 ) {
				out.push( id );
			}
		} );
	return out;
}

/**
 * The attribute value for typed IDs: "1, 2, 3" → "1,2,3" (invalid parts dropped).
 *
 * @param {string} value Typed text.
 * @return {string} Normalised attribute.
 */
export function normaliseIds( value ) {
	return parseIds( value ).join( ',' );
}

/**
 * Most columns per row on any device.
 */
export const MAX_COLUMNS = 6;

/**
 * Columns clamped to 1..6 (a value that is not a number gives the fallback).
 *
 * @param {*}      value    Any value.
 * @param {number} fallback Default (3 for desktops).
 * @return {number} Columns.
 */
export function clampColumns( value, fallback = 3 ) {
	const n = parseInt( value, 10 );
	if ( Number.isNaN( n ) ) {
		return fallback;
	}
	return Math.max( 1, Math.min( MAX_COLUMNS, n ) );
}

/**
 * The columns each device shows, as the server renders them: the tablet's at
 * most the desktop's and the phone's at most the tablet's.
 *
 * @param {*} desktop Desktop columns.
 * @param {*} tablet  Tablet columns.
 * @param {*} phone   Phone columns.
 * @return {{desktop: number, tablet: number, phone: number}} Columns.
 */
export function effectiveColumns( desktop, tablet, phone ) {
	const d = clampColumns( desktop, 3 );
	const t = Math.min( d, clampColumns( tablet, 2 ) );
	return {
		desktop: d,
		tablet: t,
		phone: Math.min( t, clampColumns( phone, 1 ) ),
	};
}
