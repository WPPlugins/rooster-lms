import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, ToggleControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import PostSelect from '../shared/post-select';
import metadata from './block.json';

function Placeholder() {
	return (
		<p>
			{ __(
				'The live lesson shows here: its time and countdown, Join or the stream, the materials and the recording, for the learners who bought it and for its trainer.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const { lessonPost, showMaterials } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<PostSelect
						postType="rooster_lesson"
						label={ __( 'Lesson', 'rooster-lms' ) }
						emptyLabel={ __( 'The page’s lesson', 'rooster-lms' ) }
						value={ lessonPost }
						onChange={ ( value ) =>
							setAttributes( { lessonPost: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the materials', 'rooster-lms' ) }
						checked={ showMaterials }
						onChange={ ( value ) =>
							setAttributes( { showMaterials: value } )
						}
					/>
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
