import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	PanelBody,
	RangeControl,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import PostSelect from '../shared/post-select';
import TermSelect from '../shared/term-select';
import metadata from './block.json';

function Placeholder() {
	return (
		<p>
			{ __(
				'Each viewer sees the live sessions they may join here.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const {
		scope,
		coursePost,
		orgId,
		count,
		layout,
		mode,
		categoryTerm,
		editions,
	} = attributes;
	const series = mode === 'series';
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Show', 'rooster-lms' ) }
						value={ mode }
						options={ [
							{
								value: 'upcoming',
								label: __(
									'Upcoming live sessions',
									'rooster-lms'
								),
							},
							{
								value: 'series',
								label: __(
									'The next lesson of a series',
									'rooster-lms'
								),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { mode: value } )
						}
					/>
					{ series && (
						<>
							<PostSelect
								postType="rooster_course"
								label={ __( 'Series (course)', 'rooster-lms' ) }
								emptyLabel={ __(
									'The page’s course',
									'rooster-lms'
								) }
								value={ coursePost }
								onChange={ ( value ) =>
									setAttributes( { coursePost: value } )
								}
							/>
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Include its editions',
									'rooster-lms'
								) }
								checked={ editions }
								onChange={ ( value ) =>
									setAttributes( { editions: value } )
								}
							/>
							<TermSelect
								taxonomy="rooster_course_category"
								label={ __( 'Or a category', 'rooster-lms' ) }
								emptyLabel={ __( 'None', 'rooster-lms' ) }
								value={ categoryTerm }
								onChange={ ( value ) =>
									setAttributes( { categoryTerm: value } )
								}
							/>
						</>
					) }
					{ ! series && (
						<>
							<SelectControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'Sessions', 'rooster-lms' ) }
								value={ scope }
								options={ [
									{
										value: 'mine',
										label: __(
											'The viewer’s',
											'rooster-lms'
										),
									},
									{
										value: 'course',
										label: __(
											'A course’s',
											'rooster-lms'
										),
									},
									{
										value: 'org',
										label: __(
											'An organisation’s',
											'rooster-lms'
										),
									},
									{
										value: 'all',
										label: __(
											'All the viewer may see',
											'rooster-lms'
										),
									},
								] }
								onChange={ ( value ) =>
									setAttributes( { scope: value } )
								}
							/>
							{ scope === 'course' && (
								<PostSelect
									postType="rooster_course"
									label={ __( 'Course', 'rooster-lms' ) }
									emptyLabel={ __(
										'The page’s course',
										'rooster-lms'
									) }
									value={ coursePost }
									onChange={ ( value ) =>
										setAttributes( { coursePost: value } )
									}
								/>
							) }
							{ scope === 'org' && (
								<TextControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									type="number"
									min={ 0 }
									label={ __(
										'Organisation ID',
										'rooster-lms'
									) }
									help={ __(
										'0: the viewer’s organisation.',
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
							) }
							<RangeControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __(
									'Number of sessions',
									'rooster-lms'
								) }
								value={ count }
								min={ 1 }
								max={ 50 }
								onChange={ ( value ) =>
									setAttributes( { count: value || 5 } )
								}
							/>
							<SelectControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'Layout', 'rooster-lms' ) }
								value={ layout }
								options={ [
									{
										value: 'list',
										label: __( 'List', 'rooster-lms' ),
									},
									{
										value: 'grid',
										label: __( 'Grid', 'rooster-lms' ),
									},
								] }
								onChange={ ( value ) =>
									setAttributes( { layout: value } )
								}
							/>
						</>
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
}
