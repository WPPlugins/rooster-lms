/**
 * The person block's editor (PERSONS-PLAN §4.3; design/PERSONS-CONTRACT.md §7): which person (0 = the person of the
 * page: the person page's template), card or full profile, the profile's sections, the presentation. The server
 * renders the preview.
 */
import { __, _x } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';
import { previewAttributes } from '../shared/persons-helpers';
import { PersonPicker } from '../shared/person-select';
import {
	Choice,
	FieldsPanel,
	PhotoPanel,
	Range,
	Toggle,
} from '../shared/persons-panels';

export default function Edit( { attributes, setAttributes } ) {
	const props = { attributes, setAttributes };
	const profile = attributes.view === 'profile';
	return (
		<>
			<InspectorControls>
				<PanelBody title={ _x( 'Person', 'persons', 'rooster-lms' ) }>
					<PersonPicker
						label={ _x( 'Person', 'persons', 'rooster-lms' ) }
						value={ attributes.person }
						onChange={ ( person ) => setAttributes( { person } ) }
					/>
					<Choice
						{ ...props }
						name="view"
						label={ __( 'Display', 'rooster-lms' ) }
						options={ [
							[ 'card', __( 'Card', 'rooster-lms' ) ],
							[ 'profile', __( 'Full profile', 'rooster-lms' ) ],
						] }
					/>
					<Range
						{ ...props }
						name="headingLevel"
						label={ __(
							'Heading level of the name',
							'rooster-lms'
						) }
						help={ __(
							'1 on the person page itself (its template), else one below the page section’s heading.',
							'rooster-lms'
						) }
						min={ 1 }
						max={ 6 }
					/>
				</PanelBody>
				{ profile && (
					<PanelBody
						title={ __( 'Profile sections', 'rooster-lms' ) }
						initialOpen={ false }
					>
						<Toggle
							{ ...props }
							name="showMemberships"
							label={ __( 'Member of', 'rooster-lms' ) }
						/>
						<Toggle
							{ ...props }
							name="showFormer"
							label={ __(
								'Show former memberships',
								'rooster-lms'
							) }
						/>
						<Toggle
							{ ...props }
							name="showContributions"
							label={ __(
								'Teaches and contributes',
								'rooster-lms'
							) }
						/>
						<Toggle
							{ ...props }
							name="showCv"
							label={ __( 'Biography', 'rooster-lms' ) }
						/>
						<Toggle
							{ ...props }
							name="showFiles"
							label={ __( 'Files', 'rooster-lms' ) }
						/>
					</PanelBody>
				) }
				<PhotoPanel { ...props } single />
				<FieldsPanel { ...props } single />
				{ ! profile && (
					<PanelBody
						title={ __( 'Card', 'rooster-lms' ) }
						initialOpen={ false }
					>
						<Choice
							{ ...props }
							name="cardLayout"
							label={ __( 'Card layout', 'rooster-lms' ) }
							options={ [
								[
									'stacked',
									__( 'Photo above the text', 'rooster-lms' ),
								],
								[
									'side',
									__(
										'Photo beside the text',
										'rooster-lms'
									),
								],
							] }
						/>
						<Choice
							{ ...props }
							name="cardStyle"
							label={ __( 'Card style', 'rooster-lms' ) }
							options={ [
								[ 'flat', __( 'Flat', 'rooster-lms' ) ],
								[ 'bordered', __( 'Bordered', 'rooster-lms' ) ],
								[ 'shadow', __( 'Shadow', 'rooster-lms' ) ],
							] }
						/>
						<Choice
							{ ...props }
							name="textAlign"
							label={ __( 'Text alignment', 'rooster-lms' ) }
							options={ [
								[ 'center', __( 'Centre', 'rooster-lms' ) ],
								[ 'start', __( 'Start', 'rooster-lms' ) ],
							] }
						/>
					</PanelBody>
				) }
			</InspectorControls>
			<div { ...useBlockProps() }>
				<ServerSideRender
					block={ metadata.name }
					attributes={ previewAttributes( attributes ) }
				/>
			</div>
		</>
	);
}
