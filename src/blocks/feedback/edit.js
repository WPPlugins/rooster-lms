/**
 * The feedback block's editor (M4C-PLAN 8, 10): the course (empty = the current one), the chapter (all due points by
 * default) and the display (the questionnaires, or a short notice with a link to them on a lesson page). The server
 * renders the preview: the learner's questionnaires, or (owner 2 Nov 2026) for who may edit the course a labelled
 * preview of its forms; the placeholder while no course or no form applies.
 */
import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, SelectControl, TextControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import PostSelect from '../shared/post-select';
import metadata from './block.json';

function Placeholder() {
	return (
		<p>
			{ __(
				'Learners see the feedback questionnaires here once a chapter or the course is complete.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes, setAttributes, context } ) {
	const { coursePost, section, display } = attributes;
	const postId = context && context.postId ? context.postId : 0;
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
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Show', 'rooster-lms' ) }
						value={ display }
						options={ [
							{
								label: __(
									'The questionnaires',
									'rooster-lms'
								),
								value: 'forms',
							},
							{
								label: __(
									'A notice with a link (lesson pages)',
									'rooster-lms'
								),
								value: 'notice',
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { display: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						min={ -1 }
						label={ __( 'Chapter ID', 'rooster-lms' ) }
						help={ __(
							'-1 shows every chapter and the course end; 0 only the course end.',
							'rooster-lms'
						) }
						value={ String( section ) }
						onChange={ ( value ) =>
							setAttributes( {
								section: Math.max(
									-1,
									parseInt( value, 10 ) || 0
								),
							} )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...useBlockProps() }>
				<ServerSideRender
					block={ metadata.name }
					attributes={ attributes }
					urlQueryArgs={ postId > 0 ? { post_id: postId } : {} }
					EmptyResponsePlaceholder={ Placeholder }
				/>
			</div>
		</>
	);
}
