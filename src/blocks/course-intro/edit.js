import { __ } from '@wordpress/i18n';
import sectionEdit, { courseControl } from '../shared/section-edit';
import metadata from './block.json';

export default sectionEdit(
	metadata,
	[
		courseControl(),
		{
			key: 'fallbackImage',
			type: 'toggle',
			label: __(
				'Show the featured image when there is no video',
				'rooster-lms'
			),
		},
		{
			key: 'imageSize',
			type: 'select',
			label: __( 'Image size', 'rooster-lms' ),
			options: [
				{ value: 'large', label: __( 'Large', 'rooster-lms' ) },
				{
					value: 'medium_large',
					label: __( 'Medium', 'rooster-lms' ),
				},
				{ value: 'full', label: __( 'Full size', 'rooster-lms' ) },
			],
		},
	],
	__(
		'The course’s intro video (or its image) shows here on a course page.',
		'rooster-lms'
	)
);
