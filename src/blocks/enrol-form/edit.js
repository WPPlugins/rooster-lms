import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import PostSelect from '../shared/post-select';
import metadata from './block.json';

export default function Edit( { attributes, setAttributes } ) {
	const { coursePost } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<PostSelect
						postType="rooster_course"
						label={ __( 'Course chosen first', 'rooster-lms' ) }
						emptyLabel={ __(
							'The page’s course, else the first of the list',
							'rooster-lms'
						) }
						value={ coursePost }
						onChange={ ( value ) =>
							setAttributes( { coursePost: value } )
						}
					/>
					<p className="components-base-control__help">
						{ __(
							'A link to this page with ?rl_course= and a course’s ID or slug chooses that course; so does a link with data-course to the form on the same page.',
							'rooster-lms'
						) }
					</p>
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
