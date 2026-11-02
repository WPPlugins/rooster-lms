/**
 * The questions designer's model (design/QUESTIONS-DESIGNER.md QD-D02): the quiz, its questions by UUID with the rev
 * each one was last seen with, the order, the categories and the copy targets, as the boot and every answer give
 * them; AQ T1: the active skills (the skill picker) and the extra metadata fields. Subscribers (the editor) are told
 * after each change. No DOM, no network.
 */
import { positionsOf } from './helpers';

/**
 * A model.
 *
 * @param {Object} boot The boot (QuestionsController::index_payload()).
 * @return {Object} Model.
 */
export function createModel( boot ) {
	const state = {
		quiz: boot.quiz || {},
		categories: Array.isArray( boot.categories ) ? boot.categories : [],
		targets: Array.isArray( boot.targets ) ? boot.targets : [],
		// AQ T1 (plan §4.3): the skill picker and the extra fields (rooster_lms_question_metadata_fields).
		skills: Array.isArray( boot.skills ) ? boot.skills : [],
		fields: Array.isArray( boot.fields ) ? boot.fields : [],
		questions: new Map(),
		order: Array.isArray( boot.order ) ? boot.order.slice() : [],
	};
	( boot.questions || [] ).forEach( ( q ) =>
		state.questions.set( String( q.uuid ).toLowerCase(), q )
	);
	const listeners = new Set();
	const emit = () => listeners.forEach( ( fn ) => fn() );
	const positions = () => {
		const at = positionsOf( state.order );
		state.questions.forEach( ( q, uuid ) => {
			if ( at[ uuid ] && q.position !== at[ uuid ] ) {
				state.questions.set( uuid, { ...q, position: at[ uuid ] } );
			}
		} );
	};
	return {
		quiz: () => state.quiz,
		setQuiz( quiz ) {
			state.quiz = { ...state.quiz, ...( quiz || {} ) };
			emit();
		},
		categories: () => state.categories,
		setCategories( list ) {
			state.categories = Array.isArray( list ) ? list : [];
			emit();
		},
		/**
		 * A category's name ('' for none / unknown).
		 *
		 * @param {number} id Category.
		 * @return {string} Name.
		 */
		categoryName( id ) {
			const c = state.categories.find(
				( x ) => Number( x.id ) === Number( id )
			);
			return c ? String( c.name || '' ) : '';
		},
		targets: () => state.targets,
		skills: () => state.skills,
		fields: () => state.fields,
		order: () => state.order.slice(),
		get: ( uuid ) =>
			state.questions.get( String( uuid || '' ).toLowerCase() ) || null,
		all: () =>
			state.order
				.map( ( u ) =>
					state.questions.get( String( u ).toLowerCase() )
				)
				.filter( Boolean ),
		rev: ( uuid ) => {
			const q = state.questions.get( String( uuid || '' ).toLowerCase() );
			return q && q.rev ? String( q.rev ) : '';
		},
		/**
		 * Puts a question (an answer's, or an optimistic copy).
		 *
		 * @param {Object} question Question.
		 */
		set( question ) {
			if ( ! question || ! question.uuid ) {
				return;
			}
			const uuid = String( question.uuid ).toLowerCase();
			state.questions.set( uuid, { ...question, uuid } );
			if ( ! state.order.includes( uuid ) ) {
				state.order.push( uuid );
				positions();
			}
			emit();
		},
		remove( uuid ) {
			uuid = String( uuid || '' ).toLowerCase();
			state.questions.delete( uuid );
			state.order = state.order.filter( ( u ) => u !== uuid );
			positions();
			emit();
		},
		/**
		 * The order after a write (every position follows).
		 *
		 * @param {Array<string>} order UUIDs.
		 */
		setOrder( order ) {
			if ( ! Array.isArray( order ) ) {
				return;
			}
			state.order = order.map( ( u ) => String( u ).toLowerCase() );
			positions();
			emit();
		},
		subscribe( fn ) {
			listeners.add( fn );
			return () => listeners.delete( fn );
		},
	};
}
