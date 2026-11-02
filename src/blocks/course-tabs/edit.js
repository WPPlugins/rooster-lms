import { __ } from '@wordpress/i18n';
import { InnerBlocks, useBlockProps } from '@wordpress/block-editor';

const TEMPLATE = [
	[ 'rooster-lms/course-tab', { key: 'description' } ],
	[
		'rooster-lms/course-tab',
		{ key: 'curriculum' },
		[ [ 'rooster-lms/course-outline' ] ],
	],
	[
		'rooster-lms/course-tab',
		{ key: 'reviews' },
		[ [ 'rooster-lms/course-reviews', { showHeading: false } ] ],
	],
];

export default function Edit() {
	const blockProps = useBlockProps( {
		className: 'rooster-lms-course-tabs is-editing',
	} );
	return (
		<div { ...blockProps }>
			<p className="rooster-lms-course-tabs__hint">
				{ __(
					'Each tab shows its blocks on the course page; an empty tab is left out.',
					'rooster-lms'
				) }
			</p>
			<InnerBlocks
				allowedBlocks={ [ 'rooster-lms/course-tab' ] }
				template={ TEMPLATE }
			/>
		</div>
	);
}
