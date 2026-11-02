/**
 * SB integration: the Details tabs that load together as one lazy chunk (org-builder-panels; plan §6 — the main chunk
 * keeps the tree, the menu, the top bar, the checklist and the Levels pane; a tab's body is needed only once a node
 * is selected, and the app preloads this chunk when the browser is idle after the first paint).
 */
export { default as DetailsPanel } from './details';
export { default as OrgPanel } from './org';
export { default as PeoplePanel } from './people';
export { default as SeatsPanel } from './seats';
export { default as LookPanel } from './look';
