/**
 * Kit (W2 cb0; COURSE-BUILDER-PLAN §5.5): the media picker — WordPress's own media frame (`wp.media`, core; the page
 * enqueues it with wp_enqueue_media()), one file, with what the server's one attachment rule (Content\AttachmentAccess:
 * the file types of the setting course_file_types; one's own uploads, files one may edit, or the open types) refuses
 * explained in place. The file type is checked before saving (boot `media.types`), the rest by the server, whose
 * refusal (400 rooster_lms_invalid, reason attachment …) is shown under the field.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { FieldRow } from './fields';
import { Button } from './ui';

/**
 * The extension of a file name or URL ('' when none).
 *
 * @param {string} name Name or URL.
 * @return {string} Extension, lower case.
 */
export function extensionOf( name ) {
	const m = /\.([a-z0-9]{1,8})(?:[?#].*)?$/i.exec( String( name || '' ) );
	return m ? m[ 1 ].toLowerCase() : '';
}

/**
 * The sentence for a refused file (a client check or the server's AttachmentAccess refusal).
 *
 * @param {Object} error {code, message, data: {reason}} or {reason: 'type', ext}.
 * @return {string} Sentence.
 */
export function attachmentError( error ) {
	const e = error || {};
	const reason = e.reason || ( e.data && e.data.reason ) || '';
	if ( 'type' === reason ) {
		return sprintf(
			/* translators: %s: file extension ("exe"). */
			__(
				'Files of type .%s cannot be used in courses (Settings → Files and media).',
				'rooster-lms'
			),
			e.ext || '?'
		);
	}
	if ( reason && /attachment|file|media|poster|track/.test( reason ) ) {
		return __(
			'You may not use this file here: choose one you uploaded, one you may edit, or an image, video or audio file of the library.',
			'rooster-lms'
		);
	}
	return (
		( e && e.message ) ||
		__( 'That did not save. Please try again.', 'rooster-lms' )
	);
}

/**
 * Opens the media frame for one file.
 *
 * @param {Object}   options          Options.
 * @param {string}   options.title    Frame title.
 * @param {string}   [options.type]   Library type filter (image, video, audio, application/pdf …).
 * @param {Function} options.onSelect ( {id, url, title, filename, mime} ).
 * @return {boolean} Whether the frame opened (false without wp.media).
 */
export function openMediaFrame( { title, type, onSelect } ) {
	const media = 'undefined' !== typeof window && window.wp && window.wp.media;
	if ( ! media ) {
		return false;
	}
	const frame = media( {
		title,
		multiple: false,
		library: type ? { type } : undefined,
		button: { text: __( 'Use this file', 'rooster-lms' ) },
	} );
	frame.on( 'select', () => {
		const a = frame.state().get( 'selection' ).first();
		const j = a ? a.toJSON() : null;
		if ( j ) {
			onSelect( {
				id: Number( j.id ) || 0,
				url: String( j.url || '' ),
				title: String( j.title || j.filename || '' ),
				filename: String( j.filename || '' ),
				mime: String( j.mime || '' ),
			} );
		}
	} );
	frame.open();
	return true;
}

/**
 * The media picker field.
 *
 * @param {Object}      props           Props of FieldRow, plus:
 * @param {Object|null} props.value     {id, url, title} or null.
 * @param {Function}    props.onCommit  ( file|null ) → Promise|void.
 * @param {string}      [props.type]    Library type filter.
 * @param {Array}       [props.allowed] Allowed extensions (boot media.types; [] = any).
 * @return {Element} Field.
 */
export function MediaPicker( props ) {
	const { value, onCommit, type, allowed = [] } = props;
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const save = ( file ) => {
		setError( '' );
		setBusy( true );
		Promise.resolve( onCommit( file ) )
			.catch( ( e ) => setError( attachmentError( e ) ) )
			.finally( () => setBusy( false ) );
	};
	const pick = () => {
		const opened = openMediaFrame( {
			title: props.label,
			type,
			onSelect: ( file ) => {
				const ext = extensionOf( file.filename || file.url );
				if ( allowed.length && ! allowed.includes( ext ) ) {
					setError( attachmentError( { reason: 'type', ext } ) );
					return;
				}
				save( file );
			},
		} );
		if ( ! opened ) {
			setError(
				__(
					'The media library is not available on this screen.',
					'rooster-lms'
				)
			);
		}
	};
	return (
		<FieldRow { ...props } error={ error || props.error }>
			{ ( { id, describedBy, readOnly } ) => (
				<div className="rl-kit-media" aria-busy={ busy || undefined }>
					{ value && value.id ? (
						<span className="rl-kit-media__file">
							{ /^image\//.test( value.mime || '' ) ||
							/\.(jpe?g|png|gif|webp|avif|svg)$/i.test(
								value.url || ''
							) ? (
								<img
									className="rl-kit-media__thumb"
									src={ value.url }
									alt=""
								/>
							) : null }
							<span className="rl-kit-media__name">
								{ value.title || value.url }
							</span>
						</span>
					) : (
						<span className="rl-kit-media__none">
							{ __( 'No file', 'rooster-lms' ) }
						</span>
					) }
					{ ! ( readOnly || props.readOnly ) && (
						<span className="rl-kit-media__actions">
							<Button
								id={ id }
								size="sm"
								variant="outline"
								aria-describedby={ describedBy }
								disabled={ busy }
								onClick={ pick }
							>
								{ value && value.id
									? __( 'Replace…', 'rooster-lms' )
									: __( 'Choose…', 'rooster-lms' ) }
							</Button>
							{ value && value.id ? (
								<Button
									size="sm"
									variant="ghost"
									disabled={ busy }
									onClick={ () => save( null ) }
								>
									{ __( 'Remove', 'rooster-lms' ) }
								</Button>
							) : null }
						</span>
					) }
				</div>
			) }
		</FieldRow>
	);
}
