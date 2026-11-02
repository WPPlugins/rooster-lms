/**
 * Folding for comparison (SB-T search; SB-FIX I18N-9: also the Move to… and template filters and type-ahead): case
 * and accents do not matter, and a final sigma is a sigma — «αθηνα» finds «Αθήνα», «κρητης» finds «ΚΡΗΤΗΣ». One
 * character in, at most one out, so a folded string's indexes stay the original's (the search's highlight).
 */

/**
 * One character folded (lower case, no accents, ς → σ).
 *
 * @param {string} char Character.
 * @return {string} Folded ('' for a lone combining mark).
 */
export function foldChar( char ) {
	return char
		.normalize( 'NFD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.replace( /ς/g, 'σ' );
}

/**
 * A string folded for comparison.
 *
 * @param {string} text Text.
 * @return {string} Folded.
 */
export function fold( text ) {
	return Array.from( String( text || '' ) )
		.map( foldChar )
		.join( '' );
}
