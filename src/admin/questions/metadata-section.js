/**
 * AQ T1 (Adaptive Quiz plan §4.3): the Metadata section's fields (split from metadata.js at the P0 integration, loaded
 * lazily): the expected time (blank = derived, the derived value as the placeholder), the variant family, "This changes
 * what the question asks" (saved questions only), Rooster LMS Pro's extra fields, and (AQ T3) a saved question's raw
 * item facts. Every field saves itself through ctx.patch( fields, label ).
 */
import { lazy, Suspense, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { FieldRow, TextInput, ToggleField, useCommit } from '../kit/fields';
import { SelectField } from '../kit/select-field';
import { Button, Dialog } from '../kit/ui';
import { chromeUi, kitClass } from '../kit/chrome-kit';
import { changeLabel } from './helpers';
import { plainText } from './writes';
import { extraOf, withExtra } from './metadata';

// AQ T3: the item facts are their own chunk.
const ItemFacts = lazy( () =>
	import( /* webpackChunkName: "questions-item-facts" */ './item-facts' )
);

/**
 * The expected time: seconds, blank = derived (the derived value as the placeholder).
 *
 * @param {Object} ctx The sections' context.
 * @return {Element} Field.
 */
function ExpectedTimeField( ctx ) {
	const { question, patch, lang } = ctx;
	const derived = Number( question.derived_time ) || 0;
	const c = useCommit( {
		value:
			null === question.expectedTime ||
			undefined === question.expectedTime
				? ''
				: String( question.expectedTime ),
		onCommit: ( v ) =>
			patch(
				{ expectedTime: '' === v ? null : Number( v ) },
				changeLabel( __( 'Expected time', 'rooster-lms' ) )
			),
		normal: ( v ) => {
			const s = String( v ?? '' ).trim();
			if ( '' === s ) {
				return '';
			}
			const n = Math.round( Number( s ) );
			return Number.isFinite( n ) && n > 0
				? String( Math.min( 7200, n ) )
				: '';
		},
	} );
	const ui = chromeUi();
	return (
		<FieldRow
			label={ __( 'Expected time', 'rooster-lms' ) }
			name="expectedTime"
			lang={ lang }
			error={ c.error }
			help={ sprintf(
				/* translators: %s: number of seconds. */
				__(
					'Seconds a learner needs to read and answer it. Empty: derived from the type and the length of the text (now %s s). Never a new version.',
					'rooster-lms'
				),
				String( derived )
			) }
		>
			{ ( { id, describedBy, invalid, readOnly } ) => (
				<span className={ ui ? 'rooster-admin-unit' : 'rl-kit-number' }>
					<input
						id={ id }
						className={ kitClass( 'rooster-lms-input', {
							short: true,
						} ) }
						type="number"
						inputMode="numeric"
						min={ 1 }
						max={ 7200 }
						step="1"
						placeholder={ derived ? String( derived ) : '' }
						value={ c.draft }
						readOnly={ readOnly }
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
					<span
						className={
							ui
								? 'rooster-admin-unit__text'
								: 'rl-kit-number__unit'
						}
					>
						{ __( 'seconds', 'rooster-lms' ) }
					</span>
				</span>
			) }
		</FieldRow>
	);
}

/**
 * The variant family: another question of this quiz (not a variant itself), or none.
 *
 * @param {Object} ctx The sections' context.
 * @return {Element} Field.
 */
function FamilyField( ctx ) {
	const { question, patch, model, lang } = ctx;
	const others = model
		.all()
		.filter( ( q ) => q.uuid !== question.uuid && ! q.family );
	const current = String( question.family || '' );
	const options = [
		{
			value: '',
			label: __( 'None: a question of its own', 'rooster-lms' ),
		},
	].concat(
		others.map( ( q ) => {
			const text = plainText( q.text );
			return {
				value: q.uuid,
				label: sprintf(
					/* translators: 1: question number, 2: its text. */
					__( 'Question %1$s: %2$s', 'rooster-lms' ),
					String( q.position || '' ),
					text.length > 60 ? text.slice( 0, 59 ) + '…' : text
				),
			};
		} )
	);
	return (
		<SelectField
			label={ __( 'Variant of', 'rooster-lms' ) }
			name="family"
			lang={ lang }
			options={ options }
			value={ current }
			onCommit={ ( v ) =>
				patch(
					{ family: String( v || '' ) },
					changeLabel( __( 'Variant of', 'rooster-lms' ) )
				)
			}
			help={ __(
				'A variant asks the same thing in another way: it takes the difficulty and skill of the question it varies.',
				'rooster-lms'
			) }
		/>
	);
}

/**
 * "This changes what the question asks": a new version whose calibration starts again (asked first).
 *
 * @param {Object} ctx The sections' context.
 * @return {Element} Row.
 */
function NewEpoch( ctx ) {
	const { question, newEpoch } = ctx;
	const [ asking, setAsking ] = useState( false );
	return (
		<div className="rl-qd-epoch">
			<p className="rl-qd-epoch__line">
				<Button
					size="sm"
					variant="outline"
					className="rl-qd-epoch__button"
					disabled={ ! newEpoch }
					onClick={ () => setAsking( true ) }
				>
					{ __(
						'This changes what the question asks…',
						'rooster-lms'
					) }
				</Button>{ ' ' }
				<span className="rl-cb-muted">
					{ sprintf(
						/* translators: %s: calibration epoch number. */
						__( 'Calibration %s', 'rooster-lms' ),
						String( Number( question.epoch ) || 1 )
					) }
				</span>
			</p>
			<p className="rl-cb-muted">
				{ __(
					'Use it after an edit that makes this another question to answer: its earlier answers then stop counting for its difficulty. Fixing a wrong answer key does not need it (a regrade handles that); adding or removing options or changing the type starts a new calibration by itself.',
					'rooster-lms'
				) }
			</p>
			{ asking && (
				<Dialog
					title={ __( 'Start a new calibration?', 'rooster-lms' ) }
					role="alertdialog"
					onClose={ () => setAsking( false ) }
					initialFocus=".rl-qd-epoch-cancel"
					footer={
						<>
							<Button
								variant="outline"
								className="rl-qd-epoch-cancel"
								onClick={ () => setAsking( false ) }
							>
								{ __( 'Cancel', 'rooster-lms' ) }
							</Button>
							<Button
								variant="primary"
								className="rl-qd-epoch-confirm"
								onClick={ () => {
									setAsking( false );
									newEpoch();
								} }
							>
								{ __( 'Save a new version', 'rooster-lms' ) }
							</Button>
						</>
					}
				>
					<p>
						{ __(
							'This saves a new version of the question. Past attempts keep the version they answered; the answers given so far no longer measure how hard the question is.',
							'rooster-lms'
						) }
					</p>
				</Dialog>
			) }
		</div>
	);
}

/**
 * A number field of an extra field (decimals as its step allows; '' takes the value out).
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.field    The descriptor.
 * @param {*}        props.value    The value.
 * @param {Function} props.onCommit ( value|null ).
 * @param {Object}   props.lang     {current, default}.
 * @return {Element} Field.
 */
function ExtraNumber( { field, value, onCommit, lang } ) {
	const c = useCommit( {
		value: null === value || undefined === value ? '' : String( value ),
		onCommit: ( v ) => onCommit( '' === v ? null : Number( v ) ),
		normal: ( v ) => {
			const s = String( v ?? '' ).trim();
			return '' === s || ! Number.isFinite( Number( s ) ) ? '' : s;
		},
	} );
	return (
		<FieldRow
			label={ field.label }
			name={ 'extra-' + field.key }
			lang={ lang }
			help={ field.help || undefined }
			error={ c.error }
		>
			{ ( { id, describedBy, readOnly } ) => (
				<input
					id={ id }
					className={ kitClass( 'rooster-lms-input', {
						short: true,
					} ) }
					type="number"
					step={ null === field.step ? 'any' : field.step }
					min={ null === field.min ? undefined : field.min }
					max={ null === field.max ? undefined : field.max }
					value={ c.draft }
					readOnly={ readOnly }
					aria-describedby={ describedBy }
					onChange={ ( e ) => c.change( e.target.value ) }
					onBlur={ c.commit }
					onKeyDown={ ( e ) => {
						if ( 'Enter' === e.key ) {
							e.preventDefault();
							c.commit();
						}
					} }
				/>
			) }
		</FieldRow>
	);
}

/**
 * The extra fields (rooster_lms_question_metadata_fields), each saved into the block's `extra`.
 *
 * @param {Object} ctx The sections' context.
 * @return {Element|null} Fields.
 */
function ExtraFields( ctx ) {
	const { question, patch, model, lang } = ctx;
	const fields = model.fields ? model.fields() : [];
	if ( ! fields.length ) {
		return null;
	}
	const extra = extraOf( question.extra );
	const save = ( field, value ) =>
		patch(
			{ extra: withExtra( question.extra, field.key, value ) },
			changeLabel( field.label )
		);
	return (
		<div className="rl-qd-extra" data-rl-qd-extra>
			{ fields.map( ( field ) => {
				const value = extra[ field.key ];
				switch ( field.type ) {
					case 'number':
						return (
							<ExtraNumber
								key={ field.key }
								field={ field }
								value={ value }
								lang={ lang }
								onCommit={ ( v ) => save( field, v ) }
							/>
						);
					case 'select':
						return (
							<SelectField
								key={ field.key }
								label={ field.label }
								name={ 'extra-' + field.key }
								lang={ lang }
								help={ field.help || undefined }
								options={ [
									{
										value: '',
										label: __( '—', 'rooster-lms' ),
									},
								].concat( field.options || [] ) }
								value={
									undefined === value ? '' : String( value )
								}
								onCommit={ ( v ) => save( field, v ) }
							/>
						);
					case 'checkbox':
						return (
							<ToggleField
								key={ field.key }
								label={ field.label }
								name={ 'extra-' + field.key }
								lang={ lang }
								help={ field.help || undefined }
								checked={ true === value }
								onCommit={ ( v ) => save( field, !! v ) }
							/>
						);
					default:
						return (
							<TextInput
								key={ field.key }
								label={ field.label }
								name={ 'extra-' + field.key }
								lang={ lang }
								help={ field.help || undefined }
								maxLength={ 500 }
								value={
									undefined === value ? '' : String( value )
								}
								onCommit={ ( v ) => save( field, v ) }
							/>
						);
				}
			} ) }
		</div>
	);
}

/**
 * The Metadata part: expected time, variant family, "this changes what the question asks" (saved questions only), the
 * extra fields.
 *
 * @param {Object} ctx The sections' context.
 * @return {Element} Section.
 */
export default function MetadataSection( ctx ) {
	const { question, survey } = ctx;
	const saved = Number( ( question.version || {} ).no ) > 0;
	return (
		<>
			{ ! survey && <ExpectedTimeField { ...ctx } /> }
			{ ! survey && <FamilyField { ...ctx } /> }
			{ ! survey && saved && <NewEpoch { ...ctx } /> }
			<ExtraFields { ...ctx } />
			{ /* AQ T3 (plan §4.7): the saved question's raw item facts (answers, % correct, median time, option share). */ }
			{ ! survey && Number( question.id ) > 0 && (
				<Suspense fallback={ null }>
					<ItemFacts question={ Number( question.id ) } />
				</Suspense>
			) }
		</>
	);
}
