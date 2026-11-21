import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	PanelBody,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

function Placeholder() {
	return (
		<p>
			{ __(
				'The learning path shows here. A path is a one-off plan for individuals with two or more courses: add one under Rooster LMS → Plans.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const { plan, headingLevel, buttonLabel, showImage, showVerify } =
		attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Path', 'rooster-lms' ) }>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						min={ 0 }
						label={ __( 'Plan ID', 'rooster-lms' ) }
						help={ __(
							'0: the first one-off plan for individuals with two or more courses, in the plans’ order. The plan gives the path’s name, words, photograph (its featured image), courses, price and button.',
							'rooster-lms'
						) }
						value={ String( plan || 0 ) }
						onChange={ ( value ) =>
							setAttributes( {
								plan: Math.max( 0, parseInt( value, 10 ) || 0 ),
							} )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Button text', 'rooster-lms' ) }
						help={ __(
							'Empty: “Start the path” (or the plan’s own call to action when it does not sell).',
							'rooster-lms'
						) }
						value={ buttonLabel }
						onChange={ ( value ) =>
							setAttributes( { buttonLabel: value } )
						}
					/>
				</PanelBody>
				<PanelBody title={ __( 'Display', 'rooster-lms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Heading level', 'rooster-lms' ) }
						value={ String( headingLevel || 2 ) }
						options={ [ 2, 3, 4 ].map( ( n ) => ( {
							value: String( n ),
							label: `H${ n }`,
						} ) ) }
						onChange={ ( value ) =>
							setAttributes( { headingLevel: Number( value ) } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the photograph', 'rooster-lms' ) }
						checked={ showImage }
						onChange={ ( value ) =>
							setAttributes( { showImage: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Link the certificate check', 'rooster-lms' ) }
						help={ __(
							'“Verify a certificate” after the path’s notes, when the site has its verification page.',
							'rooster-lms'
						) }
						checked={ showVerify }
						onChange={ ( value ) =>
							setAttributes( { showVerify: value } )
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
