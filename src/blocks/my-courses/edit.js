import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	PanelBody,
	RangeControl,
	SelectControl,
	ToggleControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

export default function Edit( { attributes, setAttributes } ) {
	const { perPage, showTabs, defaultTab } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<RangeControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Courses per page', 'rooster-lms' ) }
						value={ perPage }
						min={ 1 }
						max={ 100 }
						onChange={ ( value ) =>
							setAttributes( { perPage: value || 12 } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show tabs', 'rooster-lms' ) }
						checked={ showTabs }
						onChange={ ( value ) =>
							setAttributes( { showTabs: value } )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Default tab', 'rooster-lms' ) }
						value={ defaultTab }
						options={ [
							{ value: 'all', label: __( 'All', 'rooster-lms' ) },
							{
								value: 'in_progress',
								label: __( 'In progress', 'rooster-lms' ),
							},
							{
								value: 'completed',
								label: __( 'Completed', 'rooster-lms' ),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { defaultTab: value } )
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
