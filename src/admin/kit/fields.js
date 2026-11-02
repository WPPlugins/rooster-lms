/**
 * Kit (W2 cb0; COURSE-BUILDER-PLAN §5.3, §5.5, §5.6): field rows and the plain fields of the builders, on the Rooster
 * One component classes (assets/ui/components.css: rooster-lms-fieldrow, -input, -textarea, -toggle; never
 * Metronic). Every field saves itself (CB-D03, no Save buttons): a toggle or a select on change; a text on blur, on
 * Enter (single line) or 600 ms after typing stops. Escape restores the saved value. A rejected save shows its message
 * under the field and puts the saved value back. In another language than the default (the language chip), a
 * translatable field shows a chip with the language and the default value as a hint; the others are read-only.
 *
 * On a chrome screen (UI-PLAN Phase 4's tail) the rows, controls, switches and chips are the admin chrome kit's own
 * markup (kit/chrome-kit.js: Ui::field_row(), the kit's input, textarea, switch, unit and badge), drawn by the
 * library's stylesheet; `rl-kit-field` stays on the row as the builders' layout hook. Elsewhere, as before.
 */
import {
	Fragment,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { cx } from './ui';
import { chromeUi, kitClass, KitIcon } from './chrome-kit';
import { useRememberedHeight } from './field-size';

/** Typing pause (ms) after which a text field saves. */
export const TYPING_SAVE_AFTER = 600;

/**
 * The read-only state of a field in the language viewed.
 *
 * @param {Object}  lang           {current, default, translates}.
 * @param {boolean} [translatable] The field has translations.
 * @return {{readOnly: boolean, translating: boolean}} State.
 */
export function langState( lang, translatable = false ) {
	const other = !! lang && !! lang.current && lang.current !== lang.default;
	return {
		readOnly: other && ! translatable,
		translating: other && !! translatable,
	};
}

/**
 * The translation chip: "EL" for a field edited in another language, "Only in EN" for one that is not translated.
 *
 * @param {Object}  props             Props.
 * @param {Object}  props.lang        {current, default}.
 * @param {boolean} props.translating Edited in props.lang.current.
 * @param {boolean} props.readOnly    Not translatable.
 * @return {Element|null} Chip.
 */
export function TranslationChip( { lang, translating, readOnly } ) {
	if ( ! translating && ! readOnly ) {
		return null;
	}
	const code = String(
		( translating ? lang.current : lang.default ) || ''
	).toUpperCase();
	const ui = chromeUi();
	return (
		<span
			className={
				ui
					? ui.classes.badge( translating ? 'primary' : 'mono', {
							sm: true,
					  } )
					: cx(
							'rl-kit-chip',
							translating ? 'is-translating' : 'is-fixed'
					  )
			}
			title={
				translating
					? sprintf(
							/* translators: %s: language code ("EL"). */
							__(
								'You are editing the %s translation.',
								'rooster-lms'
							),
							code
					  )
					: sprintf(
							/* translators: %s: language code ("EN"). */
							__(
								'Not translated: edit it in %s.',
								'rooster-lms'
							),
							code
					  )
			}
		>
			{ translating
				? code
				: sprintf(
						/* translators: %s: language code ("EN"). */
						__( 'Only in %s', 'rooster-lms' ),
						code
				  ) }
		</span>
	);
}

/**
 * A field row: label, the control, help, error, the translation chip. The control gets the id and the description.
 *
 * @param {Object}   props                Props.
 * @param {string}   props.label          Label.
 * @param {Function} props.children       ( {id, describedBy, invalid, readOnly} ) → control.
 * @param {string}   [props.name]         The field's key (data-field: publish checks focus it).
 * @param {string}   [props.help]         Help.
 * @param {string}   [props.error]        Error.
 * @param {string}   [props.hint]         The default language's value (shown while translating).
 * @param {boolean}  [props.required]     Required mark.
 * @param {Object}   [props.lang]         {current, default}.
 * @param {boolean}  [props.translatable] Has translations.
 * @param {boolean}  [props.wide]         Label above the control.
 * @param {boolean}  [props.stacked]      On a chrome screen: the label over the control across the row's width (the
 *                                        kit's stacked fields), where a field needs the whole width (a reply editor).
 * @param {string}   [props.className]    Extra classes.
 * @return {Element} Row.
 */
export function FieldRow( {
	label,
	children,
	name,
	help,
	error,
	hint,
	required,
	lang,
	translatable,
	wide,
	stacked,
	className,
} ) {
	const id = useId();
	const state = langState( lang, translatable );
	const helpId = help ? id + '-help' : '';
	const errorId = error ? id + '-error' : '';
	const describedBy = [ helpId, errorId ].filter( Boolean ).join( ' ' );
	const control = children( {
		id,
		describedBy: describedBy || undefined,
		invalid: !! error,
		readOnly: state.readOnly,
	} );
	const ui = chromeUi();
	if ( ui ) {
		// Ui::field_row(): the label (the required mark in it), the control, the pin's cell, the error, the help. The
		// translation hint stays the builders' own line under the control, its language the kit's badge.
		const row = (
			<div
				className={ ui.classes.field( {
					invalid: !! error,
					class: cx(
						'rl-kit-field',
						wide && 'is-wide',
						state.readOnly && 'is-readonly',
						className
					),
				} ) }
				data-field={ name || undefined }
			>
				<div className="rooster-admin-field__label">
					<label htmlFor={ id }>
						{ label }
						{ required && (
							<>
								{ ' ' }
								<span
									className="rooster-admin-field__required"
									aria-hidden="true"
								>
									*
								</span>
							</>
						) }
					</label>
					{ /* A word's space from the label, as the required mark has (the owner, 26 Oct 2026). */ }{ ' ' }
					<TranslationChip lang={ lang } { ...state } />
				</div>
				<div className="rooster-admin-field__control">
					{ control }
					{ state.translating && hint && (
						<p className="rl-kit-field__hint">
							<span
								className={ ui.classes.badge( 'mono', {
									sm: true,
								} ) }
							>
								{ String( lang.default || '' ).toUpperCase() }
							</span>{ ' ' }
							{ hint }
						</p>
					) }
				</div>
				<div className="rooster-admin-field__pin" />
				{ error && (
					<p
						className="rooster-admin-field__error"
						id={ errorId }
						role="alert"
					>
						<KitIcon name="circle-alert" size={ 14 } />
						{ error }
					</p>
				) }
				{ help && (
					<p className="rooster-admin-field__help" id={ helpId }>
						{ help }
					</p>
				) }
			</div>
		);
		return stacked ? (
			<div className={ ui.classes.fields( { stacked: true } ) }>
				{ row }
			</div>
		) : (
			row
		);
	}
	return (
		<div
			className={ cx(
				'rooster-lms-fieldrow',
				'rl-kit-field',
				wide && 'rooster-lms-fieldrow--wide',
				state.readOnly && 'is-readonly',
				error && 'is-invalid',
				className
			) }
			data-field={ name || undefined }
		>
			<div className="rooster-lms-fieldrow__label rl-kit-field__label">
				<label htmlFor={ id }>{ label }</label>
				{ required && (
					<span
						className="rooster-lms-fieldrow__req"
						aria-hidden="true"
					>
						*
					</span>
				) }
				<TranslationChip lang={ lang } { ...state } />
			</div>
			<div className="rooster-lms-fieldrow__control rl-kit-field__control">
				{ control }
				{ state.translating && hint && (
					<p className="rl-kit-field__hint">
						<span className="rl-kit-field__hint-label">
							{ String( lang.default || '' ).toUpperCase() }
						</span>{ ' ' }
						{ hint }
					</p>
				) }
				{ help && (
					<p className="rooster-lms-field__help" id={ helpId }>
						{ help }
					</p>
				) }
				{ error && (
					<p
						className="rooster-lms-field__error"
						id={ errorId }
						role="alert"
					>
						{ error }
					</p>
				) }
			</div>
		</div>
	);
}

/**
 * The commit logic of a text control: draft state, save on blur / Enter / typing pause, Escape restores, a rejection
 * restores and reports.
 *
 * @param {Object}   options            Options.
 * @param {string}   options.value      Saved value.
 * @param {Function} options.onCommit   ( next ) → Promise|void.
 * @param {boolean}  [options.required] Refuse ''.
 * @param {number}   [options.delay]    Typing pause (ms); 0 = only on blur / Enter.
 * @param {Function} [options.normal]   ( draft ) → the value to save (default: trimmed string).
 * @return {Object} {draft, error, change( v ), commit(), reset(), flush()}.
 */
export function useCommit( {
	value,
	onCommit,
	required = false,
	delay = TYPING_SAVE_AFTER,
	normal = ( v ) => String( v ?? '' ).trim(),
} ) {
	const [ draft, setDraft ] = useState( value ?? '' );
	const [ error, setError ] = useState( '' );
	const editing = useRef( false );
	const sent = useRef( null );
	const timer = useRef( null );
	const latest = useRef( { value, onCommit, required, normal, draft } );
	latest.current = { value, onCommit, required, normal, draft };

	useEffect( () => {
		sent.current = null;
		if ( ! editing.current ) {
			setDraft( value ?? '' );
		}
	}, [ value ] );
	useEffect( () => () => clearTimeout( timer.current ), [] );

	const commit = () => {
		clearTimeout( timer.current );
		const cur = latest.current;
		const next = cur.normal( cur.draft );
		if (
			String( next ) === String( cur.normal( cur.value ) ) ||
			( null !== sent.current && String( next ) === sent.current )
		) {
			editing.current = false;
			return;
		}
		if ( cur.required && '' === String( next ) ) {
			setError( __( "This can't be empty.", 'rooster-lms' ) );
			return;
		}
		editing.current = false;
		setError( '' );
		sent.current = String( next );
		Promise.resolve( cur.onCommit( next ) ).catch( ( e ) => {
			sent.current = null;
			setDraft( latest.current.value ?? '' );
			setError(
				( e && e.message ) ||
					__( 'That did not save. Please try again.', 'rooster-lms' )
			);
		} );
	};
	return {
		draft,
		error,
		change( v ) {
			editing.current = true;
			setDraft( v );
			latest.current.draft = v;
			clearTimeout( timer.current );
			if ( delay > 0 ) {
				timer.current = setTimeout( commit, delay );
			}
		},
		commit,
		reset() {
			clearTimeout( timer.current );
			editing.current = false;
			setDraft( latest.current.value ?? '' );
			setError( '' );
		},
	};
}

/**
 * A one-line text field.
 *
 * @param {Object}   props               Props of FieldRow, plus:
 * @param {string}   props.value         Saved value.
 * @param {Function} props.onCommit      ( value ) → Promise|void.
 * @param {number}   [props.maxLength]   Most characters.
 * @param {string}   [props.type]        text | url | email.
 * @param {string}   [props.placeholder] Placeholder.
 * @return {Element} Field.
 */
export function TextInput( props ) {
	const {
		value,
		onCommit,
		maxLength = 190,
		type = 'text',
		placeholder,
	} = props;
	const c = useCommit( { value, onCommit, required: props.required } );
	// Owner 2026-10-19: a one-line field spans the control column (names and addresses are long); `narrow` keeps a
	// short code field at its own width.
	return (
		<FieldRow
			{ ...props }
			wide={ ! props.narrow }
			error={ c.error || props.error }
		>
			{ ( { id, describedBy, invalid, readOnly } ) => (
				<input
					id={ id }
					className={ kitClass( 'rooster-lms-input', {
						medium: !! props.narrow,
					} ) }
					type={ type }
					value={ c.draft }
					maxLength={ maxLength }
					placeholder={ placeholder }
					readOnly={ readOnly || props.readOnly }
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
 * A multi-line plain text field (saves on blur or a typing pause; Ctrl+Enter saves at once).
 *
 * @param {Object} props Props of TextInput, plus rows.
 * @return {Element} Field.
 */
export function TextArea( props ) {
	const { value, onCommit, maxLength = 2000, rows = 6 } = props;
	const c = useCommit( { value, onCommit, required: props.required } );
	const box = useRef( null );
	// The height the user drags the box to follows them (kit/field-size.js).
	useRememberedHeight( props.sizeKey || props.name, box );
	return (
		<FieldRow { ...props } wide error={ c.error || props.error }>
			{ ( { id, describedBy, invalid, readOnly } ) => (
				<textarea
					ref={ box }
					id={ id }
					className={ kitClass( 'rooster-lms-textarea' ) }
					rows={ rows }
					value={ c.draft }
					maxLength={ maxLength }
					readOnly={ readOnly || props.readOnly }
					aria-invalid={ invalid || undefined }
					aria-describedby={ describedBy }
					onChange={ ( e ) => c.change( e.target.value ) }
					onBlur={ c.commit }
					onKeyDown={ ( e ) => {
						if ( 'Enter' === e.key && ( e.ctrlKey || e.metaKey ) ) {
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
 * A whole-number field (min / max enforced in place; '' = null when `nullable`).
 *
 * @param {Object}  props            Props of TextInput, plus:
 * @param {number}  [props.min]      Minimum.
 * @param {number}  [props.max]      Maximum.
 * @param {boolean} [props.nullable] '' saves null.
 * @param {string}  [props.unit]     A unit after the field ("days").
 * @return {Element} Field.
 */
export function NumberInput( props ) {
	const { value, onCommit, min = 0, max, nullable, unit } = props;
	const [ problem, setProblem ] = useState( '' );
	const c = useCommit( {
		value: null === value || undefined === value ? '' : String( value ),
		onCommit: ( v ) => {
			if ( '' === v ) {
				return onCommit( nullable ? null : min );
			}
			return onCommit( Number( v ) );
		},
		normal: ( v ) => {
			const s = String( v ?? '' ).trim();
			if ( '' === s ) {
				return '';
			}
			const n = Math.round( Number( s ) );
			if ( ! Number.isFinite( n ) ) {
				return s;
			}
			return String(
				Math.min( undefined === max ? n : max, Math.max( min, n ) )
			);
		},
	} );
	// On a chrome screen the kit's short input in its unit wrapper (Ui::input()'s `unit`), else the kit row's own.
	const ui = chromeUi();
	let wrap = 'rl-kit-number';
	let unitClass = 'rl-kit-number__unit';
	if ( ui ) {
		wrap = unit ? 'rooster-admin-unit' : undefined;
		unitClass = 'rooster-admin-unit__text';
	}
	const Wrap = wrap ? 'span' : Fragment;
	return (
		<FieldRow { ...props } error={ problem || c.error || props.error }>
			{ ( { id, describedBy, invalid, readOnly } ) => (
				<Wrap { ...( wrap ? { className: wrap } : {} ) }>
					<input
						id={ id }
						className={ kitClass( 'rooster-lms-input', {
							short: true,
						} ) }
						type="number"
						inputMode="numeric"
						min={ min }
						max={ max }
						step="1"
						value={ c.draft }
						readOnly={ readOnly || props.readOnly }
						aria-invalid={ invalid || undefined }
						aria-describedby={ describedBy }
						onChange={ ( e ) => {
							const v = e.target.value;
							setProblem(
								'' !== v && ! /^-?\d+$/.test( v )
									? __( 'Use a whole number.', 'rooster-lms' )
									: ''
							);
							c.change( v );
						} }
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
					{ unit && <span className={ unitClass }>{ unit }</span> }
				</Wrap>
			) }
		</FieldRow>
	);
}

/**
 * A switch that saves on change (role switch on a checkbox, the Rooster One toggle look).
 *
 * @param {Object}   props          Props of FieldRow, plus:
 * @param {boolean}  props.checked  Value.
 * @param {Function} props.onCommit ( checked ) → Promise|void (a rejection flips it back).
 * @param {string}   [props.text]   Text beside the switch (the row's label names it).
 * @return {Element} Field.
 */
export function ToggleField( props ) {
	const { checked, onCommit, text } = props;
	const [ shown, setShown ] = useState( !! checked );
	const [ error, setError ] = useState( '' );
	useEffect( () => setShown( !! checked ), [ checked ] );
	// On a chrome screen the kit's switch (Ui::toggle(): the input under its track and thumb).
	const kit = !! chromeUi();
	return (
		<FieldRow { ...props } error={ error || props.error }>
			{ ( { id, describedBy, readOnly } ) => (
				<label
					className={
						kit ? 'rooster-admin-switch' : 'rooster-lms-toggle'
					}
					htmlFor={ id }
				>
					<input
						id={ id }
						type="checkbox"
						role="switch"
						className={
							kit
								? 'rooster-admin-switch__input'
								: 'rooster-lms-toggle__input'
						}
						checked={ shown }
						disabled={ readOnly || props.readOnly }
						aria-describedby={ describedBy }
						onChange={ ( e ) => {
							const next = e.target.checked;
							setShown( next );
							setError( '' );
							Promise.resolve( onCommit( next ) ).catch(
								( err ) => {
									setShown( ! next );
									setError(
										( err && err.message ) ||
											__(
												'That did not save. Please try again.',
												'rooster-lms'
											)
									);
								}
							);
						} }
					/>
					{ kit && (
						<span
							className="rooster-admin-switch__track"
							aria-hidden="true"
						>
							<span className="rooster-admin-switch__thumb" />
						</span>
					) }
					{ text && (
						<span
							className={
								kit
									? 'rooster-admin-switch__label'
									: 'rooster-lms-toggle__label'
							}
						>
							{ text }
						</span>
					) }
				</label>
			) }
		</FieldRow>
	);
}
