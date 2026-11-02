import { __ } from '@wordpress/i18n';
import sectionEdit, {
	courseControl,
	headingControls,
} from '../shared/section-edit';
import metadata from './block.json';

export default sectionEdit(
	metadata,
	[
		{
			key: 'source',
			type: 'select',
			label: __( 'Questions of', 'rooster-lms' ),
			options: [
				{ value: 'course', label: __( 'The course', 'rooster-lms' ) },
				{
					value: 'lesson',
					label: __( 'The page’s lesson', 'rooster-lms' ),
				},
				{ value: 'site', label: __( 'The site', 'rooster-lms' ) },
				{
					value: 'group',
					label: __( 'An FAQ group', 'rooster-lms' ),
				},
				{
					value: 'ids',
					label: __( 'Chosen questions', 'rooster-lms' ),
				},
			],
		},
		{ ...courseControl(), when: { source: [ 'course' ] } },
		{
			key: 'groupId',
			type: 'number',
			label: __( 'FAQ group ID', 'rooster-lms' ),
			help: __(
				'Rooster LMS → FAQ shows each group’s ID.',
				'rooster-lms'
			),
			when: { source: [ 'group' ] },
		},
		{
			key: 'faqIds',
			type: 'text',
			label: __( 'Question IDs, in order', 'rooster-lms' ),
			help: __( 'Separated by commas, e.g. 12, 7, 31.', 'rooster-lms' ),
			when: { source: [ 'ids' ] },
		},
		{
			key: 'layout',
			type: 'select',
			label: __( 'Layout', 'rooster-lms' ),
			options: [
				{
					value: 'accordion',
					label: __( 'Accordion', 'rooster-lms' ),
				},
				{ value: 'list', label: __( 'List', 'rooster-lms' ) },
				{
					value: 'sectioned',
					label: __( 'Sections by group', 'rooster-lms' ),
				},
			],
		},
		{
			key: 'openFirst',
			type: 'toggle',
			label: __( 'Open the first question', 'rooster-lms' ),
			when: { layout: [ 'accordion', 'sectioned' ] },
		},
		...headingControls(),
	],
	__(
		'The FAQ shows here: pick its source (this course, a group or chosen questions).',
		'rooster-lms'
	)
);
