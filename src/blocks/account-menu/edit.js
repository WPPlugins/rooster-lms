import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, TextControl, ToggleControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

export default function Edit( { attributes, setAttributes } ) {
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the greeting text', 'rooster-lms' ) }
						checked={ attributes.showButtonText }
						onChange={ ( value ) =>
							setAttributes( { showButtonText: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Log in text', 'rooster-lms' ) }
						value={ attributes.loginLabel }
						onChange={ ( value ) =>
							setAttributes( { loginLabel: value } )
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
