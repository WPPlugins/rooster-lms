import { __ } from '@wordpress/i18n';
import sectionEdit, { courseControl } from '../shared/section-edit';
import metadata from './block.json';

export default sectionEdit(
	metadata,
	[
		courseControl(),
		{
			key: 'showBadge',
			type: 'toggle',
			label: __( 'Show the badge', 'rooster-lms' ),
		},
		{
			key: 'showFeatured',
			type: 'toggle',
			label: __( 'Show “Featured”', 'rooster-lms' ),
		},
		{
			key: 'showLevel',
			type: 'toggle',
			label: __( 'Show the level', 'rooster-lms' ),
		},
		{
			key: 'showDurations',
			type: 'toggle',
			label: __( 'Show the durations', 'rooster-lms' ),
		},
		{
			key: 'showRating',
			type: 'toggle',
			label: __( 'Show the rating', 'rooster-lms' ),
		},
	],
	__(
		'The course facts (level, badge, durations, rating) show here on a course page.',
		'rooster-lms'
	)
);
