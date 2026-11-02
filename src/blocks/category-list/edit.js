import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	PanelBody,
	RangeControl,
	SelectControl,
	ToggleControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import TermSelect from '../shared/term-select';
import metadata from './block.json';

const TAXONOMIES = {
	course: 'rooster_course_category',
	lesson: 'rooster_lesson_category',
};

export default function Edit( { attributes, setAttributes } ) {
	const { taxonomy, parentTerm, depth, showCount, hideEmpty } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Categories of', 'rooster-lms' ) }
						value={ taxonomy }
						options={ [
							{
								value: 'course',
								label: __( 'Courses', 'rooster-lms' ),
							},
							{
								value: 'lesson',
								label: __( 'Lessons', 'rooster-lms' ),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { taxonomy: value, parentTerm: 0 } )
						}
					/>
					<TermSelect
						taxonomy={ TAXONOMIES[ taxonomy ] || TAXONOMIES.course }
						label={ __( 'Start below', 'rooster-lms' ) }
						emptyLabel={ __( 'All categories', 'rooster-lms' ) }
						value={ parentTerm }
						onChange={ ( value ) =>
							setAttributes( { parentTerm: value } )
						}
					/>
					<RangeControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Levels', 'rooster-lms' ) }
						help={ __( '0 shows every level.', 'rooster-lms' ) }
						value={ depth }
						min={ 0 }
						max={ 20 }
						onChange={ ( value ) =>
							setAttributes( { depth: value || 0 } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show count', 'rooster-lms' ) }
						checked={ showCount }
						onChange={ ( value ) =>
							setAttributes( { showCount: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Hide empty categories', 'rooster-lms' ) }
						checked={ hideEmpty }
						onChange={ ( value ) =>
							setAttributes( { hideEmpty: value } )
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
