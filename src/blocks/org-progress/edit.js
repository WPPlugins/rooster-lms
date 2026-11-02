import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, RangeControl, TextControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

export default function Edit( { attributes, setAttributes } ) {
	const { perPage, orgId } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<RangeControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Rows per page', 'rooster-lms' ) }
						value={ perPage }
						min={ 1 }
						max={ 100 }
						onChange={ ( value ) =>
							setAttributes( { perPage: value || 25 } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						min={ 0 }
						label={ __( 'Organisation ID', 'rooster-lms' ) }
						help={ __(
							'0 shows every organisation the viewer may report on.',
							'rooster-lms'
						) }
						value={ String( orgId || 0 ) }
						onChange={ ( value ) =>
							setAttributes( {
								orgId: Math.max(
									0,
									parseInt( value, 10 ) || 0
								),
							} )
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
