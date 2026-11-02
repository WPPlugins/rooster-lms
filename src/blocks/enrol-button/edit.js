import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, TextControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import PostSelect from '../shared/post-select';
import metadata from './block.json';

export default function Edit( { attributes, setAttributes } ) {
	const { coursePost, enrolLabel, startLabel, continueLabel } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<PostSelect
						postType="rooster_course"
						label={ __( 'Course', 'rooster-lms' ) }
						emptyLabel={ __( 'The current course', 'rooster-lms' ) }
						value={ coursePost }
						onChange={ ( value ) =>
							setAttributes( { coursePost: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Enrol label', 'rooster-lms' ) }
						help={ __(
							'Leave empty for the default text.',
							'rooster-lms'
						) }
						value={ enrolLabel }
						onChange={ ( value ) =>
							setAttributes( { enrolLabel: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Start label', 'rooster-lms' ) }
						value={ startLabel }
						onChange={ ( value ) =>
							setAttributes( { startLabel: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Continue label', 'rooster-lms' ) }
						value={ continueLabel }
						onChange={ ( value ) =>
							setAttributes( { continueLabel: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...useBlockProps() }>
				<ServerSideRender
					block={ metadata.name }
					attributes={ attributes }
				/>
			</div>
		</>
	);
}
