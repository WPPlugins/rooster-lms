/**
 * Pure helpers of the question block's editor (M4-PLAN 2.2, 2.3, 6.1; M4-D04): UUIDs for questions, options, pairs
 * and gaps (crypto.randomUUID(), generated in the editor only: the server never rewrites post content), the repair of
 * UUIDs that repeat inside a post (a duplicated block), and the gap markers [[1]] … [[n]] of a gap text. No DOM, no
 * WordPress data: unit-tested with jest (question-helpers.test.js).
 */

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/**
 * Whether a value is a UUID as the server's QuestionParser::uuid() accepts it (8-4-4-4-12 hex, any case).
 *
 * @param {*} value Value.
 * @return {boolean} Whether it is one.
 */
export function isUuid( value ) {
	return typeof value === 'string' && UUID.test( value.trim().toLowerCase() );
}

/**
 * A new lower-case version 4 UUID: crypto.randomUUID() where available, else crypto.getRandomValues().
 *
 * @param {Object} [cryptoImpl] The Web Crypto object (tests pass their own).
 * @return {string} UUID.
 */
export function newUuid( cryptoImpl ) {
	const c =
		cryptoImpl ||
		( typeof window !== 'undefined' ? window.crypto : undefined );
	if ( c && typeof c.randomUUID === 'function' ) {
		return String( c.randomUUID() ).toLowerCase();
	}
	const bytes = new Uint8Array( 16 );
	if ( c && typeof c.getRandomValues === 'function' ) {
		c.getRandomValues( bytes );
	} else {
		for ( let i = 0; i < 16; i++ ) {
			bytes[ i ] = Math.floor( Math.random() * 256 );
		}
	}
	// Version 4 (0100xxxx) and the RFC 4122 variant (10xxxxxx).
	bytes[ 6 ] = ( bytes[ 6 ] % 16 ) + 64;
	bytes[ 8 ] = ( bytes[ 8 ] % 64 ) + 128;
	const hex = Array.from( bytes, ( b ) =>
		b.toString( 16 ).padStart( 2, '0' )
	).join( '' );
	return `${ hex.slice( 0, 8 ) }-${ hex.slice( 8, 12 ) }-${ hex.slice(
		12,
		16
	) }-${ hex.slice( 16, 20 ) }-${ hex.slice( 20 ) }`;
}

/**
 * The question blocks that need a new UUID, in document order: a missing or malformed UUID, or one that an earlier
 * question block of the post already has (the copy gets the new one; the first keeps its UUID, so its rows and
 * attempts stay attached).
 *
 * @param {Array<{clientId: string, uuid: *}>} blocks Question blocks of the post in document order.
 * @return {Set<string>} Client IDs to repair.
 */
export function blocksNeedingUuid( blocks ) {
	const seen = new Set();
	const out = new Set();
	for ( const block of blocks || [] ) {
		if ( ! block ) {
			continue;
		}
		const uuid = isUuid( block.uuid )
			? String( block.uuid ).trim().toLowerCase()
			: '';
		if ( uuid === '' || seen.has( uuid ) ) {
			out.add( block.clientId );
			continue;
		}
		seen.add( uuid );
	}
	return out;
}

/**
 * The gap markers of a text: the numbers n of [[n]] in order of appearance (as QuestionParser::markers()).
 *
 * @param {string} text Question text (HTML).
 * @return {number[]} Marker numbers.
 */
export function gapMarkers( text ) {
	const out = [];
	const re = /\[\[(\d{1,3})\]\]/g;
	let m;
	while ( ( m = re.exec( String( text || '' ) ) ) !== null ) {
		out.push( parseInt( m[ 1 ], 10 ) );
	}
	return out;
}

/**
 * Whether the markers of a text are exactly [[1]] … [[n]], each once (any order): the parser's gap_count rule.
 *
 * @param {string} text Question text.
 * @return {boolean} Whether they are.
 */
export function markersAreValid( text ) {
	const markers = gapMarkers( text ).sort( ( a, b ) => a - b );
	if ( markers.length === 0 ) {
		return false;
	}
	return markers.every( ( n, i ) => n === i + 1 );
}

/**
 * The marker to insert next: one more than the highest marker of the text.
 *
 * @param {string} text Question text.
 * @return {string} "[[n]]".
 */
export function nextMarker( text ) {
	const markers = gapMarkers( text );
	const next = markers.length ? Math.max( ...markers ) + 1 : 1;
	return `[[${ next }]]`;
}

/**
 * The gaps list sized to the text's markers: the n-th entry belongs to marker n. Existing entries keep their UUIDs
 * and answers; missing ones are added empty with a new UUID; extra ones are dropped.
 *
 * @param {Array}    gaps     Current gaps [{uuid, answers, number}].
 * @param {string}   text     Question text.
 * @param {Function} makeUuid UUID factory.
 * @return {Array} Gaps.
 */
export function syncGaps( gaps, text, makeUuid = newUuid ) {
	const markers = gapMarkers( text );
	const count = markers.length ? Math.max( ...markers ) : 0;
	const list = Array.isArray( gaps ) ? gaps : [];
	const out = [];
	for ( let i = 0; i < count; i++ ) {
		const gap = list[ i ] && typeof list[ i ] === 'object' ? list[ i ] : {};
		out.push( {
			uuid: isUuid( gap.uuid ) ? gap.uuid : makeUuid(),
			answers: Array.isArray( gap.answers ) ? gap.answers : [],
			number:
				gap.number && typeof gap.number === 'object'
					? gap.number
					: null,
		} );
	}
	return out;
}

/**
 * The attribute patch that gives every option, pair (both sides) and gap a valid UUID unique inside the question
 * (the question's own UUID included); null when nothing needs repair.
 *
 * @param {Object}   attributes Block attributes.
 * @param {Function} makeUuid   UUID factory.
 * @return {Object|null} Patch for setAttributes().
 */
export function repairInnerUuids( attributes, makeUuid = newUuid ) {
	const seen = new Set();
	if ( isUuid( attributes && attributes.uuid ) ) {
		seen.add( String( attributes.uuid ).toLowerCase() );
	}
	let changed = false;
	const fresh = ( value ) => {
		const id = isUuid( value ) ? String( value ).toLowerCase() : '';
		if ( id !== '' && ! seen.has( id ) ) {
			seen.add( id );
			return value;
		}
		let next = makeUuid();
		while ( seen.has( next ) ) {
			next = makeUuid();
		}
		seen.add( next );
		changed = true;
		return next;
	};
	const patch = {};
	for ( const field of [ 'options', 'gaps' ] ) {
		const list = attributes && attributes[ field ];
		if ( Array.isArray( list ) ) {
			patch[ field ] = list.map( ( row ) => ( {
				...row,
				uuid: fresh( row && row.uuid ),
			} ) );
		}
	}
	if ( Array.isArray( attributes && attributes.pairs ) ) {
		patch.pairs = attributes.pairs.map( ( row ) => {
			const left = fresh( row && row.uuid );
			return {
				...row,
				uuid: left,
				matchUuid: fresh( row && row.matchUuid ),
			};
		} );
	}
	return changed ? patch : null;
}

/**
 * Accepted answers from a textarea: one per line, trimmed, empty lines and repeats dropped.
 *
 * @param {string} value Textarea value.
 * @return {string[]} Answers.
 */
export function answersFromLines( value ) {
	const out = [];
	for ( const line of String( value || '' ).split( /\r?\n/ ) ) {
		const answer = line.trim();
		if ( answer !== '' && ! out.includes( answer ) ) {
			out.push( answer );
		}
	}
	return out;
}

/**
 * The words a fill-the-gaps question offers in each gap's drop-down list (owner 2026-10-20): the first accepted answer
 * of every gap without a numeric answer (those keep a text box) and the extra words, each word once (compared without
 * case or accents), sorted the same way. Mirrors QuestionParser::gap_choices() for the editors' preview; fewer than two words
 * means no list (the gap stays a text box).
 *
 * @param {Array}    gaps  Gaps [{answers, number}].
 * @param {string[]} extra Extra words.
 * @return {string[]} Words ([] = no list).
 */
export function gapWords( gaps, extra ) {
	const fold = ( s ) =>
		s
			.normalize( 'NFD' )
			.replace( /[\u0300-\u036f]/g, '' )
			.toLowerCase();
	const words = new Map();
	const add = ( word ) => {
		const text = String(
			word === undefined || word === null ? '' : word
		).trim();
		if ( text !== '' && ! words.has( fold( text ) ) ) {
			words.set( fold( text ), text );
		}
	};
	for ( const gap of gaps || [] ) {
		// A gap with a numeric answer keeps its text box and gives no word.
		if ( gap && gap.number !== null && gap.number !== undefined ) {
			continue;
		}
		const first = ( ( gap && gap.answers ) || [] )
			.map( ( a ) => String( a ).trim() )
			.find( ( a ) => a !== '' );
		if ( first !== undefined ) {
			add( first );
		}
	}
	for ( const word of extra || [] ) {
		add( word );
	}
	if ( words.size < 2 ) {
		return [];
	}
	const keys = [ ...words.keys() ].sort( ( a, b ) => {
		if ( a === b ) {
			return 0;
		}
		return a < b ? -1 : 1;
	} );
	return keys.map( ( key ) => words.get( key ) );
}

/**
 * A numeric answer {value, tolerance} from two text fields; null when the value is not a number.
 *
 * @param {string} value     Value as typed ("60" or "60,5").
 * @param {string} tolerance Tolerance as typed ('' = 0).
 * @return {{value: number, tolerance: number}|null} The number.
 */
export function numberFromFields( value, tolerance ) {
	const parse = ( raw ) => {
		const text = String( raw === undefined || raw === null ? '' : raw )
			.trim()
			.replace( ',', '.' );
		return /^[-+]?\d+(\.\d+)?$/.test( text ) ? parseFloat( text ) : NaN;
	};
	const v = parse( value );
	if ( Number.isNaN( v ) ) {
		return null;
	}
	const t = parse( tolerance );
	return { value: v, tolerance: Number.isNaN( t ) ? 0 : Math.abs( t ) };
}

/**
 * The options of a type change: true/false gets exactly two options (its labels kept or the given ones), one
 * correct; single choice keeps one correct option at most. Other types keep the list.
 *
 * @param {string}   type     New type slug.
 * @param {Array}    options  Current options.
 * @param {Object}   labels   {true, false} labels for new true/false options.
 * @param {Function} makeUuid UUID factory.
 * @return {Array} Options.
 */
export function optionsForType( type, options, labels, makeUuid = newUuid ) {
	const list = Array.isArray( options ) ? options : [];
	if ( type === 'truefalse' ) {
		const first = list[ 0 ] || {};
		const second = list[ 1 ] || {};
		const firstCorrect =
			first.correct !== undefined ? !! first.correct : true;
		return [
			{
				uuid: isUuid( first.uuid ) ? first.uuid : makeUuid(),
				label: list.length === 2 ? first.label : labels.true,
				correct: firstCorrect,
			},
			{
				uuid: isUuid( second.uuid ) ? second.uuid : makeUuid(),
				label: list.length === 2 ? second.label : labels.false,
				correct: ! firstCorrect,
			},
		];
	}
	if ( type === 'single' ) {
		let found = false;
		return list.map( ( option ) => {
			const correct = !! option.correct && ! found;
			found = found || correct;
			return { ...option, correct };
		} );
	}
	return list;
}

/**
 * QT S9 (sort into groups): the pairs with one group UUID per group name: every row naming a group (compared without
 * case or accents) takes the UUID of the first row that names it. The server does the same (QuestionStore::clean(),
 * QuestionParser), so editors and the stored key agree.
 *
 * @param {Array<Object>} pairs Pairs [{uuid, label, matchUuid, matchLabel}].
 * @return {Array<Object>} Pairs.
 */
export function groupPairs( pairs ) {
	const seen = {};
	return ( pairs || [] ).map( ( row ) => {
		const name = String( row.matchLabel || '' )
			.replace( /<[^>]*>/g, '' )
			.trim()
			.normalize( 'NFD' )
			.replace( /[\u0300-\u036f]/g, '' )
			.toLowerCase();
		if ( ! name ) {
			return row;
		}
		if ( seen[ name ] && seen[ name ] !== row.matchUuid ) {
			return { ...row, matchUuid: seen[ name ] };
		}
		seen[ name ] = seen[ name ] || row.matchUuid;
		return row;
	} );
}
