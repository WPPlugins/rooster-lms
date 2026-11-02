/**
 * SB-P: the small components of the panels, dialogs, checklist, top bar and Levels pane. On a chrome screen (UI-PLAN
 * Phase 4's tail) Button, Badge, Notice, Field, TextField, Toggle, Empty and Dialog print the admin chrome kit's own
 * markup (`window.roosterAdmin.ui`, kit/chrome-kit.js) and need no CSS of their own; elsewhere (the portal, the tests)
 * the Rooster One component classes (assets/ui/components.css: rooster-lms-button, -badge, -input, -toggle, -dialog,
 * -notice; our own code, never Metronic) plus the builder's own `rl-obp-*` layout classes (panels.scss), as before.
 * Same props, refs, ids, aria and behaviour on both sides.
 *
 * Imported by the main chunk (the panels), so the lazy dialog chunks reuse it from there.
 */
import {
	useEffect,
	useId,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	chromeUi,
	kitClass,
	KitIcon,
	NOTICE_ICONS,
	NOTICE_TONES,
} from './chrome-kit';

/**
 * Class names joined (falsy dropped).
 *
 * @param {...*} names Names.
 * @return {string} Classes.
 */
export function cx( ...names ) {
	return names.filter( Boolean ).join( ' ' );
}

/**
 * A button: the kit's on a chrome screen (secondary, the default, is its outline; dim its ghost), else the Rooster
 * One look.
 *
 * @param {Object} props             Props.
 * @param {string} [props.variant]   primary | outline | ghost | destructive | secondary.
 * @param {string} [props.size]      sm | (default).
 * @param {string} [props.className] Extra classes.
 * @param {string} [props.reason]    Why it is disabled (Ui::button()'s `reason`, the library's FR7): the button is
 *                                   disabled and the reason follows it as visible text, tied by aria-describedby.
 * @param {*}      [props.children]  Content.
 * @return {Element} Button.
 */
export function Button( {
	variant,
	size,
	className,
	reason,
	children,
	...rest
} ) {
	const own = useId();
	const reasonId = reason
		? ( rest.id || 'rl-button-' + own ) + '-reason'
		: '';
	const button = (
		<button
			type="button"
			className={ kitClass(
				cx(
					'rooster-lms-button',
					'rl-obp-btn',
					variant && 'rooster-lms-button--' + variant,
					'sm' === size && 'rooster-lms-button--sm',
					className
				)
			) }
			{ ...rest }
			disabled={ reason ? true : rest.disabled }
			aria-describedby={
				cx( rest[ 'aria-describedby' ], reasonId ) || undefined
			}
		>
			{ children }
		</button>
	);
	if ( ! reason ) {
		return button;
	}
	return (
		<>
			{ button }
			<span
				className={
					chromeUi()
						? 'rooster-admin-reason is-essential'
						: 'rl-obp-help rl-obp-reason'
				}
				id={ reasonId }
			>
				{ reason }
			</span>
		</>
	);
}

/**
 * The empty place of a button that cannot act there (the first row's Move up; the library's FR7: a disabled control
 * says why, and a move to nowhere needs no reason): the button's look and width, unseen and hidden from assistive
 * technology, so the row's other buttons stay in their columns.
 *
 * @param {Object} props            Props.
 * @param {string} [props.variant]  The button's variant (its width).
 * @param {string} [props.size]     sm | (default).
 * @param {*}      [props.children] The button's content.
 * @return {Element} Place.
 */
export function Gap( { variant, size, children } ) {
	return (
		<span
			className={ cx(
				kitClass(
					cx(
						'rooster-lms-button',
						variant && 'rooster-lms-button--' + variant,
						'sm' === size && 'rooster-lms-button--sm'
					)
				),
				'rl-kit-gap'
			) }
			aria-hidden="true"
		>
			{ children }
		</span>
	);
}

/**
 * A badge, small: the kit's on a chrome screen (secondary is its mono).
 *
 * @param {Object} props             Props.
 * @param {string} [props.tone]      primary | success | warning | destructive | info | secondary | mono.
 * @param {string} [props.className] Extra classes.
 * @param {*}      [props.children]  Content.
 * @return {Element} Badge.
 */
export function Badge( { tone, className, children, ...rest } ) {
	return (
		<span
			className={ kitClass(
				cx(
					'rooster-lms-badge',
					'rooster-lms-badge--sm',
					tone && 'rooster-lms-badge--' + tone,
					className
				)
			) }
			{ ...rest }
		>
			{ children }
		</span>
	);
}

/**
 * A notice; errors are an alert, the rest a status. On a chrome screen the kit's inline notice (Ui::notice(): its
 * tone's icon, the text in its body; error is destructive, a neutral tone mono).
 *
 * @param {Object}  props             Props.
 * @param {string}  [props.tone]      info | success | warning | destructive.
 * @param {*}       [props.children]  Content.
 * @param {string}  [props.className] Extra classes.
 * @param {boolean} [props.live]      false: no live role (a notice inside a dialog's description).
 * @return {Element|null} Notice.
 */
export function Notice( { tone = 'info', children, className, live = true } ) {
	if ( ! children ) {
		return null;
	}
	let role;
	if ( live ) {
		role = 'destructive' === tone ? 'alert' : 'status';
	}
	if ( chromeUi() ) {
		return (
			<KitNotice tone={ tone } role={ role } className={ className }>
				{ children }
			</KitNotice>
		);
	}
	return (
		<p
			className={ cx(
				'rooster-lms-notice',
				'rooster-lms-notice--' + tone,
				'rl-obp-notice',
				className
			) }
			role={ role }
		>
			{ children }
		</p>
	);
}

/**
 * The kit's inline notice (Ui::notice(): its tone's icon, the text in its body), for a chrome screen.
 *
 * @param {Object} props             Props.
 * @param {string} props.tone        An LMS tone (error is destructive; neutral and secondary mono).
 * @param {string} props.role        alert | status.
 * @param {string} [props.id]        Id.
 * @param {string} [props.className] Extra classes.
 * @param {*}      props.children    Content.
 * @return {Element} Notice.
 */
function KitNotice( { tone, role, id, className, children } ) {
	const kitTone = NOTICE_TONES[ tone ] || 'info';
	return (
		<div
			className={ kitClass(
				cx(
					'rooster-lms-notice',
					'rooster-lms-notice--' + kitTone,
					'rl-obp-notice',
					className
				)
			) }
			role={ role }
			id={ id }
		>
			<KitIcon
				name={ NOTICE_ICONS[ kitTone ] }
				size={ 18 }
				className="rooster-admin-notice__icon"
			/>
			<div className="rooster-admin-notice__body">
				<p className="rooster-admin-notice__text">{ children }</p>
			</div>
		</div>
	);
}

/**
 * An error of a form as a whole (a refused save under its fields), an alert: the kit's destructive inline notice on a
 * chrome screen, the LMS's field error line elsewhere.
 *
 * @param {Object} props            Props.
 * @param {*}      [props.children] The message (nothing: no element).
 * @return {Element|null} Error.
 */
export function FormError( { children } ) {
	if ( ! children ) {
		return null;
	}
	if ( chromeUi() ) {
		return (
			<KitNotice tone="destructive" role="alert">
				{ children }
			</KitNotice>
		);
	}
	return (
		<p className="rooster-lms-field__error" role="alert">
			{ children }
		</p>
	);
}

/**
 * A switch a screen prints by hand (a checkbox with role switch; every input prop passes to it): on a chrome screen
 * the kit's (Ui::toggle(): the input under its track and thumb, the text beside it), elsewhere the LMS's toggle (with
 * `bare`, its input alone, as a table cell prints it).
 *
 * @param {Object}  props             Props: the input's (id, checked, disabled, aria-*, onChange, …), plus:
 * @param {*}       [props.label]     Text beside the switch.
 * @param {string}  [props.className] Extra classes on the label.
 * @param {boolean} [props.bare]      Off the chrome: the input without its label.
 * @return {Element} Switch.
 */
export function Switch( { label, className, bare, ...input } ) {
	const kit = !! chromeUi();
	const control = (
		<input
			type="checkbox"
			role="switch"
			className={
				kit
					? 'rooster-admin-switch__input'
					: 'rooster-lms-toggle__input'
			}
			{ ...input }
		/>
	);
	if ( bare && ! kit ) {
		return control;
	}
	return (
		<label
			className={ cx(
				kit ? 'rooster-admin-switch' : 'rooster-lms-toggle',
				className
			) }
			htmlFor={ input.id }
		>
			{ control }
			{ kit && (
				<span
					className="rooster-admin-switch__track"
					aria-hidden="true"
				>
					<span className="rooster-admin-switch__thumb" />
				</span>
			) }
			{ label && (
				<span
					className={
						kit
							? 'rooster-admin-switch__label'
							: 'rooster-lms-toggle__label'
					}
				>
					{ label }
				</span>
			) }
		</label>
	);
}

/**
 * A section of a panel: a heading, an optional help line and actions.
 *
 * @param {Object}  props             Props.
 * @param {string}  props.title       Heading.
 * @param {string}  [props.help]      Help line.
 * @param {Element} [props.aside]     Actions at the right of the heading.
 * @param {*}       [props.children]  Content.
 * @param {string}  [props.className] Extra classes.
 * @return {Element} Section.
 */
export function Section( { title, help, aside, children, className } ) {
	const id = useId();
	return (
		<section
			className={ cx( 'rl-obp-sec', className ) }
			aria-labelledby={ title ? id : undefined }
		>
			{ ( title || aside ) && (
				<div className="rl-obp-sec__head">
					{ title && (
						<h3 className="rl-obp-sec__title" id={ id }>
							{ title }
						</h3>
					) }
					{ aside }
				</div>
			) }
			{ help && <p className="rl-obp-help">{ help }</p> }
			{ children }
		</section>
	);
}

/**
 * A field row around a control the caller prints (with its own id and description). On a chrome screen the kit's
 * field row, stacked (Ui::field_row() in `rooster-admin-fields--stacked`: the label in its cell, the control in its
 * cell, the error, then the help); elsewhere the LMS's `rooster-lms-field` (the label, the control, the help, the
 * error), or with `bare` the label and the control alone, as a form that lays them out itself prints them.
 *
 * @param {Object}  props             Props.
 * @param {*}       props.label       Label.
 * @param {string}  [props.htmlFor]   The control's id (the label's target).
 * @param {*}       [props.help]      Help.
 * @param {string}  [props.helpId]    The help's id.
 * @param {*}       [props.error]     Error.
 * @param {string}  [props.errorId]   The error's id.
 * @param {string}  [props.className] Extra classes (the row's).
 * @param {boolean} [props.bare]      Off the chrome: no row around the label and the control.
 * @param {*}       [props.children]  The control.
 * @return {Element} Row.
 */
export function FieldBox( {
	label,
	htmlFor,
	help,
	helpId,
	error,
	errorId,
	className,
	bare,
	children,
} ) {
	const ui = chromeUi();
	if ( ui ) {
		return (
			<div className={ ui.classes.fields( { stacked: true } ) }>
				<div
					className={ ui.classes.field( {
						invalid: !! error,
						class: className,
					} ) }
				>
					<div className="rooster-admin-field__label">
						<label htmlFor={ htmlFor }>{ label }</label>
					</div>
					<div className="rooster-admin-field__control">
						{ children }
					</div>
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
			</div>
		);
	}
	const own = (
		<>
			<label className="rooster-lms-field__label" htmlFor={ htmlFor }>
				{ label }
			</label>
			{ children }
		</>
	);
	if ( bare ) {
		return own;
	}
	return (
		<div className={ cx( 'rooster-lms-field', 'rl-obp-field', className ) }>
			{ own }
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
	);
}

/**
 * A labelled field around one control (the control gets the id): FieldBox with the ids made here.
 *
 * @param {Object}   props             Props.
 * @param {string}   props.label       Label.
 * @param {string}   [props.help]      Help.
 * @param {string}   [props.error]     Error.
 * @param {Function} props.children    ( {id, describedBy, invalid} ) → control.
 * @param {string}   [props.className] Extra classes.
 * @param {string}   [props.id]        The control's id (default: a generated one).
 * @return {Element} Field.
 */
export function Field( {
	label,
	help,
	error,
	children,
	className,
	id: given,
} ) {
	const own = useId();
	const id = given || own;
	const helpId = help ? id + '-help' : '';
	const errorId = error ? id + '-error' : '';
	const describedBy = [ helpId, errorId ].filter( Boolean ).join( ' ' );
	return (
		<FieldBox
			label={ label }
			htmlFor={ id }
			help={ help }
			helpId={ helpId }
			error={ error }
			errorId={ errorId }
			className={ className }
		>
			{ children( {
				id,
				describedBy: describedBy || undefined,
				invalid: !! error,
			} ) }
		</FieldBox>
	);
}

/**
 * A labelled group of controls (several fields, a row of checks): on a chrome screen the kit's group row (Ui::field_row()
 * with `group`: role group, labelled by the label's span; the help after the controls), elsewhere a fieldset with its
 * legend in the field label's look and the help under it (with `bare`: the label as a line in that look, then the
 * controls, as a form that lays them out itself prints them).
 *
 * @param {Object}  props             Props.
 * @param {*}       props.label       The group's name.
 * @param {*}       [props.help]      Help.
 * @param {string}  [props.className] Extra classes (the fieldset's, the row's on a chrome screen).
 * @param {boolean} [props.bare]      Off the chrome: no fieldset, the label a paragraph.
 * @param {*}       [props.children]  The controls.
 * @return {Element} Group.
 */
export function FieldGroup( { label, help, className, bare, children } ) {
	const id = useId();
	const ui = chromeUi();
	if ( ui ) {
		return (
			<div className={ ui.classes.fields( { stacked: true } ) }>
				<div
					className={ ui.classes.field( { class: className } ) }
					role="group"
					aria-labelledby={ id + '-label' }
				>
					<div className="rooster-admin-field__label">
						<span id={ id + '-label' }>{ label }</span>
					</div>
					<div className="rooster-admin-field__control">
						{ children }
					</div>
					{ help && (
						<p className="rooster-admin-field__help">{ help }</p>
					) }
				</div>
			</div>
		);
	}
	if ( bare ) {
		return (
			<>
				<p className="rooster-lms-field__label">{ label }</p>
				{ help && <p className="rl-obp-help">{ help }</p> }
				{ children }
			</>
		);
	}
	return (
		<fieldset className={ cx( 'rl-obp-fieldset', className ) }>
			<legend className="rooster-lms-field__label">{ label }</legend>
			{ help && <p className="rl-obp-help">{ help }</p> }
			{ children }
		</fieldset>
	);
}

/**
 * A compound row's parts inside a FieldGroup (the admin library's Fields::compound(); its rule M1: a field row's
 * control holds no field row): on a chrome screen the parts side by side, each with its short label over it; off the
 * chrome the parts as before, in a row of their own.
 *
 * @param {Object} props             Props.
 * @param {string} [props.className] Extra classes off the chrome (the row's).
 * @param {*}      [props.children]  CompoundPart elements.
 * @return {Element} Parts.
 */
export function Compound( { className, children } ) {
	return chromeUi() ? (
		<span className="rooster-admin-compound">{ children }</span>
	) : (
		<div className={ className }>{ children }</div>
	);
}

/**
 * One part of a Compound: its short label over its control, named for screen readers with the row's label first
 * ("The word for a unit, Singular"); off the chrome a FieldBox, as before.
 *
 * @param {Object} props            Props.
 * @param {*}      props.label      The part's short label (Singular, From).
 * @param {string} [props.rowLabel] The row's label (read before the part's).
 * @param {string} props.htmlFor    The control's id.
 * @param {*}      [props.children] The control.
 * @return {Element} Part.
 */
export function CompoundPart( { label, rowLabel, htmlFor, children } ) {
	if ( ! chromeUi() ) {
		return (
			<FieldBox label={ label } htmlFor={ htmlFor }>
				{ children }
			</FieldBox>
		);
	}
	return (
		<span className="rooster-admin-compound__part">
			<label
				className="rooster-admin-compound__label"
				htmlFor={ htmlFor }
			>
				{ rowLabel && (
					<span className="screen-reader-text">{ rowLabel }, </span>
				) }
				{ label }
			</label>
			{ children }
		</span>
	);
}

/**
 * A text field saved on Enter or blur (one op, never per keystroke: SB-D, §2.5); Escape restores the saved value.
 *
 * @param {Object}   props               Props.
 * @param {string}   props.label         Label.
 * @param {string}   props.value         The saved value.
 * @param {Function} props.onCommit      ( value ) → Promise|void; a rejection shows its message under the field.
 * @param {boolean}  [props.required]    Refuse an empty value in place.
 * @param {boolean}  [props.disabled]    Read only.
 * @param {string}   [props.help]        Help.
 * @param {number}   [props.maxLength]   Most characters.
 * @param {string}   [props.type]        Input type.
 * @param {string}   [props.placeholder] Placeholder.
 * @param {string}   [props.className]   Extra classes.
 * @return {Element} Field.
 */
export function TextField( {
	label,
	value,
	onCommit,
	required,
	disabled,
	help,
	maxLength = 190,
	type = 'text',
	placeholder,
	className,
} ) {
	const [ draft, setDraft ] = useState( value ?? '' );
	const [ error, setError ] = useState( '' );
	const editing = useRef( false );
	const sent = useRef( null );
	useEffect( () => {
		sent.current = null;
		if ( ! editing.current ) {
			setDraft( value ?? '' );
		}
	}, [ value ] );
	const commit = () => {
		editing.current = false;
		const next = 'number' === type ? draft : String( draft ).trim();
		if (
			String( next ) === String( value ?? '' ) ||
			( null !== sent.current && String( next ) === sent.current )
		) {
			// Unchanged, or the same value already sent (Enter, then the blur that follows).
			setDraft( String( next ) );
			return;
		}
		if ( required && '' === String( next ) ) {
			setError( __( "This can't be empty.", 'rooster-lms' ) );
			return;
		}
		setError( '' );
		sent.current = String( next );
		Promise.resolve( onCommit( next ) ).catch( ( e ) => {
			sent.current = null;
			setDraft( value ?? '' );
			setError(
				( e && e.message ) ||
					__( 'That did not work. Please try again.', 'rooster-lms' )
			);
		} );
	};
	return (
		<Field
			label={ label }
			help={ help }
			error={ error }
			className={ className }
		>
			{ ( { id, describedBy, invalid } ) => (
				<input
					id={ id }
					className={ kitClass( 'rooster-lms-input', {
						short: 'number' === type,
					} ) }
					type={ type }
					value={ draft }
					maxLength={ 'number' === type ? undefined : maxLength }
					min={ 'number' === type ? 0 : undefined }
					placeholder={ placeholder }
					readOnly={ disabled }
					aria-readonly={ disabled || undefined }
					aria-invalid={ invalid || undefined }
					aria-describedby={ describedBy }
					onChange={ ( e ) => {
						editing.current = true;
						setDraft( e.target.value );
					} }
					onBlur={ () => ! disabled && commit() }
					onKeyDown={ ( e ) => {
						if ( 'Enter' === e.key && ! disabled ) {
							e.preventDefault();
							commit();
						} else if ( 'Escape' === e.key ) {
							e.stopPropagation();
							editing.current = false;
							setDraft( value ?? '' );
							setError( '' );
						}
					} }
				/>
			) }
		</Field>
	);
}

/**
 * A switch (checkbox with role switch) in the Rooster One toggle look. On a chrome screen the kit's switch
 * (Ui::toggle(): the input under its track and thumb, the label beside it) or the kit's check (`check`); with a help
 * line, a kit field row holds it (the help under the control).
 *
 * @param {Object}   props            Props.
 * @param {string}   props.label      Label.
 * @param {boolean}  props.checked    Value.
 * @param {Function} props.onChange   ( checked ).
 * @param {boolean}  [props.disabled] Read only.
 * @param {string}   [props.help]     Help under the label.
 * @param {boolean}  [props.check]    A plain checkbox instead of a switch.
 * @return {Element} Toggle.
 */
export function Toggle( { label, checked, onChange, disabled, help, check } ) {
	const id = useId();
	const ui = chromeUi();
	if ( ui ) {
		const input = (
			<input
				id={ id }
				type="checkbox"
				className={ check ? undefined : 'rooster-admin-switch__input' }
				role={ check ? undefined : 'switch' }
				checked={ !! checked }
				disabled={ disabled }
				aria-describedby={ help ? id + '-help' : undefined }
				onChange={ ( e ) => onChange( e.target.checked ) }
			/>
		);
		const control = check ? (
			<label className={ ui.classes.check() } htmlFor={ id }>
				{ input }
				<span>{ label }</span>
			</label>
		) : (
			<label className="rooster-admin-switch" htmlFor={ id }>
				{ input }
				<span
					className="rooster-admin-switch__track"
					aria-hidden="true"
				>
					<span className="rooster-admin-switch__thumb" />
				</span>
				<span className="rooster-admin-switch__label">{ label }</span>
			</label>
		);
		if ( ! help ) {
			return control;
		}
		return (
			<div className={ ui.classes.fields( { stacked: true } ) }>
				<div className={ ui.classes.field() }>
					<div className="rooster-admin-field__control">
						{ control }
					</div>
					<p
						className="rooster-admin-field__help"
						id={ id + '-help' }
					>
						{ help }
					</p>
				</div>
			</div>
		);
	}
	return (
		<div className="rl-obp-toggle">
			<label
				className={ check ? 'rooster-lms-check' : 'rooster-lms-toggle' }
				htmlFor={ id }
			>
				<input
					id={ id }
					type="checkbox"
					className={
						check ? undefined : 'rooster-lms-toggle__input'
					}
					role={ check ? undefined : 'switch' }
					checked={ !! checked }
					disabled={ disabled }
					aria-describedby={ help ? id + '-help' : undefined }
					onChange={ ( e ) => onChange( e.target.checked ) }
				/>{ ' ' }
				<span className="rooster-lms-toggle__label">{ label }</span>
			</label>
			{ help && (
				<p
					className="rl-obp-help rl-obp-toggle__help"
					id={ id + '-help' }
				>
					{ help }
				</p>
			) }
		</div>
	);
}

/**
 * Three colour swatches of a look.
 *
 * @param {Object}        props        Props.
 * @param {Array<string>} props.colors Colours.
 * @return {Element} Swatches (decorative).
 */
export function Swatches( { colors } ) {
	return (
		<span className="rl-obp-swatches" aria-hidden="true">
			{ ( colors || [] ).slice( 0, 3 ).map( ( color, i ) => (
				<span
					key={ i }
					className="rl-obp-swatches__dot"
					style={ {
						background: /^#[0-9a-f]{3,8}$/i.test( color )
							? color
							: 'transparent',
					} }
				/>
			) ) }
		</span>
	);
}

/**
 * A usage meter: amber from 90 %, red when full (§2.1).
 *
 * @param {Object} props       Props.
 * @param {number} props.used  Used.
 * @param {number} props.limit Limit.
 * @param {string} props.label Accessible label.
 * @return {Element} Meter.
 */
export function Meter( { used, limit, label } ) {
	const max = Math.max( 0, Number( limit ) || 0 );
	const value = Math.max( 0, Number( used ) || 0 );
	const ratio = max > 0 ? Math.min( 1, value / max ) : 1;
	let tone = 'ok';
	if ( max <= 0 || value >= max ) {
		tone = 'full';
	} else if ( ratio >= 0.9 ) {
		tone = 'high';
	}
	return (
		<div
			className={ 'rl-obp-meter rl-obp-meter--' + tone }
			role="meter"
			aria-label={ label }
			aria-valuemin={ 0 }
			aria-valuemax={ max }
			aria-valuenow={ Math.min( value, max ) }
		>
			<span
				className="rl-obp-meter__fill"
				style={ { width: Math.round( ratio * 100 ) + '%' } }
			/>
		</div>
	);
}

/**
 * An empty state; on a chrome screen the kit's (Ui::empty_state(): its inbox icon, the title, the text, the action).
 *
 * @param {Object}  props          Props.
 * @param {string}  props.title    Title.
 * @param {string}  [props.text]   Text.
 * @param {Element} [props.action] Action.
 * @return {Element} Empty state.
 */
export function Empty( { title, text, action } ) {
	const ui = chromeUi();
	if ( ui ) {
		return (
			<div className={ ui.classes.empty() }>
				<span className="rooster-admin-empty__icon" aria-hidden="true">
					<KitIcon name="inbox" size={ 28 } />
				</span>
				<p className="rooster-admin-empty__title">{ title }</p>
				{ text && (
					<p className="rooster-admin-empty__text">{ text }</p>
				) }
				{ action && (
					<div className="rooster-admin-empty__action">
						{ action }
					</div>
				) }
			</div>
		);
	}
	return (
		<div className="rooster-lms-empty rl-obp-empty">
			<p className="rooster-lms-empty__title">{ title }</p>
			{ text && <p className="rooster-lms-empty__text">{ text }</p> }
			{ action && (
				<div className="rooster-lms-empty__action">{ action }</div>
			) }
		</div>
	);
}

/**
 * The focusable elements inside a container.
 *
 * @param {HTMLElement} root Container.
 * @return {Array<HTMLElement>} Elements.
 */
export function focusables( root ) {
	if ( ! root ) {
		return [];
	}
	return Array.from(
		root.querySelectorAll(
			'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
		)
	).filter( ( el ) => ! el.hidden && ! el.closest( '[hidden]' ) );
}

/**
 * A modal dialog: native <dialog> in the UI::dialog look (rooster-lms-dialog), opened with showModal() where the
 * browser has it; traps Tab inside, Escape = cancel, returns the focus to where it was on close (§7).
 *
 * @param {Object}   props                Props.
 * @param {string}   props.title          Title.
 * @param {Function} props.onClose        Called with null on Escape or the close button.
 * @param {Element}  [props.footer]       Footer (the buttons).
 * @param {string}   [props.size]         wide | (default).
 * @param {string}   [props.initialFocus] A selector inside the dialog to focus first (default: the first field).
 * @param {string}   [props.describedBy]  ID of the text that describes the dialog.
 * @param {string}   [props.role]         dialog | alertdialog.
 * @param {*}        [props.children]     Content.
 * @param {string}   [props.className]    Extra classes.
 * @return {Element} Dialog.
 */
export function Dialog( {
	title,
	onClose,
	footer,
	size,
	initialFocus,
	describedBy,
	role,
	children,
	className,
} ) {
	const ref = useRef( null );
	const titleId = useId();
	useLayoutEffect( () => {
		const dialog = ref.current;
		if ( ! dialog ) {
			return undefined;
		}
		// Where the focus was when the dialog opened (it returns there on close).
		const back = dialog.ownerDocument.activeElement;
		if ( 'function' === typeof dialog.showModal && ! dialog.open ) {
			try {
				dialog.showModal();
			} catch ( e ) {
				dialog.setAttribute( 'open', '' );
			}
		} else if ( ! dialog.open ) {
			dialog.setAttribute( 'open', '' );
		}
		const first =
			( initialFocus && dialog.querySelector( initialFocus ) ) ||
			focusables(
				dialog.querySelector(
					'.rooster-lms-dialog__body, .rooster-admin-dialog__body'
				)
			)[ 0 ] ||
			focusables( dialog )[ 0 ];
		if ( first ) {
			first.focus();
		}
		return () => {
			if (
				back &&
				'function' === typeof back.focus &&
				back.isConnected
			) {
				back.focus();
			}
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once, on open.
	}, [] );
	const onKeyDown = ( event ) => {
		if ( event.defaultPrevented ) {
			return;
		}
		if ( 'Escape' === event.key ) {
			event.preventDefault();
			event.stopPropagation();
			onClose( null );
			return;
		}
		if ( 'Tab' !== event.key ) {
			return;
		}
		const list = focusables( ref.current );
		if ( ! list.length ) {
			event.preventDefault();
			return;
		}
		const first = list[ 0 ];
		const last = list[ list.length - 1 ];
		const active = ref.current.ownerDocument.activeElement;
		if ( event.shiftKey && active === first ) {
			event.preventDefault();
			last.focus();
		} else if ( ! event.shiftKey && active === last ) {
			event.preventDefault();
			first.focus();
		}
	};
	const shared = {
		ref,
		role: role || undefined,
		'aria-modal': 'true',
		'aria-labelledby': titleId,
		'aria-describedby': describedBy,
		onKeyDown,
		onCancel: ( e ) => {
			e.preventDefault();
			onClose( null );
		},
	};
	if ( chromeUi() ) {
		// The kit's dialog (Ui::dialog(): its header with the title and the close, the body, the footer). The close
		// carries no data-ra-dialog-close: React closes it, not the chrome's script. `rl-obp-dialog` stays as the
		// scope of the builders' own dialog contents.
		return (
			// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions
			<dialog
				{ ...shared }
				className={ cx(
					'rooster-admin-dialog',
					'rooster-admin-dialog--kit',
					'wide' === size && 'is-wide',
					'rl-obp-dialog',
					className
				) }
			>
				<div className="rooster-admin-dialog__header">
					<h2 id={ titleId }>{ title }</h2>
					<button
						type="button"
						className="rooster-admin-dialog__x"
						aria-label={ __( 'Close', 'rooster-lms' ) }
						onClick={ () => onClose( null ) }
					>
						<KitIcon
							name="x"
							size={ 16 }
							className="rooster-admin-icon rooster-admin-icon--close"
						/>
					</button>
				</div>
				<div className="rooster-admin-dialog__body">{ children }</div>
				{ footer && (
					<div className="rooster-admin-dialog__footer">
						{ footer }
					</div>
				) }
			</dialog>
		);
	}
	return (
		// The native dialog handles Escape itself through `cancel`; the keydown handler also covers browsers and
		// tests without showModal().
		// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions
		<dialog
			{ ...shared }
			className={ cx(
				'rooster-lms-dialog',
				'rl-obp-dialog',
				'wide' === size && 'rl-obp-dialog--wide',
				className
			) }
		>
			<div className="rooster-lms-dialog__header rl-obp-dialog__header">
				<h2 className="rl-obp-dialog__title" id={ titleId }>
					{ title }
				</h2>
				<button
					type="button"
					className="rl-obp-dialog__close"
					aria-label={ __( 'Close', 'rooster-lms' ) }
					onClick={ () => onClose( null ) }
				>
					<span aria-hidden="true">×</span>
				</button>
			</div>
			<div className="rooster-lms-dialog__body rl-obp-dialog__body">
				{ children }
			</div>
			{ footer && (
				<div className="rooster-lms-dialog__footer rl-obp-dialog__footer">
					{ footer }
				</div>
			) }
		</dialog>
	);
}

/**
 * A list of add-on badges (SB-D18: units[].addons, org.addons), each a link when it carries a URL of this site.
 *
 * @param {Object}        props        Props.
 * @param {Array<Object>} props.addons Badges.
 * @return {Element|null} Badges.
 */
export function AddonBadges( { addons } ) {
	const list = Array.isArray( addons ) ? addons : [];
	if ( ! list.length ) {
		return null;
	}
	return (
		<ul className="rl-obp-addons">
			{ list.map( ( a ) => (
				<li key={ a.key }>
					{ a.url ? (
						<a className="rl-obp-addons__link" href={ a.url }>
							<Badge tone="info">{ a.label }</Badge>
						</a>
					) : (
						<Badge tone="info">{ a.label }</Badge>
					) }
				</li>
			) ) }
		</ul>
	);
}
