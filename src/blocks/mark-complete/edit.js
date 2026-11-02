import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, TextControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import PostSelect from '../shared/post-select';
import metadata from './block.json';

function Placeholder() {
	return (
		<p>
			{ __(
				'The buttons appear to learners on a lesson or quiz.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const { lessonPost, label } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<PostSelect
						postType="rooster_lesson"
						label={ __( 'Lesson', 'rooster-lms' ) }
						emptyLabel={ __( 'The current lesson', 'rooster-lms' ) }
						value={ lessonPost }
						onChange={ ( value ) =>
							setAttributes( { lessonPost: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __(
							'"Mark as complete" label',
							'rooster-lms'
						) }
						help={ __(
							'Leave empty for the default text.',
							'rooster-lms'
						) }
						value={ label }
						onChange={ ( value ) =>
							setAttributes( { label: value } )
						}
					/>
					<p className="components-base-control__help">
						{ __(
							'Which buttons show, and whether Next completes the lesson, are settings: Rooster LMS → Settings → Content and media → Lesson buttons.',
							'rooster-lms'
						) }
					</p>
				</PanelBody>
			</InspectorControls>
			<div { ...useBlockProps() }>
				<ServerSideRender
					block={ metadata.name }
					attributes={ attributes }
					EmptyResponsePlaceholder={ Placeholder }
				/>
			</div>
		</>
	);
}
