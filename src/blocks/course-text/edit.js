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
			label: __( 'Text', 'rooster-lms' ),
			options: [
				{
					value: 'about',
					label: __( 'About this course', 'rooster-lms' ),
				},
				{ value: 'notice', label: __( 'Notice', 'rooster-lms' ) },
				{
					value: 'certificate_info',
					label: __( 'Certificate', 'rooster-lms' ),
				},
				{
					value: 'access_devices',
					label: __( 'Access on devices', 'rooster-lms' ),
				},
			],
		},
		...headingControls(),
	],
	__(
		'The course’s text of this kind shows here on a course page.',
		'rooster-lms'
	)
);
