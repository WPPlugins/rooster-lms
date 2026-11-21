import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, TextControl, ToggleControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import ItemSelect from '../shared/item-select';
import metadata from './block.json';

/**
 * What the block looks like where there is no post to follow (the Site Editor's templates).
 */
function Placeholder() {
	return (
		<nav
			className="rooster-lms rooster-lms-breadcrumbs is-placeholder"
			aria-label={ __( 'Breadcrumb', 'rooster-lms' ) }
		>
			<ol className="rooster-lms-breadcrumbs__list">
				<li className="rooster-lms-breadcrumbs__item">
					{ __( 'Home', 'rooster-lms' ) }
				</li>
				<li className="rooster-lms-breadcrumbs__item">
					{ __( 'Courses', 'rooster-lms' ) }
				</li>
				<li className="rooster-lms-breadcrumbs__item">
					{ __( 'Category', 'rooster-lms' ) }
				</li>
				<li className="rooster-lms-breadcrumbs__item is-current">
					{ __( 'Current course or lesson', 'rooster-lms' ) }
				</li>
			</ol>
		</nav>
	);
}

export default function Edit( { attributes, setAttributes, context } ) {
	const { showHome, showArchive, showCurrent, homeLabel, homeUrl } =
		attributes;
	const postId = context && context.postId ? context.postId : 0;
	// Owner 2 Nov 2026: the path to a named post or term, on any page.
	const named = attributes.postId > 0 || attributes.termId > 0;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<ItemSelect
						label={ __( 'Show the path to', 'rooster-lms' ) }
						help={ __(
							'Any course, lesson, post, product, page or category. Empty: the page the block is on.',
							'rooster-lms'
						) }
						postId={ attributes.postId }
						taxonomy={ attributes.taxonomy }
						termId={ attributes.termId }
						onChange={ setAttributes }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show home', 'rooster-lms' ) }
						checked={ showHome }
						onChange={ ( value ) =>
							setAttributes( { showHome: value } )
						}
					/>
					{ showHome && (
						<>
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'Home link text', 'rooster-lms' ) }
								help={ __(
									'Empty: “Home”. For example “Academy”.',
									'rooster-lms'
								) }
								value={ homeLabel }
								onChange={ ( value ) =>
									setAttributes( { homeLabel: value } )
								}
							/>
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								type="url"
								label={ __( 'Home link address', 'rooster-lms' ) }
								help={ __(
									'Empty: the site’s home page.',
									'rooster-lms'
								) }
								value={ homeUrl }
								onChange={ ( value ) =>
									setAttributes( { homeUrl: value } )
								}
							/>
						</>
					) }
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the courses page', 'rooster-lms' ) }
						checked={ showArchive }
						onChange={ ( value ) =>
							setAttributes( { showArchive: value } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show the current page', 'rooster-lms' ) }
						checked={ showCurrent }
						onChange={ ( value ) =>
							setAttributes( { showCurrent: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...useBlockProps() }>
				{ postId > 0 || named ? (
					<ServerSideRender
						block={ metadata.name }
						attributes={ attributes }
						urlQueryArgs={ { post_id: postId } }
						EmptyResponsePlaceholder={ Placeholder }
					/>
				) : (
					<Placeholder />
				) }
			</div>
		</>
	);
}
