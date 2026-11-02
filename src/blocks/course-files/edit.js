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
			key: 'showLocked',
			type: 'toggle',
			label: __(
				'Count the files kept for enrolled learners',
				'rooster-lms'
			),
		},
		...headingControls(),
	],
	__( 'The course files show here on a course page.', 'rooster-lms' )
);
