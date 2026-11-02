import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import PostSelect from '../shared/post-select';
import metadata from './block.json';

function Placeholder() {
	return (
		<p>
			{ __(
				'The quiz appears here for the learners of its course.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const { quizPost, coursePost } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<PostSelect
						postType="rooster_quiz"
						label={ __( 'Quiz', 'rooster-lms' ) }
						emptyLabel={ __( 'The current quiz', 'rooster-lms' ) }
						value={ quizPost }
						onChange={ ( value ) =>
							setAttributes( { quizPost: value } )
						}
					/>
					<PostSelect
						postType="rooster_course"
						label={ __( 'Course', 'rooster-lms' ) }
						emptyLabel={ __(
							'The current course, or the quiz’s only course',
							'rooster-lms'
						) }
						value={ coursePost }
						onChange={ ( value ) =>
							setAttributes( { coursePost: value } )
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
