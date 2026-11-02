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
			key: 'show',
			type: 'select',
			label: __( 'Show', 'rooster-lms' ),
			options: [
				{
					value: 'all',
					label: __( 'Summary and reviews', 'rooster-lms' ),
				},
				{
					value: 'summary',
					label: __( 'Summary only', 'rooster-lms' ),
				},
				{ value: 'list', label: __( 'Reviews only', 'rooster-lms' ) },
			],
		},
		{
			key: 'perPage',
			type: 'range',
			label: __( 'Reviews per page', 'rooster-lms' ),
			min: 1,
			max: 50,
		},
		{
			key: 'showEmpty',
			type: 'toggle',
			label: __( 'Say so when there is no review yet', 'rooster-lms' ),
		},
		...headingControls(),
	],
	__( 'The course’s reviews show here on a course page.', 'rooster-lms' )
);
