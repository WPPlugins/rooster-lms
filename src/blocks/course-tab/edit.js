import { __, _x } from '@wordpress/i18n';
import {
	InnerBlocks,
	InspectorControls,
	useBlockProps,
} from '@wordpress/block-editor';
import { PanelBody, SelectControl, TextControl } from '@wordpress/components';

const KEYS = () => [
	{
		value: 'description',
		label: _x( 'Description', 'course page tab', 'rooster-lms' ),
	},
	{
		value: 'curriculum',
		label: _x( 'Curriculum', 'course page tab', 'rooster-lms' ),
	},
	{ value: 'faq', label: _x( 'FAQ', 'course page tab', 'rooster-lms' ) },
	{
		value: 'reviews',
		label: _x( 'Reviews', 'course page tab', 'rooster-lms' ),
	},
	{
		value: 'announcement',
		label: _x( 'Announcement', 'course page tab', 'rooster-lms' ),
	},
	{ value: 'other', label: _x( 'More', 'course page tab', 'rooster-lms' ) },
];

export default function Edit( { attributes, setAttributes } ) {
	const { key, label } = attributes;
	const name =
		label || ( KEYS().find( ( k ) => k.value === key ) || {} ).label || '';
	const blockProps = useBlockProps( { className: 'rooster-lms-course-tab' } );
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Tab', 'rooster-lms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Tab', 'rooster-lms' ) }
						value={ key }
						options={ KEYS() }
						onChange={ ( value ) =>
							setAttributes( { key: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __(
							"Name (empty: the tab's own)",
							'rooster-lms'
						) }
						value={ label }
						onChange={ ( value ) =>
							setAttributes( { label: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<p className="rooster-lms-course-tab__name">{ name }</p>
				<InnerBlocks />
			</div>
		</>
	);
}
