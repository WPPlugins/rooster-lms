/**
 * Kit (W2 cb0): the inline text field of a row, moved from src/admin/org-builder/row.js (behaviour unchanged): Enter
 * or Tab commits, Escape cancels, blur commits (an empty required value cancels on blur, is refused on Enter).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * The inline text field.
 *
 * @param {Object}   props            Props.
 * @param {string}   props.value      Initial value.
 * @param {string}   props.label      Accessible name.
 * @param {boolean}  [props.required] An empty value is refused in place.
 * @param {Function} props.onCommit   ( value, how: 'enter'|'blur'|'tab' ) → false keeps editing.
 * @param {Function} props.onCancel   () Escape.
 * @param {string}   [props.error]    Refusal shown under the field.
 * @return {Element} Field.
 */
export function InlineEditor( {
	value,
	label,
	required = true,
	onCommit,
	onCancel,
	error = '',
} ) {
	const [ text, setText ] = useState( value );
	const [ problem, setProblem ] = useState( error );
	const ref = useRef( null );
	const done = useRef( false );
	useEffect( () => {
		if ( ref.current ) {
			ref.current.focus();
			ref.current.select();
		}
	}, [] );
	const commit = ( how ) => {
		if ( done.current ) {
			return;
		}
		const clean = text.replace( /\s+/g, ' ' ).trim();
		if ( required && '' === clean ) {
			if ( 'blur' === how ) {
				done.current = true;
				onCancel();
				return;
			}
			setProblem( __( 'Give it a name.', 'rooster-lms' ) );
			return;
		}
		if ( false === onCommit( clean, how ) ) {
			return;
		}
		done.current = true;
	};
	const id = useRef(
		'rl-ob-edit-' + Math.random().toString( 36 ).slice( 2, 8 )
	);
	return (
		<span className="rl-ob-edit">
			<input
				ref={ ref }
				type="text"
				className="rl-ob-edit__input"
				value={ text }
				aria-label={ label }
				aria-invalid={ problem ? 'true' : undefined }
				aria-describedby={ problem ? id.current : undefined }
				maxLength={ 191 }
				onChange={ ( e ) => {
					setText( e.target.value );
					setProblem( '' );
				} }
				onKeyDown={ ( e ) => {
					e.stopPropagation();
					if ( 'Enter' === e.key ) {
						e.preventDefault();
						commit( 'enter' );
					} else if ( 'Escape' === e.key ) {
						e.preventDefault();
						done.current = true;
						onCancel();
					} else if ( 'Tab' === e.key && ! e.shiftKey ) {
						e.preventDefault();
						commit( 'tab' );
					}
				} }
				onBlur={ () => commit( 'blur' ) }
				onPointerDown={ ( e ) => e.stopPropagation() }
				onClick={ ( e ) => e.stopPropagation() }
				onDoubleClick={ ( e ) => e.stopPropagation() }
			/>
			{ problem && (
				<span
					id={ id.current }
					className="rl-ob-edit__error"
					role="alert"
				>
					{ problem }
				</span>
			) }
		</span>
	);
}
