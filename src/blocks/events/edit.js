import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	CheckboxControl,
	PanelBody,
	RangeControl,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';
import {
	CALENDAR_VIEWS,
	defaultView,
	normaliseIds,
	toggleView,
} from './helpers';

function Placeholder() {
	return (
		<p>
			{ __(
				'Upcoming live lessons of public courses show here.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const {
		view,
		count,
		categories,
		courses,
		delivery,
		city,
		trainer,
		months,
		group,
		showFilters,
		applyOnChange,
		showPrice,
		showPlaces,
		ctaStyle,
		phoneLayout,
		showPager,
		heading,
		showHeading,
		headingLevel,
		calendarViews,
		calendarView,
	} = attributes;
	const set = ( key ) => ( value ) => setAttributes( { [ key ]: value } );
	// Track H (K7): the calendar's views (the list is always offered) and the one it opens in on wider screens.
	const viewLabels = {
		month: __( 'Month', 'rooster-lms' ),
		week: __( 'Week', 'rooster-lms' ),
		day: __( 'Day', 'rooster-lms' ),
		list: __( 'List', 'rooster-lms' ),
	};
	const offered = toggleView( calendarViews, 'list', true );
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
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
							{
								value: 'calendar',
								label: __( 'Calendar', 'rooster-lms' ),
							},
						] }
						onChange={ set( 'view' ) }
					/>
					{ 'calendar' === view && (
						<fieldset className="rooster-lms-events-editor__views">
							<legend>
								{ __(
									'Calendar views offered',
									'rooster-lms'
								) }
							</legend>
							{ CALENDAR_VIEWS.map( ( key ) => (
								<CheckboxControl
									__nextHasNoMarginBottom
									key={ key }
									label={ viewLabels[ key ] }
									checked={ offered.includes( key ) }
									disabled={ 'list' === key }
									onChange={ ( checked ) => {
										const views = toggleView(
											offered,
											key,
											checked
										);
										setAttributes( {
											calendarViews: views,
											calendarView: defaultView(
												calendarView,
												views
											),
										} );
									} }
								/>
							) ) }
						</fieldset>
					) }
					{ 'calendar' === view && (
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Opens in', 'rooster-lms' ) }
							help={ __(
								'On phones the calendar opens in the list. Each visitor’s last choice is remembered in their browser.',
								'rooster-lms'
							) }
							value={ defaultView( calendarView, offered ) }
							options={ offered.map( ( key ) => ( {
								value: key,
								label: viewLabels[ key ],
							} ) ) }
							onChange={ set( 'calendarView' ) }
						/>
					) }
					<RangeControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Events per page', 'rooster-lms' ) }
						value={ count }
						min={ 1 }
						max={ 48 }
						onChange={ ( value ) =>
							setAttributes( { count: value || 9 } )
						}
					/>
					<RangeControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Months ahead', 'rooster-lms' ) }
						value={ months }
						min={ 1 }
						max={ 24 }
						onChange={ ( value ) =>
							setAttributes( { months: value || 3 } )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Cards', 'rooster-lms' ) }
						value={ group }
						options={ [
							{
								value: 'occurrence',
								label: __( 'One card per date', 'rooster-lms' ),
							},
							{
								value: 'series',
								label: __(
									'One card per series (next date and more dates)',
									'rooster-lms'
								),
							},
						] }
						onChange={ set( 'group' ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Course categories', 'rooster-lms' ) }
						help={ __(
							'Category term IDs, separated by commas (with their subcategories). Empty: every category.',
							'rooster-lms'
						) }
						value={ categories }
						onChange={ set( 'categories' ) }
						onBlur={ () =>
							setAttributes( {
								categories: normaliseIds( categories ),
							} )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Courses', 'rooster-lms' ) }
						help={ __(
							'Course post IDs, separated by commas. Empty: every course.',
							'rooster-lms'
						) }
						value={ courses }
						onChange={ set( 'courses' ) }
						onBlur={ () =>
							setAttributes( {
								courses: normaliseIds( courses ),
							} )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Delivery', 'rooster-lms' ) }
						value={ delivery }
						options={ [
							{ value: '', label: __( 'Any', 'rooster-lms' ) },
							{
								value: 'online',
								label: __( 'Online', 'rooster-lms' ),
							},
							{
								value: 'in_person',
								label: __( 'In person', 'rooster-lms' ),
							},
							{
								value: 'hybrid',
								label: __( 'Hybrid', 'rooster-lms' ),
							},
						] }
						onChange={ set( 'delivery' ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'City', 'rooster-lms' ) }
						value={ city }
						onChange={ set( 'city' ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						label={ __( 'Trainer (user ID)', 'rooster-lms' ) }
						value={ trainer || '' }
						onChange={ ( value ) =>
							setAttributes( {
								trainer: parseInt( value, 10 ) || 0,
							} )
						}
					/>
				</PanelBody>
				<PanelBody title={ __( 'Display', 'rooster-lms' ) }>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the filters', 'rooster-lms' ) }
						checked={ showFilters }
						onChange={ set( 'showFilters' ) }
					/>
					{ showFilters && (
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Apply each choice at once (no Show button)',
								'rooster-lms'
							) }
							checked={ !! applyOnChange }
							onChange={ set( 'applyOnChange' ) }
						/>
					) }
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the price', 'rooster-lms' ) }
						checked={ showPrice }
						onChange={ set( 'showPrice' ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the places left', 'rooster-lms' ) }
						checked={ showPlaces }
						onChange={ set( 'showPlaces' ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Call to action', 'rooster-lms' ) }
						value={ ctaStyle }
						options={ [
							{
								value: 'button',
								label: __( 'Button', 'rooster-lms' ),
							},
							{
								value: 'link',
								label: __( 'Link', 'rooster-lms' ),
							},
						] }
						onChange={ set( 'ctaStyle' ) }
					/>
					{ 'grid' === view && (
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'On phones', 'rooster-lms' ) }
							help={ __(
								'On phones and tablets: a row to swipe, the next card showing at the edge, or the cards one under another.',
								'rooster-lms'
							) }
							value={ phoneLayout }
							options={ [
								{
									value: 'swipe',
									label: __( 'A row to swipe', 'rooster-lms' ),
								},
								{
									value: 'stack',
									label: __( 'One per row', 'rooster-lms' ),
								},
							] }
							onChange={ set( 'phoneLayout' ) }
						/>
					) }
					{ 'calendar' !== view && (
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Show the links to more pages', 'rooster-lms' ) }
							help={ __(
								'Off for a short showcase that links to every date itself.',
								'rooster-lms'
							) }
							checked={ showPager }
							onChange={ set( 'showPager' ) }
						/>
					) }
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the heading', 'rooster-lms' ) }
						checked={ showHeading }
						onChange={ set( 'showHeading' ) }
					/>
					{ showHeading && (
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Heading', 'rooster-lms' ) }
							help={ __(
								'Empty: “Upcoming live lessons”.',
								'rooster-lms'
							) }
							value={ heading }
							onChange={ set( 'heading' ) }
						/>
					) }
					{ showHeading && (
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Heading level', 'rooster-lms' ) }
							value={ String( headingLevel ) }
							options={ [ 2, 3, 4 ].map( ( n ) => ( {
								value: String( n ),
								label: 'H' + n,
							} ) ) }
							onChange={ ( value ) =>
								setAttributes( {
									headingLevel: parseInt( value, 10 ) || 2,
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
					EmptyResponsePlaceholder={ Placeholder }
				/>
			</div>
		</>
	);
}
