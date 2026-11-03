/**
 * The question type control (M4B-PLAN 5.1, 10; M4B-D18). A saved question (one R60 lists) shows its type as text with
 * "Change type…": a modal lists the eight types, the ones not possible with the reason, every other with what it keeps,
 * what it drops, what the author will need to do and whether earlier answers can be regraded; confirming applies the
 * conversion (the editor's undo restores it). A new question keeps the plain select, which applies the same
 * conversion. Either way the next save creates a new version of a saved question (its type is part of the version),
 * and the save re-aligns earlier answers to it where the conversion maps them (Assessment\Realign). Whether they can
 * be regraded is judged against the versions that hold them (R60 'answered'), as the regrade will judge it, not
 * against the type in the editor (which may be an unsaved conversion already). On a translation post the type is
 * shown only: types and answer keys come from the main language (M4-D06).
 */
import { Button, Modal, SelectControl } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { newUuid } from '../shared/question-helpers';
import {
	SURVEY_TYPES,
	conversions,
	convertQuestion,
	regradeAgainst,
	typesFor,
} from '../shared/question-convert';
import {
	disabledText,
	droppedText,
	keptText,
	regradeClassText,
	todoText,
	typeLabel,
} from '../shared/question-texts';

/**
 * Labels of new true/false options.
 *
 * @return {{true: string, false: string}} Labels.
 */
function trueFalseLabels() {
	return {
		true: __( 'True', 'rooster-lms' ),
		false: __( 'False', 'rooster-lms' ),
	};
}

/**
 * A UUID factory for previews only (the details of a conversion do not depend on the new UUIDs).
 *
 * @return {Function} Factory.
 */
function previewUuids() {
	let n = 0;
	return () => {
		n++;
		return `00000000-0000-4000-8000-${ String( n ).padStart( 12, '0' ) }`;
	};
}

/**
 * Applies a conversion with fresh UUIDs.
 *
 * @param {Object}   attributes Block attributes.
 * @param {string}   to         New type.
 * @param {boolean}  survey     Whether the quiz is a survey.
 * @param {Function} onConvert  Receives convertQuestion()'s result.
 */
function apply( attributes, to, survey, onConvert ) {
	const result = convertQuestion(
		attributes,
		to,
		trueFalseLabels(),
		newUuid,
		{ survey }
	);
	if ( result.allowed ) {
		onConvert( result );
	}
}

/**
 * The details of one conversion in the modal.
 *
 * @param {Object}  props
 * @param {Object}  props.result   convertQuestion() result.
 * @param {Object}  props.rule     conversions() entry.
 * @param {string}  props.from     Current type.
 * @param {string}  props.to       New type.
 * @param {boolean} props.survey   Whether the quiz is a survey.
 * @param {Array}   props.answered R60 'answered' of the question (the versions holding earlier answers).
 */
function Details( { result, rule, from, to, survey, answered } ) {
	const regrade = regradeAgainst( answered, result.attributes, {
		survey,
	} ) || { regrade: rule.regrade, regradeReason: rule.regradeReason };
	const earlier = ( answered || [] ).filter(
		( v ) => v && ( Number( v.answers ) || 0 ) > 0
	);
	// The type the earlier answers were given on, when they were all given on one type.
	const answeredType =
		earlier.length > 0 &&
		earlier.every( ( v ) => v.type === earlier[ 0 ].type )
			? earlier[ 0 ].type
			: from;
	const kept = result.kept.parts.map( keptText ).join( ', ' );
	const dropped = result.dropped.map( droppedText ).join( ', ' );
	const todo = result.todo
		.map( ( code ) => todoText( code, survey ) )
		.join( ' ' );
	return (
		<span className="rooster-lms-change-type__details">
			<span>
				{ sprintf(
					/* translators: %s: what the conversion keeps, e.g. "the question text, the options". */
					__( 'Kept: %s.', 'rooster-lms' ),
					kept
				) }
			</span>
			{ dropped !== '' && (
				<span>
					{ sprintf(
						/* translators: %s: what the conversion removes, e.g. "3 options". */
						__( 'Removed: %s.', 'rooster-lms' ),
						dropped
					) }
				</span>
			) }
			{ todo !== '' && (
				<span>
					{ sprintf(
						/* translators: %s: what the author still has to do. */
						__( 'You will need to: %s', 'rooster-lms' ),
						todo
					) }
				</span>
			) }
			<span>
				{ regradeClassText(
					regrade.regrade,
					regrade.regradeReason,
					answeredType,
					to
				) }
			</span>
		</span>
	);
}

/**
 * The control.
 *
 * @param {Object}   props
 * @param {Object}   props.attributes Block attributes.
 * @param {boolean}  props.saved      Whether the question is saved (listed by R60).
 * @param {boolean}  props.locked     Whether the type is shown only (a translation post).
 * @param {boolean}  props.survey     Whether the quiz is a survey.
 * @param {Array}    props.answered   R60 'answered' of the question ([] when unknown).
 * @param {Function} props.onConvert  Receives convertQuestion()'s result.
 */
export default function ChangeType( {
	attributes,
	saved,
	locked,
	survey,
	answered = [],
	onConvert,
} ) {
	const [ open, setOpen ] = useState( false );
	const [ choice, setChoice ] = useState( '' );
	const from = SURVEY_TYPES.includes( attributes.qtype )
		? attributes.qtype
		: 'single';
	// A survey also offers the rating scale (M4c); a rating outside a survey can still change to another type.
	const types = useMemo(
		() =>
			survey || from === 'rating' ? SURVEY_TYPES : typesFor( false ),
		[ survey, from ]
	);
	const rules = useMemo(
		() => conversions( attributes, { survey } ),
		[ attributes, survey ]
	);
	const previews = useMemo( () => {
		if ( ! open ) {
			return {};
		}
		const out = {};
		for ( const to of types ) {
			out[ to ] = convertQuestion(
				attributes,
				to,
				trueFalseLabels(),
				previewUuids(),
				{ survey }
			);
		}
		return out;
	}, [ open, attributes, survey, types ] );

	if ( locked ) {
		return (
			<p className="rooster-lms-change-type__current">
				{ sprintf(
					/* translators: %s: the question type. */
					__( 'Type: %s', 'rooster-lms' ),
					typeLabel( from )
				) }
			</p>
		);
	}

	if ( ! saved ) {
		return (
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Type', 'rooster-lms' ) }
				value={ from }
				options={ types.map( ( type ) => ( {
					label:
						type !== from && ! rules[ type ].allowed
							? sprintf(
									/* translators: 1: a question type, 2: why it cannot be chosen now. */
									__( '%1$s (%2$s)', 'rooster-lms' ),
									typeLabel( type ),
									disabledText( rules[ type ].reason )
							  )
							: typeLabel( type ),
					value: type,
					disabled: type !== from && ! rules[ type ].allowed,
				} ) ) }
				onChange={ ( to ) =>
					apply( attributes, to, survey, onConvert )
				}
			/>
		);
	}

	const close = () => {
		setOpen( false );
		setChoice( '' );
	};
	return (
		<div className="rooster-lms-change-type">
			<p className="rooster-lms-change-type__current">
				{ sprintf(
					/* translators: %s: the question type. */
					__( 'Type: %s', 'rooster-lms' ),
					typeLabel( from )
				) }
			</p>
			<Button variant="secondary" onClick={ () => setOpen( true ) }>
				{ __( 'Change type…', 'rooster-lms' ) }
			</Button>
			{ open && (
				<Modal
					title={ __( 'Change the question type', 'rooster-lms' ) }
					onRequestClose={ close }
					className="rooster-lms-change-type__modal"
				>
					<p>
						{ __(
							'Saving after a type change creates a new version of the question and re-aligns learners’ earlier answers to it; answers the new type cannot map keep their grades.',
							'rooster-lms'
						) }
					</p>
					<fieldset className="rooster-lms-change-type__list">
						<legend className="screen-reader-text">
							{ __( 'New type', 'rooster-lms' ) }
						</legend>
						{ types.map( ( to ) => {
							const rule = rules[ to ];
							const id = `rooster-lms-change-type-${ to }`;
							return (
								<div
									key={ to }
									className={ `rooster-lms-change-type__option${
										rule.allowed ? '' : ' is-disabled'
									}${ choice === to ? ' is-selected' : '' }` }
									data-type={ to }
								>
									<input
										type="radio"
										id={ id }
										name="rooster-lms-change-type"
										value={ to }
										disabled={ ! rule.allowed }
										checked={ choice === to }
										onChange={ () => setChoice( to ) }
									/>
									<label htmlFor={ id }>
										<strong>{ typeLabel( to ) }</strong>
										{ ! rule.allowed && (
											<span className="rooster-lms-change-type__reason">
												{ disabledText( rule.reason ) }
											</span>
										) }
										{ rule.allowed && previews[ to ] && (
											<Details
												result={ previews[ to ] }
												rule={ rule }
												from={ from }
												to={ to }
												survey={ survey }
												answered={ answered }
											/>
										) }
									</label>
								</div>
							);
						} ) }
					</fieldset>
					<div className="rooster-lms-modal__buttons">
						<Button variant="tertiary" onClick={ close }>
							{ __( 'Cancel', 'rooster-lms' ) }
						</Button>
						<Button
							variant="primary"
							disabled={ choice === '' }
							onClick={ () => {
								apply( attributes, choice, survey, onConvert );
								close();
							} }
						>
							{ choice
								? sprintf(
										/* translators: %s: the new question type. */
										__( 'Change to %s', 'rooster-lms' ),
										typeLabel( choice )
								  )
								: __( 'Change type', 'rooster-lms' ) }
						</Button>
					</div>
				</Modal>
			) }
		</div>
	);
}
