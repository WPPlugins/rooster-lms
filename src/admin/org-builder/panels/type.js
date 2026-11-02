/**
 * SB-P: the Details tab of a type node or a level node (the Levels pane's nodes; §2.1). The editor itself
 * (type-editor.js: names, icon, rules, units of this type, order, Remove type…) loads on first use as the chunk
 * org-builder-type (plan §6).
 */
import lazyPanel from './lazy';

export default lazyPanel( () =>
	import( /* webpackChunkName: "org-builder-type" */ './type-editor' )
);
