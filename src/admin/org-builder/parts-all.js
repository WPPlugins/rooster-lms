/**
 * SB-FX: the lazy chunk `org-builder-ui` (parts.js loadParts(); plan §6 budget) — the parts of the builder that are
 * not needed for its first paint of the tree: the right-click menu and free's items, the Levels pane, the
 * onboarding checklist's body, the Allows tab and the template-apply flow.
 */
export { Menu, MenuHost, freeMenu } from './menu';
export { default as LevelsPane } from './levels-pane-body';
export { default as Checklist } from './checklist-body';
export { default as AllowsPanel } from './panels/allows-body';
export { applyTemplate } from './panels/flows';
