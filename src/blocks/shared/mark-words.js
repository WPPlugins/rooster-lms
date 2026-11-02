/**
 * QT S18 (QT-PLAN §5 N10): the words of a Mark-the-words passage, the mirror of Assessment\MarkWords. The author
 * marks the right words with asterisks, as H5P's Mark the Words does (`The *cat* sat.`; `*two words*` marks both).
 * Pure: tests/fixtures/qt-mark-words.json holds the cases this file's Jest test and the PHP suite both check.
 */

const WORD =
	/([\p{L}\p{N}\p{M}]+(?:(?:['’-]|(?<=\p{N})[.,](?=\p{N}))[\p{L}\p{N}\p{M}]+)*)/u;
const MARK = /\*([^*\n]+)\*/gu;

const NAMED = {
	amp: '&',
	lt: '<',
	gt: '>',
	quot: '"',
	apos: "'",
	nbsp: '\u00a0',
};

/**
 * The passage with its character references decoded once (MarkWords::decode()): numeric ones and &amp; &lt; &gt;
 * &quot; &apos; &nbsp; (kses stores an author's bare & as &amp;).
 *
 * @param {string} passage Passage.
 * @return {string} Decoded.
 */
export function decode( passage ) {
	return String( passage || '' ).replace(
		/&(#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6}|amp|lt|gt|quot|apos|nbsp);/g,
		( whole, ref ) => {
			if ( ref[ 0 ] !== '#' ) {
				return NAMED[ ref ];
			}
			const code =
				ref[ 1 ] === 'x' || ref[ 1 ] === 'X'
					? parseInt( ref.slice( 2 ), 16 )
					: parseInt( ref.slice( 1 ), 10 );
			return code > 0 &&
				code <= 0x10ffff &&
				( code < 0xd800 || code > 0xdfff )
				? String.fromCodePoint( code )
				: whole;
		}
	);
}

/**
 * The passage's parts and marked word indexes (MarkWords::tokens()): parts alternate text and words, starting and
 * ending with text, so word i is parts[2i + 1].
 *
 * @param {string} passage Passage.
 * @return {{parts: string[], marked: number[]}} Tokens.
 */
export function tokens( passage ) {
	const text = decode( String( passage || '' ) ).replace( /\r\n?/g, '\n' );
	const segments = [];
	let offset = 0;
	for ( const m of text.matchAll( MARK ) ) {
		segments.push( [ text.slice( offset, m.index ), false ] );
		segments.push( [ m[ 1 ], true ] );
		offset = m.index + m[ 0 ].length;
	}
	segments.push( [ text.slice( offset ), false ] );
	const parts = [ '' ];
	const marked = [];
	for ( const [ segment, isMarked ] of segments ) {
		segment.split( WORD ).forEach( ( piece, k ) => {
			if ( k % 2 === 1 ) {
				if ( isMarked ) {
					marked.push( Math.floor( parts.length / 2 ) );
				}
				parts.push( piece, '' );
			} else {
				parts[ parts.length - 1 ] += piece;
			}
		} );
	}
	return { parts, marked };
}

/**
 * The words of a passage.
 *
 * @param {string} passage Passage.
 * @return {string[]} Words.
 */
export function words( passage ) {
	return tokens( passage ).parts.filter( ( part, i ) => i % 2 === 1 );
}

/**
 * The passage with a word's mark toggled (the editors' word buttons): the passage rebuilt from its parts, each
 * marked word between asterisks.
 *
 * @param {string} passage Passage.
 * @param {number} index   Word index.
 * @return {string} Passage.
 */
export function toggleWord( passage, index ) {
	const { parts, marked } = tokens( passage );
	const set = new Set( marked );
	if ( set.has( index ) ) {
		set.delete( index );
	} else if ( index >= 0 && index < Math.floor( parts.length / 2 ) ) {
		set.add( index );
	}
	return parts
		.map( ( part, i ) =>
			i % 2 === 1 && set.has( Math.floor( i / 2 ) ) ? `*${ part }*` : part
		)
		.join( '' );
}
