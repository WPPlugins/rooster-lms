/**
 * AQ T1 (Adaptive Quiz plan §4.3): a question's authored metadata in the editor. The header row (on top of the Question
 * section, in the list and the table's editor alike): difficulty as a segmented 1–5 control (blank = not set) and the
 * skill as a combobox over the active skills (blank = inherit from the question's category, its skill named, greyed).
 * The Metadata part ("More" in the list, a section in the editor): the expected time (blank = derived; the derived
 * value, computed by the server, is the placeholder), the variant family (another question of this quiz; a variant
 * takes that question's difficulty and skill), "This changes what the question asks" (saved questions only: a new
 * version whose calibration starts again) and the extra fields Rooster LMS Pro adds through
 * rooster_lms_question_metadata_fields (the payload's `fields`; their values live in the block's `extra`). A suspended
 * (quarantined) question says so, with Release. Every field saves itself through ctx.patch( fields, label ).
 */
import { Suspense, lazy, useId } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { FieldRow } from '../kit/fields';
import { SelectField } from '../kit/select-field';
import { Button, Notice, cx } from '../kit/ui';
import { chromeUi } from '../kit/chrome-kit';
import { changeLabel } from './helpers';

// The Metadata section's fields are their own chunk (AQ P0 integration: the course builder's questions chunk keeps
// its 30 KB gzip budget with T1's and T3's additions together; SB\BundleBudgetTest).
const LazySection = lazy( () =>
	import( /* webpackChunkName: "questions-metadata" */ './metadata-section' )
);

/** The difficulties an author may set (0 = not set). */
export const DIFFICULTIES = Object.freeze( [ 1, 2, 3, 4, 5 ] );

/**
 * A difficulty's name.
 *
 * @param {number} n 0–5.
 * @return {string} Name.
 */
export function difficultyLabel( n ) {
	switch ( Number( n ) || 0 ) {
		case 1:
			return __( 'Very easy', 'rooster-lms' );
		case 2:
			return __( 'Easy', 'rooster-lms' );
		case 3:
			return __( 'Medium', 'rooster-lms' );
		case 4:
			return __( 'Hard', 'rooster-lms' );
		case 5:
			return __( 'Very hard', 'rooster-lms' );
		default:
			return __( 'Not set', 'rooster-lms' );
	}
}

/**
 * A skill's label with its path ("Maths › Fractions").
 *
 * @param {Object} skill {name, path}.
 * @return {string} Label.
 */
export function skillLabel( skill ) {
	if ( ! skill ) {
		return '';
	}
	return skill.path ? skill.path + ' › ' + skill.name : String( skill.name );
}

/**
 * The skill a question inherits: its category's default skill (the skills' `cats`, so a category just changed is
 * followed at once), else the server's `inherited_skill`; null for none.
 *
 * @param {Object}        question The question.
 * @param {Array<Object>} skills   The active skills.
 * @return {Object|null} Skill.
 */
export function inheritedSkill( question, skills ) {
	const list = Array.isArray( skills ) ? skills : [];
	const category = Number( question && question.category ) || 0;
	if ( category > 0 ) {
		const byCategory = list.find(
			( s ) => Array.isArray( s.cats ) && s.cats.includes( category )
		);
		if ( byCategory ) {
			return byCategory;
		}
		const id = Number( question.inherited_skill ) || 0;
		return list.find( ( s ) => Number( s.id ) === id ) || null;
	}
	return null;
}

/**
 * The family's first question of a variant (the payload's `family` names it), or null.
 *
 * @param {Object} question The question.
 * @param {Object} model    The model.
 * @return {Object|null} The head.
 */
export function familyHead( question, model ) {
	const uuid = String( ( question && question.family ) || '' );
	return uuid && model ? model.get( uuid ) : null;
}

/**
 * The values of the extra fields as an object (the server answers [] for none).
 *
 * @param {*} extra The question's `extra`.
 * @return {Object} Values.
 */
export function extraOf( extra ) {
	return extra && 'object' === typeof extra && ! Array.isArray( extra )
		? extra
		: {};
}

/**
 * The extra values with one field set ('' / null / false take it out).
 *
 * @param {*}      extra The question's `extra`.
 * @param {string} key   The field.
 * @param {*}      value Its value.
 * @return {Object} Values.
 */
export function withExtra( extra, key, value ) {
	const next = { ...extraOf( extra ) };
	if (
		'' === value ||
		null === value ||
		undefined === value ||
		false === value
	) {
		delete next[ key ];
	} else {
		next[ key ] = value;
	}
	return next;
}

/**
 * A segmented control (radios drawn as segments): the admin chrome's on a chrome screen (Fields::segmented()'s
 * markup), the kit's look elsewhere.
 *
 * @param {Object}        props               Props.
 * @param {string}        props.id            Id of the group.
 * @param {string}        props.label         Accessible name.
 * @param {string}        props.value         Current value.
 * @param {Array<Object>} props.options       [{value, label, title?}].
 * @param {Function}      props.onChange      ( value ).
 * @param {boolean}       [props.disabled]    Read only.
 * @param {string}        [props.describedBy] Description ids.
 * @return {Element} Group.
 */
export function Segmented( {
	id,
	label,
	value,
	options,
	onChange,
	disabled = false,
	describedBy,
} ) {
	const kit = !! chromeUi();
	const name = id + '-choice';
	return (
		<span
			className={
				kit
					? 'rooster-admin-segmented is-choice'
					: cx( 'rl-qd-seg', disabled && 'is-disabled' )
			}
			role="radiogroup"
			id={ id }
			aria-label={ label }
			aria-describedby={ describedBy }
			aria-disabled={ disabled || undefined }
		>
			{ options.map( ( o ) => (
				<label
					key={ String( o.value ) }
					className={
						kit
							? 'rooster-admin-segmented__option'
							: 'rl-qd-seg__option'
					}
					htmlFor={ id + '-' + String( o.value ) }
					title={ o.title || undefined }
				>
					<input
						id={ id + '-' + String( o.value ) }
						type="radio"
						name={ name }
						value={ String( o.value ) }
						checked={ String( value ) === String( o.value ) }
						disabled={ disabled }
						onChange={ () => onChange( o.value ) }
					/>
					<span
						className={
							kit
								? 'rooster-admin-segmented__text'
								: 'rl-qd-seg__text'
						}
					>
						{ o.label }
					</span>
				</label>
			) ) }
		</span>
	);
}

/**
 * The header row: difficulty and skill (not in a survey: a questionnaire measures nothing).
 *
 * @param {Object} ctx The sections' context.
 * @return {Element|null} Row.
 */
export function MetaHeader( ctx ) {
	const { question, patch, model, survey, lang } = ctx;
	const group = useId();
	if ( survey ) {
		return null;
	}
	const head = familyHead( question, model );
	const skills = model.skills ? model.skills() : [];
	const own = Number( question.skill ) || 0;
	const inherited = inheritedSkill( question, skills );
	const known = skills.some( ( s ) => Number( s.id ) === own );
	const options = skills.map( ( s ) => ( {
		value: String( s.id ),
		label: skillLabel( s ),
	} ) );
	if ( own > 0 && ! known ) {
		// A skill archived or deleted since: shown until another is chosen.
		options.push( {
			value: String( own ),
			label: __( '(a skill no longer offered)', 'rooster-lms' ),
		} );
	}
	const inheritLabel = inherited
		? sprintf(
				/* translators: %s: skill name. */
				__( 'From the category: %s', 'rooster-lms' ),
				skillLabel( inherited )
		  )
		: __( 'None (the category has no skill)', 'rooster-lms' );
	const lockedHelp = head
		? sprintf(
				/* translators: %d: number of the family's first question. */
				__(
					'A variant has the difficulty and skill of question %d, the first of its family.',
					'rooster-lms'
				),
				Number( head.position ) || 0
		  )
		: '';
	return (
		<div
			className={ cx( 'rl-qd-meta', head && 'is-variant' ) }
			data-rl-qd-meta
		>
			<FieldRow
				label={ __( 'Difficulty', 'rooster-lms' ) }
				name="difficulty"
				lang={ lang }
				help={
					lockedHelp ||
					__(
						'As you judge it: 1 very easy, 3 medium, 5 very hard. Not set reads as medium.',
						'rooster-lms'
					)
				}
			>
				{ ( { describedBy } ) => (
					<Segmented
						id={ group }
						label={ __( 'Difficulty', 'rooster-lms' ) }
						value={ String( Number( question.difficulty ) || 0 ) }
						disabled={ !! head }
						describedBy={ describedBy }
						options={ [
							{
								value: '0',
								label: __( 'Not set', 'rooster-lms' ),
							},
						].concat(
							DIFFICULTIES.map( ( n ) => ( {
								value: String( n ),
								label: String( n ),
								title: difficultyLabel( n ),
							} ) )
						) }
						onChange={ ( v ) =>
							patch(
								{ difficulty: Number( v ) || 0 },
								changeLabel( __( 'Difficulty', 'rooster-lms' ) )
							)
						}
					/>
				) }
			</FieldRow>
			<SelectField
				label={ __( 'Skill', 'rooster-lms' ) }
				name="skill"
				lang={ lang }
				className={ cx(
					'rl-qd-meta__skill',
					0 === own && 'is-inherited'
				) }
				options={ [ { value: '0', label: inheritLabel } ].concat(
					options
				) }
				value={ String( own ) }
				number
				readOnly={ !! head }
				onCommit={ ( v ) =>
					patch(
						{ skill: Number( v ) || 0 },
						changeLabel( __( 'Skill', 'rooster-lms' ) )
					)
				}
				help={
					lockedHelp ||
					( 0 === own
						? __(
								'Empty: the skill of the question’s category. Choose one to set the question’s own.',
								'rooster-lms'
						  )
						: '' )
				}
			/>
		</div>
	);
}

/**
 * The Metadata section ("More" in the list, a section in the editor): its fields load with their own chunk.
 *
 * @param {Object} ctx The sections' context.
 * @return {Element} Section.
 */
export function MetadataSection( ctx ) {
	return (
		<Suspense fallback={ null }>
			<LazySection { ...ctx } />
		</Suspense>
	);
}

/**
 * A suspended (quarantined) question: the badge's words and Release (AQ-D17).
 *
 * @param {Object}   props           Props.
 * @param {Object}   props.question  The question.
 * @param {Function} [props.release] () releases it (absent: no action).
 * @return {Element|null} Notice.
 */
export function SuspendedNote( { question, release } ) {
	if ( ! question || 'suspended' !== question.state ) {
		return null;
	}
	return (
		<Notice tone="warning" className="rl-qd-suspended">
			{ __(
				'Suspended: learners are not asked this question (the item review took it out of delivery).',
				'rooster-lms'
			) }
			{ release && (
				<>
					{ ' ' }
					<Button
						size="sm"
						variant="outline"
						className="rl-qd-release"
						onClick={ () => release() }
					>
						{ __( 'Release', 'rooster-lms' ) }
					</Button>
				</>
			) }
		</Notice>
	);
}
