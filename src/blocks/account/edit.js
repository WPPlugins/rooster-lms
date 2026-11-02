import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, SelectControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

function Placeholder() {
	return (
		<p>
			{ __(
				'Each visitor sees their own account here; visitors who are not logged in see the login form.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'First section', 'rooster-lms' ) }
						value={ attributes.defaultSection }
						options={ [
							{
								value: 'dashboard',
								label: __( 'Dashboard', 'rooster-lms' ),
							},
							{
								value: 'courses',
								label: __( 'My courses', 'rooster-lms' ),
							},
							{
								value: 'certificates',
								label: __( 'My certificates', 'rooster-lms' ),
							},
							{
								value: 'settings',
								label: __( 'Settings', 'rooster-lms' ),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { defaultSection: value } )
						}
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
