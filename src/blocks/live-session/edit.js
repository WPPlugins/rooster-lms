import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, SelectControl, TextControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import PostSelect from '../shared/post-select';
import metadata from './block.json';

function Placeholder() {
	return (
		<p>
			{ __(
				'The live session shows here for the learners who may join it.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const { sessionId, show, coursePost, experience } = attributes;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Show', 'rooster-lms' ) }
						value={ show }
						options={ [
							{
								value: 'session',
								label: __(
									'One session (or the page lesson’s)',
									'rooster-lms'
								),
							},
							{
								value: 'next',
								label: __(
									'The viewer’s next live session',
									'rooster-lms'
								),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { show: value } )
						}
					/>
					{ show === 'session' && (
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							type="number"
							min={ 0 }
							label={ __( 'Session ID', 'rooster-lms' ) }
							help={ __(
								'0: the sessions of the page’s lesson.',
								'rooster-lms'
							) }
							value={ String( sessionId || 0 ) }
							onChange={ ( value ) =>
								setAttributes( {
									sessionId: Math.max(
										0,
										parseInt( value, 10 ) || 0
									),
								} )
							}
						/>
					) }
					{ show === 'next' && (
						<PostSelect
							postType="rooster_course"
							label={ __( 'Course', 'rooster-lms' ) }
							emptyLabel={ __( 'Any course', 'rooster-lms' ) }
							value={ coursePost }
							onChange={ ( value ) =>
								setAttributes( { coursePost: value } )
							}
						/>
					) }
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'eRoom meetings', 'rooster-lms' ) }
						value={ experience }
						options={ [
							{
								value: 'auto',
								label: __(
									'eRoom’s join screen when open',
									'rooster-lms'
								),
							},
							{
								value: 'eroom',
								label: __(
									'Always eRoom’s join screen when open',
									'rooster-lms'
								),
							},
							{
								value: 'rooster',
								label: __( 'The Rooster card', 'rooster-lms' ),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { experience: value } )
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
