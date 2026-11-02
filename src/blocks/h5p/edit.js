/**
 * The block editor's side of rooster-lms/h5p (QT S3, S4a): the content picked from this site's interactive
 * contents (R407 GET; S4a replaced S3's number field with the chooser), and whether the block counts for the
 * lesson's completion. Contents are made and edited in the Designer's Interactive content form (the embedded
 * editor): the block only picks one.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	ComboboxControl,
	PanelBody,
	Placeholder,
	ToggleControl,
} from '@wordpress/components';
import PostSelect from '../shared/post-select';

/**
 * The contents of this site for the chooser (the live ones; a search narrows them).
 *
 * @param {string} search Search text.
 * @return {Promise<Array>} [{value, label}].
 */
function fetchContents( search ) {
	return apiFetch( {
		path:
			'/rooster-lms/v1/h5p/contents?per_page=100' +
			( search ? '&search=' + encodeURIComponent( search ) : '' ),
	} ).then( ( answer ) =>
		( ( answer && answer.rows ) || [] ).map( ( row ) => ( {
			value: String( row.id ),
			label:
				row.title +
				' · ' +
				( row.library && row.library.title ? row.library.title : '' ) +
				' (#' +
				row.id +
				')',
		} ) )
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const { contentId, countsForCompletion, lessonPost } = attributes;
	const blockProps = useBlockProps( { className: 'rooster-lms-h5p-editor' } );
	const [ options, setOptions ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	useEffect( () => {
		let alive = true;
		fetchContents( '' ).then(
			( list ) => alive && setOptions( list ),
			() => alive && setFailed( true )
		);
		return () => {
			alive = false;
		};
	}, [] );
	const current =
		options && contentId > 0
			? options.find( ( o ) => o.value === String( contentId ) )
			: null;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Interactive content', 'rooster-lms' ) }>
					<ComboboxControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Content', 'rooster-lms' ) }
						help={
							failed
								? __(
										'The contents could not be listed.',
										'rooster-lms'
								  )
								: __(
										'An interactive content of this site; none on an interactive-content unit (its settings name the content).',
										'rooster-lms'
								  )
						}
						value={ contentId > 0 ? String( contentId ) : '' }
						options={ [
							{
								value: '',
								label: __( '— none —', 'rooster-lms' ),
							},
							...( options || [] ),
						] }
						onChange={ ( value ) =>
							setAttributes( {
								contentId: Math.max(
									0,
									parseInt( value, 10 ) || 0
								),
							} )
						}
						onFilterValueChange={ ( text ) =>
							fetchContents( text ).then( setOptions, () => {} )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Counts for the lesson’s completion',
							'rooster-lms'
						) }
						help={ __(
							'The lesson completes when the learner finishes this content (a block inside a lesson; an interactive-content unit follows its own rule).',
							'rooster-lms'
						) }
						checked={ countsForCompletion }
						onChange={ ( value ) =>
							setAttributes( { countsForCompletion: !! value } )
						}
					/>
					<PostSelect
						postType="rooster_lesson"
						label={ __( 'Lesson', 'rooster-lms' ) }
						emptyLabel={ __( 'The current lesson', 'rooster-lms' ) }
						value={ lessonPost }
						onChange={ ( value ) =>
							setAttributes( { lessonPost: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<Placeholder
					icon="grid-view"
					label={ __( 'Interactive content (H5P)', 'rooster-lms' ) }
					instructions={
						contentId > 0
							? sprintf(
									/* translators: %s: the content's title (or its id) */
									__(
										'“%s” plays here for learners.',
										'rooster-lms'
									),
									current ? current.label : '#' + contentId
							  )
							: __(
									'Choose a content in the block settings, or leave it empty on an interactive-content unit.',
									'rooster-lms'
							  )
					}
				/>
			</div>
		</>
	);
}
