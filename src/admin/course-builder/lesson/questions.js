/**
 * Owner 2026-10-20: a quiz's questions in the Designer (lazy chunk course-builder-questions; the lesson pane's
 * Questions part, the default part of a quiz): the list of the questions designer (src/admin/questions/list.js) over
 * the quiz's questions (GET rooster-lms/v1/quizzes/{unit}/questions), every change saved through the Designer's own
 * save (api.save: the top bar's Undo, Keep mine / Take theirs) on the curriculum tab, as the lesson pane's writes;
 * "Take theirs" reads the questions again. Questions are the default language's (the quiz's home post,
 * QUESTIONS-DESIGNER QD-D05): in a translation the list says so and still edits them.
 */
import {
	useEffect,
	useMemo,
	useReducer,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Skeleton } from '../../kit/frame';
import { Notice } from '../../kit/ui';
import { basePath } from '../../questions/api';
import { createModel } from '../../questions/model';
import { QuestionList } from '../../questions/list';
import { createQuestionWrites } from '../../questions/writes';
import { DrawList, createDraws } from '../../questions/draws';

/**
 * The part.
 *
 * @param {Object}   props           Props.
 * @param {Object}   props.api       CourseBuilderApi.
 * @param {Object}   props.unit      The quiz's unit header.
 * @param {Function} [props.onCount] ( n ) the number of questions, on load and after each change (the tab's badge).
 * @return {Element} Part.
 */
export default function QuestionsPart( { api, unit, onCount } ) {
	const [ state, setState ] = useState( { status: 'loading' } );
	const [ reads, reread ] = useReducer( ( x ) => x + 1, 0 );
	const register = useRef( null );
	useEffect( () => {
		let live = true;
		api.rest( basePath( unit.id ) ).then(
			( answer ) => live && setState( { status: 'ready', answer } ),
			( error ) =>
				live &&
				setState( {
					status: 'error',
					message: ( error && error.message ) || '',
				} )
		);
		return () => {
			live = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once per quiz (and after "Take theirs").
	}, [ unit.id, reads ] );
	const ready = 'ready' === state.status ? state.answer : null;
	const parts = useMemo( () => {
		if ( ! ready ) {
			return null;
		}
		const model = createModel( ready );
		const writes = createQuestionWrites( {
			unit: unit.id,
			model,
			save: ( write ) => api.save( write ),
			opened: ( uuid ) =>
				register.current && register.current.open( uuid ),
			tab: 'curriculum',
			reload: reread,
			// QT S11: the interactive (H5P) types' catalogue; without it "Interactive (H5P)…" listed nothing.
			get: ( path ) => api.rest( path ),
		} );
		// Owner 2026-10-20 (QD item 5): the quiz's bank draws, after its questions.
		const draws = createDraws( {
			unit: unit.id,
			initial: ready.draws || [],
			save: ( write ) => api.save( write ),
			get: ( path ) => api.rest( path ),
			tab: 'curriculum',
			reload: reread,
		} );
		return { model, writes, draws };
		// eslint-disable-next-line react-hooks/exhaustive-deps -- one model per read.
	}, [ ready ] );
	// Owner 2026-10-22: the Questions tab's badge follows adds and deletes (it showed the count read on load).
	useEffect( () => {
		if ( ! parts || ! onCount ) {
			return undefined;
		}
		const tell = () => onCount( parts.model.order().length );
		tell();
		return parts.model.subscribe( tell );
	}, [ parts, onCount ] );
	// Owner 2026-10-22: the interactive types' catalogue is fetched ahead (cached by the writes), so "Interactive
	// (H5P)…" usually opens at once instead of after a request.
	useEffect( () => {
		if ( parts && parts.writes.h5pCatalogue ) {
			parts.writes.h5pCatalogue();
		}
	}, [ parts ] );
	if ( 'error' === state.status ) {
		return (
			<Notice tone="warning">
				{ state.message ||
					__( 'The questions did not load.', 'rooster-lms' ) }
			</Notice>
		);
	}
	if ( ! parts ) {
		return <Skeleton lines={ 4 } />;
	}
	const lang = api.lang || {};
	const other = lang.current && lang.current !== lang.default;
	const name =
		(
			( lang.languages || [] ).find( ( l ) => l.code === lang.default ) ||
			{}
		).name || lang.default;
	return (
		<div className="rl-cb-questions">
			{ other && (
				<Notice tone="info">
					{ sprintf(
						/* translators: %s: the default language's name ("Ελληνικά"). */
						__(
							'The questions are written in %s; their translations are edited in the quiz’s block editor in each language.',
							'rooster-lms'
						),
						name
					) }
				</Notice>
			) }
			<QuestionList
				model={ parts.model }
				writes={ parts.writes }
				boot={ { media: !! api.boot.media } }
				lang={ { ...lang, current: lang.default } }
				say={ api.say }
				register={ register }
				onAddDraw={
					ready.quiz && ready.quiz.bank
						? undefined
						: () => parts.draws.addDraft()
				}
				after={
					ready.quiz && ready.quiz.bank ? null : (
						<DrawList store={ parts.draws } model={ parts.model } />
					)
				}
			/>
		</div>
	);
}
