/**
 * SB-P: the onboarding checklist (§2.2: a checklist, not a wizard) — eight steps, each opening the right place, nothing
 * blocking. Done-states are computed from the model (never stored); only "hidden" is stored (SB-D17: the builder
 * prefs, `/admin/ui-prefs` key `builder`, best effort; this browser remembers it too) and the optional steps' "Skip"
 * (this browser, per organisation). Opens by itself for a new organisation (steps 1–4 not done and not hidden); the
 * top bar's chip ("4 of 8") toggles it. Rendered through slots.js SLOTS.Checklist with {api}.
 *
 * SB-FX (plan §6 budget): this module keeps the done-states and the open state the top bar reads; the checklist's
 * body (checklist-body.js) loads with the lazy `org-builder-ui` chunk (parts.js), and only while it is shown.
 */
import { useSyncExternalStore } from '@wordpress/element';
import { __, _x } from '@wordpress/i18n';
import { lazyPart } from './parts';
import { managerTitle, managersAndRoles } from './titles';
import {
	modelOf,
	orgIdOf,
	realUnits,
	rootOf,
	unitsOf,
	useApi,
} from './panels/common';

/* ---- The open / closed state shared with the top bar's chip. ---- */

const store = { open: null, listeners: new Set() };

/**
 * Sets whether the checklist is open (null = automatic).
 *
 * @param {boolean|null} open Open.
 */
export function setChecklistOpen( open ) {
	store.open = open;
	store.listeners.forEach( ( fn ) => fn() );
}

/**
 * The checklist's open state (null = automatic).
 *
 * @return {boolean|null} Open.
 */
export function useChecklistOpen() {
	return useSyncExternalStore(
		( fn ) => {
			store.listeners.add( fn );
			return () => store.listeners.delete( fn );
		},
		() => store.open,
		() => store.open
	);
}

/* ---- Storage of "hidden" and "skipped" in this browser. ---- */

/**
 * Reads a JSON list from localStorage.
 *
 * @param {string} key Key.
 * @return {Array} List.
 */
export function readList( key ) {
	try {
		const value = JSON.parse( window.localStorage.getItem( key ) || '[]' );
		return Array.isArray( value ) ? value : [];
	} catch ( e ) {
		return [];
	}
}

/**
 * Writes a JSON list to localStorage (bounded).
 *
 * @param {string} key  Key.
 * @param {Array}  list List.
 */
export function writeList( key, list ) {
	try {
		window.localStorage.setItem( key, JSON.stringify( list.slice( -20 ) ) );
	} catch ( e ) {
		// Private mode or full storage: the state stays for this page only.
	}
}

/**
 * The viewer's user ID when the page tells it (boot.userId, else wp-admin's userSettings).
 *
 * @param {Object} api BuilderApi.
 * @return {number} ID (0 unknown).
 */
export function viewerId( api ) {
	const boot = ( api && api.boot ) || {};
	if ( Number( boot.userId ) > 0 ) {
		return Number( boot.userId );
	}
	const settings = 'undefined' !== typeof window ? window.userSettings : null;
	return settings && Number( settings.uid ) > 0 ? Number( settings.uid ) : 0;
}

/**
 * The checklist's steps with their done-states, from the model (§2.2).
 *
 * @param {Object}        model   Model.
 * @param {number}        viewer  The viewer's user ID (0 unknown).
 * @param {Array<string>} skipped Optional steps skipped in this browser.
 * @return {Array<{id: string, label: string, help: string, done: boolean, optional: boolean, skipped: boolean}>} Steps.
 */
export function checklistItems( model, viewer = 0, skipped = [] ) {
	const org = ( model && model.org ) || {};
	const units = realUnits( model );
	const root = rootOf( model );
	const types = 'types' === ( model && model.structure );
	// SB-FIX UX-2: under an apparent root unit a template would change the whole organisation above it: no step.
	const ar = !! ( model && model.apparentRoot && model.apparentRoot.unit_id );
	const levels = ( ( model && model.levels ) || [] ).filter(
		( l ) => Number( l.depth ) > 0
	);
	const assignments = units.some( ( u ) => ( u.managers || [] ).length > 0 );
	const otherManagers = ( org.managers || [] ).filter(
		( m ) => ! viewer || Number( m.user_id ) !== viewer
	);
	const managerIds = new Set();
	( org.managers || [] ).forEach( ( m ) =>
		managerIds.add( Number( m.user_id ) )
	);
	units.forEach( ( u ) =>
		( u.managers || [] ).forEach( ( m ) =>
			managerIds.add( Number( m.user_id ) )
		)
	);
	const members = root ? Number( root.members_subtree ) || 0 : 0;
	const courses =
		Number( org.courses ) ||
		Number( ( model && model.counts && model.counts.courses ) || 0 );
	const step = ( id, label, help, done, optional = false ) => ( {
		id,
		label,
		help,
		done: !! done || ( optional && skipped.includes( id ) ),
		optional,
		skipped: optional && ! done && skipped.includes( id ),
	} );
	return [
		step(
			'template',
			__( 'Choose a template', 'rooster-lms' ),
			// SB-FIX UX-17: the way without a template too (step 1 is done once the levels are shaped, UX-7).
			__(
				'Start from a ready structure: its kinds of unit and sample units. Or shape your own levels in the Levels pane.',
				'rooster-lms'
			),
			// SB-FIX UX-7: the portal's rule (OrgDashboard): a template, unit types, or levels shaped by the organisation.
			!! org.template || types || ar || false === org.default_levels
		),
		step(
			'levels',
			__( 'Shape the levels', 'rooster-lms' ),
			__(
				'The kinds of unit, what each allows and what it may contain.',
				'rooster-lms'
			),
			types
				? ( ( model && model.types ) || [] ).length > 0
				: levels.length > 0
		),
		step(
			'units',
			__( 'Build the units', 'rooster-lms' ),
			__(
				'Add units one by one, paste a list, or drag a type onto a unit.',
				'rooster-lms'
			),
			units.length > 0
		),
		step(
			'managers',
			// SB-SL (§1c): the organisation's own managers named by its title.
			managersAndRoles( managerTitle( model, null ) ),
			__(
				'Who manages each unit and the units below it.',
				'rooster-lms'
			),
			assignments || otherManagers.length > 0
		),
		step(
			'seats',
			__( 'Seats', 'rooster-lms' ),
			__( 'Limit how many learners a unit may have.', 'rooster-lms' ),
			units.some(
				( u ) => null !== u.seat_limit && undefined !== u.seat_limit
			),
			true
		),
		step(
			'courses',
			__( 'Courses', 'rooster-lms' ),
			__( 'Offerings and course intakes at the units.', 'rooster-lms' ),
			courses > 0,
			true
		),
		step(
			'invite',
			__( 'Invite people', 'rooster-lms' ),
			__( 'Create the accounts of the people of a unit.', 'rooster-lms' ),
			members > managerIds.size
		),
		step(
			'look',
			_x( 'Look', 'UI template', 'rooster-lms' ),
			__(
				'What your people see, for the organisation and per unit.',
				'rooster-lms'
			),
			!! org.ui_template ||
				unitsOf( model ).some( ( u ) => !! u.ui_template ),
			true
		),
	];
}

/**
 * SB-FIX UX-7: whether the viewer gets the checklist at all — the organisation-wide editors (who may apply a template or
 * shape the kinds of unit); unit managers cannot do its steps 1, 2 or 8.
 *
 * @param {Object} model Model.
 * @return {boolean} Whether.
 */
export function checklistViewer( model ) {
	const can = ( model && model.org && model.org.can ) || {};
	return !! ( can.template || can.types );
}

/**
 * Whether the checklist opens by itself: steps 1–4 are not all done.
 *
 * @param {Array<Object>} items checklistItems().
 * @return {boolean} Whether.
 */
export function isNew( items ) {
	return items.slice( 0, 4 ).some( ( i ) => ! i.done );
}

/**
 * Whether the viewer hid the checklist of this organisation (the builder prefs, or this browser).
 *
 * @param {Object} model Model.
 * @param {number} orgId Organisation.
 * @return {boolean} Whether.
 */
export function isHidden( model, orgId ) {
	const stored = ( model && model.prefs && model.prefs.dismissed ) || [];
	return (
		stored.map( Number ).includes( orgId ) ||
		readList( 'rl-obp-hidden' ).map( Number ).includes( orgId )
	);
}

/**
 * Whether the checklist shows now: the chip's choice, else open by itself for a new organisation not hidden.
 *
 * @param {boolean|null}  open  The shared open state (null = automatic).
 * @param {Object}        model Model.
 * @param {number}        orgId Organisation.
 * @param {Array<Object>} items checklistItems().
 * @return {boolean} Whether.
 */
export function isShown( open, model, orgId, items ) {
	return null === open
		? ! isHidden( model, orgId ) && isNew( items )
		: !! open;
}

/** SB-FX: the body (checklist-body.js) in the lazy `org-builder-ui` chunk. */
const Body = lazyPart( 'Checklist' );

/**
 * The checklist (slot): its body from the lazy chunk, only while it is shown.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api BuilderApi.
 * @return {Element|null} Checklist.
 */
export default function Checklist( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const orgId = orgIdOf( api );
	const open = useChecklistOpen();
	if ( 'template' === model.mode || ! orgId || ! checklistViewer( model ) ) {
		return null;
	}
	const items = checklistItems(
		model,
		viewerId( api ),
		readList( 'rl-obp-skip-' + orgId )
	);
	return isShown( open, model, orgId, items ) ? <Body { ...props } /> : null;
}
