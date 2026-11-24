/**
 * The question block's editor (M4-PLAN 2.2, 6.1; M4B-PLAN 10): the text on the canvas, the type, points, answer key,
 * matching rules, scoring and explanation in the inspector. UUIDs are made here (crypto.randomUUID()): for a new
 * block, for every new option, pair and gap, and again for a block whose UUID repeats an earlier question of the post
 * (a duplicated block). The server never rewrites the post (M4-D04).
 *
 * M4b: a saved question changes type only through "Change type…" (change-type.js); the block shows what saving would
 * do to its earlier answers (R59 through the rooster-lms/quiz-impact store, filled by impact.js on quiz posts), its
 * unfinished to-dos (questionTodo() and the pending to-dos of a conversion), and a Versions panel (versions-panel.js).
 *
 * M4c (M4C-PLAN 8, 10, 13.1): "Time to answer" (timeLimit, seconds; auto-graded types only, never versioned) with the
 * quiz's default as placeholder; in a survey the rating scale (scale, end labels, self-assessment) and "Required".
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	InspectorControls,
	RichText,
	useBlockProps,
	store as blockEditorStore,
} from '@wordpress/block-editor';
import {
	Button,
	CheckboxControl,
	Notice,
	PanelBody,
	SelectControl,
	TextControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import { parse } from '@wordpress/blocks';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import {
	answersFromLines,
	blocksNeedingUuid,
	gapWords,
	isUuid,
	markersAreValid,
	newUuid,
	nextMarker,
	numberFromFields,
	repairInnerUuids,
	syncGaps,
	groupPairs,
} from '../shared/question-helpers';
import {
	pendingFor,
	pendingOf,
	questionTodo,
} from '../shared/question-convert';
import { STORE_NAME } from '../shared/impact-store';
import {
	problemSentence,
	translationText,
	versionSentence,
} from '../shared/impact-helpers';
import { todoText, typeLabel } from '../shared/question-texts';
import ChangeType from './change-type';
import VersionsPanel from './versions-panel';
import MediaPanel from './media-panel';
import H5PPanel from './h5p-panel';
import { ZoneEditor } from '../shared/zone-editor';
import { MarkEditor } from '../shared/mark-editor';
import PostSelect from '../shared/post-select';

const NAME = 'rooster-lms/question';

/**
 * A textarea of accepted answers, one per line, committed when it loses focus (so new lines can be typed).
 *
 * @param {Object}   props
 * @param {string}   props.label    Label.
 * @param {string}   props.help     Help text.
 * @param {string[]} props.value    Answers.
 * @param {Function} props.onChange Receives the answers.
 */
function LinesControl( { label, help, value, onChange } ) {
	const joined = ( value || [] ).join( '\n' );
	const [ raw, setRaw ] = useState( joined );
	useEffect( () => setRaw( joined ), [ joined ] );
	return (
		<TextareaControl
			__nextHasNoMarginBottom
			label={ label }
			help={ help }
			value={ raw }
			rows={ 3 }
			onChange={ setRaw }
			onBlur={ () => onChange( answersFromLines( raw ) ) }
		/>
	);
}

/**
 * A numeric answer: value and tolerance, committed when a field loses focus; empty value = no numeric answer.
 *
 * @param {Object}      props
 * @param {Object|null} props.value    {value, tolerance} or null.
 * @param {Function}    props.onChange Receives the number or null.
 */
function NumberControl( { value, onChange } ) {
	const [ v, setV ] = useState( value ? String( value.value ) : '' );
	const [ t, setT ] = useState( value ? String( value.tolerance || 0 ) : '' );
	useEffect( () => {
		setV( value ? String( value.value ) : '' );
		setT( value ? String( value.tolerance || 0 ) : '' );
	}, [ value ] );
	const commit = () => onChange( numberFromFields( v, t ) );
	return (
		<div className="rooster-lms-question-row">
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Numeric answer (optional)', 'rooster-lms' ) }
				help={ __(
					'Any number within the tolerance is right, written with a point or a comma.',
					'rooster-lms'
				) }
				value={ v }
				onChange={ setV }
				onBlur={ commit }
				inputMode="decimal"
			/>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Tolerance (±)', 'rooster-lms' ) }
				value={ t }
				onChange={ setT }
				onBlur={ commit }
				inputMode="decimal"
			/>
		</div>
	);
}

/**
 * QT S8 (N5): the Numeric preset's extras: the unit shown after the field and a slider (min, max, step) instead of
 * a bare number field.
 *
 * @param {Object}      props
 * @param {string}      props.unit     Unit.
 * @param {Object|null} props.slider   {min, max, step} or null.
 * @param {Function}    props.onChange Receives {unit} or {slider}.
 */
function NumericExtras( { unit, slider, onChange } ) {
	const s = slider || { min: 0, max: 100, step: 1 };
	const setSlider = ( patch ) => {
		const next = { ...s, ...patch };
		onChange( {
			slider: {
				min: Number( next.min ) || 0,
				max: Number( next.max ) || 0,
				step: Number( next.step ) || 1,
			},
		} );
	};
	return (
		<>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Unit', 'rooster-lms' ) }
				help={ __(
					'Shown after the field (°C, kg, %).',
					'rooster-lms'
				) }
				value={ unit }
				onChange={ ( value ) => onChange( { unitLabel: value } ) }
			/>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Slider', 'rooster-lms' ) }
				help={ __(
					'Learners choose the value with a slider between a minimum and a maximum.',
					'rooster-lms'
				) }
				checked={ !! slider }
				onChange={ ( on ) =>
					onChange( {
						slider: on ? { min: 0, max: 100, step: 1 } : undefined,
					} )
				}
			/>
			{ slider && (
				<div className="rooster-lms-question-row">
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Minimum', 'rooster-lms' ) }
						value={ String( s.min ) }
						onChange={ ( v ) => setSlider( { min: v } ) }
						inputMode="decimal"
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Maximum', 'rooster-lms' ) }
						value={ String( s.max ) }
						onChange={ ( v ) => setSlider( { max: v } ) }
						inputMode="decimal"
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Step', 'rooster-lms' ) }
						value={ String( s.step ) }
						onChange={ ( v ) => setSlider( { step: v } ) }
						inputMode="decimal"
					/>
				</div>
			) }
		</>
	);
}

/**
 * A scale end from an attribute or a select value: 1..10, else the fallback.
 *
 * @param {*}      value    Value.
 * @param {number} fallback Fallback.
 * @return {number} 1..10.
 */
function clampScale( value, fallback ) {
	const n = parseInt( value, 10 );
	return Number.isNaN( n ) ? fallback : Math.max( 1, Math.min( 10, n ) );
}

/**
 * Select options from..to.
 *
 * @param {number} from First.
 * @param {number} to   Last.
 * @return {Array<{label: string, value: string}>} Options.
 */
function scaleOptions( from, to ) {
	const out = [];
	for ( let n = from; n <= to; n++ ) {
		out.push( { label: String( n ), value: String( n ) } );
	}
	return out;
}

/**
 * "Time to answer" in seconds (M4C-PLAN 10): empty = the quiz's default (its placeholder); 5..3600, committed when the
 * field loses focus. Applies when the quiz shows one question at a time.
 *
 * @param {Object}      props
 * @param {number|null} props.value    timeLimit.
 * @param {number|null} props.quizTime The quiz's default time per question (null = untimed or unknown).
 * @param {Function}    props.onChange Receives the seconds or null.
 */
function TimeLimitControl( { value, quizTime, onChange } ) {
	const [ raw, setRaw ] = useState( value ? String( value ) : '' );
	useEffect( () => setRaw( value ? String( value ) : '' ), [ value ] );
	const commit = () => {
		const n = parseInt( raw, 10 );
		onChange(
			Number.isNaN( n ) || n <= 0
				? null
				: Math.max( 5, Math.min( 3600, n ) )
		);
	};
	return (
		<TextControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			type="number"
			min={ 5 }
			max={ 3600 }
			label={ __( 'Time to answer (seconds)', 'rooster-lms' ) }
			placeholder={
				quizTime
					? sprintf(
							/* translators: %d: the quiz's default seconds per question. */
							__( 'Quiz default: %d s', 'rooster-lms' ),
							quizTime
					  )
					: __( 'Quiz default', 'rooster-lms' )
			}
			help={ __(
				'Used when the quiz shows one question at a time. Empty: the quiz’s default. Changing it never creates a new version.',
				'rooster-lms'
			) }
			value={ raw }
			onChange={ setRaw }
			onBlur={ commit }
		/>
	);
}

/**
 * Moves a list entry by one place.
 *
 * @param {Array}  list  List.
 * @param {number} index Entry.
 * @param {number} step  -1 or +1.
 * @return {Array} New list.
 */
function moved( list, index, step ) {
	const to = index + step;
	if ( to < 0 || to >= list.length ) {
		return list;
	}
	const out = list.slice();
	const [ entry ] = out.splice( index, 1 );
	out.splice( to, 0, entry );
	return out;
}

/**
 * The choices editor (single, multiple, true/false; ordering without "correct").
 *
 * @param {Object}   props
 * @param {string}   props.type     Type slug.
 * @param {Array}    props.options  Options.
 * @param {boolean}  props.survey   Whether the quiz is a survey (correct answers optional).
 * @param {Function} props.onChange Receives the options.
 */
function OptionsEditor( { type, options, survey, onChange } ) {
	const list = options || [];
	const isOrder = type === 'order';
	const fixed = type === 'truefalse';
	const set = ( index, patch ) =>
		onChange(
			list.map( ( row, i ) => {
				if ( i === index ) {
					return { ...row, ...patch };
				}
				// Single choice and true/false: one correct option.
				if (
					patch.correct === true &&
					( type === 'single' || type === 'truefalse' )
				) {
					return { ...row, correct: false };
				}
				return row;
			} )
		);
	return (
		<>
			{ isOrder && (
				<p>
					{ __(
						'List the items in the right order; learners see them shuffled.',
						'rooster-lms'
					) }
				</p>
			) }
			{ list.map( ( row, index ) => (
				<div
					className="rooster-lms-question-row"
					key={ row.uuid || index }
				>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={
							isOrder
								? sprintf(
										/* translators: %d: item number in the correct order. */
										__( 'Item %d', 'rooster-lms' ),
										index + 1
								  )
								: sprintf(
										/* translators: %d: option number. */
										__( 'Option %d', 'rooster-lms' ),
										index + 1
								  )
						}
						value={ row.label || '' }
						onChange={ ( label ) => set( index, { label } ) }
					/>
					{ ! isOrder && (
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Feedback (shown in the review)',
								'rooster-lms'
							) }
							value={ row.feedback || '' }
							onChange={ ( feedback ) =>
								set( index, {
									feedback: feedback || undefined,
								} )
							}
						/>
					) }
					<div className="rooster-lms-question-row__buttons">
						{ ! isOrder && (
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __( 'Correct', 'rooster-lms' ) }
								help={
									survey
										? __(
												'Optional in a survey',
												'rooster-lms'
										  )
										: undefined
								}
								checked={ !! row.correct }
								onChange={ ( correct ) =>
									set( index, { correct } )
								}
							/>
						) }
						{ isOrder && (
							<>
								<Button
									size="small"
									variant="secondary"
									disabled={ index === 0 }
									onClick={ () =>
										onChange( moved( list, index, -1 ) )
									}
								>
									{ __( 'Up', 'rooster-lms' ) }
								</Button>
								<Button
									size="small"
									variant="secondary"
									disabled={ index === list.length - 1 }
									onClick={ () =>
										onChange( moved( list, index, 1 ) )
									}
								>
									{ __( 'Down', 'rooster-lms' ) }
								</Button>
							</>
						) }
						{ ! fixed && (
							<Button
								size="small"
								variant="tertiary"
								isDestructive
								onClick={ () =>
									onChange(
										list.filter(
											( _row, i ) => i !== index
										)
									)
								}
							>
								{ __( 'Remove', 'rooster-lms' ) }
							</Button>
						) }
					</div>
				</div>
			) ) }
			{ ! fixed && (
				<Button
					variant="secondary"
					onClick={ () =>
						onChange( [
							...list,
							{ uuid: newUuid(), label: '', correct: false },
						] )
					}
				>
					{ isOrder
						? __( 'Add an item', 'rooster-lms' )
						: __( 'Add an option', 'rooster-lms' ) }
				</Button>
			) }
		</>
	);
}

/**
 * The matching pairs editor: one row per correct pair.
 *
 * @param {Object}   props
 * @param {Array}    props.pairs    Pairs.
 * @param {Function} props.onChange Receives the pairs.
 * @param {boolean}  props.many     QT S9: sort into groups (equal group names share a UUID).
 * @param {Function} props.onMany   Receives the sort-into-groups switch.
 */
function PairsEditor( { pairs, many, onChange, onMany } ) {
	const list = pairs || [];
	const set = ( index, patch ) =>
		onChange(
			( many ? groupPairs : ( x ) => x )(
				list.map( ( row, i ) =>
					i === index ? { ...row, ...patch } : row
				)
			)
		);
	return (
		<>
			{ onMany && (
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Sort into groups', 'rooster-lms' ) }
					help={ __(
						'Several items share a group: give their right side the same group name.',
						'rooster-lms'
					) }
					checked={ !! many }
					onChange={ onMany }
				/>
			) }
			<p>
				{ __(
					'One row per correct pair; learners match the right side to the left side.',
					'rooster-lms'
				) }
			</p>
			{ list.map( ( row, index ) => (
				<div
					className="rooster-lms-question-row"
					key={ row.uuid || index }
				>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ sprintf(
							/* translators: %d: pair number. */
							__( 'Pair %d: left', 'rooster-lms' ),
							index + 1
						) }
						value={ row.label || '' }
						onChange={ ( label ) => set( index, { label } ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ sprintf(
							/* translators: %d: pair number. */
							__( 'Pair %d: right', 'rooster-lms' ),
							index + 1
						) }
						value={ row.matchLabel || '' }
						onChange={ ( matchLabel ) =>
							set( index, { matchLabel } )
						}
					/>
					<Button
						size="small"
						variant="tertiary"
						isDestructive
						onClick={ () =>
							onChange(
								list.filter( ( _row, i ) => i !== index )
							)
						}
					>
						{ __( 'Remove', 'rooster-lms' ) }
					</Button>
				</div>
			) ) }
			<Button
				variant="secondary"
				onClick={ () =>
					onChange( [
						...list,
						{
							uuid: newUuid(),
							label: '',
							matchUuid: newUuid(),
							matchLabel: '',
						},
					] )
				}
			>
				{ __( 'Add a pair', 'rooster-lms' ) }
			</Button>
		</>
	);
}

/**
 * The gaps editor: accepted answers per marker, and an optional number.
 *
 * @param {Object}   props
 * @param {Array}    props.gaps     Gaps (the n-th for marker n).
 * @param {Function} props.onChange Receives the gaps.
 */
function GapsEditor( { gaps, onChange } ) {
	const list = gaps || [];
	if ( list.length === 0 ) {
		return (
			<p>
				{ __(
					'Write [[1]], [[2]] … in the question text where the gaps go.',
					'rooster-lms'
				) }
			</p>
		);
	}
	const set = ( index, patch ) =>
		onChange(
			list.map( ( row, i ) =>
				i === index ? { ...row, ...patch } : row
			)
		);
	return list.map( ( gap, index ) => (
		<div className="rooster-lms-question-row" key={ gap.uuid || index }>
			<LinesControl
				label={ sprintf(
					/* translators: %d: gap number. */
					__( 'Gap [[%d]]: accepted answers', 'rooster-lms' ),
					index + 1
				) }
				help={ __(
					'One per line. List every spelling you accept, in every language of the quiz.',
					'rooster-lms'
				) }
				value={ gap.answers }
				onChange={ ( answers ) => set( index, { answers } ) }
			/>
			<NumberControl
				value={ gap.number }
				onChange={ ( number ) => set( index, { number } ) }
			/>
		</div>
	) );
}

/**
 * Owner 2026-10-20: the gaps as drop-down lists of the question's words (on by default), the extra wrong words, and
 * the list learners will see.
 *
 * @param {Object}   props
 * @param {Array}    props.gaps     Gaps.
 * @param {boolean}  props.select   Whether the gaps are drop-down lists.
 * @param {string[]} props.extra    Extra words.
 * @param {Function} props.onChange Receives {gapSelect} or {gapExtra}.
 */
function GapChoicesEditor( { gaps, select, extra, onChange } ) {
	const words = gapWords( gaps, extra );
	return (
		<div className="rooster-lms-question-row rooster-lms-gap-choices">
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __(
					'Show the words as a drop-down list',
					'rooster-lms'
				) }
				help={ __(
					'Each gap offers the question’s words to pick from: the first accepted answer of every gap and the extra words below. A gap with a numeric answer keeps its text box. Learners need not type, so keyboards, capitals and accents no longer matter.',
					'rooster-lms'
				) }
				checked={ select }
				onChange={ ( value ) => onChange( { gapSelect: value } ) }
			/>
			{ select && (
				<>
					<LinesControl
						label={ __(
							'Extra words (wrong choices)',
							'rooster-lms'
						) }
						help={ __(
							'One per line. Added to every gap’s list.',
							'rooster-lms'
						) }
						value={ extra }
						onChange={ ( next ) => onChange( { gapExtra: next } ) }
					/>
					{ words.length >= 2 ? (
						<p className="rooster-lms-gap-choices__list">
							{ sprintf(
								/* translators: %s: the words, separated by " · ". */
								__( 'The list: %s', 'rooster-lms' ),
								words.join( ' · ' )
							) }
						</p>
					) : (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'A list needs at least two different words: add extra words. Until then the gaps stay text boxes.',
								'rooster-lms'
							) }
						</Notice>
					) }
				</>
			) }
		</div>
	);
}

/**
 * The block's notices: what saving would do to the question's earlier answers (R59), why it would not be saved, and
 * its unfinished to-dos (pending ones of a conversion with a "Done" button).
 *
 * @param {Object}      props
 * @param {Object|null} props.impact  R59 entry of the question.
 * @param {Object|null} props.problem R59 problem of the block.
 * @param {string[]}    props.todo    questionTodo() codes.
 * @param {string[]}    props.pending Pending codes.
 * @param {boolean}     props.survey  Whether the quiz is a survey.
 * @param {Function}    props.onDone  Receives a pending code the author marks done.
 */
function BlockNotices( { impact, problem, todo, pending, survey, onDone } ) {
	return (
		<>
			{ impact && impact.change === 'version' && (
				<Notice
					status="warning"
					isDismissible={ false }
					className="rooster-lms-question__impact"
				>
					{ versionSentence( impact ) }
				</Notice>
			) }
			{ problem && (
				<Notice
					status="error"
					isDismissible={ false }
					className="rooster-lms-question__problem"
				>
					{ problemSentence( problem ) }
				</Notice>
			) }
			{ todo.length + pending.length > 0 && (
				<Notice
					status="warning"
					isDismissible={ false }
					className="rooster-lms-question__todo"
				>
					<p>{ __( 'To finish this question:', 'rooster-lms' ) }</p>
					<ul>
						{ todo.map( ( code ) => (
							<li key={ code } data-todo={ code }>
								{ todoText( code, survey ) }
							</li>
						) ) }
						{ pending.map( ( code ) => (
							<li key={ code } data-todo={ code }>
								{ todoText( code, survey ) }{ ' ' }
								<Button
									variant="link"
									onClick={ () => onDone( code ) }
								>
									{ __( 'Done', 'rooster-lms' ) }
								</Button>
							</li>
						) ) }
					</ul>
				</Notice>
			) }
		</>
	);
}

/**
 * The question blocks of a quiz post, for the page's "a question from a quiz" (the multi-look demo's Hilma, 21 Nov
 * 2026): [{value: uuid, label: "n. text"}] in the quiz's order, or null while the quiz is not chosen or its content
 * cannot be read (an author who may not edit quizzes types the UUID instead).
 *
 * @param {number} quizPost Quiz post ID (0 = none).
 * @return {Array<{value: string, label: string}>|null} Options.
 */
function useQuizQuestions( quizPost ) {
	const raw = useSelect(
		( select ) => {
			if ( ! quizPost ) {
				return null;
			}
			const record = select( coreStore ).getEntityRecord(
				'postType',
				'rooster_quiz',
				quizPost,
				{ context: 'edit' }
			);
			return record &&
				record.content &&
				typeof record.content.raw === 'string'
				? record.content.raw
				: null;
		},
		[ quizPost ]
	);
	if ( raw === null ) {
		return null;
	}
	const out = [];
	const walk = ( blocks ) =>
		( blocks || [] ).forEach( ( block ) => {
			if ( block.name === NAME && isUuid( block.attributes.uuid ) ) {
				const text = String( block.attributes.text || '' )
					.replace( /\[\[\d{1,3}\]\]/g, '…' )
					.replace( /<[^>]*>/g, '' )
					.trim();
				out.push( {
					value: block.attributes.uuid,
					label: `${ out.length + 1 }. ${
						text.length > 70 ? text.slice( 0, 69 ) + '…' : text
					}`,
				} );
			}
			walk( block.innerBlocks );
		} );
	try {
		walk( parse( raw ) );
	} catch ( e ) {
		return null;
	}
	return out;
}

/**
 * On a page (never in a quiz; the multi-look demo's Hilma, 21 Nov 2026): a question of a quiz in place of the block's
 * own, with its course and place above it; the tries; for a gaps question the word bank and its words in the author's
 * order.
 *
 * @param {Object}     props
 * @param {Object}     props.attributes    Attributes.
 * @param {Function}   props.setAttributes Setter.
 * @param {Array|null} props.questions     useQuizQuestions().
 */
function PagePanel( { attributes, setAttributes, questions } ) {
	const { quizPost, quizQuestion, kicker, tries, bankWords, qtype } =
		attributes;
	const embedded = quizPost > 0;
	const words = attributes.gapWords === 'bank' ? 'bank' : 'select';
	return (
		<PanelBody title={ __( 'On a page', 'rooster-lms' ) }>
			<p>
				{ __(
					'How this practice question works on a page. In a quiz these settings do nothing.',
					'rooster-lms'
				) }
			</p>
			<PostSelect
				postType="rooster_quiz"
				label={ __( 'Show a question from a quiz', 'rooster-lms' ) }
				emptyLabel={ __(
					'None: this block’s own question',
					'rooster-lms'
				) }
				value={ quizPost }
				onChange={ ( id ) =>
					setAttributes( { quizPost: id, quizQuestion: '' } )
				}
			/>
			{ embedded && questions && (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'The question', 'rooster-lms' ) }
					value={ quizQuestion || '' }
					options={ [
						{
							value: '',
							label: __( 'Choose a question…', 'rooster-lms' ),
						},
						...questions,
					] }
					onChange={ ( value ) =>
						setAttributes( { quizQuestion: value } )
					}
				/>
			) }
			{ embedded && ! questions && (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'The question’s UUID', 'rooster-lms' ) }
					value={ quizQuestion || '' }
					onChange={ ( value ) =>
						setAttributes( { quizQuestion: value.trim() } )
					}
				/>
			) }
			{ embedded && (
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Show the course and the question’s place above it',
						'rooster-lms'
					) }
					help={ __(
						'For example “Hair science · Question 2 of 5”.',
						'rooster-lms'
					) }
					checked={ !! kicker }
					onChange={ ( value ) => setAttributes( { kicker: value } ) }
				/>
			) }
			{ ( qtype === 'gaps' || embedded ) && (
				<>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						min={ 0 }
						max={ 20 }
						label={ __( 'Tries', 'rooster-lms' ) }
						help={ __(
							'Fill-the-gaps questions: how many checks a visitor has. After a wrong one the gaps empty; after the last, the answer is shown. 0: as many as they like, and the answer is never shown.',
							'rooster-lms'
						) }
						value={ String( tries || 0 ) }
						onChange={ ( value ) =>
							setAttributes( {
								tries: Math.max(
									0,
									Math.min( 20, parseInt( value, 10 ) || 0 )
								),
							} )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'The words', 'rooster-lms' ) }
						value={ words }
						options={ [
							{
								value: 'select',
								label: __(
									'A drop-down list in each gap',
									'rooster-lms'
								),
							},
							{
								value: 'bank',
								label: __(
									'A word bank under the sentence',
									'rooster-lms'
								),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { gapWords: value } )
						}
					/>
					{ words === 'bank' && (
						<LinesControl
							label={ __(
								'The bank’s words, in order',
								'rooster-lms'
							) }
							help={ __(
								'One per line, in the order the bank shows them; wrong words too. Empty: the question’s words in alphabetical order. A gap’s answer you leave out is added after them.',
								'rooster-lms'
							) }
							value={ bankWords || [] }
							onChange={ ( next ) =>
								setAttributes( { bankWords: next } )
							}
						/>
					) }
				</>
			) }
		</PanelBody>
	);
}

export default function Edit( { attributes, setAttributes, clientId } ) {
	const {
		uuid,
		qtype,
		points,
		text,
		explanation,
		options,
		pairs,
		gaps,
		gapSelect,
		gapExtra,
		answers,
		number,
		fold,
		partial,
		revision,
		timeLimit,
		required,
		scale,
		lowLabel,
		highLabel,
		self,
	} = attributes;

	// The post type: questions belong in a quiz post (a notice elsewhere).
	const postType = useSelect( ( select ) => {
		try {
			const editor = select( 'core/editor' );
			return editor && editor.getCurrentPostType
				? editor.getCurrentPostType()
				: '';
		} catch ( e ) {
			return '';
		}
	}, [] );

	// A missing UUID, or one an earlier question of the post already has: this block gets a new one. Also the block's
	// index among the post's question blocks (R59 reports skipped blocks by index).
	const { needsUuid, index } = useSelect(
		( select ) => {
			const be = select( blockEditorStore );
			const list = be
				.getClientIdsWithDescendants()
				.filter( ( id ) => be.getBlockName( id ) === NAME )
				.map( ( id ) => ( {
					clientId: id,
					uuid: ( be.getBlockAttributes( id ) || {} ).uuid,
				} ) );
			return {
				needsUuid: blocksNeedingUuid( list ).has( clientId ),
				index: list.findIndex( ( b ) => b.clientId === clientId ),
			};
		},
		[ clientId ]
	);
	useEffect( () => {
		if ( needsUuid ) {
			setAttributes( { uuid: newUuid() } );
		}
	}, [ needsUuid, setAttributes ] );

	// What the quiz editor knows about this question (filled on quiz posts only).
	const { saved, mode, impact, problem, pending, translation, quizTime } =
		useSelect(
			( select ) => {
				const s = select( STORE_NAME );
				return {
					saved: s.getSavedQuestion( uuid ),
					mode: s.getMode(),
					quizTime: s.getQuestionTimeSec(),
					impact: s.getImpactFor( uuid ),
					problem: s.getProblemAt( index ),
					pending: s.getPending( clientId ),
					translation: s.isTranslation(),
				};
			},
			[ uuid, index, clientId ]
		);
	const { addPending, clearPending } = useDispatch( STORE_NAME );
	const survey = mode === 'survey';

	// Options, pairs and gaps: every UUID present, valid and unique inside the question.
	useEffect( () => {
		const patch = repairInnerUuids( { uuid, options, pairs, gaps } );
		if ( patch ) {
			setAttributes( patch );
		}
	}, [ uuid, options, pairs, gaps, setAttributes ] );

	// Gap questions: one gap per marker of the text.
	useEffect( () => {
		if ( qtype !== 'gaps' ) {
			return;
		}
		const synced = syncGaps( gaps, text );
		if ( JSON.stringify( synced ) !== JSON.stringify( gaps || [] ) ) {
			setAttributes( { gaps: synced } );
		}
	}, [ qtype, text, gaps, setAttributes ] );

	// Pending to-dos of a conversion that the text shows done: the appended marker moved, the "…" reworded.
	const pendingNow = pendingFor( pending, qtype );
	const pendingKey = pendingNow.join( ',' );
	useEffect( () => {
		const value = String( text || '' );
		const codes = pendingKey === '' ? [] : pendingKey.split( ',' );
		if (
			codes.includes( 'move_marker' ) &&
			! /\[\[1\]\]\s*$/.test( value )
		) {
			clearPending( clientId, 'move_marker' );
		}
		if ( codes.includes( 'reword' ) && ! value.includes( '…' ) ) {
			clearPending( clientId, 'reword' );
		}
	}, [ text, pendingKey, clientId, clearPending ] );

	// A type change: the converted attributes (undo restores them) and the to-dos the attributes cannot show.
	const onConvert = ( result ) => {
		setAttributes( result.attributes );
		clearPending( clientId );
		const codes = pendingOf( result.todo );
		if ( codes.length ) {
			addPending( clientId, codes );
		}
	};

	const usesOptions = [ 'single', 'multiple', 'truefalse', 'order' ].includes(
		qtype
	);
	const typed = qtype === 'gaps' || qtype === 'short';
	const rating = qtype === 'rating';
	const timeable = qtype !== 'essay' && ! rating;
	const scaleMin = clampScale( scale && scale.min, 1 );
	const scaleMax = Math.max(
		scaleMin + 1,
		clampScale( scale && scale.max, 5 )
	);
	const accents = ( fold && fold.accents ) || 'caps';
	const homoglyphs = ! fold || fold.homoglyphs !== false;
	let partialValue = '';
	if ( partial === true ) {
		partialValue = 'yes';
	} else if ( partial === false ) {
		partialValue = 'no';
	}
	const todo = questionTodo( attributes, { survey } );
	const questions = useQuizQuestions( attributes.quizPost || 0 );
	const blockProps = useBlockProps();
	const pagePanel =
		postType !== 'rooster_quiz' ? (
			<PagePanel
				attributes={ attributes }
				setAttributes={ setAttributes }
				questions={ questions }
			/>
		) : null;

	if ( pagePanel && attributes.quizPost > 0 ) {
		// A question of a quiz: the quiz's question shows on the page, not this block's own.
		const chosen = ( questions || [] ).find(
			( q ) => q.value === attributes.quizQuestion
		);
		return (
			<>
				<InspectorControls>{ pagePanel }</InspectorControls>
				<div { ...blockProps }>
					<Notice
						status="info"
						isDismissible={ false }
						className="rooster-lms-question__problem"
					>
						{ chosen
							? sprintf(
									/* translators: %s: the chosen question, "n. its text". */
									__(
										'This block shows a question of a quiz as a practice question, checked against the quiz’s answer key: %s',
										'rooster-lms'
									),
									chosen.label
							  )
							: __(
									'Choose the quiz’s question in the block settings (On a page).',
									'rooster-lms'
							  ) }
					</Notice>
				</div>
			</>
		);
	}

	return (
		<>
			<InspectorControls>
				{ pagePanel }
				<PanelBody title={ __( 'Question', 'rooster-lms' ) }>
					{ translation && <p>{ translationText() }</p> }
					<ChangeType
						attributes={ attributes }
						saved={ !! saved }
						locked={ translation }
						survey={ survey }
						answered={
							saved && Array.isArray( saved.answered )
								? saved.answered
								: []
						}
						onConvert={ onConvert }
					/>
					{ ! rating && (
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							type="number"
							min={ 0 }
							max={ 100 }
							step={ 0.5 }
							label={ __( 'Points', 'rooster-lms' ) }
							value={ String( points ) }
							onChange={ ( value ) => {
								const n = parseFloat( value );
								setAttributes( {
									points: Number.isNaN( n )
										? 1
										: Math.max( 0, Math.min( 100, n ) ),
								} );
							} }
						/>
					) }
					{ timeable && (
						<TimeLimitControl
							value={ timeLimit }
							quizTime={ quizTime }
							onChange={ ( next ) =>
								setAttributes( { timeLimit: next } )
							}
						/>
					) }
					{ ! rating && qtype !== 'essay' && qtype !== 'short' && (
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Interactive rendering',
								'rooster-lms'
							) }
							help={ __(
								'Whether this question renders through an interactive H5P widget; the quiz’s setting decides by default.',
								'rooster-lms'
							) }
							value={ attributes.interactive || '' }
							options={ [
								{
									label: __( 'Quiz default', 'rooster-lms' ),
									value: '',
								},
								{
									label: __( 'Always', 'rooster-lms' ),
									value: 'on',
								},
								{
									label: __( 'Never', 'rooster-lms' ),
									value: 'off',
								},
							] }
							onChange={ ( value ) =>
								setAttributes( { interactive: value } )
							}
						/>
					) }
					{ mode !== 'bank' && (
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Required', 'rooster-lms' ) }
							help={
								survey
									? __(
											'Learners must answer it before they can send the questionnaire.',
											'rooster-lms'
									  )
									: __(
											'Learners must answer it before they can submit the quiz.',
											'rooster-lms'
									  )
							}
							checked={ !! required }
							onChange={ ( value ) =>
								setAttributes( { required: value } )
							}
						/>
					) }
				</PanelBody>
				{ rating && (
					<PanelBody title={ __( 'Rating scale', 'rooster-lms' ) }>
						<div className="rooster-lms-question-row">
							<SelectControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'From', 'rooster-lms' ) }
								value={ String( scaleMin ) }
								options={ scaleOptions( 1, 9 ) }
								onChange={ ( value ) =>
									setAttributes( {
										scale: {
											min: clampScale( value, 1 ),
											max: Math.max(
												clampScale( value, 1 ) + 1,
												scaleMax
											),
										},
									} )
								}
							/>
							<SelectControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'To', 'rooster-lms' ) }
								value={ String( scaleMax ) }
								options={ scaleOptions( scaleMin + 1, 10 ) }
								onChange={ ( value ) =>
									setAttributes( {
										scale: {
											min: scaleMin,
											max: clampScale( value, 5 ),
										},
									} )
								}
							/>
						</div>
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Label of the lowest point',
								'rooster-lms'
							) }
							help={ __(
								'For example: Not at all',
								'rooster-lms'
							) }
							value={ lowLabel || '' }
							onChange={ ( value ) =>
								setAttributes( { lowLabel: value } )
							}
						/>
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Label of the highest point',
								'rooster-lms'
							) }
							help={ __(
								'For example: Very much',
								'rooster-lms'
							) }
							value={ highLabel || '' }
							onChange={ ( value ) =>
								setAttributes( { highLabel: value } )
							}
						/>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Recommend score (NPS, 0–10)',
								'rooster-lms'
							) }
							help={ __(
								'“How likely are you to recommend …?”: the scale runs from 0 to 10 and the report shows the recommend score.',
								'rooster-lms'
							) }
							checked={ !! attributes.nps }
							onChange={ ( value ) =>
								setAttributes(
									value
										? {
												nps: true,
												self: false,
												scale: { min: 0, max: 10 },
										  }
										: {
												nps: false,
												scale: { min: 1, max: 5 },
										  }
								)
							}
						/>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Self-assessment', 'rooster-lms' ) }
							help={ __(
								'For “How well do you think you did?”: the feedback report compares these ratings with the chapter’s quiz results.',
								'rooster-lms'
							) }
							checked={ !! self }
							onChange={ ( value ) =>
								setAttributes( { self: value } )
							}
						/>
					</PanelBody>
				) }
				<PanelBody
					title={ __( 'Answer key', 'rooster-lms' ) }
					className={ rating ? 'is-hidden' : undefined }
				>
					{ usesOptions && (
						<OptionsEditor
							type={ qtype }
							options={ options }
							survey={ survey }
							onChange={ ( next ) =>
								setAttributes( { options: next } )
							}
						/>
					) }
					{ qtype === 'match' && (
						<PairsEditor
							pairs={ pairs }
							many={ !! attributes.many }
							onChange={ ( next ) =>
								setAttributes( { pairs: next } )
							}
							onMany={ ( value ) =>
								setAttributes(
									value
										? {
												many: true,
												pairs: groupPairs( pairs ),
										  }
										: { many: false }
								)
							}
						/>
					) }
					{ qtype === 'gaps' && (
						<>
							<GapsEditor
								gaps={ gaps }
								onChange={ ( next ) =>
									setAttributes( { gaps: next } )
								}
							/>
							<GapChoicesEditor
								gaps={ gaps }
								select={ gapSelect !== false }
								extra={ gapExtra || [] }
								onChange={ setAttributes }
							/>
						</>
					) }
					{ qtype === 'short' && (
						<>
							<LinesControl
								label={ __(
									'Accepted answers',
									'rooster-lms'
								) }
								help={ __(
									'One per line. List every spelling you accept, in every language of the quiz.',
									'rooster-lms'
								) }
								value={ answers }
								onChange={ ( next ) =>
									setAttributes( { answers: next } )
								}
							/>
							<NumberControl
								value={ number }
								onChange={ ( next ) =>
									setAttributes( { number: next } )
								}
							/>
							{ number && (
								<NumericExtras
									unit={ attributes.unitLabel || '' }
									slider={ attributes.slider || null }
									onChange={ ( next ) =>
										setAttributes( next )
									}
								/>
							) }
						</>
					) }
					{ qtype === 'essay' && (
						<p>
							{ __(
								'Essays are graded by course staff and by the organisation’s managers and instructors.',
								'rooster-lms'
							) }
						</p>
					) }
				</PanelBody>
				{ typed && (
					<PanelBody
						title={ __( 'Matching typed answers', 'rooster-lms' ) }
						initialOpen={ false }
					>
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Accents', 'rooster-lms' ) }
							value={ accents }
							options={ [
								{
									label: __(
										'Ignore accents only in capitals (Greek rule)',
										'rooster-lms'
									),
									value: 'caps',
								},
								{
									label: __(
										'Always ignore accents',
										'rooster-lms'
									),
									value: 'always',
								},
								{
									label: __(
										'Accents must match',
										'rooster-lms'
									),
									value: 'never',
								},
							] }
							onChange={ ( value ) =>
								setAttributes( {
									fold: { accents: value, homoglyphs },
								} )
							}
						/>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Accept Latin letters that look like Greek ones (and the reverse)',
								'rooster-lms'
							) }
							checked={ homoglyphs }
							onChange={ ( value ) =>
								setAttributes( {
									fold: { accents, homoglyphs: value },
								} )
							}
						/>
					</PanelBody>
				) }
				{ qtype !== 'essay' && ! rating && (
					<PanelBody
						title={ __( 'Scoring', 'rooster-lms' ) }
						initialOpen={ false }
					>
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Partly right answers',
								'rooster-lms'
							) }
							value={ partialValue }
							options={ [
								{
									label: __(
										'Default for this type',
										'rooster-lms'
									),
									value: '',
								},
								{
									label: __(
										'Give points for the right part',
										'rooster-lms'
									),
									value: 'yes',
								},
								{
									label: __(
										'All or nothing',
										'rooster-lms'
									),
									value: 'no',
								},
							] }
							onChange={ ( value ) => {
								let next = null;
								if ( value === 'yes' ) {
									next = true;
								} else if ( value === 'no' ) {
									next = false;
								}
								setAttributes( { partial: next } );
							} }
						/>
					</PanelBody>
				) }
				{ qtype === 'h5p' && (
					<H5PPanel
						attributes={ attributes }
						setAttributes={ setAttributes }
					/>
				) }
				<MediaPanel
					attributes={ attributes }
					setAttributes={ setAttributes }
					bank={ mode === 'bank' }
				/>
				<PanelBody
					title={ __( 'Explanation', 'rooster-lms' ) }
					initialOpen={ false }
				>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __(
							'Shown with the correct answers',
							'rooster-lms'
						) }
						value={ explanation }
						onChange={ ( value ) =>
							setAttributes( { explanation: value } )
						}
					/>
				</PanelBody>
				{ saved && (
					<VersionsPanel
						question={ saved }
						revision={ revision }
						onNewVersion={ ( next ) =>
							setAttributes( { revision: next } )
						}
					/>
				) }
			</InspectorControls>
			<div { ...blockProps }>
				{ postType && postType !== 'rooster_quiz' && (
					<Notice
						status="info"
						isDismissible={ false }
						className="rooster-lms-question__problem"
					>
						{ __(
							'Outside a quiz this question is for practice: visitors answer it and press Check, nothing is saved, and checking shows the right answer. Do not reuse a graded quiz question here.',
							'rooster-lms'
						) }
					</Notice>
				) }
				<div className="rooster-lms-question__head">
					<span>{ typeLabel( qtype ) }</span>
					{ ! rating && (
						<span>
							{ sprintf(
								/* translators: %s: points of the question. */
								_n(
									'%s point',
									'%s points',
									Math.ceil( Number( points ) || 0 ),
									'rooster-lms'
								),
								String( points )
							) }
						</span>
					) }
					{ timeable && timeLimit > 0 && (
						<span>
							{ sprintf(
								/* translators: %d: seconds to answer the question. */
								__( '%d s to answer', 'rooster-lms' ),
								timeLimit
							) }
						</span>
					) }
				</div>
				<BlockNotices
					impact={ impact }
					problem={ problem }
					todo={ todo }
					pending={ pendingNow }
					survey={ survey }
					onDone={ ( code ) => clearPending( clientId, code ) }
				/>
				<RichText
					tagName="div"
					className="rooster-lms-question__text"
					value={ text }
					onChange={ ( value ) => setAttributes( { text: value } ) }
					placeholder={ __( 'Write the question…', 'rooster-lms' ) }
					allowedFormats={ [
						'core/bold',
						'core/italic',
						'core/link',
						'core/subscript',
						'core/superscript',
					] }
				/>
				{ qtype === 'gaps' && (
					<>
						<Button
							variant="secondary"
							size="small"
							onClick={ () =>
								setAttributes( {
									text: `${ text || '' } ${ nextMarker(
										text
									) }`,
								} )
							}
						>
							{ __( 'Insert a gap', 'rooster-lms' ) }
						</Button>
						{ ! markersAreValid( text ) && (
							<p className="rooster-lms-question__help">
								{ __(
									'Number the gaps [[1]], [[2]] … once each, without leaving a number out.',
									'rooster-lms'
								) }
							</p>
						) }
					</>
				) }
				{ usesOptions && ( options || [] ).length > 0 && (
					<ol className="rooster-lms-question__preview">
						{ ( options || [] ).map( ( row ) => (
							<li
								key={ row.uuid }
								className={
									row.correct && qtype !== 'order'
										? 'is-correct'
										: undefined
								}
							>
								{ row.label || '…' }
							</li>
						) ) }
					</ol>
				) }
				{ rating && (
					<p className="rooster-lms-question__rating">
						{ lowLabel && <span>{ lowLabel }</span> }
						{ Array.from(
							{ length: scaleMax - scaleMin + 1 },
							( _x, i ) => scaleMin + i
						).map( ( n ) => (
							<span
								key={ n }
								className="rooster-lms-question__point"
							>
								{ n }
							</span>
						) ) }
						{ highLabel && <span>{ highLabel }</span> }
					</p>
				) }
				{ rating && ! survey && mode !== '' && (
					<Notice
						status="warning"
						isDismissible={ false }
						className="rooster-lms-question__problem"
					>
						{ __(
							'A rating scale counts only in a survey quiz (a feedback questionnaire). Set the quiz’s mode to survey, or change the type.',
							'rooster-lms'
						) }
					</Notice>
				) }
				{ qtype === 'match' && ( pairs || [] ).length > 0 && (
					<ol className="rooster-lms-question__preview">
						{ ( pairs || [] ).map( ( row ) => (
							<li key={ row.uuid }>
								{ `${ row.label || '…' } → ${
									row.matchLabel || '…'
								}` }
							</li>
						) ) }
					</ol>
				) }
				{ ( qtype === 'hotspot' || qtype === 'label' ) && (
					<ZoneEditor
						kind={ qtype }
						imageId={ attributes.image }
						zones={ attributes.zones }
						onChange={ ( zones ) => setAttributes( { zones } ) }
						noImage={ __(
							'Choose the question’s image first (block settings, Images and hint): the areas are drawn on it.',
							'rooster-lms'
						) }
					/>
				) }
				{ qtype === 'mark' && (
					<MarkEditor
						passage={ attributes.passage }
						onChange={ ( passage ) => setAttributes( { passage } ) }
					/>
				) }
				{ ! isUuid( uuid ) && (
					<p className="rooster-lms-question__help">
						{ __( 'Preparing the question…', 'rooster-lms' ) }
					</p>
				) }
				<p className="rooster-lms-question__help">
					{ __(
						'Learners never see this block itself: the quiz shows its questions.',
						'rooster-lms'
					) }
				</p>
			</div>
		</>
	);
}
