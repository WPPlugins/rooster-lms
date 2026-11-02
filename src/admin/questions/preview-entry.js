/**
 * Owner 2026-10-20: the question preview on pages without the questions designer (the Quizzes list's question rows):
 * window.roosterLms.questionPreview.open( {unit, uuid, title} ) mounts the dialog (preview.js) until it closes.
 */
import { createRoot } from '@wordpress/element';
import { PreviewDialog } from './preview';
import './preview-entry.scss';

/**
 * Opens the preview of one question.
 *
 * @param {Object} options       Options.
 * @param {number} options.unit  Quiz unit.
 * @param {string} options.uuid  Question UUID.
 * @param {string} options.title The question's name.
 */
function open( { unit, uuid, title } ) {
	if ( ! unit || ! uuid ) {
		return;
	}
	const host = document.createElement( 'div' );
	host.className = 'rooster-lms rl-qd-preview-host';
	document.body.appendChild( host );
	const root = createRoot( host );
	const close = () => {
		root.unmount();
		host.remove();
	};
	root.render(
		<PreviewDialog
			unit={ unit }
			uuid={ uuid }
			title={ title }
			onClose={ close }
		/>
	);
}

window.roosterLms = window.roosterLms || {};
window.roosterLms.questionPreview = { open };
