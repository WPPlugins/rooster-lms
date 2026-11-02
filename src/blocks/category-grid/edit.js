import { __, sprintf } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	PanelBody,
	RangeControl,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import TermSelect from '../shared/term-select';
import LevelTargets from './level-targets';
import metadata from './block.json';

const TAXONOMIES = {
	course: 'rooster_course_category',
	lesson: 'rooster_lesson_category',
};

export default function Edit( { attributes, setAttributes } ) {
	const {
		taxonomy,
		parentTerm,
		depth,
		columns,
		showCount,
		showImage,
		showDescription,
		hideEmpty,
		headingLevel,
		singleCourseLink,
		showLessonCount,
		levelTargets,
		parentFromUrl,
		tileStyle,
		moreLabel,
	} = attributes;
	const isCourse = taxonomy !== 'lesson';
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
						label={ __( 'Parent category', 'rooster-lms' ) }
						emptyLabel={ __(
							'Top level, or the current category page',
							'rooster-lms'
						) }
						value={ parentTerm }
						onChange={ ( value ) =>
							setAttributes( { parentTerm: value } )
						}
					/>
					<RangeControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Levels', 'rooster-lms' ) }
						help={ __(
							'Levels shown: 1 shows the tiles only; more list the subcategories of each tile as links.',
							'rooster-lms'
						) }
						value={ depth }
						min={ 1 }
						max={ 6 }
						onChange={ ( value ) =>
							setAttributes( { depth: value || 1 } )
						}
					/>
					<RangeControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Columns', 'rooster-lms' ) }
						value={ columns }
						min={ 1 }
						max={ 6 }
						onChange={ ( value ) =>
							setAttributes( { columns: value || 3 } )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __(
							'Heading level of the titles',
							'rooster-lms'
						) }
						help={ __(
							'One level below the heading before the block.',
							'rooster-lms'
						) }
						value={ String( headingLevel ) }
						options={ [ 2, 3, 4, 5, 6 ].map( ( level ) => ( {
							value: String( level ),
							label: sprintf(
								/* translators: %d: heading level, 2 to 6. */
								__( 'Heading %d', 'rooster-lms' ),
								level
							),
						} ) ) }
						onChange={ ( value ) =>
							setAttributes( {
								headingLevel: parseInt( value, 10 ) || 3,
							} )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Tile style', 'rooster-lms' ) }
						value={ tileStyle }
						options={ [
							{
								value: 'card',
								label: __( 'Card', 'rooster-lms' ),
							},
							{
								value: 'spotlight',
								label: __(
									'Spotlight (picture, title, "more" link)',
									'rooster-lms'
								),
							},
							{
								value: 'overlay',
								label: __(
									'Picture with the text on it',
									'rooster-lms'
								),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { tileStyle: value } )
						}
					/>
					{ tileStyle === 'spotlight' && (
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( '"More" link text', 'rooster-lms' ) }
							help={ __( 'Empty: "Learn more".', 'rooster-lms' ) }
							value={ moreLabel }
							onChange={ ( value ) =>
								setAttributes( { moreLabel: value } )
							}
						/>
					) }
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
						label={ __( 'Show image', 'rooster-lms' ) }
						checked={ showImage }
						onChange={ ( value ) =>
							setAttributes( { showImage: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show description', 'rooster-lms' ) }
						checked={ showDescription }
						onChange={ ( value ) =>
							setAttributes( { showDescription: value } )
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
					{ isCourse && (
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Show the number of lessons',
								'rooster-lms'
							) }
							help={ __(
								'The lessons of the courses in the category and its subcategories, each lesson counted once.',
								'rooster-lms'
							) }
							checked={ showLessonCount }
							onChange={ ( value ) =>
								setAttributes( { showLessonCount: value } )
							}
						/>
					) }
				</PanelBody>
				<PanelBody
					title={ __( 'Links', 'rooster-lms' ) }
					initialOpen={ false }
				>
					{ isCourse && (
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Link straight to a single course',
								'rooster-lms'
							) }
							help={ __(
								'A category (with its subcategories) that holds exactly one course the visitor can see links to that course.',
								'rooster-lms'
							) }
							checked={ singleCourseLink }
							onChange={ ( value ) =>
								setAttributes( { singleCourseLink: value } )
							}
						/>
					) }
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Subcategories of the category in the address',
							'rooster-lms'
						) }
						help={ __(
							'On a level target page, show the subcategories of the category the link carries (?rl_cat). Without one, the parent category above is used.',
							'rooster-lms'
						) }
						checked={ parentFromUrl }
						onChange={ ( value ) =>
							setAttributes( { parentFromUrl: value } )
						}
					/>
					<LevelTargets
						value={ levelTargets }
						onChange={ ( value ) =>
							setAttributes( { levelTargets: value } )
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
