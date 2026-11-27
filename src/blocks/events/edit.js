import { __ } from '@wordpress/i18n';
import {
	InspectorControls,
	MediaUpload,
	MediaUploadCheck,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	Button,
	CheckboxControl,
	PanelBody,
	RangeControl,
	SelectControl,
	TextareaControl,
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
		showImage,
		showKind,
		showLabels,
		showMoreDates,
		showBar,
		showCalendar,
		showCourse,
		cardStyle,
		ctaText,
		ctaStyle,
		phoneLayout,
		showPager,
		heading,
		intro,
		linkText,
		linkUrl,
		imageId,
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
						label={ __( 'Card style', 'rooster-lms' ) }
						value={ cardStyle || '' }
						options={ [
							{
								value: '',
								label: __( 'Card', 'rooster-lms' ),
							},
							{
								value: 'plain',
								label: __( 'Plain', 'rooster-lms' ),
							},
							{
								value: 'rows',
								label: __(
									'Rows: the date, the title, the price, the action',
									'rooster-lms'
								),
							},
							{
								// One event a fold, one open at a time (Katsushika's masterclasses).
								value: 'accordion',
								label: __( 'Accordion', 'rooster-lms' ),
							},
						] }
						onChange={ set( 'cardStyle' ) }
					/>
					{ /* The extras: unset, a card shows them and a row or a fold does not (Events::attributes()). */ }
					{ [
						[
							'showImage',
							showImage,
							__( 'Show the lesson’s picture', 'rooster-lms' ),
						],
						[
							'showKind',
							showKind,
							__( 'Show how it happens', 'rooster-lms' ),
						],
						[
							'showLabels',
							showLabels,
							__( 'Show the When and Where labels', 'rooster-lms' ),
						],
						[
							'showMoreDates',
							showMoreDates,
							__( 'Show the further dates', 'rooster-lms' ),
						],
						[
							'showBar',
							showBar,
							__( 'Show the places’ bar', 'rooster-lms' ),
						],
						[
							'showCalendar',
							showCalendar,
							__( 'Show the calendar links', 'rooster-lms' ),
						],
						[
							'showCourse',
							showCourse,
							__( 'Show the course’s name', 'rooster-lms' ),
						],
					].map( ( [ key, value, label ] ) => (
						<ToggleControl
							key={ key }
							__nextHasNoMarginBottom
							label={ label }
							checked={
								typeof value === 'boolean'
									? value
									: 'rows' !== cardStyle &&
									  'accordion' !== cardStyle
							}
							onChange={ set( key ) }
						/>
					) ) }
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'The booking button’s words', 'rooster-lms' ) }
						help={ __(
							'Empty: the block’s own («Book a place», «Enrol free»).',
							'rooster-lms'
						) }
						value={ ctaText || '' }
						onChange={ set( 'ctaText' ) }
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
				<PanelBody
					title={ __( 'Introduction, link and picture', 'rooster-lms' ) }
					initialOpen={ false }
				>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Introduction', 'rooster-lms' ) }
						help={ __(
							'A few words under the heading. Empty: none.',
							'rooster-lms'
						) }
						value={ intro }
						onChange={ set( 'intro' ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Link text', 'rooster-lms' ) }
						help={ __(
							'A link under the introduction, for example “All dates of the term”. Shown with an address.',
							'rooster-lms'
						) }
						value={ linkText }
						onChange={ set( 'linkText' ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="url"
						label={ __( 'Link address', 'rooster-lms' ) }
						value={ linkUrl }
						onChange={ set( 'linkUrl' ) }
					/>
					<MediaUploadCheck>
						<MediaUpload
							allowedTypes={ [ 'image' ] }
							value={ imageId }
							onSelect={ ( media ) =>
								setAttributes( { imageId: media?.id || 0 } )
							}
							render={ ( { open } ) => (
								<p>
									<Button
										variant="secondary"
										onClick={ open }
									>
										{ imageId
											? __(
													'Replace the picture',
													'rooster-lms'
											  )
											: __(
													'Choose a picture',
													'rooster-lms'
											  ) }
									</Button>{ ' ' }
									{ imageId > 0 && (
										<Button
											variant="link"
											isDestructive
											onClick={ () =>
												setAttributes( { imageId: 0 } )
											}
										>
											{ __(
												'Remove the picture',
												'rooster-lms'
											) }
										</Button>
									) }
								</p>
							) }
						/>
					</MediaUploadCheck>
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
