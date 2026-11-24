/**
 * The persons blocks' shared inspector panels (PERSONS-PLAN §4.1, PE-D20; design/PERSONS-CONTRACT.md §7): filters,
 * order, layout, photo, fields and heading — the same attributes, names and defaults as block.json, so the block, the
 * shortcode (snake case) and the Elementor widget offer the same choices.
 */
import { __ } from '@wordpress/i18n';
import {
	BaseControl,
	ColorPalette,
	PanelBody,
	RangeControl,
	SelectControl,
	TextareaControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useSettings } from '@wordpress/block-editor';
import { useInstanceId } from '@wordpress/compose';
import { VocabListControl } from './persons-sources';
import { colorShown, colorValue } from './persons-helpers';

/**
 * Whether the theme holds the design authority (RX3; UI\Theme::editor_flag()): the blocks' own design attributes
 * (photo corners, border, shadow, role colour) are not printed then.
 *
 * @return {boolean} True under the theme's authority.
 */
export function themeDesigns() {
	return !! ( window.roosterLmsDesign && window.roosterLmsDesign.themed );
}

/**
 * The note in place of the design controls under the theme's authority.
 */
export function ManagedByTheme() {
	return (
		<p className="components-base-control__help">
			{ __(
				'Managed by the theme (Appearance → Rooster Zero → Design).',
				'rooster-lms'
			) }
		</p>
	);
}

/**
 * A switch bound to a boolean attribute.
 *
 * @param {Object}   props
 * @param {string}   props.name          Attribute.
 * @param {string}   props.label         Label.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @param {string}   [props.help]        Help.
 */
export function Toggle( { name, label, attributes, setAttributes, help } ) {
	return (
		<ToggleControl
			__nextHasNoMarginBottom
			label={ label }
			help={ help }
			checked={ !! attributes[ name ] }
			onChange={ ( value ) => setAttributes( { [ name ]: value } ) }
		/>
	);
}

/**
 * A select bound to an attribute (numbers kept as numbers).
 *
 * @param {Object}   props
 * @param {string}   props.name          Attribute.
 * @param {string}   props.label         Label.
 * @param {Array}    props.options       [value, label] pairs.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @param {string}   [props.help]        Help.
 */
export function Choice( {
	name,
	label,
	options,
	attributes,
	setAttributes,
	help,
} ) {
	const numeric = typeof options[ 0 ][ 0 ] === 'number';
	return (
		<SelectControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			help={ help }
			value={ String( attributes[ name ] ) }
			options={ options.map( ( [ value, text ] ) => ( {
				value: String( value ),
				label: text,
			} ) ) }
			onChange={ ( value ) =>
				setAttributes( {
					[ name ]: numeric ? parseInt( value, 10 ) : value,
				} )
			}
		/>
	);
}

/**
 * A range bound to a number attribute.
 *
 * @param {Object}   props
 * @param {string}   props.name          Attribute.
 * @param {string}   props.label         Label.
 * @param {number}   props.min           Minimum.
 * @param {number}   props.max           Maximum.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @param {string}   [props.help]        Help.
 */
export function Range( {
	name,
	label,
	min,
	max,
	attributes,
	setAttributes,
	help,
} ) {
	return (
		<RangeControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			help={ help }
			value={ attributes[ name ] }
			min={ min }
			max={ max }
			onChange={ ( value ) =>
				setAttributes( {
					[ name ]: Math.max(
						min,
						Math.min( max, Number( value ) || min )
					),
				} )
			}
		/>
	);
}

/**
 * A text bound to a string attribute.
 *
 * @param {Object}   props
 * @param {string}   props.name          Attribute.
 * @param {string}   props.label         Label.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @param {string}   [props.help]        Help.
 */
export function Text( { name, label, attributes, setAttributes, help } ) {
	return (
		<TextControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			help={ help }
			value={ attributes[ name ] || '' }
			onChange={ ( value ) => setAttributes( { [ name ]: value } ) }
		/>
	);
}

/**
 * A colour picker bound to a colour attribute (PE review PRESENTATION-10): the theme's palette and a custom colour;
 * a palette colour is stored as its slug (it follows the theme), a custom one as #hex, none as ''.
 *
 * @param {Object}   props
 * @param {string}   props.name          Attribute.
 * @param {string}   props.label         Label.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @param {string}   [props.help]        Help.
 */
export function ColorChoice( {
	name,
	label,
	attributes,
	setAttributes,
	help,
} ) {
	const [ palette ] = useSettings( 'color.palette' );
	const colors = Array.isArray( palette ) ? palette : [];
	const id = useInstanceId( ColorChoice, 'rooster-lms-color' );
	return (
		<BaseControl
			__nextHasNoMarginBottom
			id={ id }
			label={ label }
			help={ help }
		>
			<ColorPalette
				colors={ colors }
				value={ colorShown( attributes[ name ], colors ) }
				onChange={ ( color ) =>
					setAttributes( { [ name ]: colorValue( color, colors ) } )
				}
				disableAlpha
				clearable
			/>
		</BaseControl>
	);
}

/**
 * Roles and specialities filters.
 *
 * @param {Object} props Attributes and setter.
 */
export function FiltersPanel( props ) {
	const { attributes, setAttributes } = props;
	return (
		<PanelBody
			title={ __( 'Filters', 'rooster-lms' ) }
			initialOpen={ false }
		>
			<VocabListControl
				route="person-roles"
				label={ __( 'Only these person roles', 'rooster-lms' ) }
				help={ __(
					'Empty: every role, and persons without one.',
					'rooster-lms'
				) }
				value={ attributes.roles }
				onChange={ ( roles ) => setAttributes( { roles } ) }
			/>
			<VocabListControl
				route="person-tags"
				label={ __( 'Only these specialities', 'rooster-lms' ) }
				value={ attributes.specialities }
				onChange={ ( specialities ) =>
					setAttributes( { specialities } )
				}
			/>
		</PanelBody>
	);
}

/**
 * Order of the persons and former members.
 *
 * @param {Object} props Attributes and setter.
 */
export function OrderPanel( props ) {
	return (
		<PanelBody
			title={ __( 'Order of the persons', 'rooster-lms' ) }
			initialOpen={ false }
		>
			<Choice
				{ ...props }
				name="orderBy"
				label={ __( 'Order of the persons', 'rooster-lms' ) }
				options={ [
					[ 'manual', __( 'As arranged', 'rooster-lms' ) ],
					[
						'name',
						__( 'Alphabetical (family name)', 'rooster-lms' ),
					],
					[
						'role',
						__( 'By role, then as arranged', 'rooster-lms' ),
					],
				] }
			/>
			<Choice
				{ ...props }
				name="showFormer"
				label={ __( 'Former members', 'rooster-lms' ) }
				options={ [
					[ 'no', __( 'Hidden', 'rooster-lms' ) ],
					[ 'section', __( 'In their own section', 'rooster-lms' ) ],
					[
						'mixed',
						__( 'With the current members', 'rooster-lms' ),
					],
				] }
			/>
			<Toggle
				{ ...props }
				name="showCount"
				label={ __( 'Show the number of persons', 'rooster-lms' ) }
			/>
		</PanelBody>
	);
}

/**
 * Columns per device, gaps, the card's layout and style.
 *
 * @param {Object} props Attributes and setter.
 */
export function LayoutPanel( props ) {
	const { attributes } = props;
	return (
		<PanelBody
			title={ __( 'Layout', 'rooster-lms' ) }
			initialOpen={ false }
		>
			<Choice
				{ ...props }
				name="layout"
				label={ __( 'Layout', 'rooster-lms' ) }
				options={ [
					[ 'grid', __( 'Grid', 'rooster-lms' ) ],
					[ 'list', __( 'List', 'rooster-lms' ) ],
					[ 'compact', __( 'Compact', 'rooster-lms' ) ],
					// The persons block's slider (owner 2026-10-19), its lead and its list of roles (L4, 23 Nov 2026).
					...( props.carousel
						? [
								[
									'carousel',
									__( 'Carousel (slides)', 'rooster-lms' ),
								],
								[
									'lead',
									__(
										'Lead (the first person large)',
										'rooster-lms'
									),
								],
								[
									'board',
									__( 'Roles without photos', 'rooster-lms' ),
								],
						  ]
						: [] ),
				] }
			/>
			<Range
				{ ...props }
				name="columns"
				label={ __( 'Columns (desktop)', 'rooster-lms' ) }
				min={ 1 }
				max={ 6 }
			/>
			<Range
				{ ...props }
				name="columnsTablet"
				label={ __( 'Columns (tablet)', 'rooster-lms' ) }
				min={ 1 }
				max={ 6 }
			/>
			<Range
				{ ...props }
				name="columnsPhone"
				label={ __( 'Columns (phone)', 'rooster-lms' ) }
				min={ 1 }
				max={ 3 }
			/>
			<Choice
				{ ...props }
				name="gap"
				label={ __( 'Space between cards', 'rooster-lms' ) }
				options={ [
					[ 's', __( 'Small', 'rooster-lms' ) ],
					[ 'm', __( 'Medium', 'rooster-lms' ) ],
					[ 'l', __( 'Large', 'rooster-lms' ) ],
				] }
			/>
			<Toggle
				{ ...props }
				name="centerLastRow"
				label={ __( 'Centre an odd last card', 'rooster-lms' ) }
			/>
			<Choice
				{ ...props }
				name="cardLayout"
				label={ __( 'Card layout', 'rooster-lms' ) }
				options={ [
					[ 'stacked', __( 'Photo above the text', 'rooster-lms' ) ],
					[ 'side', __( 'Photo beside the text', 'rooster-lms' ) ],
				] }
			/>
			{ attributes.cardLayout === 'side' && (
				<>
					<Choice
						{ ...props }
						name="stackBelow"
						label={ __( 'Photo above the text on', 'rooster-lms' ) }
						options={ [
							[ 0, __( 'Never', 'rooster-lms' ) ],
							[
								768,
								__( 'Phones (below 768 px)', 'rooster-lms' ),
							],
							[
								1024,
								__(
									'Tablets and phones (below 1024 px)',
									'rooster-lms'
								),
							],
						] }
					/>
					<Choice
						{ ...props }
						name="verticalAlign"
						label={ __( 'Text beside the photo', 'rooster-lms' ) }
						options={ [
							[ 'center', __( 'Centre', 'rooster-lms' ) ],
							[ 'top', __( 'At the top', 'rooster-lms' ) ],
						] }
					/>
				</>
			) }
			<Choice
				{ ...props }
				name="cardStyle"
				label={ __( 'Card style', 'rooster-lms' ) }
				options={ [
					[ 'flat', __( 'Flat', 'rooster-lms' ) ],
					[ 'bordered', __( 'Bordered', 'rooster-lms' ) ],
					[ 'shadow', __( 'Shadow', 'rooster-lms' ) ],
				] }
			/>
			<Choice
				{ ...props }
				name="textAlign"
				label={ __( 'Text alignment', 'rooster-lms' ) }
				options={ [
					[ 'center', __( 'Centre', 'rooster-lms' ) ],
					[ 'start', __( 'Start', 'rooster-lms' ) ],
				] }
			/>
			<Toggle
				{ ...props }
				name="equalHeights"
				label={ __( 'Equal card heights', 'rooster-lms' ) }
			/>
		</PanelBody>
	);
}

/**
 * The photo: shape, size, proportions, border, shadow, hover, placeholder, image size, link.
 *
 * @param {Object}  props          Attributes and setter.
 * @param {boolean} [props.single] The person block (its showPhoto switch).
 */
export function PhotoPanel( props ) {
	const { attributes, single } = props;
	return (
		<PanelBody title={ __( 'Photo', 'rooster-lms' ) } initialOpen={ false }>
			{ single && (
				<Toggle
					{ ...props }
					name="showPhoto"
					label={ __( 'Show the photo', 'rooster-lms' ) }
				/>
			) }
			<Choice
				{ ...props }
				name="photoShape"
				label={ __( 'Photo shape', 'rooster-lms' ) }
				options={ [
					[ 'circle', __( 'Circle', 'rooster-lms' ) ],
					[ 'rounded', __( 'Rounded', 'rooster-lms' ) ],
					[ 'square', __( 'Square', 'rooster-lms' ) ],
					[ 'none', __( 'No photo', 'rooster-lms' ) ],
				] }
			/>
			{ attributes.photoShape !== 'none' && (
				<>
					<Text
						{ ...props }
						name="photoSize"
						label={ __( 'Photo size', 'rooster-lms' ) }
						help={ __(
							's, m, l, or a width in pixels (48–320).',
							'rooster-lms'
						) }
					/>
					<Choice
						{ ...props }
						name="photoRatio"
						label={ __( 'Photo proportions', 'rooster-lms' ) }
						options={ [
							[ '1:1', __( 'Square (1:1)', 'rooster-lms' ) ],
							[ '4:5', __( 'Portrait (4:5)', 'rooster-lms' ) ],
							[ '3:4', __( 'Portrait (3:4)', 'rooster-lms' ) ],
							[ 'original', __( 'As uploaded', 'rooster-lms' ) ],
						] }
					/>
					{ themeDesigns() ? (
						<ManagedByTheme />
					) : (
						<>
							{ attributes.photoShape === 'rounded' && (
								<Range
									{ ...props }
									name="photoRadius"
									label={ __(
										'Rounded corners (px)',
										'rooster-lms'
									) }
									min={ 0 }
									max={ 64 }
								/>
							) }
							<Range
								{ ...props }
								name="photoBorderWidth"
								label={ __(
									'Photo border width (px)',
									'rooster-lms'
								) }
								min={ 0 }
								max={ 8 }
							/>
							{ attributes.photoBorderWidth > 0 && (
								<>
									<Choice
										{ ...props }
										name="photoBorderStyle"
										label={ __(
											'Photo border style',
											'rooster-lms'
										) }
										options={ [
											[
												'solid',
												__( 'Solid', 'rooster-lms' ),
											],
											[
												'dashed',
												__( 'Dashed', 'rooster-lms' ),
											],
											[
												'dotted',
												__( 'Dotted', 'rooster-lms' ),
											],
											[
												'double',
												__( 'Double', 'rooster-lms' ),
											],
										] }
									/>
									<ColorChoice
										{ ...props }
										name="photoBorderColor"
										label={ __(
											'Photo border colour',
											'rooster-lms'
										) }
										help={ __(
											'A colour of the theme or your own; none: the border colour of the theme.',
											'rooster-lms'
										) }
									/>
								</>
							) }
							<Choice
								{ ...props }
								name="photoShadow"
								label={ __( 'Photo shadow', 'rooster-lms' ) }
								options={ [
									[ 'none', __( 'None', 'rooster-lms' ) ],
									[ 'ring', __( 'Ring', 'rooster-lms' ) ],
									[
										'soft',
										__( 'Soft shadow', 'rooster-lms' ),
									],
								] }
							/>
						</>
					) }
					<Choice
						{ ...props }
						name="photoHover"
						label={ __( 'Photo on hover', 'rooster-lms' ) }
						help={ __(
							'Never moves for visitors who ask for reduced motion.',
							'rooster-lms'
						) }
						options={ [
							[ 'none', __( 'None', 'rooster-lms' ) ],
							[ 'lift', __( 'Lift', 'rooster-lms' ) ],
							[ 'zoom', __( 'Zoom', 'rooster-lms' ) ],
						] }
					/>
					<Choice
						{ ...props }
						name="placeholder"
						label={ __( 'Without a photo', 'rooster-lms' ) }
						options={ [
							[ 'initials', __( 'Initials', 'rooster-lms' ) ],
							[ 'silhouette', __( 'Silhouette', 'rooster-lms' ) ],
							[ 'none', __( 'Nothing', 'rooster-lms' ) ],
						] }
					/>
					<Text
						{ ...props }
						name="imageSize"
						label={ __( 'Image size', 'rooster-lms' ) }
						help={ __(
							'A registered image size (thumbnail, medium…); empty: chosen for the photo size.',
							'rooster-lms'
						) }
					/>
					<Toggle
						{ ...props }
						name="linkPhoto"
						label={ __(
							'Link the photo to the page',
							'rooster-lms'
						) }
						help={ __(
							'The name stays the one stop for keyboards and screen readers.',
							'rooster-lms'
						) }
					/>
				</>
			) }
		</PanelBody>
	);
}

/**
 * What each card shows.
 *
 * @param {Object}  props          Attributes and setter.
 * @param {boolean} [props.single] The person block (no roles, organisation or committees on its card).
 */
export function FieldsPanel( props ) {
	const { single, courses } = props;
	return (
		<PanelBody
			title={ __( 'Fields', 'rooster-lms' ) }
			initialOpen={ false }
		>
			{ courses && (
				<Toggle
					{ ...props }
					name="showCourses"
					label={ __( 'Show how many courses each teaches', 'rooster-lms' ) }
					help={ __(
						'“5 courses”, linked to the person’s page, which lists them. Courses every visitor may see are counted.',
						'rooster-lms'
					) }
				/>
			) }
			<Toggle
				{ ...props }
				name="showHonorific"
				label={ __( 'Show the honorific', 'rooster-lms' ) }
			/>
			{ ! single && (
				<Toggle
					{ ...props }
					name="showRole"
					label={ __( 'Show the roles', 'rooster-lms' ) }
					help={ __(
						'A badge only where the membership has a role or a label.',
						'rooster-lms'
					) }
				/>
			) }
			<Toggle
				{ ...props }
				name="showHeadline"
				label={ __( 'Show the headline', 'rooster-lms' ) }
			/>
			<Toggle
				{ ...props }
				name="showSummary"
				label={ __( 'Show the summary', 'rooster-lms' ) }
			/>
			<Range
				{ ...props }
				name="summaryWords"
				label={ __( 'Summary length in words', 'rooster-lms' ) }
				help={ __( '0: the whole summary.', 'rooster-lms' ) }
				min={ 0 }
				max={ 200 }
			/>
			<Toggle
				{ ...props }
				name="showLinks"
				label={ __( 'Show the links', 'rooster-lms' ) }
			/>
			<Toggle
				{ ...props }
				name="showSpecialities"
				label={ __( 'Show the specialities', 'rooster-lms' ) }
			/>
			{ ! single && (
				<>
					<Toggle
						{ ...props }
						name="showOrganisation"
						label={ __( 'Show the organisation', 'rooster-lms' ) }
					/>
					<Toggle
						{ ...props }
						name="showCommittees"
						label={ __( 'Show the committees', 'rooster-lms' ) }
					/>
					{ props.carousel && props.attributes.showCommittees && (
						<>
							<Range
								{ ...props }
								name="committeesShown"
								label={ __(
									'Committees shown (0: all)',
									'rooster-lms'
								) }
								min={ 0 }
								max={ 10 }
							/>
							<Choice
								{ ...props }
								name="committeesPlace"
								label={ __(
									'Where the committees show',
									'rooster-lms'
								) }
								options={ [
									[
										'text',
										__( 'Under the name', 'rooster-lms' ),
									],
									[
										'photo',
										__( 'On the photo', 'rooster-lms' ),
									],
								] }
							/>
						</>
					) }
					{ props.carousel && (
						<Toggle
							{ ...props }
							name="detailsOnHover"
							label={ __(
								'Headline and summary in a pop-over on hover',
								'rooster-lms'
							) }
						/>
					) }
					{ ! themeDesigns() && (
						<ColorChoice
							{ ...props }
							name="roleColor"
							label={ __( 'Role colour', 'rooster-lms' ) }
							help={ __(
								'A colour of the theme or your own; check the contrast.',
								'rooster-lms'
							) }
						/>
					) }
				</>
			) }
			<Choice
				{ ...props }
				name="nameTag"
				label={ __( 'Name tag', 'rooster-lms' ) }
				options={ [
					[
						'auto',
						__(
							'Automatic (one below the heading)',
							'rooster-lms'
						),
					],
					[ 'h2', 'H2' ],
					[ 'h3', 'H3' ],
					[ 'h4', 'H4' ],
					[ 'h5', 'H5' ],
					[ 'h6', 'H6' ],
					[ 'p', __( 'Paragraph', 'rooster-lms' ) ],
					[ 'div', __( 'Plain', 'rooster-lms' ) ],
				] }
			/>
			<Toggle
				{ ...props }
				name="linkToPage"
				label={ __(
					'Link the name to the person page',
					'rooster-lms'
				) }
			/>
			<Text
				{ ...props }
				name="readMoreText"
				label={ __( '"Read more" text', 'rooster-lms' ) }
				help={ __( 'Empty: no "Read more" link.', 'rooster-lms' ) }
			/>
			{ ! single && (
				<Text
					{ ...props }
					name="emptyText"
					label={ __(
						'Text when there is nobody to show',
						'rooster-lms'
					) }
					help={ __(
						'Empty: the block shows nothing.',
						'rooster-lms'
					) }
				/>
			) }
		</PanelBody>
	);
}

/**
 * The block's own heading.
 *
 * @param {Object} props              Attributes and setter.
 * @param {string} props.fallback     The heading's default text.
 * @param {string} [props.levelLabel] The level's label (the Committees block: "Committee heading level").
 * @param {string} [props.levelHelp]  The level's help.
 */
export function HeadingPanel( props ) {
	const { attributes, fallback, levelLabel, levelHelp, intro } = props;
	return (
		<PanelBody
			title={ __( 'Heading', 'rooster-lms' ) }
			initialOpen={ false }
		>
			<Toggle
				{ ...props }
				name="showHeading"
				label={ __( 'Show the heading', 'rooster-lms' ) }
			/>
			{ attributes.showHeading && (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Heading', 'rooster-lms' ) }
					placeholder={ fallback }
					value={ attributes.heading || '' }
					onChange={ ( heading ) =>
						props.setAttributes( { heading } )
					}
				/>
			) }
			<Range
				{ ...props }
				name="headingLevel"
				label={ levelLabel || __( 'Heading level', 'rooster-lms' ) }
				help={ levelHelp }
				min={ 2 }
				max={ 6 }
			/>
			{ intro && (
				<TextareaControl
					__nextHasNoMarginBottom
					label={ __( 'Introduction', 'rooster-lms' ) }
					help={ __(
						'A few words beside the heading (under it on a phone). Empty: none.',
						'rooster-lms'
					) }
					value={ attributes.intro || '' }
					onChange={ ( value ) =>
						props.setAttributes( { intro: value } )
					}
				/>
			) }
		</PanelBody>
	);
}
