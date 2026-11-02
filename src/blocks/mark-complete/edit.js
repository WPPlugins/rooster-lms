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
				'The button appears to enrolled learners on a lesson.',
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
						label={ __( 'Button label', 'rooster-lms' ) }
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
							'Where the button leads afterwards is a site setting: Rooster LMS → Settings → Media.',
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
