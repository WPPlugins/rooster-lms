/**
 * Pure helpers of the practice question's store (rooster-lms/question; src/blocks/question/view.js): the word bank's
 * gaps and words, the answer sent to the check, and what the check's answer does to them (the multi-look demo's
 * Hilma, 21 Nov 2026; Blocks\QuestionBank, Assessment\Practice::check_tries()).
 *
 * A bank gap is {uuid, n (its number as shown), blank, word ('' when empty), w (the index of the bank's word in it,
 * -1 for none)}; a field gap is a drop-down list or a text box of the form, named q[{question}][g][{gap}].
 */

/**
 * A template's %s, %1$s, %2$s … filled in order.
 *
 * @param {string} template Template (translated on the server).
 * @param {...*}   args     Values.
 * @return {string} Text.
 */
export function format( template, ...args ) {
	let next = 0;
	return String( template || '' ).replace(
		/%(?:(\d+)\$)?s/g,
		( match, position ) => {
			const i = position ? parseInt( position, 10 ) - 1 : next++;
			return args[ i ] === undefined ? '' : String( args[ i ] );
		}
	);
}

/**
 * The first empty bank gap, in order.
 *
 * @param {Array<Object>} gaps Bank gaps.
 * @return {number} Its index, or -1 when every gap is filled.
 */
export function firstEmpty( gaps ) {
	return ( gaps || [] ).findIndex( ( g ) => ! g.word );
}

/**
 * The bank gap that holds a word of the bank.
 *
 * @param {Array<Object>} gaps Bank gaps.
 * @param {number}        w    The word's index in the bank.
 * @return {number} The gap's index, or -1 when the word is free.
 */
export function holder( gaps, w ) {
	return ( gaps || [] ).findIndex( ( g ) => g.word && g.w === w );
}

/**
 * The gap UUID of a field's name q[{question}][g][{gap}], or ''.
 *
 * @param {string} name Field name.
 * @return {string} Gap UUID.
 */
export function gapOf( name ) {
	const m = /^q\[[^\]]+\]\[g\]\[([^\]]+)\]$/.exec( String( name || '' ) );
	return m ? m[ 1 ] : '';
}

/**
 * How many gaps are empty: bank gaps without a word, fields without text.
 *
 * @param {Array<Object>}                gaps   Bank gaps.
 * @param {Array<{name, value: string}>} fields Field gaps.
 * @return {number} Empty gaps.
 */
export function emptyCount( gaps, fields ) {
	return (
		( gaps || [] ).filter( ( g ) => ! g.word ).length +
		( fields || [] ).filter(
			( f ) => String( f.value || '' ).trim() === ''
		).length
	);
}

/**
 * The gap answers in the check's shape ({gap uuid: text}): the bank gaps' words and the fields' texts.
 *
 * @param {Array<Object>}                gaps   Bank gaps.
 * @param {Array<{name, value: string}>} fields Field gaps.
 * @return {Object<string, string>} Answers.
 */
export function answersOf( gaps, fields ) {
	const out = {};
	( gaps || [] ).forEach( ( g ) => {
		if ( g.word ) {
			out[ g.uuid ] = g.word;
		}
	} );
	( fields || [] ).forEach( ( f ) => {
		const uuid = gapOf( f.name );
		if ( uuid && String( f.value || '' ).trim() !== '' ) {
			out[ uuid ] = String( f.value );
		}
	} );
	return out;
}

/**
 * Applies the check's answer {verdict, status, done, left, key?} to the context and the fields: the status line
 * always; a gap left empty changes nothing else (no try spent); an answered question, or the key after the last try,
 * locks the gaps (the key filled in); a wrong try empties the gaps and counts the next try.
 *
 * @param {Object}        ctx    Context {gaps, words, try, done, status}.
 * @param {Array<Object>} fields Field gaps (elements: name, value, disabled).
 * @param {Object}        data   The check's answer.
 */
export function settle( ctx, fields, data ) {
	ctx.status = String( data.status || '' );
	if ( data.verdict === 'empty' ) {
		return;
	}
	if ( data.done ) {
		const key = data.key && typeof data.key === 'object' ? data.key : null;
		if ( key ) {
			ctx.gaps.forEach( ( g ) => {
				if ( typeof key[ g.uuid ] === 'string' ) {
					g.word = key[ g.uuid ];
					g.w = ctx.words.indexOf( key[ g.uuid ] );
				}
			} );
		}
		( fields || [] ).forEach( ( f ) => {
			const uuid = gapOf( f.name );
			if ( key && typeof key[ uuid ] === 'string' ) {
				f.value = key[ uuid ];
			}
			f.disabled = true;
		} );
		ctx.done = true;
		return;
	}
	ctx.try = ( Number( ctx.try ) || 1 ) + 1;
	ctx.gaps.forEach( ( g ) => {
		g.word = '';
		g.w = -1;
	} );
	( fields || [] ).forEach( ( f ) => {
		f.value = '';
	} );
}
