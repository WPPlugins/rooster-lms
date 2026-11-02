/**
 * The quiz editor's store rooster-lms/quiz-impact (M4B-PLAN 10): the R59 answer for the edited content (what a save
 * would version), the R60 answer for the saved quiz (its questions with their versions and earlier answers, the
 * quiz mode, pending re-evaluations), the R61 answers of the questions whose Versions panel was opened, and the
 * pending to-dos of "Change type…" per block. The editor plugin (question/impact.js) fills it on quiz posts only;
 * the question block reads it. Editors' data only: nothing here reaches a learner.
 */
import { createReduxStore, register, select } from '@wordpress/data';

export const STORE_NAME = 'rooster-lms/quiz-impact';

const DEFAULT_STATE = {
	impact: null,
	impactStatus: 'idle',
	quiz: null,
	quizStatus: 'idle',
	versions: {},
	versionsStatus: {},
	pending: {},
};

const actions = {
	setImpact( impact ) {
		return { type: 'SET_IMPACT', impact };
	},
	setImpactStatus( status ) {
		return { type: 'SET_IMPACT_STATUS', status };
	},
	setQuiz( quiz ) {
		return { type: 'SET_QUIZ', quiz };
	},
	setQuizStatus( status ) {
		return { type: 'SET_QUIZ_STATUS', status };
	},
	setVersions( questionId, versions ) {
		return { type: 'SET_VERSIONS', questionId, versions };
	},
	setVersionsStatus( questionId, status ) {
		return { type: 'SET_VERSIONS_STATUS', questionId, status };
	},
	forgetVersions() {
		return { type: 'FORGET_VERSIONS' };
	},
	addPending( clientId, codes ) {
		return { type: 'ADD_PENDING', clientId, codes };
	},
	clearPending( clientId, code = null ) {
		return { type: 'CLEAR_PENDING', clientId, code };
	},
};

/**
 * Reducer.
 *
 * @param {Object} state  State.
 * @param {Object} action Action.
 * @return {Object} State.
 */
function reducer( state = DEFAULT_STATE, action ) {
	switch ( action.type ) {
		case 'SET_IMPACT':
			return { ...state, impact: action.impact, impactStatus: 'ready' };
		case 'SET_IMPACT_STATUS':
			return { ...state, impactStatus: action.status };
		case 'SET_QUIZ':
			return { ...state, quiz: action.quiz, quizStatus: 'ready' };
		case 'SET_QUIZ_STATUS':
			return { ...state, quizStatus: action.status };
		case 'SET_VERSIONS':
			return {
				...state,
				versions: {
					...state.versions,
					[ action.questionId ]: action.versions,
				},
				versionsStatus: {
					...state.versionsStatus,
					[ action.questionId ]: 'ready',
				},
			};
		case 'SET_VERSIONS_STATUS':
			return {
				...state,
				versionsStatus: {
					...state.versionsStatus,
					[ action.questionId ]: action.status,
				},
			};
		case 'FORGET_VERSIONS':
			return { ...state, versions: {}, versionsStatus: {} };
		case 'ADD_PENDING': {
			const now = state.pending[ action.clientId ] || [];
			const next = [ ...now ];
			for ( const code of action.codes || [] ) {
				if ( ! next.includes( code ) ) {
					next.push( code );
				}
			}
			return {
				...state,
				pending: { ...state.pending, [ action.clientId ]: next },
			};
		}
		case 'CLEAR_PENDING': {
			const now = state.pending[ action.clientId ] || [];
			const next =
				action.code === null
					? []
					: now.filter( ( code ) => code !== action.code );
			if ( next.length === now.length ) {
				return state;
			}
			return {
				...state,
				pending: { ...state.pending, [ action.clientId ]: next },
			};
		}
		default:
			return state;
	}
}

const NO_CODES = [];

const selectors = {
	getImpact( state ) {
		return state.impact;
	},
	getImpactStatus( state ) {
		return state.impactStatus;
	},
	/**
	 * The R59 entry of a question by UUID, or null.
	 *
	 * @param {Object} state State.
	 * @param {string} uuid  Question UUID.
	 * @return {Object|null} Entry.
	 */
	getImpactFor( state, uuid ) {
		const questions = state.impact && state.impact.questions;
		if ( ! Array.isArray( questions ) || ! uuid ) {
			return null;
		}
		return questions.find( ( q ) => q.uuid === uuid ) || null;
	},
	/**
	 * The R59 problem of the n-th question block, or null.
	 *
	 * @param {Object} state State.
	 * @param {number} index Block index among the post's question blocks.
	 * @return {Object|null} Problem {code, index}.
	 */
	getProblemAt( state, index ) {
		const problems = state.impact && state.impact.problems;
		if ( ! Array.isArray( problems ) || index < 0 ) {
			return null;
		}
		return problems.find( ( p ) => p.index === index ) || null;
	},
	getQuiz( state ) {
		return state.quiz;
	},
	getQuizStatus( state ) {
		return state.quizStatus;
	},
	/**
	 * The R60 question of a UUID (a saved question), or null.
	 *
	 * @param {Object} state State.
	 * @param {string} uuid  Question UUID.
	 * @return {Object|null} Question.
	 */
	getSavedQuestion( state, uuid ) {
		const questions = state.quiz && state.quiz.questions;
		if ( ! Array.isArray( questions ) || ! uuid ) {
			return null;
		}
		return questions.find( ( q ) => q.uuid === uuid ) || null;
	},
	/**
	 * The quiz's mode slug (graded, practice, survey), '' before R60 answered.
	 *
	 * @param {Object} state State.
	 * @return {string} Mode.
	 */
	getMode( state ) {
		return ( state.quiz && state.quiz.mode ) || '';
	},
	/**
	 * The quiz's default time per question in seconds (the QUIZ level of its policy; M4c), null when untimed or not
	 * known (R60 without it).
	 *
	 * @param {Object} state State.
	 * @return {number|null} Seconds.
	 */
	getQuestionTimeSec( state ) {
		const value = state.quiz && state.quiz.question_time_sec;
		return typeof value === 'number' && value > 0 ? value : null;
	},
	/**
	 * Whether the post is a translation of the quiz (R60 is_home false, or R59 status translation).
	 *
	 * @param {Object} state State.
	 * @return {boolean} Whether it is.
	 */
	isTranslation( state ) {
		if ( state.impact && state.impact.status === 'translation' ) {
			return true;
		}
		return !! (
			state.quiz &&
			state.quiz.unit_id > 0 &&
			state.quiz.is_home === false
		);
	},
	getVersions( state, questionId ) {
		return state.versions[ questionId ] || null;
	},
	getVersionsStatus( state, questionId ) {
		return state.versionsStatus[ questionId ] || 'idle';
	},
	getPending( state, clientId ) {
		return state.pending[ clientId ] || NO_CODES;
	},
};

export const store = createReduxStore( STORE_NAME, {
	reducer,
	actions,
	selectors,
} );

// One registration per page, whichever module loads first.
if ( ! select( STORE_NAME ) ) {
	register( store );
}
