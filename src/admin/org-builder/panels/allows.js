/**
 * The Allows tab (slots.js freePanels(); SB-P's tab in allows-body.js). SB-FX: its body loads with the lazy
 * `org-builder-ui` chunk (parts.js; plan §6 budget) together with the Levels pane, which shares its rules editor.
 */
import lazyPanel from './lazy';
import { loadParts } from '../parts';

export default lazyPanel( () =>
	loadParts().then( ( parts ) => ( { default: parts.AllowsPanel } ) )
);
