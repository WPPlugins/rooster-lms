import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, SelectControl, TextControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

export default function Edit( { attributes, setAttributes } ) {
	const { formId, variant } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						min={ 0 }
						label={ __( 'Registration form (ID)', 'rooster-lms' ) }
						help={ __(
							'0 = the default form. Forms are edited under Rooster LMS → Registration.',
							'rooster-lms'
						) }
						value={ String( formId || 0 ) }
						onChange={ ( value ) =>
							setAttributes( {
								formId: Math.max(
									0,
									parseInt( value, 10 ) || 0
								),
							} )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Variant', 'rooster-lms' ) }
						value={ variant }
						options={ [
							{
								value: '',
								label: __( 'Person', 'rooster-lms' ),
							},
							{
								value: 'organisation',
								label: __(
									'Organisation (Rooster LMS Pro)',
									'rooster-lms'
								),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { variant: value } )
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
