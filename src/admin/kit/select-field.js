/**
 * Kit (W2 cb0; COURSE-BUILDER-PLAN §5.5): select and multi-select, wrapping the site's searchable select
 * (assets/ui/select.js, window.roosterLmsSelect): the native <select> stays the value and the source of truth, the
 * combobox (type-ahead, Greek-folded search, chips) is drawn beside it. Saved on change; a rejected save puts the
 * saved value back. Without select.js (a test, a page that did not load it) the native select works alone.
 */
import { useEffect, useLayoutEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { FieldRow } from './fields';
import { chromeUi, kitClass } from './chrome-kit';

/**
 * The native select, upgraded by select.js once mounted, and refreshed when React changes its value.
 *
 * @param {Object}   props               Props.
 * @param {string}   props.id            Id.
 * @param {Array}    props.options       [{value, label, meta?}].
 * @param {*}        props.value         Value (an array when multiple).
 * @param {boolean}  [props.multiple]    Several values.
 * @param {boolean}  [props.readOnly]    Read only.
 * @param {string}   [props.empty]       Label of the '' option (single only; '' = no such option).
 * @param {string}   [props.describedBy] Description ids.
 * @param {Function} props.onChange      ( value ).
 * @return {Element} Select.
 */
export function Select( {
	id,
	options,
	value,
	multiple = false,
	readOnly = false,
	empty = '',
	describedBy,
	onChange,
} ) {
	const ref = useRef( null );
	// On a chrome screen the admin chrome's searchable select (the library's select.js, which upgrades every select of
	// the screen) and never the LMS's own (data-rl-native keeps it off); elsewhere the LMS's, as before.
	const kit = !! chromeUi();
	useEffect( () => {
		if ( 'undefined' === typeof window || ! ref.current ) {
			return;
		}
		const lib = kit
			? window.roosterAdminSelect ||
			  ( window.roosterAdmin && window.roosterAdmin.select )
			: window.roosterLmsSelect;
		if ( lib && 'function' === typeof lib.enhance ) {
			lib.enhance( ref.current );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once, on mount.
	}, [] );
	useLayoutEffect( () => {
		const el = ref.current;
		const combo = el && ( el.roosterAdminCombo || el.roosterLmsCombo );
		if ( combo && 'function' === typeof combo.refresh ) {
			combo.refresh();
		}
	} );
	const current = multiple
		? ( Array.isArray( value ) ? value : [] ).map( String )
		: String( value ?? '' );
	return (
		<span className="rl-kit-select">
			<select
				ref={ ref }
				id={ id }
				className={ kitClass( 'rooster-lms-select' ) }
				data-rl-native={ kit ? '' : undefined }
				multiple={ multiple }
				value={ current }
				disabled={ readOnly }
				aria-describedby={ describedBy }
				onChange={ ( e ) => {
					onChange(
						multiple
							? Array.from(
									e.target.selectedOptions,
									( o ) => o.value
							  )
							: e.target.value
					);
				} }
			>
				{ ! multiple && '' !== empty && (
					<option value="">{ empty }</option>
				) }
				{ options.map( ( o ) => (
					<option
						key={ String( o.value ) }
						value={ String( o.value ) }
					>
						{ o.label }
					</option>
				) ) }
			</select>
		</span>
	);
}

/**
 * A select field saved on change.
 *
 * @param {Object}   props          Props of FieldRow, plus:
 * @param {Array}    props.options  [{value, label}].
 * @param {*}        props.value    Value.
 * @param {Function} props.onCommit ( value ) → Promise|void.
 * @param {string}   [props.empty]  Label of the "none" option ('' = none offered).
 * @param {boolean}  [props.number] Values are numbers.
 * @return {Element} Field.
 */
export function SelectField( props ) {
	const { options, value, onCommit, empty = '', number = false } = props;
	return (
		<FieldRow { ...props }>
			{ ( { id, describedBy, readOnly } ) => (
				<Select
					id={ id }
					options={ options }
					value={ value }
					empty={ empty }
					readOnly={ readOnly || props.readOnly }
					describedBy={ describedBy }
					onChange={ ( v ) =>
						onCommit( number ? Number( v ) || 0 : v )
					}
				/>
			) }
		</FieldRow>
	);
}

/**
 * A multi-select field saved on change (chips; "select all shown" and "clear" from select.js).
 *
 * @param {Object}   props          Props of FieldRow, plus:
 * @param {Array}    props.options  [{value, label}].
 * @param {Array}    props.value    Values.
 * @param {Function} props.onCommit ( values ) → Promise|void.
 * @param {boolean}  [props.number] Values are numbers.
 * @return {Element} Field.
 */
export function MultiSelectField( props ) {
	const { options, value, onCommit, number = false } = props;
	return (
		<FieldRow
			{ ...props }
			help={
				props.help ||
				( options.length > 7
					? __( 'Type to narrow the list.', 'rooster-lms' )
					: '' )
			}
		>
			{ ( { id, describedBy, readOnly } ) => (
				<Select
					id={ id }
					multiple
					options={ options }
					value={ value }
					readOnly={ readOnly || props.readOnly }
					describedBy={ describedBy }
					onChange={ ( list ) =>
						onCommit( number ? list.map( Number ) : list )
					}
				/>
			) }
		</FieldRow>
	);
}
