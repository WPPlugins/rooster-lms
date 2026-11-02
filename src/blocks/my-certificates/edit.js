import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

function Placeholder() {
	return (
		<p>
			{ __(
				'Each learner sees their own certificates here.',
				'rooster-lms'
			) }
		</p>
	);
}

export default function Edit( { attributes } ) {
	return (
		<div { ...useBlockProps() }>
			<ServerSideRender
				block={ metadata.name }
				attributes={ attributes }
				EmptyResponsePlaceholder={ Placeholder }
			/>
		</div>
	);
}
