import { __, _x, sprintf } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	CheckboxControl,
	PanelBody,
	RangeControl,
	SelectControl,
	TextareaControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import TermSelect from '../shared/term-select';
import metadata from './block.json';

/**
 * The filter groups a key above the courses may show (filterGroups; the Prospectus design draws them as columns), in
 * their order.
 *
 * @return {Array<{value: string, label: string}>} Groups.
 */
const keyGroups = () => [
	{ value: 'category', label: __( 'Category', 'rooster-lms' ) },
	{ value: 'levels', label: __( 'Level', 'rooster-lms' ) },
	{ value: 'format', label: __( 'Format', 'rooster-lms' ) },
	{ value: 'date', label: __( 'Date', 'rooster-lms' ) },
	{ value: 'location', label: __( 'Location', 'rooster-lms' ) },
	{ value: 'price', label: __( 'Price', 'rooster-lms' ) },
	{ value: 'rating', label: __( 'Rating', 'rooster-lms' ) },
	{ value: 'instructor', label: __( 'Instructor', 'rooster-lms' ) },
	{ value: 'badge', label: __( 'Badge', 'rooster-lms' ) },
	{ value: 'availability', label: __( 'Availability', 'rooster-lms' ) },
	{ value: 'language', label: __( 'Language', 'rooster-lms' ) },
	{ value: 'duration', label: __( 'Duration', 'rooster-lms' ) },
];

export default function Edit( { attributes, setAttributes } ) {
	const {
		perPage,
		columns,
		layout,
		cardStyle,
		centerLastRow,
		orderBy,
		show,
		showProgress,
		showExcerpt,
		categoryTerm,
		includeSubcategories,
		showFilters,
		showSort,
		showSearch,
		filtersLayout,
		headingLevel,
		showBadges,
		showRating,
		showWishlist,
		showLevels,
		showHeading,
		heading,
		view,
		showViewSwitch,
		showCategory,
		showSummary,
		showPager,
		intro,
		filterGroups,
		listDensity,
		showLessonGroups,
		leadCourse,
		catalogueUrl,
		priceUpTo,
	} = attributes;
	const groups = Array.isArray( filterGroups ) ? filterGroups : [];
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the heading', 'rooster-lms' ) }
						checked={ showHeading }
						onChange={ ( value ) =>
							setAttributes( { showHeading: value } )
						}
					/>
					{ showHeading && (
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Heading', 'rooster-lms' ) }
							help={ __(
								'Empty: "Related courses" for the related courses, else none.',
								'rooster-lms'
							) }
							value={ heading }
							onChange={ ( value ) =>
								setAttributes( { heading: value } )
							}
						/>
					) }
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __(
							'Paragraph beside the heading',
							'rooster-lms'
						) }
						help={ __(
							'A sentence or two about the list; empty: none.',
							'rooster-lms'
						) }
						value={ intro }
						onChange={ ( value ) => setAttributes( { intro: value } ) }
					/>
					<TermSelect
						taxonomy="rooster_course_category"
						label={ __( 'Category', 'rooster-lms' ) }
						emptyLabel={ __(
							'All, or the current category page',
							'rooster-lms'
						) }
						value={ categoryTerm }
						onChange={ ( value ) =>
							setAttributes( { categoryTerm: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Include subcategories', 'rooster-lms' ) }
						checked={ includeSubcategories }
						onChange={ ( value ) =>
							setAttributes( { includeSubcategories: value } )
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
					<RangeControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Courses per page', 'rooster-lms' ) }
						value={ perPage }
						min={ 1 }
						max={ 48 }
						onChange={ ( value ) =>
							setAttributes( { perPage: value || 12 } )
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
						label={ __( 'Layout', 'rooster-lms' ) }
						help={ __(
							'A carousel shows one row of courses with buttons to scroll through them.',
							'rooster-lms'
						) }
						value={ layout }
						options={ [
							{
								value: 'grid',
								label: __( 'Grid', 'rooster-lms' ),
							},
							{
								value: 'carousel',
								label: __( 'Carousel', 'rooster-lms' ),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { layout: value } )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Card style', 'rooster-lms' ) }
						value={ cardStyle }
						options={ [
							{
								value: 'classic',
								label: __(
									'Picture above the text',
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
							{
								value: 'feature',
								label: __(
									'Picture beside the text, with a button',
									'rooster-lms'
								),
							},
							{
								value: 'plain',
								label: __(
									'Text only: lessons, title, excerpt and price',
									'rooster-lms'
								),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { cardStyle: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Centre a last row that is not full',
							'rooster-lms'
						) }
						checked={ centerLastRow }
						onChange={ ( value ) =>
							setAttributes( { centerLastRow: value } )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ _x( 'Order', 'sort position', 'rooster-lms' ) }
						value={ orderBy }
						options={ [
							{
								value: 'newest',
								label: __( 'Newest first', 'rooster-lms' ),
							},
							{
								value: 'oldest',
								label: __( 'Oldest first', 'rooster-lms' ),
							},
							{
								value: 'title',
								label: __( 'Title', 'rooster-lms' ),
							},
							{
								value: 'category',
								label: __( 'Category order', 'rooster-lms' ),
							},
							{
								value: 'popularity',
								label: __( 'Most popular', 'rooster-lms' ),
							},
							{
								value: 'featured',
								label: __( 'Featured first', 'rooster-lms' ),
							},
							{
								value: 'rating',
								label: __( 'Best rated', 'rooster-lms' ),
							},
							{
								// W2 cl3: the categories' manual order (the Courses page).
								value: 'arranged',
								label: __( 'By category order', 'rooster-lms' ),
							},
							{
								// The Academy's prospectus: by department, then by course code.
								value: 'code',
								label: __( 'By course code', 'rooster-lms' ),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { orderBy: value } )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Show', 'rooster-lms' ) }
						value={ show }
						options={ [
							{
								value: 'all',
								label: __( 'All courses', 'rooster-lms' ),
							},
							{
								value: 'enrolled',
								label: __( 'My courses only', 'rooster-lms' ),
							},
							{
								value: 'related',
								label: __(
									'Related to the current course',
									'rooster-lms'
								),
							},
							{
								value: 'saved',
								label: __(
									'The visitor’s saved courses',
									'rooster-lms'
								),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { show: value } )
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
						label={ __( 'Show excerpt', 'rooster-lms' ) }
						checked={ showExcerpt }
						onChange={ ( value ) =>
							setAttributes( { showExcerpt: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show badges', 'rooster-lms' ) }
						checked={ showBadges }
						onChange={ ( value ) =>
							setAttributes( { showBadges: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the rating', 'rooster-lms' ) }
						checked={ showRating }
						onChange={ ( value ) =>
							setAttributes( { showRating: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Show the heart that saves a course',
							'rooster-lms'
						) }
						checked={ showWishlist }
						onChange={ ( value ) =>
							setAttributes( { showWishlist: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show category filters', 'rooster-lms' ) }
						checked={ showFilters }
						onChange={ ( value ) =>
							setAttributes( { showFilters: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the level filter', 'rooster-lms' ) }
						help={ __(
							'With the category filters.',
							'rooster-lms'
						) }
						checked={ showLevels }
						onChange={ ( value ) =>
							setAttributes( { showLevels: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Let visitors change the order',
							'rooster-lms'
						) }
						checked={ showSort }
						onChange={ ( value ) =>
							setAttributes( { showSort: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show a search field', 'rooster-lms' ) }
						checked={ showSearch }
						onChange={ ( value ) =>
							setAttributes( { showSearch: value } )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Filters', 'rooster-lms' ) }
						value={ filtersLayout }
						options={ [
							{
								value: 'top',
								label: __( 'Above the courses', 'rooster-lms' ),
							},
							{
								value: 'side',
								label: __(
									'Beside the courses',
									'rooster-lms'
								),
							},
							{
								value: 'sentence',
								label: __(
									'In one sentence above the courses',
									'rooster-lms'
								),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { filtersLayout: value } )
						}
					/>
					{ showFilters && 'sentence' === filtersLayout && (
						<>
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __(
									'The catalogue’s address',
									'rooster-lms'
								) }
								help={ __(
									'Without scripts the sentence opens it with the choices made. A path from the site’s root, or empty for the course archive.',
									'rooster-lms'
								) }
								value={ catalogueUrl }
								onChange={ ( value ) =>
									setAttributes( { catalogueUrl: value } )
								}
							/>
							<RangeControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __(
									'A price choice «up to» (0: none)',
									'rooster-lms'
								) }
								value={ priceUpTo }
								min={ 0 }
								max={ 1000 }
								step={ 5 }
								onChange={ ( value ) =>
									setAttributes( { priceUpTo: value || 0 } )
								}
							/>
						</>
					) }
					{ showFilters && 'top' === filtersLayout && (
						<fieldset className="rooster-lms-inspector-group">
							<legend>
								{ __(
									'Filter groups above the courses',
									'rooster-lms'
								) }
							</legend>
							<p className="components-base-control__help">
								{ __(
									'In the Prospectus design the filters above the courses are a key of these groups, in this order; none ticked: the groups of Settings, Catalogue filters.',
									'rooster-lms'
								) }
							</p>
							{ keyGroups().map( ( group ) => (
								<CheckboxControl
									__nextHasNoMarginBottom
									key={ group.value }
									label={ group.label }
									checked={ groups.includes( group.value ) }
									onChange={ ( on ) =>
										setAttributes( {
											filterGroups: keyGroups()
												.map( ( g ) => g.value )
												.filter( ( g ) =>
													g === group.value
														? on
														: groups.includes( g )
												),
										} )
									}
								/>
							) ) }
						</fieldset>
					) }
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'View', 'rooster-lms' ) }
						value={ view }
						options={ [
							{
								value: 'grid',
								label: __( 'Grid', 'rooster-lms' ),
							},
							{
								value: 'list',
								label: __( 'List', 'rooster-lms' ),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { view: value } )
						}
					/>
					{ 'list' === view && (
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'List density', 'rooster-lms' ) }
							help={ __(
								'In the Prospectus design: every fact of a course, or one line a course.',
								'rooster-lms'
							) }
							value={ listDensity }
							options={ [
								{
									value: 'detailed',
									label: __( 'Detailed', 'rooster-lms' ),
								},
								{
									value: 'compact',
									label: __( 'Compact', 'rooster-lms' ),
								},
							] }
							onChange={ ( value ) =>
								setAttributes( { listDensity: value } )
							}
						/>
					) }
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Let visitors switch between grid and list',
							'rooster-lms'
						) }
						help={ __(
							'In the Prospectus design: between the detailed and the compact list.',
							'rooster-lms'
						) }
						checked={ showViewSwitch }
						onChange={ ( value ) =>
							setAttributes( { showViewSwitch: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Show the category above the title',
							'rooster-lms'
						) }
						checked={ showCategory }
						onChange={ ( value ) =>
							setAttributes( { showCategory: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show a summary on hover', 'rooster-lms' ) }
						checked={ showSummary }
						onChange={ ( value ) =>
							setAttributes( { showSummary: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the pages', 'rooster-lms' ) }
						help={ __(
							'Off: only the first page of courses (a chosen selection).',
							'rooster-lms'
						) }
						checked={ showPager }
						onChange={ ( value ) =>
							setAttributes( { showPager: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'The first course as the lead', 'rooster-lms' ) }
						help={ __(
							'In the Prospectus design: the first course large, two thirds wide, the others beside it, and no pages (the Lead style does the same).',
							'rooster-lms'
						) }
						checked={ leadCourse }
						onChange={ ( value ) =>
							setAttributes( { leadCourse: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Show the lead course’s lesson groups',
							'rooster-lms'
						) }
						help={ __(
							'With the Lead style in the Prospectus design: the course’s sections with their lessons, beside its summary.',
							'rooster-lms'
						) }
						checked={ showLessonGroups }
						onChange={ ( value ) =>
							setAttributes( { showLessonGroups: value } )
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
