/**
 * Editor registration (the server renders the block), and the quiz editor's "Online test" panel: the quiz-level switch
 * "Available as an online test" in the document settings of a quiz post.
 */
import { __ } from '@wordpress/i18n';
import { useSelect } from '@wordpress/data';
import { registerPlugin } from '@wordpress/plugins';
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import register from '../shared/register';
import metadata from './block.json';
import Edit, { OnlineTestToggle } from './edit';
import './style.scss';

register( metadata, Edit );

function OnlineTestPanel() {
	const post = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return editor && editor.getCurrentPostType
			? {
					id: editor.getCurrentPostId(),
					type: editor.getCurrentPostType(),
					saved: ! editor.isEditedPostNew(),
			  }
			: { id: 0, type: '', saved: false };
	}, [] );
	if ( post.type !== 'rooster_quiz' ) {
		return null;
	}
	return (
		<PluginDocumentSettingPanel
			name="rooster-lms-online-test"
			title={ __( 'Online test', 'rooster-lms' ) }
		>
			{ post.saved ? (
				<OnlineTestToggle postId={ post.id } />
			) : (
				<p>
					{ __(
						'Save the quiz first, then make it available as an online test.',
						'rooster-lms'
					) }
				</p>
			) }
		</PluginDocumentSettingPanel>
	);
}

if ( PluginDocumentSettingPanel ) {
	registerPlugin( 'rooster-lms-online-test', { render: OnlineTestPanel } );
}
