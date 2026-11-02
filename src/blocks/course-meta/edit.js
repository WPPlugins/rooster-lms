import { __ } from '@wordpress/i18n';
import sectionEdit, { courseControl } from '../shared/section-edit';
import metadata from './block.json';

export default sectionEdit(
	metadata,
	[
		courseControl(),
		{
			key: 'showInstructor',
			type: 'toggle',
			label: __( 'Show the instructor', 'rooster-lms' ),
		},
		{
			key: 'showLearners',
			type: 'toggle',
			label: __( 'Show the learners enrolled', 'rooster-lms' ),
		},
		{
			key: 'showRating',
			type: 'toggle',
			label: __( 'Show the rating', 'rooster-lms' ),
		},
	],
	__(
		'The instructor, the learners and the rating show here on a course page.',
		'rooster-lms'
	)
);
