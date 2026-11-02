/**
 * The Committees block's editor (PERSONS-PLAN §4.2, PE-D19; design/PERSONS-CONTRACT.md §7): which committees (the
 * page's, their owners', chosen ones, all) of which types, their order and headings, then the members' cards with the
 * persons grid's presentation (PE-D20). The server renders the preview.
 */
import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, SelectControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';
import { previewAttributes } from '../shared/persons-helpers';
import CommitteeListControl from '../shared/group-select';
import {
	CategoryListControl,
	OrgListControl,
	PostListControl,
	UnitListControl,
	VocabListControl,
} from '../shared/persons-sources';
import {
	Choice,
	FieldsPanel,
	FiltersPanel,
	HeadingPanel,
	LayoutPanel,
	OrderPanel,
	PhotoPanel,
	Toggle,
} from '../shared/persons-panels';

const SOURCES = [
	[
		'context',
		__( 'This page', 'rooster-lms' ),
		__(
			'The committees shown on this page, else those of its course, category or organisation.',
			'rooster-lms'
		),
	],
	[
		'owners',
		__( 'Organisations, units, courses or categories', 'rooster-lms' ),
		__(
			'The committees they own (with committee types: of those types only).',
			'rooster-lms'
		),
	],
	[
		'committees',
		__( 'Committees I choose', 'rooster-lms' ),
		__( 'These committees, in this order.', 'rooster-lms' ),
	],
	[
		'all',
		__( 'All committees', 'rooster-lms' ),
		__(
			'Every active committee, or every committee of the types chosen.',
			'rooster-lms'
		),
	],
];

export default function Edit( { attributes, setAttributes } ) {
	const props = { attributes, setAttributes };
	const source = attributes.source || 'context';
	const set = ( key ) => ( value ) => setAttributes( { [ key ]: value } );
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Committees to show', 'rooster-lms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Show the committees of', 'rooster-lms' ) }
						value={ source }
						options={ SOURCES.map( ( [ value, label ] ) => ( {
							value,
							label,
						} ) ) }
						help={
							( SOURCES.find( ( s ) => s[ 0 ] === source ) ||
								SOURCES[ 0 ] )[ 2 ]
						}
						onChange={ set( 'source' ) }
					/>
					{ source === 'committees' && (
						<CommitteeListControl
							label={ __( 'Committees', 'rooster-lms' ) }
							value={ attributes.committees }
							onChange={ set( 'committees' ) }
						/>
					) }
					{ source === 'owners' && (
						<>
							<OrgListControl
								label={ __( 'Organisations', 'rooster-lms' ) }
								value={ attributes.orgs }
								onChange={ set( 'orgs' ) }
							/>
							<UnitListControl
								label={ __( 'Units', 'rooster-lms' ) }
								value={ attributes.units }
								orgs={ attributes.orgs }
								onChange={ set( 'units' ) }
							/>
							<PostListControl
								postType="rooster_course"
								label={ __( 'Courses', 'rooster-lms' ) }
								value={ attributes.courses }
								onChange={ set( 'courses' ) }
							/>
							<CategoryListControl
								label={ __( 'Categories', 'rooster-lms' ) }
								value={ attributes.categories }
								onChange={ set( 'categories' ) }
							/>
							<Toggle
								{ ...props }
								name="subtree"
								label={ __(
									'Include subcategories and lower units',
									'rooster-lms'
								) }
							/>
						</>
					) }
					<VocabListControl
						route="person-group-types"
						label={ __( 'Committee types', 'rooster-lms' ) }
						help={ __(
							'Only committees of these types (for example the Scientific Committee).',
							'rooster-lms'
						) }
						value={ attributes.committeeTypes }
						onChange={ set( 'committeeTypes' ) }
					/>
				</PanelBody>
				<PanelBody
					title={ __( 'Committees', 'rooster-lms' ) }
					initialOpen={ false }
				>
					<Choice
						{ ...props }
						name="committeeOrder"
						label={ __( 'Order of the committees', 'rooster-lms' ) }
						options={ [
							[ 'manual', __( 'As arranged', 'rooster-lms' ) ],
							[ 'name', __( 'Alphabetical', 'rooster-lms' ) ],
						] }
					/>
					<Toggle
						{ ...props }
						name="groupByOwner"
						label={ __( 'One section per owner', 'rooster-lms' ) }
					/>
					<Toggle
						{ ...props }
						name="showCommitteeHeading"
						label={ __(
							'Show the committee headings',
							'rooster-lms'
						) }
					/>
					<Toggle
						{ ...props }
						name="showDescription"
						label={ __( 'Show the descriptions', 'rooster-lms' ) }
					/>
					<Toggle
						{ ...props }
						name="hideEmpty"
						label={ __(
							'Hide committees without members',
							'rooster-lms'
						) }
					/>
					<Toggle
						{ ...props }
						name="navigation"
						label={ __(
							'Links to the committees on top (3 or more)',
							'rooster-lms'
						) }
					/>
				</PanelBody>
				<FiltersPanel { ...props } />
				<OrderPanel { ...props } />
				<LayoutPanel { ...props } />
				<PhotoPanel { ...props } />
				<FieldsPanel { ...props } />
				<HeadingPanel
					{ ...props }
					fallback={ __( 'Committees', 'rooster-lms' ) }
					levelLabel={ __(
						'Committee heading level',
						'rooster-lms'
					) }
					levelHelp={ __(
						"The block's heading, when shown, is one level above.",
						'rooster-lms'
					) }
				/>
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
