/**
 * The questions designer's pure helpers (design/QUESTIONS-DESIGNER.md QD-D02, QD-D03, QD-D07): row ids ↔ UUIDs, the
 * neighbours of a moved row (what the order route takes), the order applied to the rows' # cells, the stale-write
 * decision, the type conversion on top of the blocks' shared rules, option edits, and small texts. No DOM, no network.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	convertQuestion,
	questionTodo,
} from '../../blocks/shared/question-convert';
import { newUuid, syncGaps } from '../../blocks/shared/question-helpers';
import { todoText as blockTodoText } from '../../blocks/shared/question-texts';

/** The block's type slugs in menu order (rating last: surveys only). */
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
	'rating',
];

/** Types whose answer key is a list of options. */
export const OPTION_TYPES = [ 'single', 'multiple', 'truefalse', 'order' ];

/** The error code of a stale write (CourseBuilder\Rev::STALE). */
export const STALE = 'rooster_lms_stale';

/**
 * The tree row id of a question.
 *
 * @param {string} uuid UUID.
 * @return {string} Row id.
 */
export function rowId( uuid ) {
	return 'q' + String( uuid || '' ).toLowerCase();
}

/**
 * The UUID of a question row id ('' for a head or anything else).
 *
 * @param {string} id Row id.
 * @return {string} UUID.
 */
export function uuidOf( id ) {
	const m = /^q([0-9a-f-]{36})$/i.exec( String( id || '' ) );
	return m ? m[ 1 ].toLowerCase() : '';
}

/**
 * The tree row id of a category head.
 *
 * @param {number|string} category Category (0 = none).
 * @return {string} Row id.
 */
export function headId( category ) {
	return 'c' + ( Number( category ) || 0 );
}

/**
 * The category of a head row id (0 = none, -1 = not a head).
 *
 * @param {string} id Row id.
 * @return {number} Category.
 */
export function categoryOf( id ) {
	const m = /^c(\d+)$/.exec( String( id || '' ) );
	return m ? Number( m[ 1 ] ) : -1;
}

/**
 * The body of the order route for a move (QD-D03): the moved UUID, its new category and the sibling before / after
 * its new place (UUIDs, '' when none), from the tree's sibling list after the move.
 *
 * @param {Object}        op       The tree's move op {id, parent, position, order}.
 * @param {Array<string>} siblings The new parent's children (row ids) after the move.
 * @return {{uuid: string, category: number, after: string, before: string}} Body.
 */
export function moveBody( op, siblings ) {
	const list = ( siblings || [] ).map( uuidOf ).filter( Boolean );
	const uuid = uuidOf( op.id );
	const at = list.indexOf( uuid );
	return {
		uuid,
		category: Math.max( 0, categoryOf( op.parent ) ),
		after: at > 0 ? list[ at - 1 ] : '',
		before: at >= 0 && at < list.length - 1 ? list[ at + 1 ] : '',
	};
}

/**
 * The positions (1-based) by UUID of an order list.
 *
 * @param {Array<string>} order UUIDs in quiz order.
 * @return {Object<string, number>} UUID → position.
 */
export function positionsOf( order ) {
	const out = {};
	( order || [] ).forEach( ( uuid, i ) => {
		out[ String( uuid ).toLowerCase() ] = i + 1;
	} );
	return out;
}

/**
 * Whether a REST error is a stale write (409 rooster_lms_stale).
 *
 * @param {Object} error Error.
 * @return {boolean} Stale.
 */
export function isStale( error ) {
	return Boolean(
		error &&
			( STALE === error.code ||
				( error.data && 409 === Number( error.data.status ) ) )
	);
}

/**
 * The question of a stale answer's value ({question, rows} or the question itself).
 *
 * @param {Object} error Error.
 * @return {Object|null} Question.
 */
export function staleQuestion( error ) {
	const value = error && error.data && error.data.value;
	if ( ! value ) {
		return null;
	}
	return value.question || ( value.uuid ? value : null );
}

/**
 * The rows of a stale answer's value ([] when none).
 *
 * @param {Object} error Error.
 * @return {Array} Rows.
 */
export function staleRows( error ) {
	const value = error && error.data && error.data.value;
	return value && Array.isArray( value.rows ) ? value.rows : [];
}

/**
 * A type change (QD-D07): the attributes converted with the blocks' shared rules (what "Change type…" does in the
 * block editor), or null with the reason when the conversion is not allowed.
 *
 * @param {Object}  question Question (block attributes).
 * @param {string}  to       New type.
 * @param {Object}  labels   Labels for new options ({ trueLabel, falseLabel }).
 * @param {boolean} survey   Whether the quiz is a survey.
 * @return {{patch: Object|null, reason: string, todo: Array<string>}} Result.
 */
export function convertType( question, to, labels = {}, survey = false ) {
	const result = convertQuestion( question, to, labels, newUuid, { survey } );
	if ( ! result.allowed ) {
		return { patch: null, reason: result.reason || 'bad_type', todo: [] };
	}
	const patch = {};
	Object.keys( result.attributes || {} ).forEach( ( key ) => {
		if ( 'uuid' !== key ) {
			patch[ key ] = result.attributes[ key ];
		}
	} );
	patch.qtype = to;
	return { patch, reason: '', todo: result.todo || [] };
}

/**
 * The to-dos of a question (the blocks' questionTodo()). Owner 2026-10-22: an interactive (H5P) question has none
 * (its content is the answer key; questionTodo() read it as a single choice and asked for options).
 *
 * @param {Object}  question Question.
 * @param {boolean} survey   Whether the quiz is a survey.
 * @return {Array<string>} Codes.
 */
export function todosOf( question, survey = false ) {
	const q = question || {};
	if ( 'h5p' === ( q.qtype || q.type ) ) {
		return [];
	}
	return questionTodo( q, { survey } );
}

/**
 * The gaps synced with the markers of a text (one per [[n]]).
 *
 * @param {Array}  gaps Gaps.
 * @param {string} text Text.
 * @return {Array} Gaps.
 */
export function gapsFor( gaps, text ) {
	return syncGaps( gaps || [], text || '' );
}

/**
 * An options list with one option changed; for single choice and true/false a newly correct option makes the others
 * wrong.
 *
 * @param {Array}  options Options.
 * @param {number} index   Which.
 * @param {Object} patch   Fields.
 * @param {string} type    Question type.
 * @return {Array} Options.
 */
export function setOption( options, index, patch, type ) {
	const one = 'single' === type || 'truefalse' === type;
	return ( options || [] ).map( ( row, i ) => {
		if ( i === index ) {
			return { ...row, ...patch };
		}
		if ( one && true === patch.correct ) {
			return { ...row, correct: false };
		}
		return row;
	} );
}

/**
 * A new, empty option.
 *
 * @param {boolean} [correct] Whether it is correct.
 * @return {Object} Option.
 */
export function newOption( correct = false ) {
	return { uuid: newUuid(), label: '', correct };
}

/**
 * A new, empty pair.
 *
 * @return {Object} Pair.
 */
export function newPair() {
	return { uuid: newUuid(), label: '', matchUuid: newUuid(), matchLabel: '' };
}

/**
 * A list with an entry moved.
 *
 * @param {Array}  list List.
 * @param {number} from From.
 * @param {number} to   To.
 * @return {Array} List.
 */
export function moved( list, from, to ) {
	const out = ( list || [] ).slice();
	if ( from < 0 || from >= out.length || to < 0 || to >= out.length ) {
		return out;
	}
	const [ entry ] = out.splice( from, 1 );
	out.splice( to, 0, entry );
	return out;
}

/**
 * Points as the server stores them: 0..100, two decimals; '' or garbage → null (keep).
 *
 * @param {string|number} value Value.
 * @return {number|null} Points.
 */
export function pointsOf( value ) {
	const n = parseFloat( String( value ).replace( ',', '.' ) );
	if ( Number.isNaN( n ) ) {
		return null;
	}
	return Math.round( Math.max( 0, Math.min( 100, n ) ) * 100 ) / 100;
}

/**
 * The lines of a textarea as accepted answers (trimmed, unique, non-empty).
 *
 * @param {string} text Text.
 * @return {Array<string>} Answers.
 */
export function linesOf( text ) {
	const out = [];
	String( text || '' )
		.split( /\r?\n/ )
		.forEach( ( line ) => {
			const v = line.trim();
			if ( v && ! out.includes( v ) ) {
				out.push( v );
			}
		} );
	return out;
}

/**
 * A numeric answer from its two fields, or null.
 *
 * @param {string} value     Value.
 * @param {string} tolerance Tolerance.
 * @return {Object|null} {value, tolerance}.
 */
export function numberOf( value, tolerance ) {
	const v = parseFloat( String( value ?? '' ).replace( ',', '.' ) );
	if ( Number.isNaN( v ) ) {
		return null;
	}
	const t = parseFloat( String( tolerance ?? '' ).replace( ',', '.' ) );
	return { value: v, tolerance: Number.isNaN( t ) ? 0 : Math.abs( t ) };
}

/**
 * The type's label.
 *
 * @param {string} type Type slug.
 * @return {string} Label.
 */
export function typeLabel( type ) {
	switch ( type ) {
		case 'multiple':
			return __( 'Multiple choice', 'rooster-lms' );
		case 'truefalse':
			return __( 'True or false', 'rooster-lms' );
		case 'gaps':
			return __( 'Fill the gaps', 'rooster-lms' );
		case 'short':
			return __( 'Short answer', 'rooster-lms' );
		case 'order':
			return __( 'Ordering', 'rooster-lms' );
		case 'match':
			return __( 'Matching', 'rooster-lms' );
		case 'essay':
			return __( 'Essay', 'rooster-lms' );
		case 'h5p':
			return __( 'Interactive (H5P)', 'rooster-lms' );
		case 'hotspot':
			return __( 'Hotspot', 'rooster-lms' );
		case 'label':
			return __( 'Label the image', 'rooster-lms' );
		case 'mark':
			return __( 'Mark the words', 'rooster-lms' );
		case 'rating':
			return __( 'Rating', 'rooster-lms' );
		default:
			return __( 'Single choice', 'rooster-lms' );
	}
}

/**
 * The label of a field change for the Undo toast ("Change “Points”").
 *
 * @param {string} field Field label.
 * @return {string} Label.
 */
export function changeLabel( field ) {
	return sprintf(
		/* translators: %s: field name. */
		__( 'Change “%s”', 'rooster-lms' ),
		field
	);
}

/**
 * The texts of the to-do codes the editor shows (the blocks' texts cover more: these are the ones a question of the
 * designer can have).
 *
 * @param {string}  code   Code.
 * @param {boolean} survey Whether the quiz is a survey.
 * @return {string} Text.
 */
export function todoText( code, survey ) {
	switch ( code ) {
		case 'text':
			return __( 'Write the question text.', 'rooster-lms' );
		case 'options':
			return __( 'Add at least two options.', 'rooster-lms' );
		case 'correct':
			return survey
				? __(
						'Mark the right option (optional in a survey).',
						'rooster-lms'
				  )
				: __( 'Mark the right option.', 'rooster-lms' );
		case 'pairs':
			return __( 'Add at least one pair.', 'rooster-lms' );
		case 'gaps':
			return __(
				'Put [[1]], [[2]] … in the text where the gaps go, once each.',
				'rooster-lms'
			);
		case 'answers':
			return __(
				'List at least one accepted answer, or a number.',
				'rooster-lms'
			);
		case 'labels':
			return __( 'Fill in every option.', 'rooster-lms' );
		default:
			// The blocks' codes (questionTodo(): add_options, mark_one_correct …) have their texts there.
			return blockTodoText( code, survey );
	}
}
