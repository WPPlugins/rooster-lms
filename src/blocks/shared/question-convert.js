/**
 * Pure helpers of the question block's "Change type…" (M4B-PLAN 5.1, 10; M4B-D17, M4B-D18): which conversions a
 * question allows, what each keeps (with its option, item and pair UUIDs, so a regrade can follow the answers), what
 * it drops, and what the author still has to do; and the to-dos of any question's attributes. The same helper serves
 * the "Change type…" modal of a saved question and the plain type select of a new block. No DOM, no WordPress data:
 * unit-tested with jest (question-convert.test.js).
 *
 * The regrade class of a conversion mirrors the server's TypeConversion::rule() for the UUIDs this helper keeps:
 * 'same' | 'always' (earlier answers can be regraded), 'per_response' (partly), 'never' (they keep their grades).
 * Where R60 lists the versions that hold earlier answers (answered), regradeAgainst() judges the converted question
 * against each of them, as the server will after the save, not against the type in the editor.
 */
import {
	gapMarkers,
	isUuid,
	markersAreValid,
	newUuid,
} from './question-helpers';

/**
 * The question types, in the order the editor lists them (QT S17 / S18: Hotspot, Label the image, Mark the words
 * after the eight of M4).
 */
export const TYPES = [
	'single',
	'multiple',
	'truefalse',
	'gaps',
	'short',
	'order',
	'match',
	'essay',
	'hotspot',
	'label',
	'mark',
];

/**
 * The types of a survey quiz (feedback questionnaires, M4C-PLAN 8): the eight, and the rating scale, which only a
 * survey may use (elsewhere the block is skipped: survey_only).
 */
export const SURVEY_TYPES = [ ...TYPES, 'rating' ];

/**
 * The types the editor offers in a quiz of a mode.
 *
 * @param {boolean} survey Whether the quiz is a survey.
 * @return {string[]} Type slugs.
 */
export function typesFor( survey ) {
	return survey ? SURVEY_TYPES : TYPES;
}

/**
 * To-dos that the attributes cannot show once the conversion is applied (the author confirms them): a converted
 * ordering's items in the order they had, a gap marker appended at the end of the text, a text whose gap markers were
 * replaced by "…". Each applies to the types listed.
 */
export const PENDING_TODOS = {
	order_items: [ 'order' ],
	move_marker: [ 'gaps' ],
	reword: [
		'single',
		'multiple',
		'truefalse',
		'short',
		'order',
		'match',
		'essay',
		'rating',
		'hotspot',
		'label',
		'mark',
	],
};

const CHOICE = [ 'single', 'multiple', 'truefalse' ];

/**
 * QT S17 / S18: the types whose answers have their own shape (clicks, labels on zones, marked words): nothing maps to
 * or from them (TypeConversion::own_shape()).
 */
const OWN_SHAPE = [ 'hotspot', 'label', 'mark' ];

/**
 * QT S17: the types answered on the question's image (QuestionType::is_zoned()).
 */
export const ZONED = [ 'hotspot', 'label' ];

/**
 * Whether a type keeps its answers in the options attribute (choices and ordering items).
 *
 * @param {string} type Type slug.
 * @return {boolean} Whether it does.
 */
function usesOptions( type ) {
	return CHOICE.includes( type ) || type === 'order';
}

/**
 * An array attribute, or [].
 *
 * @param {*} value Value.
 * @return {Array} List.
 */
function list( value ) {
	return Array.isArray( value ) ? value : [];
}

/**
 * The type slug of attributes (unknown types count as single choice, as the block's default).
 *
 * @param {Object} attributes Attributes.
 * @return {string} Type slug.
 */
function typeOf( attributes ) {
	const type = attributes && attributes.qtype;
	return SURVEY_TYPES.includes( type ) ? type : 'single';
}

/**
 * The number of gaps of a gap question: its gap list or its text's markers, whichever is larger.
 *
 * @param {Object} attributes Attributes.
 * @return {number} Gaps.
 */
function gapCount( attributes ) {
	const markers = gapMarkers( attributes && attributes.text );
	const highest = markers.length ? Math.max( ...markers ) : 0;
	return Math.max( list( attributes && attributes.gaps ).length, highest );
}

/**
 * The text with every gap marker [[n]] replaced by "…".
 *
 * @param {string} text Text.
 * @return {string} Text.
 */
function withoutMarkers( text ) {
	return String( text || '' ).replace( /\[\[\d{1,3}\]\]/g, '…' );
}

/**
 * The regrade class of a type change, for the UUIDs convertQuestion() keeps (TypeConversion::rule() on the server).
 *
 * @param {string} from Current type.
 * @param {string} to   New type.
 * @return {{regrade: string, regradeReason: string}} Class and reason code.
 */
function regradeOf( from, to ) {
	if ( from === 'essay' || to === 'essay' ) {
		return { regrade: 'never', regradeReason: 'essay' };
	}
	if ( from !== to && ( from === 'rating' || to === 'rating' ) ) {
		// A rating keeps no answer of another type (TypeConversion::rule(): never).
		return { regrade: 'never', regradeReason: 'type_changed' };
	}
	if ( from === to ) {
		return { regrade: 'same', regradeReason: '' };
	}
	if ( from === 'single' && to === 'multiple' ) {
		return { regrade: 'always', regradeReason: '' };
	}
	if ( from === 'multiple' && to === 'single' ) {
		return { regrade: 'per_response', regradeReason: 'several_options' };
	}
	if (
		( from === 'truefalse' && to === 'single' ) ||
		( from === 'single' && to === 'truefalse' )
	) {
		return { regrade: 'always', regradeReason: '' };
	}
	if (
		( from === 'short' && to === 'gaps' ) ||
		( from === 'gaps' && to === 'short' )
	) {
		return { regrade: 'always', regradeReason: '' };
	}
	return { regrade: 'never', regradeReason: 'type_changed' };
}

/**
 * The structure of block attributes as the server's display snapshot holds it: the type, the side-0 UUIDs (choices,
 * ordering items, match left sides), the side-1 UUIDs (match targets) and the gap UUIDs.
 *
 * @param {Object} attributes Block attributes.
 * @return {{type: string, options: string[], targets: string[], gaps: string[]}} Structure.
 */
export function structureOf( attributes ) {
	const type = typeOf( attributes );
	const uuids = ( items, field ) =>
		list( items )
			.map( ( item ) => item && item[ field ] )
			.filter( ( uuid ) => typeof uuid === 'string' && uuid !== '' );
	if ( ZONED.includes( type ) ) {
		// QT S17 / S18: the zones are the side-0 UUIDs; a Label question's labels the targets.
		const zones = list( attributes && attributes.zones );
		return {
			type,
			options: uuids( zones, 'uuid' ),
			targets:
				type === 'label'
					? [ ...new Set( uuids( zones, 'matchUuid' ) ) ]
					: [],
			gaps: [],
		};
	}
	const pairs = list( attributes && attributes.pairs );
	return {
		type,
		options:
			type === 'match'
				? uuids( pairs, 'uuid' )
				: uuids(
						usesOptions( type ) ? attributes.options : [],
						'uuid'
				  ),
		targets:
			type === 'match'
				? [ ...new Set( uuids( pairs, 'matchUuid' ) ) ]
				: [],
		gaps: type === 'gaps' ? uuids( attributes.gaps, 'uuid' ) : [],
	};
}

/**
 * Whether every value of a is in b.
 *
 * @param {string[]} a Values.
 * @param {string[]} b Values.
 * @return {boolean} Whether it is.
 */
function subset( a, b ) {
	return list( a ).every( ( value ) => list( b ).includes( value ) );
}

/**
 * TypeConversion::rule() of the server: the class of answers given on one version (from, an R60 'answered' entry or
 * structureOf()) against a question's structure (to).
 *
 * @param {Object}  from         {type, options, targets, gaps, known}.
 * @param {Object}  to           structureOf() of the question.
 * @param {boolean} [toGradable] Whether the question's key can grade (false: no correct answer yet).
 * @return {{regrade: string, regradeReason: string}} Class and reason code.
 */
export function ruleBetween( from, to, toGradable = true ) {
	const a = from.type;
	const b = to.type;
	if ( a === 'essay' || b === 'essay' ) {
		return { regrade: 'never', regradeReason: 'essay' };
	}
	if ( a !== b && ( a === 'rating' || b === 'rating' ) ) {
		return { regrade: 'never', regradeReason: 'type_changed' };
	}
	if ( a !== b && ( OWN_SHAPE.includes( a ) || OWN_SHAPE.includes( b ) ) ) {
		return { regrade: 'never', regradeReason: 'type_changed' };
	}
	if ( ! toGradable ) {
		return { regrade: 'never', regradeReason: 'no_key' };
	}
	if ( from.known === false ) {
		// A version from before snapshots were kept: only the same type maps (the server's fallback).
		return a === b
			? { regrade: 'same', regradeReason: '' }
			: { regrade: 'never', regradeReason: 'type_changed' };
	}
	if ( a === b ) {
		return subset( from.options, to.options ) &&
			subset( from.targets, to.targets ) &&
			subset( from.gaps, to.gaps )
			? { regrade: 'same', regradeReason: '' }
			: { regrade: 'per_response', regradeReason: 'option_removed' };
	}
	if ( a === 'single' && b === 'multiple' ) {
		return subset( from.options, to.options )
			? { regrade: 'always', regradeReason: '' }
			: { regrade: 'per_response', regradeReason: 'option_removed' };
	}
	if ( a === 'multiple' && b === 'single' ) {
		return { regrade: 'per_response', regradeReason: 'several_options' };
	}
	if (
		( a === 'truefalse' && b === 'single' ) ||
		( a === 'single' && b === 'truefalse' )
	) {
		return subset( from.options, to.options ) &&
			subset( to.options, from.options )
			? { regrade: 'always', regradeReason: '' }
			: { regrade: 'never', regradeReason: 'options_differ' };
	}
	if ( a === 'short' && b === 'gaps' ) {
		return list( to.gaps ).length === 1
			? { regrade: 'always', regradeReason: '' }
			: { regrade: 'never', regradeReason: 'gap_count' };
	}
	if ( a === 'gaps' && b === 'short' ) {
		return list( from.gaps ).length === 1
			? { regrade: 'always', regradeReason: '' }
			: { regrade: 'never', regradeReason: 'gap_count' };
	}
	return { regrade: 'never', regradeReason: 'type_changed' };
}

/**
 * The regrade class of earlier answers after a save of these attributes, from every version that holds them (R60
 * 'answered'): 'same' when every version maps, 'never' when none does (the reason of the most answers), else
 * 'per_response' (partly). Null without earlier answers.
 *
 * @param {Array}   answered       R60 answered: [{version_no, type, answers, known, options, targets, gaps}].
 * @param {Object}  attributes     The question's attributes as they would be saved.
 * @param {Object}  context        Context.
 * @param {boolean} context.survey Whether the quiz is a survey (a key is optional there).
 * @return {{regrade: string, regradeReason: string}|null} Class and reason, or null.
 */
export function regradeAgainst(
	answered,
	attributes,
	{ survey = false } = {}
) {
	const versions = list( answered ).filter(
		( v ) => v && ( Number( v.answers ) || 0 ) > 0
	);
	if ( versions.length === 0 ) {
		return null;
	}
	const to = structureOf( attributes );
	const gradable = ! survey || questionTodo( attributes ).length === 0;
	const classes = versions.map( ( v ) => ( {
		...ruleBetween( v, to, gradable ),
		answers: Number( v.answers ) || 0,
	} ) );
	const maps = ( c ) => c.regrade === 'same' || c.regrade === 'always';
	if ( classes.every( maps ) ) {
		return { regrade: 'same', regradeReason: '' };
	}
	const reasons = {};
	for ( const c of classes ) {
		if ( ! maps( c ) && c.regradeReason ) {
			reasons[ c.regradeReason ] =
				( reasons[ c.regradeReason ] || 0 ) + c.answers;
		}
	}
	const reason =
		Object.keys( reasons ).sort(
			( x, y ) => reasons[ y ] - reasons[ x ]
		)[ 0 ] || '';
	if ( classes.every( ( c ) => c.regrade === 'never' ) ) {
		return { regrade: 'never', regradeReason: reason };
	}
	return { regrade: 'per_response', regradeReason: reason };
}

/**
 * Every type a question can change to: whether it is allowed (with the reason when not) and the regrade class.
 * True or false needs exactly two options (or none yet: a blank question gets True and False); a gap question
 * becomes a short answer only with one gap (or none yet). The current type is listed as not allowed ('current').
 *
 * A survey also lists the rating scale (M4c).
 *
 * @param {Object}  attributes     Block attributes.
 * @param {Object}  context        Context.
 * @param {boolean} context.survey Whether the quiz is a survey (the rating scale is offered).
 * @return {Object<string, {allowed: boolean, reason: string, regrade: string, regradeReason: string}>} By type.
 */
export function conversions( attributes, { survey = false } = {} ) {
	const from = typeOf( attributes );
	const options = list( attributes && attributes.options );
	const out = {};
	for ( const to of from === 'rating' ? SURVEY_TYPES : typesFor( survey ) ) {
		let allowed = true;
		let reason = '';
		if ( to === from ) {
			allowed = false;
			reason = 'current';
		} else if (
			to === 'truefalse' &&
			usesOptions( from ) &&
			options.length !== 2 &&
			options.length !== 0
		) {
			allowed = false;
			reason = 'truefalse_two';
		} else if (
			to === 'short' &&
			from === 'gaps' &&
			gapCount( attributes ) > 1
		) {
			allowed = false;
			reason = 'short_one_gap';
		}
		out[ to ] = { allowed, reason, ...regradeOf( from, to ) };
	}
	return out;
}

/**
 * The to-dos a question's attributes show (a block warning until done): missing correct answers (optional in a
 * survey), too few options, items or pairs, empty match sides, gap markers out of order, gaps or short answers without
 * accepted answers (optional in a survey).
 *
 * @param {Object}  attributes     Block attributes.
 * @param {Object}  context        Context.
 * @param {boolean} context.survey Whether the quiz is a survey (no correct answers needed).
 * @return {string[]} To-do codes in a stable order.
 */
export function questionTodo( attributes, { survey = false } = {} ) {
	const type = typeOf( attributes );
	const out = [];
	const options = list( attributes && attributes.options );
	if ( type === 'order' ) {
		if ( options.length < 2 ) {
			out.push( 'add_items' );
		}
	} else if ( CHOICE.includes( type ) ) {
		if ( options.length < 2 ) {
			out.push( 'add_options' );
		} else if ( ! survey ) {
			const correct = options.filter( ( o ) => o && o.correct ).length;
			if ( type === 'single' && correct !== 1 ) {
				out.push( 'mark_one_correct' );
			} else if ( type === 'truefalse' && correct !== 1 ) {
				out.push( 'mark_true_false' );
			} else if ( type === 'multiple' && correct === 0 ) {
				out.push( 'mark_correct' );
			}
		}
	} else if ( type === 'match' ) {
		const pairs = list( attributes && attributes.pairs );
		if ( pairs.length === 0 ) {
			out.push( 'add_pairs' );
		} else if (
			pairs.some(
				( p ) =>
					! p ||
					String( p.label || '' ).trim() === '' ||
					String( p.matchLabel || '' ).trim() === ''
			)
		) {
			out.push( 'fill_matches' );
		}
	} else if ( type === 'gaps' ) {
		if ( ! markersAreValid( attributes && attributes.text ) ) {
			out.push( 'fix_markers' );
		} else if (
			! survey &&
			list( attributes && attributes.gaps ).some(
				( g ) =>
					! g ||
					( list( g.answers ).length === 0 &&
						! ( g.number && typeof g.number === 'object' ) )
			)
		) {
			out.push( 'add_answers' );
		}
	} else if ( type === 'short' ) {
		const number = attributes && attributes.number;
		if (
			! survey &&
			list( attributes && attributes.answers ).length === 0 &&
			! ( number && typeof number === 'object' )
		) {
			out.push( 'add_answers' );
		}
	} else if ( ZONED.includes( type ) ) {
		// QT S17 / S18: an image, its areas, a Hotspot's right one(s), a Label question's labels.
		const zones = list( attributes && attributes.zones );
		if ( ! ( Number( attributes && attributes.image ) > 0 ) ) {
			out.push( 'add_image' );
		}
		if ( zones.length > 30 ) {
			// Zones::MAX: the parser keeps the first 30 areas.
			out.push( 'too_many_zones' );
		}
		if ( zones.length === 0 ) {
			out.push( 'add_zones' );
		} else if (
			type === 'hotspot' &&
			! survey &&
			! zones.some( ( z ) => z && z.correct )
		) {
			out.push( 'mark_zone' );
		} else if (
			type === 'label' &&
			zones.some(
				( z ) => ! z || String( z.matchLabel || '' ).trim() === ''
			)
		) {
			out.push( 'fill_labels' );
		}
	} else if ( type === 'mark' ) {
		// QT S18: a passage, its right words between asterisks.
		const passage = String( ( attributes && attributes.passage ) || '' );
		if ( ! /[\p{L}\p{N}]/u.test( passage ) ) {
			out.push( 'add_passage' );
		} else if ( ! survey && ! /\*[^*\n]+\*/u.test( passage ) ) {
			out.push( 'mark_words' );
		}
	}
	return out;
}

/**
 * Converts a question to another type (M4B-PLAN 5.1). Kept: the text, points and explanation always; options keep
 * their UUIDs, labels and (where the new type has them) correct flags between single, multiple and true/false;
 * choices become ordering items and back; ordering items become the left side of matching pairs and back (the right
 * side is dropped); a short answer's accepted answers, number and matching rules become gap 1 and back. Everything
 * else is dropped and listed. Scoring of partly right answers returns to the type's default. A conversion that is not
 * allowed returns the attributes unchanged.
 *
 * @param {Object}   attributes     Block attributes.
 * @param {string}   to             New type slug.
 * @param {Object}   labels         Labels of new true/false options: {true, false}.
 * @param {Function} makeUuid       UUID factory.
 * @param {Object}   context        Context.
 * @param {boolean}  context.survey Whether the quiz is a survey (questionTodo()).
 * @return {{allowed: boolean, reason: string, attributes: Object, kept: {parts: string[], uuids: string[]}, dropped: Array<{part: string, count: number}>, todo: string[]}} The result.
 */
export function convertQuestion(
	attributes,
	to,
	labels = {},
	makeUuid = newUuid,
	{ survey = false } = {}
) {
	const a = attributes || {};
	const rule = SURVEY_TYPES.includes( to )
		? conversions( a, { survey } )[ to ]
		: null;
	if ( ! rule || ! rule.allowed ) {
		return {
			allowed: false,
			reason: rule ? rule.reason : 'bad_type',
			attributes: a,
			kept: { parts: [], uuids: [] },
			dropped: [],
			todo: [],
		};
	}
	const from = typeOf( a );
	const options = list( a.options );
	const pairs = list( a.pairs );
	const gaps = list( a.gaps );
	const answers = list( a.answers );
	const number = a.number && typeof a.number === 'object' ? a.number : null;
	let text = typeof a.text === 'string' ? a.text : '';
	const next = {
		qtype: to,
		options: [],
		pairs: [],
		gaps: [],
		answers: [],
		number: null,
		partial: null,
		zones: [],
		passage:
			to === 'mark' && typeof a.passage === 'string' ? a.passage : '',
	};
	const zones = list( a.zones );
	const parts = [ 'text', 'points', 'explanation' ];
	const uuids = [];
	const dropped = [];
	const todo = [];
	const used = {
		options: false,
		pairs: false,
		gaps: false,
		answers: false,
		number: false,
	};
	const freshPair = ( firstCorrect ) => [
		{
			uuid: makeUuid(),
			label: labels.true || 'True',
			correct: firstCorrect,
		},
		{ uuid: makeUuid(), label: labels.false || 'False', correct: false },
	];
	const keep = ( uuid ) => {
		if ( isUuid( uuid ) ) {
			uuids.push( uuid );
		}
	};

	if ( usesOptions( from ) && usesOptions( to ) ) {
		used.options = true;
		if ( to === 'truefalse' && options.length === 0 ) {
			// A blank question: True and False, True marked (as a new true/false block).
			next.options = freshPair( true );
		} else {
			let rows = options.map( ( o ) => ( {
				uuid: o && o.uuid,
				label: ( o && o.label ) || '',
				correct:
					to !== 'order' && from !== 'order' && !! ( o && o.correct ),
			} ) );
			rows.forEach( ( row ) => keep( row.uuid ) );
			parts.push( to === 'order' ? 'items' : 'options' );
			const correct = options.filter( ( o ) => o && o.correct ).length;
			if ( to === 'order' ) {
				if ( from !== 'order' && correct > 0 ) {
					dropped.push( { part: 'correct', count: correct } );
				}
				todo.push( 'order_items' );
			} else if (
				( to === 'single' || to === 'truefalse' ) &&
				from !== 'order' &&
				correct !== 1
			) {
				if ( correct > 1 ) {
					dropped.push( { part: 'correct', count: correct } );
				}
				rows = rows.map( ( row ) => ( { ...row, correct: false } ) );
			} else if ( from !== 'order' && correct > 0 ) {
				parts.push( 'correct' );
			}
			next.options = rows;
		}
	} else if ( from === 'short' && to === 'gaps' ) {
		used.answers = true;
		used.number = true;
		if ( answers.length ) {
			parts.push( 'answers' );
		}
		if ( number ) {
			parts.push( 'number' );
		}
		if ( gapMarkers( text ).length === 0 ) {
			text = text === '' ? '[[1]]' : `${ text } [[1]]`;
			todo.push( 'move_marker' );
		}
		next.gaps = [ { uuid: makeUuid(), answers: answers.slice(), number } ];
	} else if ( from === 'gaps' && to === 'short' ) {
		used.gaps = true;
		const gap = gaps[ 0 ] || {};
		next.answers = list( gap.answers ).slice();
		next.number =
			gap.number && typeof gap.number === 'object' ? gap.number : null;
		if ( next.answers.length ) {
			parts.push( 'answers' );
		}
		if ( next.number ) {
			parts.push( 'number' );
		}
	} else if ( from === 'order' && to === 'match' ) {
		used.options = true;
		next.pairs = options.map( ( o ) => ( {
			uuid: o && o.uuid,
			label: ( o && o.label ) || '',
			matchUuid: makeUuid(),
			matchLabel: '',
		} ) );
		next.pairs.forEach( ( p ) => keep( p.uuid ) );
		if ( next.pairs.length ) {
			parts.push( 'items' );
		}
	} else if ( from === 'match' && to === 'order' ) {
		used.pairs = true;
		next.options = pairs.map( ( p ) => ( {
			uuid: p && p.uuid,
			label: ( p && p.label ) || '',
			correct: false,
		} ) );
		next.options.forEach( ( o ) => keep( o.uuid ) );
		if ( next.options.length ) {
			parts.push( 'items' );
			dropped.push( { part: 'targets', count: pairs.length } );
		}
		todo.push( 'order_items' );
	} else if ( to === 'truefalse' ) {
		next.options = freshPair( false );
	} else if ( to === 'rating' ) {
		// A rating scale (M4c): 1 to 5 by default, no key.
		next.scale =
			a.scale && typeof a.scale === 'object'
				? a.scale
				: { min: 1, max: 5 };
	} else if ( ZONED.includes( from ) && ZONED.includes( to ) ) {
		// QT S17 / S18: Hotspot and Label the image share their areas; a Hotspot's right marks or a Label question's
		// labels stay behind.
		next.zones = zones.map( ( z ) => {
			const zone = {
				uuid: z && z.uuid,
				label: ( z && z.label ) || '',
				shape: z && z.shape,
				coords: list( z && z.coords ).slice(),
			};
			return to === 'label'
				? { ...zone, matchUuid: makeUuid(), matchLabel: '' }
				: { ...zone, correct: false };
		} );
		next.zones.forEach( ( z ) => keep( z.uuid ) );
		if ( next.zones.length ) {
			parts.push( 'zones' );
		}
		const lost =
			from === 'hotspot'
				? zones.filter( ( z ) => z && z.correct ).length
				: zones.filter(
						( z ) => z && String( z.matchLabel || '' ).trim() !== ''
				  ).length;
		if ( lost ) {
			dropped.push( {
				part: from === 'hotspot' ? 'correct' : 'labels',
				count: lost,
			} );
		}
	} else if ( to === 'gaps' ) {
		if ( gapMarkers( text ).length === 0 ) {
			text = text === '' ? '[[1]]' : `${ text } [[1]]`;
			todo.push( 'move_marker' );
		}
		const markers = gapMarkers( text );
		const count = Math.max( 1, ...markers );
		for ( let i = 0; i < count; i++ ) {
			next.gaps.push( { uuid: makeUuid(), answers: [], number: null } );
		}
	}

	// A gap text that is no longer a gap question loses its markers.
	if ( from === 'gaps' && to !== 'gaps' && gapMarkers( text ).length ) {
		text = withoutMarkers( text );
		todo.push( 'reword' );
	}

	// What the new type does not carry.
	if ( ! used.options && options.length ) {
		dropped.push( {
			part: from === 'order' ? 'items' : 'options',
			count: options.length,
		} );
	}
	if ( ! used.pairs && pairs.length ) {
		dropped.push( { part: 'pairs', count: pairs.length } );
	}
	if ( ! used.gaps && from === 'gaps' && gaps.length ) {
		dropped.push( { part: 'gaps', count: gaps.length } );
	}
	if ( ! used.answers && answers.length ) {
		dropped.push( { part: 'answers', count: answers.length } );
	}
	if ( ! used.number && number ) {
		dropped.push( { part: 'number', count: 1 } );
	}
	if (
		zones.length &&
		! ( ZONED.includes( from ) && ZONED.includes( to ) )
	) {
		dropped.push( { part: 'zones', count: zones.length } );
	}
	if (
		from === 'mark' &&
		to !== 'mark' &&
		String( a.passage || '' ) !== ''
	) {
		dropped.push( { part: 'passage', count: 1 } );
	}

	next.text = text;
	if ( to === 'essay' || to === 'rating' ) {
		// Essays and ratings are never timed (M4C-D04).
		next.timeLimit = null;
	}
	const converted = { ...a, ...next };
	const all = [];
	for ( const code of [
		...todo,
		...questionTodo( converted, { survey } ),
	] ) {
		if ( ! all.includes( code ) ) {
			all.push( code );
		}
	}
	return {
		allowed: true,
		reason: '',
		attributes: converted,
		kept: { parts, uuids },
		dropped,
		todo: all,
	};
}

/**
 * The pending to-dos that still apply to a question of a type (PENDING_TODOS), in their order.
 *
 * @param {string[]} codes Pending codes.
 * @param {string}   type  The question's type now.
 * @return {string[]} Codes.
 */
export function pendingFor( codes, type ) {
	return list( codes ).filter(
		( code ) =>
			PENDING_TODOS[ code ] && PENDING_TODOS[ code ].includes( type )
	);
}

/**
 * The pending to-dos of a conversion's result (the ones questionTodo() cannot see).
 *
 * @param {string[]} todo convertQuestion() to-dos.
 * @return {string[]} Pending codes.
 */
export function pendingOf( todo ) {
	return list( todo ).filter( ( code ) => code in PENDING_TODOS );
}
