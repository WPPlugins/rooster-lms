/**
 * The persons block's editor (PERSONS-PLAN §4.1; design/PERSONS-CONTRACT.md §7): the source (the page, committees,
 * organisations / units / courses / lessons / categories, hand-picked persons, everyone) with committee types (PE-D19:
 * type × owner), the filters, the order and groups, and the presentation (PE-D20). The server renders the preview.
 */
import { __, _x } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, SelectControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';
import { previewAttributes } from '../shared/persons-helpers';
import CommitteeListControl from '../shared/group-select';
import PersonListControl from '../shared/person-select';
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
	Range,
	Toggle,
} from '../shared/persons-panels';

/**
 * The source choices and what each means.
 */
const SOURCES = [
	[
		'context',
		__( 'This page', 'rooster-lms' ),
		__(
			'The persons of the course, lesson or category of the page, or of the committees shown on this page.',
			'rooster-lms'
		),
	],
	[
		'committees',
		__( 'Committees', 'rooster-lms' ),
		__( 'The members of these committees, in this order.', 'rooster-lms' ),
	],
	[
		'targets',
		__(
			'Organisations, units, courses, lessons or categories',
			'rooster-lms'
		),
		__(
			'The persons linked to them directly; with committee types, the members of their committees of those types.',
			'rooster-lms'
		),
	],
	[
		'persons',
		__( 'Persons I choose', 'rooster-lms' ),
		__( 'These persons, in this order.', 'rooster-lms' ),
	],
	[
		'all',
		__( 'Everyone', 'rooster-lms' ),
		__(
			'Every published person; with committee types, every committee of those types.',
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
				<PanelBody title={ __( 'Persons to show', 'rooster-lms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Show the persons of', 'rooster-lms' ) }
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
					{ source === 'targets' && (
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
							<PostListControl
								postType="rooster_lesson"
								label={ __( 'Lessons', 'rooster-lms' ) }
								value={ attributes.lessons }
								onChange={ set( 'lessons' ) }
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
							<Toggle
								{ ...props }
								name="includeCommittees"
								label={ __(
									'Also the members of their committees',
									'rooster-lms'
								) }
							/>
						</>
					) }
					{ ( source === 'targets' || source === 'context' ) && (
						<Toggle
							{ ...props }
							name="withCategories"
							label={ __(
								'Also the persons of their categories',
								'rooster-lms'
							) }
							help={ __(
								'For a course or a lesson: the persons of its categories follow it.',
								'rooster-lms'
							) }
						/>
					) }
					{ source === 'persons' && (
						<PersonListControl
							label={ __( 'Persons', 'rooster-lms' ) }
							value={ attributes.persons }
							onChange={ set( 'persons' ) }
						/>
					) }
					{ source !== 'persons' && (
						<VocabListControl
							route="person-group-types"
							label={ __( 'Committee types', 'rooster-lms' ) }
							help={ __(
								'Only the members of committees of these types (for example the Scientific Committee of an organisation).',
								'rooster-lms'
							) }
							value={ attributes.committeeTypes }
							onChange={ set( 'committeeTypes' ) }
						/>
					) }
				</PanelBody>
				<FiltersPanel { ...props } />
				<OrderPanel { ...props } />
				<PanelBody
					title={ __( 'Groups and pages', 'rooster-lms' ) }
					initialOpen={ false }
				>
					<Choice
						{ ...props }
						name="groupBy"
						label={ __( 'Group by', 'rooster-lms' ) }
						options={ [
							[ 'none', __( 'None', 'rooster-lms' ) ],
							[
								'role',
								_x( 'Role', 'person role', 'rooster-lms' ),
							],
							[ 'committee', __( 'Committee', 'rooster-lms' ) ],
							[ 'type', __( 'Committee type', 'rooster-lms' ) ],
							[
								'owner',
								__( 'Organisation or owner', 'rooster-lms' ),
							],
						] }
					/>
					{ attributes.groupBy !== 'none' && (
						<Range
							{ ...props }
							name="groupHeadingLevel"
							label={ __( 'Group heading level', 'rooster-lms' ) }
							min={ 2 }
							max={ 6 }
						/>
					) }
					<Range
						{ ...props }
						name="perPage"
						label={ __( 'Persons per page', 'rooster-lms' ) }
						help={ __(
							'0: all of them on one page.',
							'rooster-lms'
						) }
						min={ 0 }
						max={ 500 }
					/>
				</PanelBody>
				<LayoutPanel { ...props } carousel />
				<PhotoPanel { ...props } />
				<FieldsPanel { ...props } carousel courses />
				<HeadingPanel
					{ ...props }
					fallback={ __( 'Persons', 'rooster-lms' ) }
					intro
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
