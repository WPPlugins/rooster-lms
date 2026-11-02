/**
 * The editor of the manager portal's blocks: the organisation ID (honoured for site-wide users only; managers always
 * see their own organisation) and, for the portal, the first tab. The server renders the preview.
 */
import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, SelectControl, TextControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';

/**
 * The portal's tabs for the "first tab" control: every core tab of Blocks\OrgContext::TABS in the portal's order,
 * labelled as Render\OrgPortal::labels() labels them, then free's Offerings tab (rooster_lms_portal_tabs). A tab
 * switched off for the organisation (Settings → Manager portal → Portal tabs; the organisation's Settings) falls back
 * to the first offered tab on the page.
 *
 * @return {Array<{label: string, value: string}>} Options.
 */
function tabOptions() {
	return [
		{ label: __( 'Dashboard', 'rooster-lms' ), value: '' },
		{ label: __( 'Branding', 'rooster-lms' ), value: 'branding' },
		// HC-PLAN 6: the structure tab's slug; pages saved with 'locations' open the same tab (OrgContext::TAB_ALIASES).
		{ label: __( 'Structure', 'rooster-lms' ), value: 'structure' },
		{ label: __( 'Job roles', 'rooster-lms' ), value: 'job-roles' },
		{
			label: __( 'Registration fields', 'rooster-lms' ),
			value: 'registration-fields',
		},
		{ label: __( 'Members', 'rooster-lms' ), value: 'members' },
		{ label: __( 'Assignments', 'rooster-lms' ), value: 'assignments' },
		{ label: __( 'Access matrix', 'rooster-lms' ), value: 'matrix' },
		{ label: __( 'Enroller', 'rooster-lms' ), value: 'enroller' },
		{ label: __( 'Progress', 'rooster-lms' ), value: 'progress' },
		{ label: __( 'Quizzes', 'rooster-lms' ), value: 'grading' },
		{ label: __( 'Assessments', 'rooster-lms' ), value: 'assessments' },
		{ label: __( 'Sessions', 'rooster-lms' ), value: 'sessions' },
		{ label: __( 'Offerings', 'rooster-lms' ), value: 'offerings' },
	];
}

/**
 * Builds the Edit component of an org block.
 *
 * @param {Object}  metadata block.json.
 * @param {boolean} withTab  Whether the block has the "first tab" attribute (the portal).
 * @return {Function} Edit component.
 */
export default function orgEdit( metadata, withTab = false ) {
	return function Edit( { attributes, setAttributes } ) {
		const { orgId } = attributes;
		return (
			<>
				<InspectorControls>
					<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
						{ withTab && (
							<SelectControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'First tab', 'rooster-lms' ) }
								value={ attributes.tab || '' }
								options={ tabOptions() }
								onChange={ ( value ) =>
									setAttributes( { tab: value } )
								}
							/>
						) }
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							type="number"
							min={ 0 }
							label={ __( 'Organisation ID', 'rooster-lms' ) }
							help={ __(
								'Used for site administrators only. Managers always see their own organisation.',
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
						{ withTab && (
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'Apparent root', 'rooster-lms' ) }
								help={ __(
									'Present an organisation or unit of the site’s branch as the top of this portal: org:ID or unit:ID. Empty: the site’s apparent root.',
									'rooster-lms'
								) }
								value={ attributes.apparentRoot || '' }
								onChange={ ( value ) =>
									// The server reads only org:ID / unit:ID.
									setAttributes( {
										apparentRoot: value.trim(),
									} )
								}
							/>
						) }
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
	};
}
