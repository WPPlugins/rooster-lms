/**
 * W2 mad: the editor of the course page sections and the points blocks — an inspector built from a list of controls
 * (each with its translated label) and the server's preview.
 */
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
import PostSelect from './post-select';

/**
 * The heading controls every section shares: its text (empty: the section's own), whether it shows, its level.
 *
 * @return {Array<Object>} Controls.
 */
export function headingControls() {
	return [
		{
			key: 'showHeading',
			type: 'toggle',
			label: __( 'Show the heading', 'rooster-lms' ),
		},
		{
			key: 'heading',
			type: 'text',
			label: __( 'Heading', 'rooster-lms' ),
			help: __( 'Empty: the section’s own heading.', 'rooster-lms' ),
		},
		{
			key: 'headingLevel',
			type: 'select',
			label: __( 'Heading level', 'rooster-lms' ),
			options: [ 2, 3, 4, 5, 6 ].map( ( level ) => ( {
				value: level,
				label: sprintf(
					/* translators: %d: heading level, 2 to 6. */
					__( 'Heading %d', 'rooster-lms' ),
					level
				),
			} ) ),
		},
	];
}

/**
 * The "Course" picker (0: the page's course).
 *
 * @return {Object} Control.
 */
export function courseControl() {
	return {
		key: 'coursePost',
		type: 'course',
		label: __( 'Course', 'rooster-lms' ),
	};
}

/**
 * One control.
 *
 * @param {Object}   control       Control description {key, type, label, help, options, min, max}.
 * @param {Object}   attributes    Block attributes.
 * @param {Function} setAttributes Setter.
 * @return {Element} Control element.
 */
function renderControl( control, attributes, setAttributes ) {
	const value = attributes[ control.key ];
	const set = ( next ) => setAttributes( { [ control.key ]: next } );
	switch ( control.type ) {
		case 'course':
			return (
				<PostSelect
					key={ control.key }
					postType="rooster_course"
					label={ control.label }
					emptyLabel={ __( 'The current course', 'rooster-lms' ) }
					value={ value }
					onChange={ set }
				/>
			);
		case 'toggle':
			return (
				<ToggleControl
					__nextHasNoMarginBottom
					key={ control.key }
					label={ control.label }
					help={ control.help }
					checked={ !! value }
					onChange={ set }
				/>
			);
		case 'select':
			return (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					key={ control.key }
					label={ control.label }
					help={ control.help }
					value={ String( value ) }
					options={ control.options.map( ( option ) => ( {
						value: String( option.value ),
						label: option.label,
					} ) ) }
					onChange={ ( next ) =>
						set(
							typeof control.options[ 0 ].value === 'number'
								? parseInt( next, 10 ) || 0
								: next
						)
					}
				/>
			);
		case 'range':
			return (
				<RangeControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					key={ control.key }
					label={ control.label }
					help={ control.help }
					value={ value }
					min={ control.min }
					max={ control.max }
					onChange={ ( next ) => set( next || control.min ) }
				/>
			);
		case 'number':
			return (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					key={ control.key }
					type="number"
					min={ 0 }
					label={ control.label }
					help={ control.help }
					value={ String( value || 0 ) }
					onChange={ ( next ) => set( parseInt( next, 10 ) || 0 ) }
				/>
			);
		default:
			return (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					key={ control.key }
					label={ control.label }
					help={ control.help }
					value={ value || '' }
					onChange={ set }
				/>
			);
	}
}

/**
 * Whether a control applies with the current attributes (a `when` map: attribute => accepted values).
 *
 * @param {Object} control    Control.
 * @param {Object} attributes Attributes.
 * @return {boolean} Shown.
 */
export function applies( control, attributes ) {
	if ( ! control.when ) {
		return true;
	}
	return Object.keys( control.when ).every( ( key ) =>
		control.when[ key ].includes( attributes[ key ] )
	);
}

/**
 * An Edit component.
 *
 * @param {Object}        metadata    block.json.
 * @param {Array<Object>} controls    Controls.
 * @param {string}        placeholder Text of the preview when the block prints nothing here.
 * @return {Function} Edit.
 */
export default function sectionEdit( metadata, controls, placeholder ) {
	function Placeholder() {
		return <p className="rooster-lms-notice">{ placeholder }</p>;
	}
	return function Edit( { attributes, setAttributes } ) {
		return (
			<>
				<InspectorControls>
					<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
						{ controls
							.filter( ( control ) =>
								applies( control, attributes )
							)
							.map( ( control ) =>
								renderControl(
									control,
									attributes,
									setAttributes
								)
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
	};
}
