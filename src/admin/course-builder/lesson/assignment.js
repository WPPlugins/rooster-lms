/**
 * The Assignment form (W2 cb1; lazy chunk course-builder-kind-assignment): MA track Q's assignment settings (PUT
 * units/{unit}/assignment, the whole set each time): tries, time limit, pass mark of a score, a full time limit for
 * each try. The task itself is the lesson's content (Edit content); grading is in the grading queue.
 */
import { __ } from '@wordpress/i18n';
import { ROUTES } from '../contract';
import { NumberInput, ToggleField } from '../../kit/fields';
import { DurationField } from '../../kit/duration';
import { writeField } from './common';

/**
 * The body of the PUT (R-route values: 0 = unlimited tries or no limit, -1 = the grader decides).
 *
 * @param {Object} a Settings {tries, time_limit_sec, pass_percent, retake_reset} (null = none).
 * @return {Object} Body.
 */
export function assignmentBody( a ) {
	return {
		tries: a.tries || 0,
		time_limit_sec: a.time_limit_sec || 0,
		pass_percent:
			null === a.pass_percent || undefined === a.pass_percent
				? -1
				: a.pass_percent,
		retake_reset: !! a.retake_reset,
	};
}

/**
 * The form.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.api      Api.
 * @param {Object}   props.pane     R272 answer.
 * @param {Object}   props.unit     Unit header.
 * @param {Function} props.setForm  ( fields ).
 * @param {boolean}  props.readOnly Another language.
 * @return {Element} Form.
 */
export default function AssignmentForm( {
	api,
	pane,
	unit,
	setForm,
	readOnly,
} ) {
	const a = pane.form.assignment || {};
	const lang = api.lang;
	const set = ( field, value, label ) => {
		const next = { ...a, [ field ]: value };
		setForm( { assignment: next } );
		return writeField( api, {
			label,
			method: 'PUT',
			path: ROUTES.assignment( unit.id ),
			data: assignmentBody( next ),
			undoData: assignmentBody( a ),
			show: ( answer, back ) => back && setForm( { assignment: a } ),
		} );
	};
	return (
		<div className="rl-cb-kindform">
			<NumberInput
				name="tries"
				label={ __( 'Tries', 'rooster-lms' ) }
				help={ __( 'Empty: unlimited.', 'rooster-lms' ) }
				min={ 1 }
				max={ 65535 }
				nullable
				value={ a.tries }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set( 'tries', v, __( 'Change the tries', 'rooster-lms' ) )
				}
			/>
			<DurationField
				name="time_limit_sec"
				label={ __( 'Time limit of a try', 'rooster-lms' ) }
				help={ __( 'Empty: no limit.', 'rooster-lms' ) }
				value={ a.time_limit_sec }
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
			<NumberInput
				name="pass_percent"
				label={ __( 'Pass mark of a score', 'rooster-lms' ) }
				help={ __(
					'Empty: the grader decides pass or fail.',
					'rooster-lms'
				) }
				min={ 0 }
				max={ 100 }
				unit="%"
				nullable
				value={ a.pass_percent }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'pass_percent',
						v,
						__( 'Change the pass mark', 'rooster-lms' )
					)
				}
			/>
			<ToggleField
				name="retake_reset"
				label={ __( 'Full time for each try', 'rooster-lms' ) }
				checked={ !! a.retake_reset }
				lang={ lang }
				readOnly={ readOnly }
				onCommit={ ( v ) =>
					set(
						'retake_reset',
						v,
						__( 'Change “full time for each try”', 'rooster-lms' )
					)
				}
			/>
		</div>
	);
}
