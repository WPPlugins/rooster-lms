import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, RangeControl, ToggleControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import PostSelect from '../shared/post-select';
import metadata from './block.json';

export default function Edit( { attributes, setAttributes } ) {
	const { coursePost, showProgress, showMoreCourses, moreCoursesCount } =
		attributes;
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
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show progress', 'rooster-lms' ) }
						checked={ showProgress }
						onChange={ ( value ) =>
							setAttributes( { showProgress: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Show more courses of the category',
							'rooster-lms'
						) }
						help={ __(
							"Below the outline, on lesson pages: other courses of the course's category that the visitor may see, with their status.",
							'rooster-lms'
						) }
						checked={ showMoreCourses }
						onChange={ ( value ) =>
							setAttributes( { showMoreCourses: value } )
						}
					/>
					{ showMoreCourses && (
						<RangeControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Number of courses', 'rooster-lms' ) }
							value={ moreCoursesCount }
							min={ 1 }
							max={ 12 }
							onChange={ ( value ) =>
								setAttributes( {
									moreCoursesCount: value || 5,
								} )
							}
						/>
					) }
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
