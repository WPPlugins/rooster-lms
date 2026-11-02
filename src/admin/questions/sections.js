/**
 * The editor's sections (design/QUESTIONS-DESIGNER.md QD-D07): Question (type, text, required, category), Answer key
 * (per type: options with a Correct switch, true/false, ordering items, matching pairs, gaps' accepted answers, short
 * answers and a numeric answer, the rating scale), Scoring (points, time to answer, partly right answers, typed-answer
 * matching), Images and hint, Explanation, Advanced (versions, the block editor, delete). Every field saves itself
 * through ctx.patch( fields, label ).
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	FieldRow,
	NumberInput,
	TextArea,
	TextInput,
	ToggleField,
	useCommit,
} from '../kit/fields';
import { RichTextField } from '../kit/rich-text';
import { SelectField } from '../kit/select-field';
import { MediaPicker, openMediaFrame } from '../kit/media';
import { SortableList } from '../kit/reorder-list';
import { Button, Notice, Switch, cx } from '../kit/ui';
import {
	OPTION_TYPES,
	TYPES,
	changeLabel,
	convertType,
	gapsFor,
	linesOf,
	moved,
	newOption,
	newPair,
	numberOf,
	pointsOf,
	setOption,
	todoText,
	todosOf,
	typeLabel,
} from './helpers';
import { rememberThumb, useThumbs } from './thumbs';
import { H5PKey } from './h5p-key';
import { ZoneEditor } from '../../blocks/shared/zone-editor';
import { MarkEditor } from '../../blocks/shared/mark-editor';
import { gapWords, groupPairs } from '../../blocks/shared/question-helpers';
import { chromeUi, kitClass } from '../kit/chrome-kit';
import { MetaHeader } from './metadata';

/**
 * The question's to-dos as a notice.
 *
 * @param {Object}  props          Props.
 * @param {Object}  props.question Question.
 * @param {boolean} props.survey   Survey quiz.
 * @return {Element|null} Notice.
 */
function Todos( { question, survey } ) {
	const todo = todosOf( question, survey );
	if ( ! todo.length ) {
		return null;
	}
	return (
		<Notice tone="warning">
			{ __( 'To finish this question:', 'rooster-lms' ) }{ ' ' }
			{ todo.map( ( code ) => todoText( code, survey ) ).join( ' ' ) }
		</Notice>
	);
}

/**
 * Question: (AQ T1) the header row of difficulty and skill, then type, text, required, category.
 *
 * @param {Object} ctx Context.
 * @return {Element} Section.
 */
export function QuestionSection( ctx ) {
	const { question, patch, survey, bank, model, lang } = ctx;
	const [ problem, setProblem ] = useState( '' );
	const type = question.qtype || question.type;
	// Owner 2026-10-22: an interactive (H5P) question shows its own type (the list fell back to "Single choice").
	const types = TYPES.concat( 'h5p' === type ? [ 'h5p' ] : [] )
		.filter( ( t ) => 'rating' !== t || survey )
		.map( ( value ) => ( {
			value,
			label: typeLabel( value ),
		} ) );
	const categories = [
		{ value: '0', label: __( 'No category', 'rooster-lms' ) },
	].concat(
		model
			.categories()
			.filter(
				( c ) =>
					! c.archived ||
					Number( c.id ) === Number( question.category )
			)
			.map( ( c ) => ( { value: String( c.id ), label: c.name } ) )
	);
	return (
		<>
			<Todos question={ question } survey={ survey } />
			<MetaHeader { ...ctx } />
			<SelectField
				label={ __( 'Type', 'rooster-lms' ) }
				name="qtype"
				lang={ lang }
				options={ types }
				value={ type }
				onCommit={ ( to ) => {
					if ( to === type ) {
						return null;
					}
					const result = convertType(
						question,
						to,
						{
							trueLabel: __( 'True', 'rooster-lms' ),
							falseLabel: __( 'False', 'rooster-lms' ),
						},
						survey
					);
					if ( ! result.patch ) {
						setProblem(
							__(
								'This question cannot become that type: change the type of a new question instead.',
								'rooster-lms'
							)
						);
						return Promise.reject(
							new Error( __( 'Not converted.', 'rooster-lms' ) )
						);
					}
					setProblem( '' );
					return patch(
						result.patch,
						changeLabel( __( 'Type', 'rooster-lms' ) )
					);
				} }
				help={ __(
					'Changing the type keeps the text and what can be kept of the answers; earlier attempts keep the version they answered.',
					'rooster-lms'
				) }
			/>
			<Notice tone="destructive">{ problem }</Notice>
			<RichTextField
				label={ __( 'Question text', 'rooster-lms' ) }
				name="text"
				lang={ lang }
				value={ question.text || '' }
				minRows={ 5 }
				help={
					'gaps' === type
						? __(
								'Write [[1]], [[2]] … where the gaps go; each marker gets its accepted answers in the Answer key.',
								'rooster-lms'
						  )
						: undefined
				}
				onCommit={ ( html ) => {
					const fields = { text: html };
					if ( 'gaps' === type ) {
						fields.gaps = gapsFor( question.gaps, html );
					}
					return patch(
						fields,
						changeLabel( __( 'Question text', 'rooster-lms' ) )
					);
				} }
			/>
			{ ! bank && (
				<ToggleField
					label={ __( 'Required', 'rooster-lms' ) }
					name="required"
					lang={ lang }
					checked={ Boolean( question.required ) }
					text={
						survey
							? __(
									'Learners must answer it before they send the questionnaire',
									'rooster-lms'
							  )
							: __(
									'Learners must answer it before they submit the quiz',
									'rooster-lms'
							  )
					}
					onCommit={ ( v ) =>
						patch(
							{ required: v },
							changeLabel( __( 'Required', 'rooster-lms' ) )
						)
					}
				/>
			) }
			<SelectField
				label={ __( 'Category', 'rooster-lms' ) }
				name="category"
				lang={ lang }
				options={ categories }
				value={ String( question.category || 0 ) }
				number
				onCommit={ ( v ) =>
					patch(
						{ category: Number( v ) || 0 },
						changeLabel( __( 'Category', 'rooster-lms' ) )
					)
				}
				help={
					bank
						? __(
								'Quizzes draw questions of one category or of any.',
								'rooster-lms'
						  )
						: __(
								'The table groups the questions by category.',
								'rooster-lms'
						  )
				}
			/>
		</>
	);
}

/**
 * A plain text that saves on blur / Enter / a typing pause (an option's label, a pair's side).
 *
 * @param {Object}   props               Props.
 * @param {string}   props.value         Value.
 * @param {Function} props.onCommit      ( value ).
 * @param {string}   props.label         Accessible label.
 * @param {string}   [props.placeholder] Placeholder.
 * @return {Element} Input.
 */
function Inline( { value, onCommit, label, placeholder } ) {
	const c = useCommit( { value, onCommit } );
	return (
		<input
			className={ kitClass( 'rooster-lms-input rl-qd-inline' ) }
			type="text"
			value={ c.draft }
			aria-label={ label }
			placeholder={ placeholder }
			maxLength={ 2000 }
			onChange={ ( e ) => c.change( e.target.value ) }
			onBlur={ c.commit }
			onKeyDown={ ( e ) => {
				if ( 'Enter' === e.key ) {
					e.preventDefault();
					c.commit();
				} else if ( 'Escape' === e.key ) {
					e.stopPropagation();
					c.reset();
				}
			} }
		/>
	);
}

/**
 * The lead line of the options editor.
 *
 * @param {boolean} isOrder An ordering question.
 * @param {boolean} survey  A survey quiz.
 * @return {string} Text.
 */
function optionsHelp( isOrder, survey ) {
	if ( isOrder ) {
		return __(
			'List the items in the right order; learners see them shuffled.',
			'rooster-lms'
		);
	}
	if ( survey ) {
		return __(
			'Mark the right options (optional in a survey).',
			'rooster-lms'
		);
	}
	return __(
		'Mark the right option(s). Learners see the options in this order unless the quiz shuffles them.',
		'rooster-lms'
	);
}

/**
 * The accessible name of an option's field.
 *
 * @param {boolean} isOrder An ordering question.
 * @param {number}  n       1-based number.
 * @return {string} Name.
 */
function optionName( isOrder, n ) {
	if ( isOrder ) {
		/* translators: %d: item number in the correct order. */
		return sprintf( __( 'Item %d', 'rooster-lms' ), n );
	}
	/* translators: %d: option number. */
	return sprintf( __( 'Option %d', 'rooster-lms' ), n );
}

/**
 * The partial-credit value of the select ('' = the type's default).
 *
 * @param {string} v Select value.
 * @return {boolean|null} Value.
 */
function partialOf( v ) {
	if ( 'yes' === v ) {
		return true;
	}
	return 'no' === v ? false : null;
}

/**
 * An answer's image (image answers): its thumbnail (or "#id" until the URL is known), a click chooses another in the
 * media frame, × takes it off; an empty slot chooses one.
 *
 * @param {Object}   props          Props.
 * @param {number}   props.id       Attachment ID (0 = none).
 * @param {string}   props.url      Thumbnail URL ('' = not known yet).
 * @param {boolean}  props.can      Whether the user may choose files.
 * @param {number}   props.n        The answer's number.
 * @param {Function} props.onCommit ( id ) 0 = none.
 * @param {Function} props.say      ( text ) the live region.
 * @return {Element} Image.
 */
function OptionImage( { id, url, can, n, onCommit, say } ) {
	const pick = () => {
		const opened = openMediaFrame( {
			/* translators: %d: answer number. */
			title: sprintf( __( 'Image of answer %d', 'rooster-lms' ), n ),
			type: 'image',
			onSelect: ( file ) => {
				rememberThumb( file.id, file.url );
				onCommit( Number( file.id ) || 0 );
			},
		} );
		if ( ! opened ) {
			say(
				__(
					'The media library is not available on this screen.',
					'rooster-lms'
				)
			);
		}
	};
	return (
		<span className="rl-qd-option__image">
			<button
				type="button"
				className={ cx( 'rl-qd-option__thumb', ! id && 'is-empty' ) }
				disabled={ ! can }
				onClick={ pick }
				aria-label={
					id
						? sprintf(
								/* translators: %d: answer number. */
								__(
									'Replace the image of answer %d',
									'rooster-lms'
								),
								n
						  )
						: sprintf(
								/* translators: %d: answer number. */
								__(
									'Choose an image for answer %d',
									'rooster-lms'
								),
								n
						  )
				}
			>
				{ id && url ? <img src={ url } alt="" /> : null }
				{ id && ! url ? (
					<span className="rl-qd-option__thumb-id">{ '#' + id }</span>
				) : null }
				{ ! id ? (
					<svg
						viewBox="0 0 24 24"
						width="18"
						height="18"
						aria-hidden="true"
						focusable="false"
					>
						<path
							d="M4 5h16v14H4zm0 10 4-4 4 4 3-3 5 5M15 9.5a1.5 1.5 0 1 0 0-.01"
							fill="none"
							stroke="currentColor"
							strokeWidth="1.6"
							strokeLinejoin="round"
						/>
					</svg>
				) : null }
			</button>
			{ id && can ? (
				<button
					type="button"
					className="rl-qd-option__unimage"
					aria-label={ sprintf(
						/* translators: %d: answer number. */
						__( 'Remove the image of answer %d', 'rooster-lms' ),
						n
					) }
					onClick={ () => onCommit( 0 ) }
				>
					<span aria-hidden="true">×</span>
				</button>
			) : null }
		</span>
	);
}

/**
 * "Add new answer": type it, Enter adds it at the end (and the field stays, for the next one).
 *
 * @param {Object}   props         Props.
 * @param {boolean}  props.isOrder An ordering question (items).
 * @param {Function} props.onAdd   ( label ).
 * @return {Element} Field.
 */
function NewAnswer( { isOrder, onAdd } ) {
	const [ text, setText ] = useState( '' );
	const label = isOrder
		? __( 'Add new item', 'rooster-lms' )
		: __( 'Add new answer', 'rooster-lms' );
	const add = () => {
		const v = text.trim();
		if ( ! v ) {
			return;
		}
		onAdd( v );
		setText( '' );
	};
	return (
		<div className="rl-qd-newanswer">
			<input
				className={ kitClass(
					'rooster-lms-input rl-qd-newanswer__input'
				) }
				type="text"
				value={ text }
				maxLength={ 2000 }
				placeholder={ label + '…' }
				aria-label={ label }
				onChange={ ( e ) => setText( e.target.value ) }
				onKeyDown={ ( e ) => {
					if ( 'Enter' === e.key ) {
						e.preventDefault();
						add();
					} else if ( 'Escape' === e.key && text ) {
						e.stopPropagation();
						setText( '' );
					}
				} }
			/>
			<Button
				size="sm"
				variant="outline"
				disabled={ ! text.trim() }
				onClick={ add }
			>
				{ isOrder
					? __( 'Add an item', 'rooster-lms' )
					: __( 'Add an option', 'rooster-lms' ) }
			</Button>
		</div>
	);
}

/**
 * The answers of a choice question (single, multiple, true/false, ordering), edited in place (owner 2026-10-20):
 * a drag handle (Alt+↑ / Alt+↓ on it), the text, a Correct checkbox, remove; "Add new answer" on Enter; the Image
 * answers switch (a thumbnail per answer; off takes the images off, with Undo).
 *
 * @param {Object} ctx Context.
 * @return {Element} Editor.
 */
function OptionsEditor( ctx ) {
	const { question, patch, survey, boot, say } = ctx;
	const type = question.qtype || question.type;
	const list = question.options || [];
	const isOrder = 'order' === type;
	const fixed = 'truefalse' === type;
	const label = changeLabel( __( 'Options', 'rooster-lms' ) );
	const set = ( next ) => patch( { options: next }, label );
	const hasImages = list.some( ( o ) => Number( o.image ) > 0 );
	const [ imagesOn, setImagesOn ] = useState( hasImages );
	const images = ! fixed && ( imagesOn || hasImages );
	const can = Boolean( boot && boot.media );
	const thumbs = useThumbs(
		images ? list.map( ( o ) => Number( o.image ) || 0 ) : []
	);
	const toggleImages = ( on ) => {
		setImagesOn( on );
		if ( ! on && hasImages ) {
			patch(
				{
					options: list.map( ( o ) => {
						const { image, ...rest } = o; // eslint-disable-line no-unused-vars -- taken off.
						return rest;
					} ),
				},
				changeLabel( __( 'Image answers', 'rooster-lms' ) )
			);
		}
	};
	const name = ( row, index ) =>
		row.label || optionName( isOrder, index + 1 );
	const switchId = 'rl-qd-images-' + ( question.uuid || '' );
	return (
		<div
			className={ cx( 'rl-qd-options', images && 'has-images' ) }
			data-field="options"
		>
			<div className="rl-qd-options__head">
				<p className="rl-cb-section__desc">
					{ optionsHelp( isOrder, survey ) }
				</p>
				{ ! fixed && (
					<Switch
						className="rl-qd-options__images"
						id={ switchId }
						checked={ images }
						disabled={ ! can && ! hasImages }
						onChange={ ( e ) => toggleImages( e.target.checked ) }
						label={ __( 'Image answers', 'rooster-lms' ) }
					/>
				) }
			</div>
			<SortableList
				items={ list.map( ( row, index ) => ( {
					...row,
					key: row.uuid || 'o' + index,
				} ) ) }
				label={
					isOrder
						? __( 'Items', 'rooster-lms' )
						: __( 'Answers', 'rooster-lms' )
				}
				nameOf={ ( row ) => name( row, list.indexOf( row ) ) }
				onMove={ ( from, to ) => set( moved( list, from, to ) ) }
				renderItem={ ( row, index ) => (
					<div className="rl-qd-option">
						<span className="rl-qd-option__n" aria-hidden="true">
							{ index + 1 }
						</span>
						{ images && (
							<OptionImage
								id={ Number( row.image ) || 0 }
								url={ thumbs[ Number( row.image ) || 0 ] || '' }
								can={ can }
								n={ index + 1 }
								say={ say || ( () => {} ) }
								onCommit={ ( id ) =>
									patch(
										{
											options: setOption(
												list,
												index,
												{ image: id },
												type
											),
										},
										changeLabel(
											__( 'Option images', 'rooster-lms' )
										)
									)
								}
							/>
						) }
						<Inline
							value={ row.label || '' }
							label={ optionName( isOrder, index + 1 ) }
							placeholder={
								isOrder
									? __( 'Item…', 'rooster-lms' )
									: __( 'Option…', 'rooster-lms' )
							}
							onCommit={ ( v ) =>
								set(
									setOption( list, index, { label: v }, type )
								)
							}
						/>
						{ ! isOrder && (
							<label
								className={ kitClass(
									'rooster-lms-check rl-qd-option__correct'
								) }
								htmlFor={
									'rl-qd-correct-' + ( row.uuid || index )
								}
							>
								<input
									id={
										'rl-qd-correct-' + ( row.uuid || index )
									}
									type="checkbox"
									checked={ Boolean( row.correct ) }
									onChange={ ( e ) =>
										set(
											setOption(
												list,
												index,
												{ correct: e.target.checked },
												type
											)
										)
									}
								/>
								<span>{ __( 'Correct', 'rooster-lms' ) }</span>
							</label>
						) }
						{ ! fixed && (
							<button
								type="button"
								className="rl-qd-option__remove"
								aria-label={ sprintf(
									/* translators: %s: the answer's text or "Option 2". */
									__( 'Remove %s', 'rooster-lms' ),
									name( row, index )
								) }
								onClick={ () =>
									set(
										list.filter( ( _r, i ) => i !== index )
									)
								}
							>
								<span aria-hidden="true">×</span>
							</button>
						) }
					</div>
				) }
			/>
			{ ! fixed && (
				<NewAnswer
					isOrder={ isOrder }
					onAdd={ ( text ) =>
						set(
							list.concat( [
								{ ...newOption( false ), label: text },
							] )
						)
					}
				/>
			) }
		</div>
	);
}

/**
 * The matching pairs.
 *
 * @param {Object} ctx Context.
 * @return {Element} Editor.
 */
function PairsEditor( ctx ) {
	const { question, patch, lang } = ctx;
	const list = question.pairs || [];
	const label = changeLabel( __( 'Pairs', 'rooster-lms' ) );
	const many = Boolean( question.many );
	const set = ( next ) =>
		patch( { pairs: many ? groupPairs( next ) : next }, label );
	const one = ( index, fields ) =>
		set(
			list.map( ( row, i ) =>
				i === index ? { ...row, ...fields } : row
			)
		);
	return (
		<div className="rl-qd-options" data-field="pairs">
			<ToggleField
				label={ __( 'Sort into groups', 'rooster-lms' ) }
				name="many"
				lang={ lang }
				checked={ many }
				text={ __(
					'Several items share a group: give their right side the same group name',
					'rooster-lms'
				) }
				onCommit={ ( v ) =>
					patch(
						v
							? { many: true, pairs: groupPairs( list ) }
							: { many: false },
						changeLabel( __( 'Sort into groups', 'rooster-lms' ) )
					)
				}
			/>
			<p className="rl-cb-section__desc">
				{ many
					? __(
							'One row per item; the right side names its group.',
							'rooster-lms'
					  )
					: __(
							'One row per correct pair; learners match the right side to the left side.',
							'rooster-lms'
					  ) }
			</p>
			<ol className="rl-qd-options__list">
				{ list.map( ( row, index ) => (
					<li
						className="rl-qd-option rl-qd-option--pair"
						key={ row.uuid || index }
					>
						<span className="rl-qd-option__n">{ index + 1 }</span>
						<Inline
							value={ row.label || '' }
							label={ sprintf(
								/* translators: %d: pair number. */ __(
									'Pair %d: left',
									'rooster-lms'
								),
								index + 1
							) }
							placeholder={ __( 'Left…', 'rooster-lms' ) }
							onCommit={ ( v ) => one( index, { label: v } ) }
						/>
						<span
							className="rl-qd-option__arrow"
							aria-hidden="true"
						>
							→
						</span>
						<Inline
							value={ row.matchLabel || '' }
							label={ sprintf(
								/* translators: %d: pair number. */ __(
									'Pair %d: right',
									'rooster-lms'
								),
								index + 1
							) }
							placeholder={ __( 'Right…', 'rooster-lms' ) }
							onCommit={ ( v ) =>
								one( index, { matchLabel: v } )
							}
						/>
						<span className="rl-qd-option__tools">
							<Button
								size="sm"
								variant="ghost"
								aria-label={ __( 'Remove', 'rooster-lms' ) }
								onClick={ () =>
									set(
										list.filter( ( _r, i ) => i !== index )
									)
								}
							>
								×
							</Button>
						</span>
					</li>
				) ) }
			</ol>
			<Button
				size="sm"
				variant="outline"
				onClick={ () => set( list.concat( [ newPair() ] ) ) }
			>
				{ __( 'Add a pair', 'rooster-lms' ) }
			</Button>
		</div>
	);
}

/**
 * Owner 2026-10-20: the gaps as drop-down lists of the question's words (on by default), the extra wrong words, and
 * the list learners will see (gapWords(), the parser's own rule).
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.question Question.
 * @param {string}   props.lang     Editing language.
 * @param {Function} props.patch    ctx.patch.
 * @return {Element} Fields.
 */
function GapChoicesFields( { question, lang, patch } ) {
	const select = false !== question.gapSelect;
	const extra = question.gapExtra || [];
	const words = gapWords( question.gaps || [], extra );
	return (
		<div className="rl-qd-gap rl-qd-gap-choices">
			<ToggleField
				label={ __( 'Drop-down lists', 'rooster-lms' ) }
				name="gap_select"
				lang={ lang }
				checked={ select }
				text={ __(
					'Show the words as a drop-down list',
					'rooster-lms'
				) }
				help={ __(
					'Each gap offers the question’s words to pick from: the first accepted answer of every gap and the extra words below. A gap with a numeric answer keeps its text box. Learners need not type, so keyboards, capitals and accents no longer matter.',
					'rooster-lms'
				) }
				onCommit={ ( v ) =>
					patch(
						{ gapSelect: v },
						changeLabel( __( 'Drop-down lists', 'rooster-lms' ) )
					)
				}
			/>
			{ select && (
				<>
					<TextArea
						label={ __(
							'Extra words (wrong choices)',
							'rooster-lms'
						) }
						name="gap_extra"
						lang={ lang }
						rows={ 3 }
						value={ extra.join( '\n' ) }
						help={ __(
							'One per line. Added to every gap’s list.',
							'rooster-lms'
						) }
						onCommit={ ( text ) =>
							patch(
								{ gapExtra: linesOf( text ) },
								changeLabel(
									__(
										'Extra words (wrong choices)',
										'rooster-lms'
									)
								)
							)
						}
					/>
					{ words.length >= 2 ? (
						<Notice tone="info" className="rl-qd-gap-choices__list">
							{ sprintf(
								/* translators: %s: the words, separated by " · ". */
								__( 'The list: %s', 'rooster-lms' ),
								words.join( ' · ' )
							) }
						</Notice>
					) : (
						<Notice tone="warning">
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
 * Accepted answers (one per line) and an optional numeric answer: the short answer's, or one gap's.
 *
 * @param {Object}   props          Props.
 * @param {string}   props.label    Label.
 * @param {Array}    props.answers  Answers.
 * @param {Object}   props.number   {value, tolerance} or null.
 * @param {Function} props.onCommit ( {answers, number} ).
 * @param {Object}   props.lang     Language.
 * @return {Element} Fields.
 */
function AnswersFields( { label, answers, number, onCommit, lang } ) {
	const [ v, setV ] = useState( number ? String( number.value ) : '' );
	const [ t, setT ] = useState(
		number ? String( number.tolerance || 0 ) : ''
	);
	useEffect( () => {
		setV( number ? String( number.value ) : '' );
		setT( number ? String( number.tolerance || 0 ) : '' );
	}, [ number ] );
	const commitNumber = () => {
		const next = numberOf( v, t );
		if ( JSON.stringify( next ) !== JSON.stringify( number || null ) ) {
			onCommit( { answers, number: next } );
		}
	};
	const kit = !! chromeUi();
	return (
		<>
			<TextArea
				label={ label }
				name="answers"
				lang={ lang }
				rows={ 3 }
				value={ ( answers || [] ).join( '\n' ) }
				help={ __(
					'One per line. List every spelling you accept, in every language of the quiz.',
					'rooster-lms'
				) }
				onCommit={ ( text ) =>
					onCommit( { answers: linesOf( text ), number } )
				}
			/>
			<FieldRow
				label={ __( 'Numeric answer (optional)', 'rooster-lms' ) }
				name="number"
				lang={ lang }
				help={ __(
					'Any number within the tolerance is right, written with a point or a comma.',
					'rooster-lms'
				) }
			>
				{ ( { id, describedBy } ) => (
					// On a chrome screen the kit's short inputs in its unit wrapper, the ± its unit text.
					<span
						className={
							kit ? 'rooster-admin-unit' : 'rl-qd-number'
						}
					>
						<input
							id={ id }
							className={ kitClass( 'rooster-lms-input', {
								short: true,
							} ) }
							inputMode="decimal"
							value={ v }
							aria-describedby={ describedBy }
							onChange={ ( e ) => setV( e.target.value ) }
							onBlur={ commitNumber }
							placeholder={ __( 'Value', 'rooster-lms' ) }
						/>
						<span
							className={
								kit
									? 'rooster-admin-unit__text'
									: 'rl-kit-number__unit'
							}
						>
							±
						</span>
						<input
							className={ kitClass( 'rooster-lms-input', {
								short: true,
							} ) }
							inputMode="decimal"
							value={ t }
							aria-label={ __( 'Tolerance', 'rooster-lms' ) }
							onChange={ ( e ) => setT( e.target.value ) }
							onBlur={ commitNumber }
							placeholder="0"
						/>
					</span>
				) }
			</FieldRow>
		</>
	);
}

/**
 * QT S8 (N5): the Numeric preset's unit and slider (shown when the question has a numeric answer).
 *
 * @param {Object} ctx The editor context.
 * @return {Element} The fields.
 */
function NumericFields( ctx ) {
	const { question, patch, lang } = ctx;
	const slider = question.slider || null;
	const s = slider || { min: 0, max: 100, step: 1 };
	const setSlider = ( part ) => {
		const next = { ...s, ...part };
		patch(
			{
				slider: {
					min: Number( next.min ) || 0,
					max: Number( next.max ) || 0,
					step: Number( next.step ) || 1,
				},
			},
			changeLabel( __( 'Slider', 'rooster-lms' ) )
		);
	};
	return (
		<>
			<TextInput
				label={ __( 'Unit', 'rooster-lms' ) }
				name="unitLabel"
				lang={ lang }
				value={ question.unitLabel || '' }
				help={ __(
					'Shown after the field (°C, kg, %).',
					'rooster-lms'
				) }
				onCommit={ ( v ) =>
					patch(
						{ unitLabel: v },
						changeLabel( __( 'Unit', 'rooster-lms' ) )
					)
				}
			/>
			<ToggleField
				name="slider"
				label={ __( 'Slider', 'rooster-lms' ) }
				help={ __(
					'Learners choose the value with a slider between a minimum and a maximum.',
					'rooster-lms'
				) }
				checked={ !! slider }
				lang={ lang }
				onCommit={ ( on ) =>
					patch(
						{ slider: on ? { min: 0, max: 100, step: 1 } : null },
						changeLabel( __( 'Slider', 'rooster-lms' ) )
					)
				}
			/>
			{ slider && (
				<div className="rl-qd-slider">
					<NumberInput
						label={ __( 'Minimum', 'rooster-lms' ) }
						name="slider_min"
						lang={ lang }
						value={ s.min }
						step={ 0.001 }
						onCommit={ ( v ) => setSlider( { min: v } ) }
					/>
					<NumberInput
						label={ __( 'Maximum', 'rooster-lms' ) }
						name="slider_max"
						lang={ lang }
						value={ s.max }
						step={ 0.001 }
						onCommit={ ( v ) => setSlider( { max: v } ) }
					/>
					<NumberInput
						label={ __( 'Step', 'rooster-lms' ) }
						name="slider_step"
						lang={ lang }
						value={ s.step }
						min={ 0.001 }
						step={ 0.001 }
						onCommit={ ( v ) => setSlider( { step: v } ) }
					/>
				</div>
			) }
		</>
	);
}

/**
 * QT S8 (N4): a feedback per answer, shown in the review beside the chosen answer.
 *
 * @param {Object} ctx The editor context.
 * @return {Element|null} The fields.
 */
function OptionFeedback( ctx ) {
	const { question, patch, lang } = ctx;
	const list = question.options || [];
	const has = list.some( ( o ) => !! o.feedback );
	const [ on, setOn ] = useState( has );
	const show = on || has;
	const switchId = 'rl-qd-feedback-' + ( question.uuid || '' );
	if ( ! list.length ) {
		return null;
	}
	return (
		<div className="rl-qd-feedback">
			<Switch
				id={ switchId }
				checked={ show }
				onChange={ ( e ) => setOn( e.target.checked ) }
				label={ __( 'Feedback per answer', 'rooster-lms' ) }
			/>
			{ show &&
				list.map( ( row, index ) => (
					<TextInput
						key={ row.uuid || index }
						label={ sprintf(
							/* translators: %d: answer number. */
							__( 'Feedback for answer %d', 'rooster-lms' ),
							index + 1
						) }
						name={ 'feedback_' + index }
						lang={ lang }
						translatable
						value={ row.feedback || '' }
						help={
							0 === index
								? __(
										'Shown in the review beside the answer the learner chose, never while answering.',
										'rooster-lms'
								  )
								: undefined
						}
						onCommit={ ( v ) =>
							patch(
								{
									options: list.map( ( o, i ) =>
										i === index
											? { ...o, feedback: v || undefined }
											: o
									),
								},
								changeLabel(
									__( 'Feedback per answer', 'rooster-lms' )
								)
							)
						}
					/>
				) ) }
		</div>
	);
}

/**
 * Answer key: per type.
 *
 * @param {Object} ctx Context.
 * @return {Element} Section.
 */
export function KeySection( ctx ) {
	const { question, patch, lang } = ctx;
	const type = question.qtype || question.type;
	if ( 'h5p' === type ) {
		// QT S11: the content is the key: edit it in the embedded editor, or pick another.
		return <H5PKey { ...ctx } />;
	}
	if ( 'hotspot' === type || 'label' === type ) {
		// QT S17 / S18: the areas drawn on the question's image (the zone editor the block editor shares).
		return (
			<ZoneEditor
				kind={ type }
				imageId={ Number( question.image ) || 0 }
				zones={ question.zones || [] }
				onChange={ ( zones ) =>
					patch(
						{ zones },
						changeLabel( __( 'Areas on the image', 'rooster-lms' ) )
					)
				}
				noImage={ __(
					'Choose the question’s image first (Images and hint, below): the areas are drawn on it.',
					'rooster-lms'
				) }
			/>
		);
	}
	if ( 'mark' === type ) {
		// QT S18: the passage, its right words marked.
		return (
			<MarkEditor
				passage={ question.passage || '' }
				onChange={ ( passage ) =>
					patch(
						{ passage },
						changeLabel( __( 'The text', 'rooster-lms' ) )
					)
				}
			/>
		);
	}
	if ( OPTION_TYPES.includes( type ) ) {
		return (
			<>
				<OptionsEditor { ...ctx } />
				{ 'order' !== type && <OptionFeedback { ...ctx } /> }
			</>
		);
	}
	if ( 'match' === type ) {
		return <PairsEditor { ...ctx } />;
	}
	if ( 'short' === type ) {
		return (
			<>
				<AnswersFields
					label={ __( 'Accepted answers', 'rooster-lms' ) }
					answers={ question.answers || [] }
					number={ question.number || null }
					lang={ lang }
					onCommit={ ( fields ) =>
						patch(
							fields,
							changeLabel(
								__( 'Accepted answers', 'rooster-lms' )
							)
						)
					}
				/>
				{ question.number && <NumericFields { ...ctx } /> }
			</>
		);
	}
	if ( 'gaps' === type ) {
		const gaps = question.gaps || [];
		if ( ! gaps.length ) {
			return (
				<Notice tone="info">
					{ __(
						'Write [[1]], [[2]] … in the question text where the gaps go.',
						'rooster-lms'
					) }
				</Notice>
			);
		}
		return (
			<>
				{ gaps.map( ( gap, index ) => (
					<div className="rl-qd-gap" key={ gap.uuid || index }>
						<AnswersFields
							label={ sprintf(
								/* translators: %d: gap number. */ __(
									'Gap [[%d]]: accepted answers',
									'rooster-lms'
								),
								index + 1
							) }
							answers={ gap.answers || [] }
							number={ gap.number || null }
							lang={ lang }
							onCommit={ ( fields ) =>
								patch(
									{
										gaps: gaps.map( ( g, i ) =>
											i === index
												? { ...g, ...fields }
												: g
										),
									},
									changeLabel(
										sprintf(
											/* translators: %d: gap number. */ __(
												'Gap %d',
												'rooster-lms'
											),
											index + 1
										)
									)
								)
							}
						/>
					</div>
				) ) }
				<GapChoicesFields
					question={ question }
					lang={ lang }
					patch={ patch }
				/>
			</>
		);
	}
	if ( 'rating' === type ) {
		const scale = question.scale || { min: 1, max: 5 };
		const nums = ( from, to ) =>
			Array.from( { length: to - from + 1 }, ( _x, i ) => ( {
				value: String( from + i ),
				label: String( from + i ),
			} ) );
		return (
			<>
				<SelectField
					label={ __( 'From', 'rooster-lms' ) }
					name="scale_min"
					lang={ lang }
					options={ nums( 1, 9 ) }
					value={ String( scale.min ) }
					number
					onCommit={ ( v ) =>
						patch(
							{
								scale: {
									min: v,
									max: Math.max( v + 1, scale.max ),
								},
							},
							changeLabel( __( 'Rating scale', 'rooster-lms' ) )
						)
					}
				/>
				<SelectField
					label={ __( 'To', 'rooster-lms' ) }
					name="scale_max"
					lang={ lang }
					options={ nums( scale.min + 1, 10 ) }
					value={ String( scale.max ) }
					number
					onCommit={ ( v ) =>
						patch(
							{ scale: { min: scale.min, max: v } },
							changeLabel( __( 'Rating scale', 'rooster-lms' ) )
						)
					}
				/>
				<TextInput
					label={ __( 'Label of the lowest point', 'rooster-lms' ) }
					name="lowLabel"
					lang={ lang }
					translatable
					value={ question.lowLabel || '' }
					placeholder={ __( 'Not at all', 'rooster-lms' ) }
					onCommit={ ( v ) =>
						patch(
							{ lowLabel: v },
							changeLabel(
								__( 'Label of the lowest point', 'rooster-lms' )
							)
						)
					}
				/>
				<TextInput
					label={ __( 'Label of the highest point', 'rooster-lms' ) }
					name="highLabel"
					lang={ lang }
					translatable
					value={ question.highLabel || '' }
					placeholder={ __( 'Very much', 'rooster-lms' ) }
					onCommit={ ( v ) =>
						patch(
							{ highLabel: v },
							changeLabel(
								__(
									'Label of the highest point',
									'rooster-lms'
								)
							)
						)
					}
				/>
				<ToggleField
					label={ __( 'Recommend score (NPS, 0–10)', 'rooster-lms' ) }
					name="nps"
					lang={ lang }
					checked={ Boolean( question.nps ) }
					text={ __(
						'The scale runs from 0 to 10 and the report shows the recommend score',
						'rooster-lms'
					) }
					onCommit={ ( v ) =>
						patch(
							v
								? {
										nps: true,
										self: false,
										scale: { min: 0, max: 10 },
								  }
								: { nps: false, scale: { min: 1, max: 5 } },
							changeLabel(
								__( 'Recommend score', 'rooster-lms' )
							)
						)
					}
				/>
				<ToggleField
					label={ __( 'Self-assessment', 'rooster-lms' ) }
					name="self"
					lang={ lang }
					checked={ Boolean( question.self ) }
					text={ __(
						'The feedback report compares these ratings with the chapter’s quiz results',
						'rooster-lms'
					) }
					onCommit={ ( v ) =>
						patch(
							{ self: v },
							changeLabel(
								__( 'Self-assessment', 'rooster-lms' )
							)
						)
					}
				/>
			</>
		);
	}
	return (
		<Notice tone="info">
			{ __(
				'Essays are graded by course staff and by the organisation’s managers and instructors.',
				'rooster-lms'
			) }
		</Notice>
	);
}

/**
 * Points (decimals allowed).
 *
 * @param {Object} ctx Context.
 * @return {Element} Field.
 */
function PointsField( ctx ) {
	const { question, patch, lang } = ctx;
	const c = useCommit( {
		value: String( question.points ?? 1 ),
		onCommit: ( v ) => {
			const n = pointsOf( v );
			return null === n
				? null
				: patch(
						{ points: n },
						changeLabel( __( 'Points', 'rooster-lms' ) )
				  );
		},
		normal: ( v ) => {
			const n = pointsOf( v );
			return null === n ? String( v ).trim() : String( n );
		},
	} );
	return (
		<FieldRow
			label={ __( 'Points', 'rooster-lms' ) }
			name="points"
			lang={ lang }
			error={ c.error }
			help={ __( '0 to 100, halves allowed.', 'rooster-lms' ) }
		>
			{ ( { id, describedBy, invalid } ) => (
				<input
					id={ id }
					className={ kitClass( 'rooster-lms-input rl-qd-points', {
						short: true,
					} ) }
					inputMode="decimal"
					value={ c.draft }
					aria-invalid={ invalid || undefined }
					aria-describedby={ describedBy }
					onChange={ ( e ) => c.change( e.target.value ) }
					onBlur={ c.commit }
					onKeyDown={ ( e ) => {
						if ( 'Enter' === e.key ) {
							e.preventDefault();
							c.commit();
						} else if ( 'Escape' === e.key ) {
							e.stopPropagation();
							c.reset();
						}
					} }
				/>
			) }
		</FieldRow>
	);
}

/**
 * Scoring: points, time to answer, partly right answers, typed-answer matching.
 *
 * @param {Object} ctx Context.
 * @return {Element} Section.
 */
export function ScoringSection( ctx ) {
	const { question, patch, lang } = ctx;
	const type = question.qtype || question.type;
	const rating = 'rating' === type;
	const essay = 'essay' === type;
	const typed = 'gaps' === type || 'short' === type;
	const fold = question.fold || { accents: 'caps', homoglyphs: true };
	let partial = '';
	if ( true === question.partial ) {
		partial = 'yes';
	} else if ( false === question.partial ) {
		partial = 'no';
	}
	return (
		<>
			{ ! rating && <PointsField { ...ctx } /> }
			{ ! rating && ! essay && (
				<NumberInput
					label={ __( 'Time to answer', 'rooster-lms' ) }
					name="timeLimit"
					lang={ lang }
					value={ question.timeLimit }
					min={ 5 }
					max={ 3600 }
					nullable
					unit={ __( 'seconds', 'rooster-lms' ) }
					placeholder={ __( 'Quiz default', 'rooster-lms' ) }
					help={ __(
						'Used when the quiz shows one question at a time. Empty: the quiz’s default. Changing it never creates a new version.',
						'rooster-lms'
					) }
					onCommit={ ( v ) =>
						patch(
							{ timeLimit: v },
							changeLabel( __( 'Time to answer', 'rooster-lms' ) )
						)
					}
				/>
			) }
			{ ! rating && ! essay && 'short' !== type && (
				<SelectField
					label={ __( 'Interactive rendering', 'rooster-lms' ) }
					name="interactive"
					lang={ lang }
					help={ __(
						'Whether this question renders through an interactive H5P widget; the quiz’s setting decides by default.',
						'rooster-lms'
					) }
					options={ [
						{
							value: '',
							label: __( 'Quiz default', 'rooster-lms' ),
						},
						{ value: 'on', label: __( 'Always', 'rooster-lms' ) },
						{ value: 'off', label: __( 'Never', 'rooster-lms' ) },
					] }
					value={ question.interactive || '' }
					onCommit={ ( v ) =>
						patch(
							{ interactive: v },
							changeLabel(
								__( 'Interactive rendering', 'rooster-lms' )
							)
						)
					}
				/>
			) }
			{ ! rating && ! essay && (
				<SelectField
					label={ __( 'Partly right answers', 'rooster-lms' ) }
					name="partial"
					lang={ lang }
					options={ [
						{
							value: '',
							label: __( 'Default for this type', 'rooster-lms' ),
						},
						{
							value: 'yes',
							label: __(
								'Give points for the right part',
								'rooster-lms'
							),
						},
						{
							value: 'no',
							label: __( 'All or nothing', 'rooster-lms' ),
						},
					] }
					value={ partial }
					onCommit={ ( v ) =>
						patch(
							{ partial: partialOf( v ) },
							changeLabel(
								__( 'Partly right answers', 'rooster-lms' )
							)
						)
					}
					help={ __(
						'Gaps and matching give partial points by default; the others are all or nothing.',
						'rooster-lms'
					) }
				/>
			) }
			{ typed && (
				<>
					<SelectField
						label={ __( 'Accents', 'rooster-lms' ) }
						name="fold_accents"
						lang={ lang }
						options={ [
							{
								value: 'caps',
								label: __(
									'Ignore accents only in capitals (Greek rule)',
									'rooster-lms'
								),
							},
							{
								value: 'always',
								label: __(
									'Always ignore accents',
									'rooster-lms'
								),
							},
							{
								value: 'never',
								label: __(
									'Accents must match',
									'rooster-lms'
								),
							},
						] }
						value={ fold.accents || 'caps' }
						onCommit={ ( v ) =>
							patch(
								{ fold: { ...fold, accents: v } },
								changeLabel( __( 'Accents', 'rooster-lms' ) )
							)
						}
					/>
					<ToggleField
						label={ __( 'Lookalike letters', 'rooster-lms' ) }
						name="fold_homoglyphs"
						lang={ lang }
						checked={ false !== fold.homoglyphs }
						text={ __(
							'Accept Latin letters that look like Greek ones (and the reverse)',
							'rooster-lms'
						) }
						onCommit={ ( v ) =>
							patch(
								{ fold: { ...fold, homoglyphs: v } },
								changeLabel(
									__( 'Lookalike letters', 'rooster-lms' )
								)
							)
						}
					/>
				</>
			) }
			{ rating && (
				<Notice tone="info">
					{ __(
						'A rating is recorded, never graded.',
						'rooster-lms'
					) }
				</Notice>
			) }
		</>
	);
}

/**
 * Images and hint: the question's image, one per option (choices) or pair side (matching), the hint.
 *
 * @param {Object} ctx Context.
 * @return {Element} Section.
 */
export function MediaSection( ctx ) {
	const { question, patch, lang, boot } = ctx;
	const type = question.qtype || question.type;
	const can = Boolean( boot.media );
	const file = ( id ) =>
		id > 0
			? {
					id,
					title: sprintf(
						/* translators: %d: attachment ID. */ __(
							'Image #%d',
							'rooster-lms'
						),
						id
					),
			  }
			: null;
	const options = question.options || [];
	const pairs = question.pairs || [];
	return (
		<>
			{ ! can && (
				<Notice tone="info">
					{ __(
						'You may not upload files on this site; images are chosen in the block editor by someone who may.',
						'rooster-lms'
					) }
				</Notice>
			) }
			<MediaPicker
				label={ __( 'Image with the question', 'rooster-lms' ) }
				name="image"
				lang={ lang }
				type="image"
				value={ file( Number( question.image ) || 0 ) }
				readOnly={ ! can }
				onCommit={ ( f ) =>
					patch(
						{ image: f ? Number( f.id ) : 0 },
						changeLabel(
							__( 'Image with the question', 'rooster-lms' )
						)
					)
				}
			/>
			<MediaPicker
				label={ __(
					'Sound or video with the question',
					'rooster-lms'
				) }
				name="media"
				lang={ lang }
				type={ [ 'audio', 'video' ] }
				value={
					Number( question.media ) > 0
						? {
								id: Number( question.media ),
								title: sprintf(
									/* translators: %d: attachment ID. */ __(
										'File #%d',
										'rooster-lms'
									),
									Number( question.media )
								),
						  }
						: null
				}
				readOnly={ ! can }
				onCommit={ ( f ) =>
					patch(
						{ media: f ? Number( f.id ) : 0 },
						changeLabel(
							__(
								'Sound or video with the question',
								'rooster-lms'
							)
						)
					)
				}
			/>
			{ OPTION_TYPES.includes( type ) &&
				options.map( ( row, index ) => (
					<MediaPicker
						key={ row.uuid || index }
						label={ sprintf(
							/* translators: 1: option number, 2: option text. */ __(
								'Image of option %1$d (%2$s)',
								'rooster-lms'
							),
							index + 1,
							row.label || '…'
						) }
						name={ 'option_image_' + index }
						lang={ lang }
						type="image"
						value={ file( Number( row.image ) || 0 ) }
						readOnly={ ! can }
						onCommit={ ( f ) =>
							patch(
								{
									options: options.map( ( o, i ) =>
										i === index
											? {
													...o,
													image: f
														? Number( f.id )
														: 0,
											  }
											: o
									),
								},
								changeLabel(
									__( 'Option images', 'rooster-lms' )
								)
							)
						}
					/>
				) ) }
			{ 'match' === type &&
				pairs.map( ( row, index ) => (
					<div
						className="rl-qd-pair-images"
						key={ row.uuid || index }
					>
						<MediaPicker
							label={ sprintf(
								/* translators: %d: pair number. */ __(
									'Image of pair %d, left',
									'rooster-lms'
								),
								index + 1
							) }
							name={ 'pair_image_' + index }
							lang={ lang }
							type="image"
							value={ file( Number( row.image ) || 0 ) }
							readOnly={ ! can }
							onCommit={ ( f ) =>
								patch(
									{
										pairs: pairs.map( ( p, i ) =>
											i === index
												? {
														...p,
														image: f
															? Number( f.id )
															: 0,
												  }
												: p
										),
									},
									changeLabel(
										__( 'Pair images', 'rooster-lms' )
									)
								)
							}
						/>
						<MediaPicker
							label={ sprintf(
								/* translators: %d: pair number. */ __(
									'Image of pair %d, right',
									'rooster-lms'
								),
								index + 1
							) }
							name={ 'pair_match_image_' + index }
							lang={ lang }
							type="image"
							value={ file( Number( row.matchImage ) || 0 ) }
							readOnly={ ! can }
							onCommit={ ( f ) =>
								patch(
									{
										pairs: pairs.map( ( p, i ) =>
											i === index
												? {
														...p,
														matchImage: f
															? Number( f.id )
															: 0,
												  }
												: p
										),
									},
									changeLabel(
										__( 'Pair images', 'rooster-lms' )
									)
								)
							}
						/>
					</div>
				) ) }
			<TextArea
				label={ __( 'Hint', 'rooster-lms' ) }
				name="hint"
				lang={ lang }
				translatable
				rows={ 3 }
				value={ question.hint || '' }
				help={ __(
					'Shown when a learner asks for a hint.',
					'rooster-lms'
				) }
				onCommit={ ( v ) =>
					patch(
						{ hint: v },
						changeLabel( __( 'Hint', 'rooster-lms' ) )
					)
				}
			/>
		</>
	);
}

/**
 * Explanation: shown with the correct answers.
 *
 * @param {Object} ctx Context.
 * @return {Element} Section.
 */
export function ExplanationSection( ctx ) {
	const { question, patch, lang } = ctx;
	return (
		<RichTextField
			label={ __( 'Explanation', 'rooster-lms' ) }
			name="explanation"
			lang={ lang }
			translatable
			value={ question.explanation || '' }
			minRows={ 6 }
			help={ __(
				'Shown with the correct answers when the quiz reveals them.',
				'rooster-lms'
			) }
			onCommit={ ( html ) =>
				patch(
					{ explanation: html },
					changeLabel( __( 'Explanation', 'rooster-lms' ) )
				)
			}
		/>
	);
}

/**
 * Advanced: the version shown, "Save as a new version", the block editor, delete.
 *
 * @param {Object} ctx Context.
 * @return {Element} Section.
 */
export function AdvancedSection( ctx ) {
	const { question, patch, quiz, remove } = ctx;
	const version = question.version || {};
	return (
		<>
			<p className="rl-cb-section__desc">
				{ version.no
					? sprintf(
							/* translators: 1: version number, 2: date. */
							__(
								'Version %1$s, saved %2$s. A change of the answer key, the type, the points or the options makes a new version; earlier attempts keep theirs.',
								'rooster-lms'
							),
							String( version.no ),
							version.at || ''
					  )
					: __(
							'Not saved as a question yet (the quiz has no mirrored row for it).',
							'rooster-lms'
					  ) }
			</p>
			<p>
				<Button
					size="sm"
					variant="outline"
					onClick={ () =>
						patch(
							{
								revision:
									( Number( question.revision ) || 0 ) + 1,
							},
							__( 'Save as a new version', 'rooster-lms' )
						)
					}
				>
					{ __( 'Save as a new version', 'rooster-lms' ) }
				</Button>{ ' ' }
				<span className="rl-cb-muted">
					{ __(
						'Forces a new version without changing the key (a regrade boundary).',
						'rooster-lms'
					) }
				</span>
			</p>
			<p className="rl-cb-muted">
				{ sprintf(
					/* translators: %s: UUID. */
					__( 'Identifier: %s', 'rooster-lms' ),
					question.uuid
				) }
			</p>
			<p>
				{ quiz.edit && (
					<a
						className={ kitClass(
							'rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm'
						) }
						href={ quiz.edit }
					>
						{ __(
							'Open the quiz in the block editor',
							'rooster-lms'
						) }
					</a>
				) }{ ' ' }
				<Button size="sm" variant="destructive" onClick={ remove }>
					{ __( 'Delete this question', 'rooster-lms' ) }
				</Button>
			</p>
		</>
	);
}
