import { __ } from '@wordpress/i18n';
import sectionEdit, { headingControls } from '../shared/section-edit';
import metadata from './block.json';

export default sectionEdit(
	metadata,
	[
		{
			key: 'showHistory',
			type: 'toggle',
			label: __( 'Show the history', 'rooster-lms' ),
		},
		{
			key: 'perPage',
			type: 'range',
			label: __( 'Rows per page', 'rooster-lms' ),
			min: 1,
			max: 100,
		},
		...headingControls(),
	],
	__( 'The learner’s points show here.', 'rooster-lms' )
);
