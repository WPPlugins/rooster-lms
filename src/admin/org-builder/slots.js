/**
 * SB-0 CONTRACT (frozen; design/SB-CONTRACT.md §9.3): the slots that wire track SB-P's modules into track SB-T's app,
 * so both build in parallel without editing each other's files.
 *
 * - SLOTS: the components app.js renders around the tree — Topbar (top), LevelsPane (left / a tab), Checklist (the
 *   onboarding checklist, under the top bar while open). Each receives {api: BuilderApi}.
 * - freePanels(): free's Details tabs (contract.js Panel); app.js passes them through contract.js panels() (the
 *   FILTERS.panels filter) and renders the tab list (SB-T) with the chosen panel's Component ({node, api}).
 * - DIALOGS: name → a loader of the dialog's module (a lazy chunk named org-builder-<file>); app.js's openDialog(
 *   name, props ) loads it, renders its default export with {api, props, onClose} and resolves with the result.
 */
import { __, _x } from '@wordpress/i18n';
import { PANEL_TABS } from './contract';
import Topbar from './topbar';
import Checklist from './checklist';
import LevelsPane from './levels-pane';
import AllowsPanel from './panels/allows';
import CoursesPanel from './panels/courses';
import TypePanel from './panels/type';
import lazyPanel from './panels/lazy';
import './panels.scss';

/**
 * The Details tabs' chunk (SB integration, plan §6 budget): details, org/template, people, seats and look load
 * together on first use (org-builder-panels); Courses and the type editor have their own chunks (SB-P).
 *
 * @return {Promise<Object>} The module of panels/all.js.
 */
export function preloadPanels() {
	return import(
		/* webpackChunkName: "org-builder-panels" */ './panels/all'
	);
}

/**
 * A lazily loaded Details tab of the shared chunk.
 *
 * @param {string} name Export of panels/all.js.
 * @return {Function} Component.
 */
function chunkPanel( name ) {
	return lazyPanel( () =>
		preloadPanels().then( ( module ) => ( { default: module[ name ] } ) )
	);
}

const DetailsPanel = chunkPanel( 'DetailsPanel' );
const OrgPanel = chunkPanel( 'OrgPanel' );
const PeoplePanel = chunkPanel( 'PeoplePanel' );
const SeatsPanel = chunkPanel( 'SeatsPanel' );
const LookPanel = chunkPanel( 'LookPanel' );

/**
 * The slot components (SB-P's).
 */
export const SLOTS = Object.freeze( { Topbar, Checklist, LevelsPane } );

/**
 * Whether a free tab belongs to a node kind (PANEL_TABS; a level node shows the type tab).
 *
 * @param {string} id   Tab id.
 * @param {string} kind Node kind.
 * @return {boolean} Whether.
 */
function tabOf( id, kind ) {
	const tabs = PANEL_TABS[ 'level' === kind ? 'type' : kind ] || [];
	return tabs.includes( id );
}

/**
 * Free's Details tabs (built when called, so the labels are translated). The capabilities hide People, Seats,
 * Courses and Look where the adapter lacks them (template mode); "template" is the organisation's Template tab, which
 * the Org panel's module renders too (SB-P decides the split: both ids map to OrgPanel).
 *
 * @return {Array<import('./contract').Panel>} Panels.
 */
export function freePanels() {
	const panel = ( id, label, Component, order, capability ) => ( {
		id,
		label,
		Component,
		order,
		capability,
		when: ( node ) => !! node && tabOf( id, node.kind ),
	} );
	return [
		panel( 'details', __( 'Details', 'rooster-lms' ), DetailsPanel, 10 ),
		panel( 'org', __( 'Details', 'rooster-lms' ), OrgPanel, 10 ),
		panel( 'type', __( 'Details', 'rooster-lms' ), TypePanel, 10 ),
		panel(
			'template',
			__( 'Template', 'rooster-lms' ),
			OrgPanel,
			15,
			'template'
		),
		panel( 'allows', __( 'Allows', 'rooster-lms' ), AllowsPanel, 20 ),
		panel(
			'people',
			__( 'People', 'rooster-lms' ),
			PeoplePanel,
			30,
			'people'
		),
		panel( 'seats', __( 'Seats', 'rooster-lms' ), SeatsPanel, 40, 'seats' ),
		panel(
			'courses',
			__( 'Courses', 'rooster-lms' ),
			CoursesPanel,
			50,
			'courses'
		),
		panel(
			'look',
			_x( 'Look', 'UI template', 'rooster-lms' ),
			LookPanel,
			60,
			'looks'
		),
	];
}

/**
 * The lazily loaded dialogs: name → () => Promise<module> (default export: the dialog component).
 */
export const DIALOGS = Object.freeze( {
	confirmImpact: () =>
		import(
			/* webpackChunkName: "org-builder-confirm-impact" */ './dialogs/confirm-impact'
		),
	moveTo: () =>
		import(
			/* webpackChunkName: "org-builder-move-to" */ './dialogs/move-to'
		),
	paste: () =>
		import( /* webpackChunkName: "org-builder-paste" */ './dialogs/paste' ),
	invite: () =>
		import(
			/* webpackChunkName: "org-builder-invite" */ './dialogs/invite'
		),
	templateGallery: () =>
		import(
			/* webpackChunkName: "org-builder-template-gallery" */ './dialogs/template-gallery'
		),
	mapping: () =>
		import(
			/* webpackChunkName: "org-builder-mapping" */ './dialogs/mapping'
		),
	// SB-FIX UX-13: one text field (add-ons' questions, e.g. Pro's "Save as template…").
	prompt: () =>
		import(
			/* webpackChunkName: "org-builder-prompt" */ './dialogs/prompt'
		),
} );
