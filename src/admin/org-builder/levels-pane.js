/**
 * The Levels pane slot (slots.js SLOTS.LevelsPane; SB-P's pane in levels-pane-body.js). SB-FX: the pane's body loads
 * with the lazy `org-builder-ui` chunk (parts.js; plan §6 budget), which the app starts loading when it mounts.
 */
import { __ } from '@wordpress/i18n';
import { lazyPart } from './parts';

export default lazyPart( 'LevelsPane', () => (
	<p className="rl-obp-meta" role="status">
		{ __( 'Loading…', 'rooster-lms' ) }
	</p>
) );
