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
				'Continue learning appears to a signed-in learner with a course in progress: the course opened last, the next lesson and a Resume button. Guests see nothing here.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const { coursePost, showProgress, showMyCourses } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<PostSelect
						postType="rooster_course"
						label={ __( 'Course', 'rooster-lms' ) }
						emptyLabel={ __(
							'The course the learner opened last',
							'rooster-lms'
						) }
						value={ coursePost }
						onChange={ ( value ) =>
							setAttributes( { coursePost: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the progress line', 'rooster-lms' ) }
						checked={ showProgress }
						onChange={ ( value ) =>
							setAttributes( { showProgress: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the My courses link', 'rooster-lms' ) }
						checked={ showMyCourses }
						onChange={ ( value ) =>
							setAttributes( { showMyCourses: value } )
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
