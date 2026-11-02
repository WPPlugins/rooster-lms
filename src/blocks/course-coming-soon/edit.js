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
					label: __(
						'Message, date, countdown, price and waitlist',
						'rooster-lms'
					),
				},
				{
					value: 'countdown',
					label: __( 'Countdown only', 'rooster-lms' ),
				},
				{
					value: 'message',
					label: __( 'Message only', 'rooster-lms' ),
				},
				{
					value: 'waitlist',
					label: __( 'Waitlist button only', 'rooster-lms' ),
				},
			],
		},
		{
			key: 'until',
			type: 'text',
			label: __( 'Count down to (site time)', 'rooster-lms' ),
			help: __(
				'YYYY-MM-DD HH:MM. Empty: the course’s launch.',
				'rooster-lms'
			),
		},
		...headingControls(),
	],
	__(
		'The coming-soon notice shows here while the course is coming soon.',
		'rooster-lms'
	)
);
