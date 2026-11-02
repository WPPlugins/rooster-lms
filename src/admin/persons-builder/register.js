/**
 * PE-B: the structure builder's "Committees and profiles" tab («Επιτροπές και προφίλ») and menu item, added through
 * SB's JS filters only (design/PERSONS-CONTRACT.md §9; PERSONS-PLAN §3.4): `rooster_lms.builder.panels` and
 * `rooster_lms.builder.menu` (SB contract.js FILTERS). No file of src/admin/org-builder/ is changed or imported, and
 * SB's frozen CAPABILITIES are not used: whether the tab shows is decided by the boot object PHP prints
 * (window.roosterLmsPersonsBuilder = Persons\BuilderPanel::boot()), the owner's PE-Q5 answer (organisation managers
 * and unit managers through their scope; administrators and the LMS editor role everywhere).
 *
 * The tab shows on the organisation node when boot.org, and on a unit node when boot.units is null (every unit) or
 * lists the unit or one of its ancestors. Never in Pro's template mode, on unsaved (tmp) or archived units, on
 * context-only ancestors, or on another organisation's mount than the boot's.
 */
import { __ } from '@wordpress/i18n';

/**
 * The wp.hooks namespace of our callbacks.
 *
 * @type {string}
 */
export const NAMESPACE = 'rooster-lms/persons';

/**
 * The tab's id (the panel id the menu item opens).
 *
 * @type {string}
 */
export const PANEL_ID = 'persons';

/**
 * SB's filter names (contract.js FILTERS; repeated here so the panel does not import an SB file).
 *
 * @type {{panels: string, menu: string}}
 */
export const FILTERS = Object.freeze( {
	panels: 'rooster_lms.builder.panels',
	menu: 'rooster_lms.builder.menu',
} );

/**
 * The tab's order (add-ons from 100; contract.js Panel).
 *
 * @type {number}
 */
export const ORDER = 100;

/**
 * The boot object, cleaned ({api, canManagePersons, orgId, org, units, site}); null without one.
 *
 * @param {*} raw window.roosterLmsPersonsBuilder.
 * @return {Object|null} Boot.
 */
export function cleanBoot( raw ) {
	if ( ! raw || 'object' !== typeof raw || 1 !== Number( raw.api ) ) {
		return null;
	}
	const orgId = Number( raw.orgId );
	if ( ! raw.canManagePersons || ! Number.isInteger( orgId ) || orgId <= 0 ) {
		return null;
	}
	return {
		api: 1,
		canManagePersons: true,
		orgId,
		org: !! raw.org,
		units: Array.isArray( raw.units )
			? raw.units.map( Number ).filter( ( id ) => id > 0 )
			: null,
		site: !! raw.site,
	};
}

/**
 * The model of the builder context (api.model), or an empty one.
 *
 * @param {Object} api BuilderApi.
 * @return {Object} Model.
 */
function modelOf( api ) {
	return ( api && api.model ) || { units: [] };
}

/**
 * Whether the builder shows the boot's organisation in organisation mode.
 *
 * @param {Object} boot Boot.
 * @param {Object} api  BuilderApi.
 * @return {boolean} Same organisation.
 */
function sameOrg( boot, api ) {
	const model = modelOf( api );
	if ( model.mode && 'org' !== model.mode ) {
		return false;
	}
	const orgId = Number( ( model.org && model.org.id ) || 0 );
	return orgId === boot.orgId;
}

/**
 * Whether a unit (by ID) or one of its ancestors is among `ids`, walking the model's parent links.
 *
 * @param {Object}        model  Model.
 * @param {number}        unitId Unit.
 * @param {Array<number>} ids    Top units of the managed subtrees.
 * @return {boolean} Inside.
 */
export function inSubtrees( model, unitId, ids ) {
	const byId = new Map();
	( model.units || [] ).forEach( ( u ) => byId.set( Number( u.id ), u ) );
	let id = Number( unitId );
	const seen = new Set();
	while ( id > 0 && ! seen.has( id ) ) {
		if ( ids.includes( id ) ) {
			return true;
		}
		seen.add( id );
		const unit = byId.get( id );
		if ( ! unit ) {
			return false;
		}
		id = Number( unit.parent_id ) || 0;
	}
	return false;
}

/**
 * The persons target of a builder node: {type: 'org'|'org_unit', id, unitId} or null (no tab there).
 *
 * @param {Object} boot Boot.
 * @param {Object} node Node ({kind, id, data, unit?}).
 * @param {Object} api  BuilderApi.
 * @return {Object|null} Target.
 */
export function targetOf( boot, node, api ) {
	if ( ! boot || ! node || ! sameOrg( boot, api ) ) {
		return null;
	}
	if ( 'org' === node.kind ) {
		if ( ! boot.org ) {
			return null;
		}
		const root = node.unit || null;
		return {
			type: 'org',
			id: boot.orgId,
			unitId: root ? Number( root.id ) || 0 : 0,
		};
	}
	if ( 'unit' !== node.kind ) {
		return null;
	}
	const id = node.id;
	if ( 'number' !== typeof id || ! Number.isInteger( id ) || id <= 0 ) {
		return null; // An unsaved unit (tmp id): the tab appears once it is saved.
	}
	const data = node.data || {};
	if ( data.context || 2 === Number( data.state ) ) {
		return null;
	}
	if (
		null !== boot.units &&
		! inSubtrees( modelOf( api ), id, boot.units )
	) {
		return null;
	}
	return { type: 'org_unit', id, unitId: id };
}

/**
 * The tab's label.
 *
 * @return {string} Label.
 */
export function panelLabel() {
	return __( 'Committees and profiles', 'rooster-lms' );
}

/**
 * Adds the tab and the menu item to SB's filters.
 *
 * @param {Object}   boot      Cleaned boot (cleanBoot()).
 * @param {Object}   hooks     wp.hooks ({addFilter}).
 * @param {Function} Component The tab's component ( PanelProps ).
 * @return {boolean} Whether anything was added.
 */
export function registerPanel( boot, hooks, Component ) {
	if ( ! boot || ! hooks || 'function' !== typeof hooks.addFilter ) {
		return false;
	}
	const when = ( node, api ) => null !== targetOf( boot, node, api );
	hooks.addFilter( FILTERS.panels, NAMESPACE, ( list, node, api ) => {
		const panels = Array.isArray( list ) ? list : [];
		if ( ! when( node, api ) ) {
			return panels;
		}
		return panels.concat( [
			{
				id: PANEL_ID,
				label: panelLabel(),
				Component,
				order: ORDER,
				when,
			},
		] );
	} );
	hooks.addFilter( FILTERS.menu, NAMESPACE, ( list, node, api ) => {
		const items = Array.isArray( list ) ? list : [];
		const target = targetOf( boot, node, api );
		if ( ! target ) {
			return items;
		}
		return items.concat( [
			{
				id: 'persons-panel',
				label: __( 'Committees and profiles…', 'rooster-lms' ),
				section: 'people',
				can: ( n, a ) => when( n, a ),
				run: ( n, a ) => {
					const t = targetOf( boot, n, a );
					if ( ! t || ! a || 'function' !== typeof a.openPanel ) {
						return;
					}
					// BuilderApi.openPanel( tab ) opens a tab of the CURRENT node (the first of the selection): the
					// menu's node is selected alone first (BuilderApi.select), as SB's own items do.
					if ( t.unitId && 'function' === typeof a.select ) {
						a.select( [ t.unitId ] );
					}
					a.openPanel( PANEL_ID );
				},
			},
		] );
	} );
	return true;
}
