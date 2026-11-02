import { __ } from '@wordpress/i18n';
import sectionEdit, {
	courseControl,
	headingControls,
} from '../shared/section-edit';
import metadata from './block.json';

export default sectionEdit(
	metadata,
	[
		courseControl(),
		{
			key: 'kind',
			type: 'select',
			label: __( 'List', 'rooster-lms' ),
			options: [
				{
					value: 'learn',
					label: __( 'What you’ll learn', 'rooster-lms' ),
				},
				{
					value: 'requirements',
					label: __( 'Requirements', 'rooster-lms' ),
				},
				{
					value: 'audience',
					label: __( 'Who this course is for', 'rooster-lms' ),
				},
				{
					value: 'includes',
					label: __( 'This course includes', 'rooster-lms' ),
				},
			],
		},
		{
			key: 'columns',
			type: 'range',
			label: __( 'Columns', 'rooster-lms' ),
			min: 1,
			max: 2,
		},
		...headingControls(),
	],
	__(
		'The course’s points of this kind show here on a course page.',
		'rooster-lms'
	)
);
