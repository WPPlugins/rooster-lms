import { __ } from '@wordpress/i18n';
import sectionEdit, { courseControl } from '../shared/section-edit';
import metadata from './block.json';

export default sectionEdit(
	metadata,
	[
		courseControl(),
		{
			key: 'showWishlist',
			type: 'toggle',
			label: __( 'Show the wishlist', 'rooster-lms' ),
		},
		{
			key: 'showShare',
			type: 'toggle',
			label: __( 'Show the share button', 'rooster-lms' ),
		},
	],
	__(
		'The wishlist and share links show here on a course page.',
		'rooster-lms'
	)
);
