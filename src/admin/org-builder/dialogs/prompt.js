/**
 * SB-FIX UX-13: a small question with one text field, the builder's own (no browser prompt): props {title, label,
 * help?, value?, maxLength?, confirm?, preview?( value ) → a line shown live under the field (e.g. the slug a name
 * makes)}. Resolves the trimmed text, or null (Cancel, Escape). Add-ons open it with api.openDialog( 'prompt', … )
 * (Pro's "Save as template…"). Lazy chunk org-builder-prompt.
 */
import { useId, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Dialog, FieldBox } from '../panels/ui';
import { chromeUi, kitClass } from '../../kit/chrome-kit';

/**
 * The dialog.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.props   {title, label, help?, value?, maxLength?, confirm?, preview?}.
 * @param {Function} props.onClose ( text | null ).
 * @return {Element} Dialog.
 */
export default function PromptDialog( { props, onClose } ) {
	const args = props || {};
	const id = useId();
	const [ value, setValue ] = useState( String( args.value || '' ) );
	const text = value.trim();
	const preview =
		'function' === typeof args.preview && text ? args.preview( text ) : '';
	const done = () => {
		if ( text ) {
			onClose( text );
		}
	};
	// On a chrome screen the help is the kit field row's own; elsewhere the line under the input, as before.
	const kit = !! chromeUi();
	return (
		<Dialog
			title={ args.title || '' }
			onClose={ onClose }
			initialFocus="input"
			className="rl-obp-prompt"
			footer={
				<>
					<Button variant="outline" onClick={ () => onClose( null ) }>
						{ __( 'Cancel', 'rooster-lms' ) }
					</Button>
					<Button
						variant="primary"
						disabled={ ! text }
						onClick={ done }
					>
						{ args.confirm || __( 'Save', 'rooster-lms' ) }
					</Button>
				</>
			}
		>
			<form
				onSubmit={ ( e ) => {
					e.preventDefault();
					done();
				} }
			>
				<FieldBox
					label={ args.label || '' }
					htmlFor={ id }
					help={ kit ? args.help : undefined }
					helpId={ id + '-help' }
				>
					<input
						id={ id }
						className={ kitClass( 'rooster-lms-input' ) }
						value={ value }
						maxLength={ Number( args.maxLength ) || 190 }
						aria-describedby={
							args.help ? id + '-help' : undefined
						}
						onChange={ ( e ) => setValue( e.target.value ) }
					/>
					{ ! kit && args.help && (
						<p id={ id + '-help' } className="rl-obp-help">
							{ args.help }
						</p>
					) }
					{ preview && (
						<p className="rl-obp-meta" aria-live="polite">
							{ preview }
						</p>
					) }
				</FieldBox>
			</form>
		</Dialog>
	);
}
