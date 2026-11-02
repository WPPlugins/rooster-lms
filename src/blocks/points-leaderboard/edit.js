import { __ } from '@wordpress/i18n';
import sectionEdit, { headingControls } from '../shared/section-edit';
import metadata from './block.json';

export default sectionEdit(
	metadata,
	[
		{
			key: 'limit',
			type: 'range',
			label: __( 'Learners', 'rooster-lms' ),
			min: 1,
			max: 50,
		},
		...headingControls(),
	],
	__( 'The leaderboard shows here.', 'rooster-lms' )
);
