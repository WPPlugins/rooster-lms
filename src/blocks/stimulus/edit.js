/**
 * The stimulus block's editor (QT S8; QT-PLAN section 5 N2): rich text and one media file (an image, a sound or a
 * video). The questions that follow it, until the next stimulus, show it; the quiz keeps them together when it
 * shuffles. Translated with the quiz post like a question's texts (wpml-config.xml).
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	MediaUpload,
	MediaUploadCheck,
	RichText,
	useBlockProps,
} from '@wordpress/block-editor';
import { Button } from '@wordpress/components';
import { useEffect } from '@wordpress/element';
import { newUuid } from '../shared/question-helpers';

/**
 * The block's editor.
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @return {Element} The editor.
 */
export default function Edit( { attributes, setAttributes } ) {
	const { uuid, text, media } = attributes;
	useEffect( () => {
		if ( ! uuid ) {
			setAttributes( { uuid: newUuid() } );
		}
	}, [ uuid, setAttributes ] );
	const id = Number( media ) || 0;
	return (
		<div { ...useBlockProps( { className: 'rooster-lms-stimulus' } ) }>
			<p className="rooster-lms-stimulus__kicker">
				{ __(
					'Stimulus: the questions below refer to it',
					'rooster-lms'
				) }
			</p>
			<RichText
				tagName="div"
				className="rooster-lms-stimulus__text"
				value={ text }
				placeholder={ __(
					'Write the passage, the case or the instructions…',
					'rooster-lms'
				) }
				onChange={ ( value ) => setAttributes( { text: value } ) }
			/>
			<div className="rooster-lms-stimulus__media">
				<MediaUploadCheck>
					<MediaUpload
						allowedTypes={ [ 'image', 'audio', 'video' ] }
						value={ id || undefined }
						onSelect={ ( file ) =>
							setAttributes( {
								media: file && file.id ? Number( file.id ) : 0,
							} )
						}
						render={ ( { open } ) => (
							<Button
								variant="secondary"
								size="small"
								onClick={ open }
							>
								{ id
									? sprintf(
											/* translators: %d: attachment ID of the chosen file. */
											__(
												'Replace file #%d',
												'rooster-lms'
											),
											id
									  )
									: __(
											'Add a picture, a sound or a video',
											'rooster-lms'
									  ) }
							</Button>
						) }
					/>
				</MediaUploadCheck>
				{ id > 0 && (
					<Button
						variant="link"
						isDestructive
						size="small"
						onClick={ () => setAttributes( { media: 0 } ) }
					>
						{ __( 'Remove', 'rooster-lms' ) }
					</Button>
				) }
			</div>
		</div>
	);
}
