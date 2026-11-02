/**
 * The Quiz form (W2 cb1; lazy chunk course-builder-kind-quiz): the quiz's settings through R278 (each field on its
 * own, against the settings' `rev`), the number of its questions and a link to the question editor (the quiz's block
 * editor; a builder version of question authoring is a later plan, COURSE-BUILDER-PLAN §8).
 */
import { useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ROUTES } from '../contract';
import { NumberInput, ToggleField } from '../../kit/fields';
import { DurationField } from '../../kit/duration';
import { SelectField } from '../../kit/select-field';
import { writeField } from './common';

/**
 * The form.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.api      Api.
 * @param {Object}   props.pane     R272 answer.
 * @param {Object}   props.unit     Unit header.
 * @param {Function} props.setForm  ( fields ).
 * @param {Function} props.reload   ().
 * @param {Object}   props.tracker  The pane's rev tracker.
 * @param {boolean}  props.readOnly Another language.
 * @return {Element} Form.
 */
export default function QuizForm( {
	api,
	pane,
	unit,
	setForm,
	reload,
	tracker,
	readOnly,
} ) {
	const quiz = pane.form.quiz || { settings: {}, questions: 0, rev: '' };
	const s = quiz.settings;
	const seen = useRef( false );
	if ( ! seen.current ) {
		seen.current = true;
		tracker.seen( 'quiz', quiz.rev );
	}
	const lang = api.lang;
	const set = ( field, value, label ) => {
		const old = s[ field ];
		const show = ( settings ) => setForm( { quiz: { ...quiz, settings } } );
		show( { ...s, [ field ]: value } );
		// The "none" values of R278: -1 = any submitted attempt passes, 0 = unlimited attempts or no time limit.
		const wire = ( v ) => {
			if ( null === v || undefined === v ) {
				return (
					{ pass_percent: -1, max_attempts: 0, time_limit_sec: 0 }[
						field
					] ?? v
				);
			}
			return v;
		};
		return writeField( api, {
			label,
			method: 'PUT',
			path: ROUTES.R278( unit.id ),
			data: { [ field ]: wire( value ) },
			undoData: { [ field ]: wire( old ) },
			tracker,
			revKey: 'quiz',
			reload,
			apply: ( a ) => a && a.settings && setForm( { quiz: a } ),
			show: ( a, back ) =>
				back &&
				( a && a.settings
					? setForm( { quiz: a } )
					: show( { ...s, [ field ]: old } ) ),
		} );
	};
	return (
		<div className="rl-cb-kindform">
			<p className="rl-cb-quiz__questions">
				{ sprintf(
					/* translators: %d: number of questions. */
					_n(
						'%d question',
						'%d questions',
						quiz.questions,
						'rooster-lms'
					),
					quiz.questions
				) }{ ' ' }
				{ unit.edit_url && (
					<a href={ unit.edit_url } target="_blank" rel="noreferrer">
						{ quiz.questions
							? __( 'Edit the questions', 'rooster-lms' )
							: __( 'Add questions', 'rooster-lms' ) }
					</a>
				) }
			</p>
			<SelectField
				name="mode"
				label={ __( 'Kind of quiz', 'rooster-lms' ) }
				options={ [
					{ value: 'graded', label: __( 'Graded', 'rooster-lms' ) },
					{
						value: 'practice',
						label: __( 'Practice', 'rooster-lms' ),
					},
					{ value: 'survey', label: __( 'Survey', 'rooster-lms' ) },
				] }
				value={ s.mode || 'graded' }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'mode',
						v,
						__( 'Change the kind of quiz', 'rooster-lms' )
					)
				}
			/>
			<NumberInput
				name="pass_percent"
				label={ __( 'Pass mark', 'rooster-lms' ) }
				help={ __(
					'Empty: any submitted attempt passes.',
					'rooster-lms'
				) }
				min={ 0 }
				max={ 100 }
				unit="%"
				nullable
				value={ s.pass_percent }
				lang={ lang }
				readOnly={ readOnly || 'survey' === s.mode }
				onCommit={ ( v ) =>
					set(
						'pass_percent',
						v,
						__( 'Change the pass mark', 'rooster-lms' )
					)
				}
			/>
			<NumberInput
				name="max_attempts"
				label={ __( 'Attempts', 'rooster-lms' ) }
				help={ __( 'Empty: unlimited.', 'rooster-lms' ) }
				min={ 1 }
				max={ 65535 }
				nullable
				value={ s.max_attempts }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'max_attempts',
						v,
						__( 'Change the attempts', 'rooster-lms' )
					)
				}
			/>
			<DurationField
				name="time_limit_sec"
				label={ __( 'Time limit', 'rooster-lms' ) }
				help={ __( 'Empty: no limit.', 'rooster-lms' ) }
				value={ s.time_limit_sec }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'time_limit_sec',
						v || null,
						__( 'Change the time limit', 'rooster-lms' )
					)
				}
			/>
			<SelectField
				name="review"
				label={ __( 'After an attempt, learners see', 'rooster-lms' ) }
				options={ [
					{
						value: 'score',
						label: __( 'Their score only', 'rooster-lms' ),
					},
					{
						value: 'answers',
						label: __(
							'Their answers, right or wrong',
							'rooster-lms'
						),
					},
					{
						value: 'full_after_pass',
						label: __(
							'Everything, once they pass',
							'rooster-lms'
						),
					},
					{
						value: 'full',
						label: __(
							'Everything, with the right answers',
							'rooster-lms'
						),
					},
				] }
				value={ s.review || 'answers' }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'review',
						v,
						__( 'Change what learners see', 'rooster-lms' )
					)
				}
			/>
			<ToggleField
				name="shuffle_questions"
				label={ __( 'Shuffle questions', 'rooster-lms' ) }
				checked={ !! s.shuffle_questions }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'shuffle_questions',
						v,
						__( 'Change “shuffle questions”', 'rooster-lms' )
					)
				}
			/>
			<ToggleField
				name="shuffle_options"
				label={ __( 'Shuffle answers', 'rooster-lms' ) }
				checked={ !! s.shuffle_options }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'shuffle_options',
						v,
						__( 'Change “shuffle answers”', 'rooster-lms' )
					)
				}
			/>
			<ToggleField
				name="require_all"
				label={ __( 'Every question required', 'rooster-lms' ) }
				checked={ !! s.require_all }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'require_all',
						v,
						__( 'Change “every question required”', 'rooster-lms' )
					)
				}
			/>
			<ToggleField
				name="retake_after_pass"
				label={ __( 'Retake after passing', 'rooster-lms' ) }
				checked={ !! s.retake_after_pass }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'retake_after_pass',
						v,
						__( 'Change “retake after passing”', 'rooster-lms' )
					)
				}
			/>
			<ToggleField
				name="h5p_counts"
				label={ __(
					'Interactive (H5P) questions count towards the grade',
					'rooster-lms'
				) }
				help={ __(
					'Their score is reported by the learner’s browser; off, they are shown and recorded but weigh nothing.',
					'rooster-lms'
				) }
				checked={ false !== s.h5p_counts }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'h5p_counts',
						v,
						__(
							'Change “interactive questions count”',
							'rooster-lms'
						)
					)
				}
			/>
			<ToggleField
				name="widgets"
				label={ __( 'Interactive widgets', 'rooster-lms' ) }
				help={ __(
					'Choice, true/false, gap, ordering and matching questions render as interactive H5P widgets; each question can override it.',
					'rooster-lms'
				) }
				checked={ false !== s.widgets }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'widgets',
						v,
						__( 'Change “interactive widgets”', 'rooster-lms' )
					)
				}
			/>
		</div>
	);
}
