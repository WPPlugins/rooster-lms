import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	PanelBody,
	RangeControl,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';
import { MAX_COLUMNS, clampColumns, normaliseIds } from './helpers';

function Placeholder() {
	return (
		<p>
			{ __(
				'Active plans show here. Add plans under Rooster LMS → Plans.',
				'rooster-lms'
			) }
		</p>
	);
}

/**
 * The show / hide switches of a card's elements: attribute and label.
 */
const ELEMENT_TOGGLES = [
	[ 'showBadge', __( 'Badge', 'rooster-lms' ) ],
	[ 'showSubtitle', __( 'Short line', 'rooster-lms' ) ],
	[ 'showPrice', __( 'Price', 'rooster-lms' ) ],
	[ 'showPeriod', __( 'Billing period (“/ year”)', 'rooster-lms' ) ],
	[
		'showTaxNote',
		__( 'Tax note (the shop’s price suffix)', 'rooster-lms' ),
	],
	[ 'showSeats', __( 'Seats', 'rooster-lms' ) ],
	[ 'showFeatures', __( 'Features', 'rooster-lms' ) ],
	[ 'showCta', __( 'Button', 'rooster-lms' ) ],
	[ 'showFootnote', __( 'Footnote', 'rooster-lms' ) ],
];

/**
 * The switches of special offers.
 */
const OFFER_TOGGLES = [
	[
		'showComparePrice',
		__( 'Show the earlier price crossed out', 'rooster-lms' ),
	],
	[ 'showOfferEnds', __( 'Show “Offer ends on …”', 'rooster-lms' ) ],
	[
		'hideEndedOffers',
		__(
			'Hide the offer once it ends (badge, earlier price)',
			'rooster-lms'
		),
	],
];

function Toggles( { list, attributes, setAttributes } ) {
	return list.map( ( [ key, label ] ) => (
		<ToggleControl
			key={ key }
			__nextHasNoMarginBottom
			label={ label }
			checked={ false !== attributes[ key ] }
			onChange={ ( value ) => setAttributes( { [ key ]: value } ) }
		/>
	) );
}

export default function Edit( { attributes, setAttributes } ) {
	const {
		columns,
		columnsTablet,
		columnsPhone,
		kind,
		plans,
		heading,
		showHeading,
		headingLevel,
		footnote,
		equalHeights,
		highlightPlan,
		cardStyle,
		textAlign,
	} = attributes;
	const columnControl = ( key, label, value, fallback ) => (
		<RangeControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			value={ value }
			min={ 1 }
			max={ MAX_COLUMNS }
			onChange={ ( next ) =>
				setAttributes( { [ key ]: clampColumns( next, fallback ) } )
			}
		/>
	);
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Plans for', 'rooster-lms' ) }
						value={ kind }
						options={ [
							{
								value: 'all',
								label: __(
									'Organisations and individuals',
									'rooster-lms'
								),
							},
							{
								value: 'organisation',
								label: __( 'Organisations', 'rooster-lms' ),
							},
							{
								value: 'individual',
								label: __( 'Individuals', 'rooster-lms' ),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { kind: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Only these plans', 'rooster-lms' ) }
						help={ __(
							'Plan IDs separated by commas, in the order to show. Empty: every active plan.',
							'rooster-lms'
						) }
						value={ plans }
						onChange={ ( value ) =>
							setAttributes( { plans: value } )
						}
						onBlur={ () =>
							setAttributes( { plans: normaliseIds( plans ) } )
						}
					/>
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
								'Empty: “Subscription plans”.',
								'rooster-lms'
							) }
							value={ heading }
							onChange={ ( value ) =>
								setAttributes( { heading: value } )
							}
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
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Footnote', 'rooster-lms' ) }
						help={ __(
							'Shown under the cards, e.g. “AI agent usage is billed separately”.',
							'rooster-lms'
						) }
						value={ footnote }
						onChange={ ( value ) =>
							setAttributes( { footnote: value } )
						}
					/>
				</PanelBody>
				<PanelBody
					title={ __( 'Layout', 'rooster-lms' ) }
					initialOpen={ false }
				>
					{ columnControl(
						'columns',
						__( 'Columns on desktops', 'rooster-lms' ),
						columns,
						3
					) }
					{ columnControl(
						'columnsTablet',
						__( 'Columns on tablets', 'rooster-lms' ),
						columnsTablet,
						2
					) }
					{ columnControl(
						'columnsPhone',
						__( 'Columns on phones', 'rooster-lms' ),
						columnsPhone,
						1
					) }
					<p className="components-base-control__help">
						{ __(
							'A smaller screen never shows more columns than a larger one.',
							'rooster-lms'
						) }
					</p>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Card style', 'rooster-lms' ) }
						value={ cardStyle }
						options={ [
							{
								value: 'bordered',
								label: __( 'Bordered', 'rooster-lms' ),
							},
							{
								value: 'shadow',
								label: __( 'Shadow', 'rooster-lms' ),
							},
							{
								value: 'flat',
								label: __( 'Flat', 'rooster-lms' ),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { cardStyle: value } )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Text alignment', 'rooster-lms' ) }
						value={ textAlign }
						options={ [
							{
								value: 'start',
								label: __( 'Start', 'rooster-lms' ),
							},
							{
								value: 'center',
								label: __( 'Centre', 'rooster-lms' ),
							},
							{ value: 'end', label: __( 'End', 'rooster-lms' ) },
						] }
						onChange={ ( value ) =>
							setAttributes( { textAlign: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Equal card heights', 'rooster-lms' ) }
						checked={ false !== equalHeights }
						onChange={ ( value ) =>
							setAttributes( { equalHeights: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						min={ 0 }
						label={ __( 'Highlighted plan (ID)', 'rooster-lms' ) }
						help={ __(
							'This plan gets the featured style. 0: the plans with a badge.',
							'rooster-lms'
						) }
						value={ String( highlightPlan || 0 ) }
						onChange={ ( value ) =>
							setAttributes( {
								highlightPlan: Math.max(
									0,
									parseInt( value, 10 ) || 0
								),
							} )
						}
					/>
				</PanelBody>
				<PanelBody
					title={ __( 'Show on the cards', 'rooster-lms' ) }
					initialOpen={ false }
				>
					<Toggles
						list={ ELEMENT_TOGGLES }
						attributes={ attributes }
						setAttributes={ setAttributes }
					/>
				</PanelBody>
				<PanelBody
					title={ __( 'Special offers', 'rooster-lms' ) }
					initialOpen={ false }
				>
					<Toggles
						list={ OFFER_TOGGLES }
						attributes={ attributes }
						setAttributes={ setAttributes }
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
