/**
 * The builder's model (SB-T; STRUCTURE-BUILDER-PLAN §2, §4.1, §4.2): built from R134's payload, changed by ops
 * (optimistically, before the server answers: SB-D04) and by R135's answers (merge). Pure functions only: every
 * function answers a new model and never mutates its argument.
 *
 * The units are kept in preorder (root first, each unit followed by its subtree, siblings by position) with `depth`
 * recomputed from the parents, so the tree can be read from the array alone. Positions are 1-based and contiguous
 * among the active siblings after every local change (what OrgUnitService::move_locked() writes).
 */
/* eslint-disable no-bitwise -- FLAGS are bit masks (Orgs\Level::ALLOWS_*). */
import { FLAGS, LIMITS } from './contract';

/** Unit states (Orgs\OrgUnit). */
export const ACTIVE = 1;
export const ARCHIVED = 2;

/**
 * The model of a payload (R134's answer or the inline boot's).
 *
 * @param {import('./contract').Payload} payload Payload.
 * @param {Object}                       [extra] {view: 'active'|'archived'}.
 * @return {import('./contract').Model} Model.
 */
export function fromPayload( payload, extra = {} ) {
	const p = payload && 'object' === typeof payload ? payload : {};
	const org = p.org && 'object' === typeof p.org ? p.org : {};
	const structure = 'levels' === org.mode ? 'levels' : 'types';
	return normalize( {
		mode: 'org',
		rev: 'string' === typeof p.rev ? p.rev : '',
		org: { ...org, can: { ...( org.can || {} ) } },
		structure,
		levels: Array.isArray( p.levels )
			? p.levels.map( ( l ) => ( { ...l } ) )
			: [],
		types: Array.isArray( p.types )
			? p.types.map( ( t ) => ( {
					...t,
					children: Array.isArray( t.children )
						? [ ...t.children ]
						: [],
			  } ) )
			: [],
		typesNext: Number( p.types_next ) || 1,
		units: Array.isArray( p.units ) ? p.units.map( cleanUnit ) : [],
		looks: Array.isArray( p.looks ) ? p.looks : [],
		limits: { ...LIMITS, ...( p.limits || {} ) },
		maxDepth: Number( p.max_depth ) || LIMITS.max_depth,
		editingLang: p.editing_lang || '',
		defaultLang: p.default_lang || '',
		prefs: p.prefs || null,
		pane: p.pane || null,
		// SB-AR: the apparent root heading the tree ({unit_id, depth, path?}), or null.
		apparentRoot:
			p.apparent_root && 'object' === typeof p.apparent_root
				? { ...p.apparent_root }
				: null,
		view: 'archived' === extra.view ? 'archived' : 'active',
	} );
}

/**
 * A unit row with every field the app reads (defaults for absent ones).
 *
 * @param {Object} u Row.
 * @return {import('./contract').UnitNode} Unit.
 */
export function cleanUnit( u ) {
	return {
		...u,
		parent_id: u.parent_id ?? 0,
		position: Number( u.position ) || 0,
		state: Number( u.state ) || ACTIVE,
		name: 'string' === typeof u.name ? u.name : '',
		address: 'string' === typeof u.address ? u.address : '',
		type_id: u.type_id ?? 0,
		seat_limit:
			null === u.seat_limit || undefined === u.seat_limit
				? null
				: Number( u.seat_limit ),
		members: Number( u.members ) || 0,
		members_subtree: Number( u.members_subtree ) || 0,
		managers: Array.isArray( u.managers ) ? u.managers : [],
		can: { ...( u.can || {} ) },
	};
}

/* -------------------------------------------------------------------------------------------------------------
 * Reading.
 * ----------------------------------------------------------------------------------------------------------- */

/**
 * The root unit (depth 0, the organisation itself).
 *
 * @param {import('./contract').Model} model Model.
 * @return {import('./contract').UnitNode|undefined} Root.
 */
export function rootOf( model ) {
	return model.units.find( ( u ) => ! u.parent_id || 0 === u.parent_id );
}

/**
 * SB-FIX BR-12: how many levels lie below the top row (the organisation, or an apparent root unit with its true
 * depth) — the "Collapse to level" choices; at least 1.
 *
 * @param {import('./contract').Model} model Model.
 * @return {number} Levels.
 */
export function levelsBelowTop( model ) {
	const top = rootOf( model );
	const base = top ? Number( top.depth ) || 0 : 0;
	let most = 1;
	( model.units || [] ).forEach( ( u ) => {
		most = Math.max( most, ( Number( u.depth ) || 0 ) - base );
	} );
	return most;
}

/**
 * SB-FIX BR-12: the units a big tree opens collapsed — every parent below the top row (a hotel group of 26 hotels
 * opens as its 26 hotels, whatever its depth; context rows stay open).
 *
 * @param {import('./contract').Model} model Model.
 * @return {Array<*>} Unit IDs.
 */
export function bigTreeCollapsed( model ) {
	const top = rootOf( model );
	const parents = new Set( model.units.map( ( u ) => u.parent_id ) );
	return model.units
		.filter(
			( u ) =>
				( ! top || u.id !== top.id ) &&
				parents.has( u.id ) &&
				! u.context
		)
		.map( ( u ) => u.id );
}

/**
 * One unit by ID (string and number IDs compare as given: tmp IDs are strings).
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    ID.
 * @return {import('./contract').UnitNode|undefined} Unit.
 */
export function unitOf( model, id ) {
	return indexOf( model ).get( id );
}

const indexes = new WeakMap();

/**
 * A Map id → unit, memoised per units array.
 *
 * @param {import('./contract').Model} model Model.
 * @return {Map} Index.
 */
function indexOf( model ) {
	let map = indexes.get( model.units );
	if ( ! map ) {
		map = new Map( model.units.map( ( u ) => [ u.id, u ] ) );
		indexes.set( model.units, map );
	}
	return map;
}

/**
 * The children of a unit, in sibling order.
 *
 * @param {import('./contract').Model} model    Model.
 * @param {*}                          parentId Parent.
 * @return {Array<import('./contract').UnitNode>} Children.
 */
export function childrenOf( model, parentId ) {
	return sortSiblings(
		model.units.filter(
			( u ) => u.parent_id === parentId && u.id !== parentId
		)
	);
}

/**
 * Sorts siblings by position, then ID.
 *
 * @param {Array} list Units.
 * @return {Array} Sorted copy.
 */
function sortSiblings( list ) {
	return [ ...list ].sort(
		( a, b ) =>
			a.position - b.position ||
			String( a.id ).localeCompare( String( b.id ), undefined, {
				numeric: true,
			} )
	);
}

/**
 * The IDs of a unit and everything below it.
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @return {Array<*>} IDs (the unit first, preorder).
 */
export function subtreeIds( model, id ) {
	const out = [];
	const seen = new Set();
	const walk = ( nodeId ) => {
		if ( seen.has( nodeId ) ) {
			return;
		}
		seen.add( nodeId );
		out.push( nodeId );
		childrenOf( model, nodeId ).forEach( ( c ) => walk( c.id ) );
	};
	walk( id );
	return out;
}

/**
 * Whether `id` is `ancestorId` or below it.
 *
 * @param {import('./contract').Model} model      Model.
 * @param {*}                          ancestorId Ancestor.
 * @param {*}                          id         Node.
 * @return {boolean} Whether.
 */
export function isInSubtree( model, ancestorId, id ) {
	const seen = new Set();
	let node = unitOf( model, id );
	while ( node && ! seen.has( node.id ) ) {
		if ( node.id === ancestorId ) {
			return true;
		}
		seen.add( node.id );
		node = node.parent_id ? unitOf( model, node.parent_id ) : undefined;
	}
	return false;
}

/**
 * The ancestors of a unit, nearest first (without the unit).
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @return {Array<import('./contract').UnitNode>} Ancestors.
 */
export function ancestorsOf( model, id ) {
	const out = [];
	const seen = new Set( [ id ] );
	let node = unitOf( model, id );
	while ( node && node.parent_id && ! seen.has( node.parent_id ) ) {
		const parent = unitOf( model, node.parent_id );
		if ( ! parent ) {
			break;
		}
		seen.add( parent.id );
		out.push( parent );
		node = parent;
	}
	return out;
}

/**
 * How many levels a unit's subtree reaches below it (0 = a leaf).
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @return {number} Height.
 */
export function heightOf( model, id ) {
	const unit = unitOf( model, id );
	if ( ! unit ) {
		return 0;
	}
	let max = 0;
	subtreeIds( model, id ).forEach( ( other ) => {
		const u = unitOf( model, other );
		if ( u ) {
			max = Math.max( max, u.depth - unit.depth );
		}
	} );
	return max;
}

/**
 * The 1-based place of a unit among its siblings.
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @return {number} Place (0 when unknown).
 */
export function placeOf( model, id ) {
	const unit = unitOf( model, id );
	if ( ! unit ) {
		return 0;
	}
	return (
		childrenOf( model, unit.parent_id ).findIndex( ( u ) => u.id === id ) +
		1
	);
}

/**
 * A type by ID.
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Type ID.
 * @return {import('./contract').TypeNode|undefined} Type.
 */
export function typeOf( model, id ) {
	return model.types.find( ( t ) => t.id === id );
}

/**
 * The level of a depth (levels mode).
 *
 * @param {import('./contract').Model} model Model.
 * @param {number}                     depth Depth.
 * @return {import('./contract').LevelNode|undefined} Level.
 */
export function levelOf( model, depth ) {
	return model.levels.find( ( l ) => Number( l.depth ) === depth );
}

/**
 * The types a unit may hold as children (type mode): the top types under the root, else its type's children.
 * Levels mode answers [].
 *
 * @param {import('./contract').Model} model    Model.
 * @param {*}                          parentId Parent unit.
 * @return {Array<import('./contract').TypeNode>} Types.
 */
export function childTypesOf( model, parentId ) {
	if ( 'types' !== model.structure ) {
		return [];
	}
	const parent = unitOf( model, parentId );
	if ( ! parent ) {
		return [];
	}
	if ( 0 === parent.depth ) {
		return model.types.filter( ( t ) => t.top );
	}
	const type = typeOf( model, parent.type_id );
	if ( ! type ) {
		return [];
	}
	return type.children.map( ( id ) => typeOf( model, id ) ).filter( Boolean );
}

/**
 * The words of a unit's kind: its type's singular / plural, its level's in levels mode, else the organisation's
 * unit word, else ''.
 *
 * @param {import('./contract').Model}    model Model.
 * @param {import('./contract').UnitNode} unit  Unit.
 * @return {{singular: string, plural: string}} Words.
 */
export function kindOf( model, unit ) {
	if ( unit && 'types' === model.structure ) {
		const type = typeOf( model, unit.type_id );
		if ( type ) {
			return { singular: type.singular || '', plural: type.plural || '' };
		}
	}
	if ( unit && 'levels' === model.structure ) {
		const level = levelOf( model, unit.depth );
		if ( level ) {
			return {
				singular: level.singular || '',
				plural: level.plural || '',
			};
		}
	}
	const word = model.org && model.org.words ? model.org.words.unit : null;
	return {
		singular: ( word && word.singular ) || '',
		plural: ( word && word.plural ) || '',
	};
}

/**
 * What a unit holds, as FLAGS bits it needs from its type or level: members → MEMBERS, a pool → WALLET, managers →
 * MANAGERS.
 *
 * @param {import('./contract').UnitNode} unit Unit.
 * @return {number} Bits.
 */
export function holdsOf( unit ) {
	let bits = 0;
	if ( unit.members > 0 ) {
		bits |= FLAGS.MEMBERS;
	}
	if ( null !== unit.seat_limit && undefined !== unit.seat_limit ) {
		bits |= FLAGS.WALLET;
	}
	if ( Array.isArray( unit.managers ) && unit.managers.length ) {
		bits |= FLAGS.MANAGERS;
	}
	return bits;
}

/**
 * The flags of a unit's type (type mode) or level (levels mode), FLAGS.ALL when unknown.
 *
 * @param {import('./contract').Model}    model Model.
 * @param {import('./contract').UnitNode} unit  Unit.
 * @return {number} Bits.
 */
export function flagsOf( model, unit ) {
	if ( 'types' === model.structure ) {
		const type = typeOf( model, unit.type_id );
		return type ? Number( type.flags ) : FLAGS.ALL;
	}
	const level = levelOf( model, unit.depth );
	return level ? Number( level.flags ) : FLAGS.ALL;
}

/**
 * The nearest seat pool at or above a unit (the root's pool is the organisation's `seat_limit`).
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @return {import('./contract').UnitNode|null} The unit holding the pool.
 */
export function poolAbove( model, id ) {
	const chain = [ unitOf( model, id ), ...ancestorsOf( model, id ) ];
	for ( const unit of chain ) {
		if ( unit && 0 !== unit.depth && null !== unit.seat_limit ) {
			return unit;
		}
	}
	return null;
}

/**
 * The look a unit's people see in the builder's terms: its own override, else the nearest ancestor's, else the
 * organisation's, else '' (the site's).
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @return {{key: string, from: import('./contract').UnitNode|null}} Key and where it comes from (null = org/site).
 */
export function lookOf( model, id ) {
	const chain = [ unitOf( model, id ), ...ancestorsOf( model, id ) ];
	for ( const unit of chain ) {
		if ( unit && unit.depth > 0 && unit.ui_template ) {
			return { key: unit.ui_template, from: unit };
		}
	}
	return { key: ( model.org && model.org.ui_template ) || '', from: null };
}

/**
 * The visible rows in tree order, skipping collapsed subtrees (and, with `only`, rows outside that set).
 *
 * @param {import('./contract').Model} model     Model.
 * @param {Set<*>}                     collapsed Collapsed unit IDs.
 * @param {Set<*>|null}                only      Rows to keep (search), or null for all.
 * @return {Array<{unit: Object, level: number, hasChildren: boolean, setSize: number, posInSet: number}>} Rows.
 */
export function visibleRows( model, collapsed = new Set(), only = null ) {
	const rows = [];
	const root = rootOf( model );
	if ( ! root ) {
		return rows;
	}
	const kids = childMap( model );
	const seen = new Set();
	const walk = ( unit, level, setSize, posInSet ) => {
		if ( seen.has( unit.id ) ) {
			return;
		}
		seen.add( unit.id );
		const children = ( kids.get( unit.id ) || [] ).filter(
			( c ) => ! only || only.has( c.id )
		);
		rows.push( {
			unit,
			level,
			hasChildren: children.length > 0,
			setSize,
			posInSet,
		} );
		if ( children.length && ( only || ! collapsed.has( unit.id ) ) ) {
			children.forEach( ( c, i ) =>
				walk( c, level + 1, children.length, i + 1 )
			);
		}
	};
	walk( root, 1, 1, 1 );
	return rows;
}

/**
 * parent → sorted children, for every unit (orphans, e.g. archived units whose parent is active and absent from the
 * archived view, hang under the root).
 *
 * @param {import('./contract').Model} model Model.
 * @return {Map} Map.
 */
function childMap( model ) {
	const index = indexOf( model );
	const root = rootOf( model );
	const map = new Map();
	model.units.forEach( ( u ) => {
		if ( root && u.id === root.id ) {
			return;
		}
		const parent = index.has( u.parent_id ) ? u.parent_id : root && root.id;
		if ( ! map.has( parent ) ) {
			map.set( parent, [] );
		}
		map.get( parent ).push( u );
	} );
	map.forEach( ( list, key ) => map.set( key, sortSiblings( list ) ) );
	return map;
}

/* -------------------------------------------------------------------------------------------------------------
 * Writing (pure).
 * ----------------------------------------------------------------------------------------------------------- */

/**
 * Units in preorder with depths from their parents. Orphans keep their place under the root.
 *
 * @param {import('./contract').Model} model Model.
 * @return {import('./contract').Model} Model.
 */
export function normalize( model ) {
	const root = rootOf( model );
	if ( ! root ) {
		return model;
	}
	const kids = childMap( model );
	const out = [];
	const seen = new Set();
	const walk = ( unit, depth ) => {
		if ( seen.has( unit.id ) ) {
			return;
		}
		seen.add( unit.id );
		out.push( unit.depth === depth ? unit : { ...unit, depth } );
		( kids.get( unit.id ) || [] ).forEach( ( c ) => walk( c, depth + 1 ) );
	};
	// The top row keeps its own depth: 0 for the root; an apparent root (SB-AR) heads the tree at its true depth, so
	// levels, child types and the depth limit stay right below it.
	walk( root, Number( root.depth ) || 0 );
	// Units in a cycle (never from the server) are kept at the end rather than lost.
	model.units.forEach( ( u ) => {
		if ( ! seen.has( u.id ) ) {
			out.push( u );
		}
	} );
	return { ...model, units: out };
}

/**
 * Renumbers a parent's active children 1..n in their current order.
 *
 * @param {Array} units    Units.
 * @param {*}     parentId Parent.
 * @param {Array} [order]  IDs in the wanted order (others follow in their order).
 * @return {Array} Units.
 */
function renumber( units, parentId, order = null ) {
	let siblings = sortSiblings(
		units.filter(
			( u ) => u.parent_id === parentId && u.state !== ARCHIVED
		)
	);
	if ( order ) {
		const wanted = order
			.map( ( id ) => siblings.find( ( u ) => u.id === id ) )
			.filter( Boolean );
		siblings = wanted.concat(
			siblings.filter( ( u ) => ! order.includes( u.id ) )
		);
	}
	const place = new Map( siblings.map( ( u, i ) => [ u.id, i + 1 ] ) );
	return units.map( ( u ) =>
		place.has( u.id ) && place.get( u.id ) !== u.position
			? { ...u, position: place.get( u.id ) }
			: u
	);
}

/**
 * Patches one unit.
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @param {Object}                     patch Fields.
 * @return {import('./contract').Model} Model.
 */
export function patchUnit( model, id, patch ) {
	if ( ! unitOf( model, id ) ) {
		return model;
	}
	return {
		...model,
		units: model.units.map( ( u ) =>
			u.id === id ? { ...u, ...patch } : u
		),
	};
}

/**
 * Removes units (with their subtrees) and renumbers the siblings they left.
 *
 * @param {import('./contract').Model} model Model.
 * @param {Array<*>}                   ids   Units.
 * @return {import('./contract').Model} Model.
 */
export function removeUnits( model, ids ) {
	const gone = new Set();
	const parents = new Set();
	ids.forEach( ( id ) => {
		const unit = unitOf( model, id );
		if ( ! unit || 0 === unit.depth ) {
			return;
		}
		parents.add( unit.parent_id );
		subtreeIds( model, id ).forEach( ( x ) => gone.add( x ) );
	} );
	if ( ! gone.size ) {
		return model;
	}
	let units = model.units.filter( ( u ) => ! gone.has( u.id ) );
	parents.forEach( ( p ) => {
		units = renumber( units, p );
	} );
	return normalize( { ...model, units } );
}

/**
 * Moves a unit under `parentId` at `position` (1-based among the new siblings without it; 0 or past the end = last).
 *
 * @param {import('./contract').Model} model    Model.
 * @param {*}                          id       Unit.
 * @param {*}                          parentId New parent.
 * @param {number}                     position Position.
 * @param {Object}                     [patch]  More fields (type_id).
 * @return {import('./contract').Model} Model.
 */
export function moveUnit( model, id, parentId, position, patch = {} ) {
	const unit = unitOf( model, id );
	if (
		! unit ||
		! unitOf( model, parentId ) ||
		isInSubtree( model, id, parentId )
	) {
		return model;
	}
	const others = childrenOf( model, parentId ).filter(
		( u ) => u.id !== id && u.state !== ARCHIVED
	);
	const index =
		! position || position < 1 || position > others.length + 1
			? others.length
			: position - 1;
	const order = others.map( ( u ) => u.id );
	order.splice( index, 0, id );
	let units = model.units.map( ( u ) =>
		u.id === id ? { ...u, ...patch, parent_id: parentId } : u
	);
	if ( unit.parent_id !== parentId ) {
		units = renumber( units, unit.parent_id );
	}
	units = renumber( units, parentId, order );
	return normalize( { ...model, units } );
}

/**
 * Reorders a parent's children (`ids` first in that order).
 *
 * @param {import('./contract').Model} model    Model.
 * @param {*}                          parentId Parent.
 * @param {Array<*>}                   ids      Order.
 * @return {import('./contract').Model} Model.
 */
export function reorderUnits( model, parentId, ids ) {
	return normalize( {
		...model,
		units: renumber( model.units, parentId, ids ),
	} );
}

/**
 * Adds a unit (optimistic create).
 *
 * @param {import('./contract').Model} model  Model.
 * @param {Object}                     fields {id, parent_id, name, address, type_id, position}.
 * @return {import('./contract').Model} Model.
 */
export function addUnit( model, fields ) {
	const parent = unitOf( model, fields.parent_id );
	if ( ! parent || unitOf( model, fields.id ) ) {
		return model;
	}
	const pc = parent.can || {};
	const unit = cleanUnit( {
		id: fields.id,
		parent_id: fields.parent_id,
		depth: parent.depth + 1,
		position: 0,
		state: ACTIVE,
		name: fields.name || '',
		address: fields.address || '',
		type_id: fields.type_id || 0,
		seat_limit: null,
		members: 0,
		members_subtree: 0,
		managers: [],
		pending: true,
		can: {
			add: !! pc.add,
			rename: !! pc.add,
			move_out: !! pc.add,
			type: !! pc.add,
			pool: !! pc.add,
			archive: !! pc.add,
			restore: false,
			delete: false,
			roles: !! pc.add,
			look: !! pc.look,
		},
	} );
	const units = model.units.concat( [ unit ] );
	return moveUnit(
		{ ...model, units },
		unit.id,
		fields.parent_id,
		fields.position || 0
	);
}

/**
 * Replaces IDs everywhere (tmp → real): units, parents, types, type children, the organisation's references.
 *
 * @param {import('./contract').Model} model Model.
 * @param {Object<string, number>}     ids   tmp → id.
 * @return {import('./contract').Model} Model.
 */
export function remapIds( model, ids ) {
	if ( ! ids || ! Object.keys( ids ).length ) {
		return model;
	}
	const map = ( v ) =>
		'string' === typeof v && Object.prototype.hasOwnProperty.call( ids, v )
			? ids[ v ]
			: v;
	return normalize( {
		...model,
		units: model.units.map( ( u ) => {
			const id = map( u.id );
			const parentId = map( u.parent_id );
			const typeId = map( u.type_id );
			return id === u.id &&
				parentId === u.parent_id &&
				typeId === u.type_id
				? u
				: { ...u, id, parent_id: parentId, type_id: typeId };
		} ),
		types: model.types.map( ( t ) => ( {
			...t,
			id: map( t.id ),
			children: t.children.map( map ),
		} ) ),
	} );
}

/**
 * Applies ops to the model as the server would (the optimistic part of a step). Ops whose effect needs the server
 * (unarchive from a receipt, role assignments, mode switches) change nothing here: their answer brings the rows.
 *
 * @param {import('./contract').Model}     model Model.
 * @param {Array<import('./contract').Op>} ops   Ops.
 * @return {import('./contract').Model} Model.
 */
export function applyOps( model, ops ) {
	return ( ops || [] ).reduce( applyOp, model );
}

/**
 * One op (applyOps()).
 *
 * @param {import('./contract').Model} model Model.
 * @param {import('./contract').Op}    op    Op.
 * @return {import('./contract').Model} Model.
 */
export function applyOp( model, op ) {
	if ( ! op || 'object' !== typeof op ) {
		return model;
	}
	const archivedView = 'archived' === model.view;
	switch ( op.op ) {
		case 'unit.create':
			return archivedView
				? model
				: addUnit( model, {
						id: op.tmp,
						parent_id: op.parent,
						name: op.name,
						address: op.address,
						type_id: op.type_id,
						position: op.position,
				  } );
		case 'unit.uncreate':
		case 'unit.delete':
			return removeUnits( model, [ op.id ] );
		case 'unit.rename': {
			const patch = {};
			if ( 'string' === typeof op.name ) {
				patch.name = op.name;
			}
			if ( 'string' === typeof op.address ) {
				patch.address = op.address;
			}
			return patchUnit( model, op.id, patch );
		}
		case 'unit.move':
			return moveUnit(
				model,
				op.id,
				op.parent,
				op.position,
				undefined !== op.type_id ? { type_id: op.type_id } : {}
			);
		case 'unit.reorder':
			return reorderUnits( model, op.parent, op.ids || [] );
		case 'unit.pool':
			return patchUnit( model, op.id, {
				seat_limit:
					null === op.seat_limit ? null : Number( op.seat_limit ),
			} );
		case 'unit.type':
			return patchUnit( model, op.id, { type_id: op.type_id } );
		case 'unit.archive':
			// The active view loses the unit (and its subtree); the archived view gets it from the answer.
			return archivedView ? model : removeUnits( model, [ op.id ] );
		case 'unit.restore':
			return archivedView ? removeUnits( model, [ op.id ] ) : model;
		case 'unit.look':
			return patchUnit( model, op.id, {
				ui_template: op.ui_template || '',
			} );
		case 'role.revoke':
			return {
				...model,
				units: model.units.map( ( u ) =>
					u.managers.some(
						( m ) => m.assignment_id === op.assignment
					)
						? {
								...u,
								managers: u.managers.filter(
									( m ) => m.assignment_id !== op.assignment
								),
						  }
						: u
				),
			};
		case 'type.add': {
			if ( typeOf( model, op.tmp ) ) {
				return model;
			}
			const type = {
				id: op.tmp,
				key: op.key || '',
				singular: op.singular,
				plural: op.plural,
				icon: op.icon || '',
				flags: undefined === op.flags ? FLAGS.ALL : Number( op.flags ),
				top: !! op.top,
				children: Array.isArray( op.children )
					? [ ...op.children ]
					: [],
			};
			const parents = Array.isArray( op.parents ) ? op.parents : [];
			return {
				...model,
				types: model.types
					.map( ( t ) =>
						parents.includes( t.id ) &&
						! t.children.includes( op.tmp )
							? {
									...t,
									children: t.children.concat( [ op.tmp ] ),
							  }
							: t
					)
					.concat( [ type ] ),
			};
		}
		case 'type.update': {
			const patch = {};
			[
				'key',
				'singular',
				'plural',
				'icon',
				'flags',
				'top',
				'children',
			].forEach( ( k ) => {
				if ( undefined !== op[ k ] ) {
					patch[ k ] = op[ k ];
				}
			} );
			return {
				...model,
				types: model.types.map( ( t ) =>
					t.id === op.id ? { ...t, ...patch } : t
				),
			};
		}
		case 'type.remove':
			return {
				...model,
				types: model.types
					.filter( ( t ) => t.id !== op.id )
					.map( ( t ) => ( {
						...t,
						children: t.children.filter( ( c ) => c !== op.id ),
					} ) ),
			};
		case 'type.order': {
			const ids = op.ids || [];
			const listed = ids
				.map( ( id ) => typeOf( model, id ) )
				.filter( Boolean );
			return {
				...model,
				types: listed.concat(
					model.types.filter( ( t ) => ! ids.includes( t.id ) )
				),
			};
		}
		case 'levels.set':
			return Array.isArray( op.levels )
				? { ...model, levels: op.levels }
				: model;
		case 'org.words': {
			const words = { ...( model.org.words || {} ) };
			if ( undefined !== op.unit_word ) {
				words.unit = op.unit_word;
			}
			if ( undefined !== op.cohort_word ) {
				words.cohort = op.cohort_word;
			}
			return { ...model, org: { ...model.org, words } };
		}
		case 'org.presets': {
			const presets = { ...( model.org.presets || {} ) };
			[ 'multi_unit', 'multi_org' ].forEach( ( k ) => {
				if ( undefined !== op[ k ] ) {
					presets[ k ] = !! op[ k ];
				}
			} );
			return { ...model, org: { ...model.org, presets } };
		}
		case 'org.look':
			return {
				...model,
				org: { ...model.org, ui_template: op.ui_template || '' },
			};
		default:
			return model;
	}
}

/**
 * Merges R135's answer into the confirmed model: the step's ops are applied with the answer's IDs (so a partial
 * answer still shows the step), then the changed rows, the removed IDs, types, levels, organisation and rev from the
 * answer win. A `tree` (base_rev was behind, every expect held) replaces the whole tree.
 *
 * @param {import('./contract').Model}     model  Confirmed model.
 * @param {import('./contract').OpsAnswer} answer Answer.
 * @param {import('./contract').Step}      [step] The step it answers.
 * @return {import('./contract').Model} Model.
 */
export function mergeAnswer( model, answer, step = null ) {
	if ( ! answer || 'object' !== typeof answer ) {
		return model;
	}
	if ( answer.tree && 'object' === typeof answer.tree ) {
		return replaceTree( model, answer.tree );
	}
	let next = model;
	if ( step && Array.isArray( step.ops ) ) {
		next = applyOps( next, step.ops );
		next = remapIds( next, answer.ids || {} );
	}
	const changed = answer.changed || {};
	if ( Array.isArray( changed.removed ) && changed.removed.length ) {
		const gone = new Set( changed.removed );
		next = normalize( {
			...next,
			units: next.units.filter( ( u ) => ! gone.has( u.id ) ),
		} );
	}
	if ( Array.isArray( changed.units ) && changed.units.length ) {
		next = upsertUnits( next, changed.units );
	}
	if ( Array.isArray( changed.types ) ) {
		next = {
			...next,
			types: changed.types.map( ( t ) => ( {
				...t,
				children: [ ...( t.children || [] ) ],
			} ) ),
		};
	}
	if ( Array.isArray( changed.levels ) ) {
		next = { ...next, levels: changed.levels };
	}
	if ( changed.org && 'object' === typeof changed.org ) {
		next = {
			...next,
			org: { ...next.org, ...changed.org },
			structure: [ 'levels', 'types' ].includes( changed.org.mode )
				? changed.org.mode
				: next.structure,
		};
	}
	if ( undefined !== changed.types_next ) {
		next = {
			...next,
			typesNext: Number( changed.types_next ) || next.typesNext,
		};
	}
	if ( 'string' === typeof answer.rev && answer.rev ) {
		next = { ...next, rev: answer.rev };
	}
	return next;
}

/**
 * Upserts rows (R134 unit shape). Rows whose state does not belong to the view are dropped from it.
 *
 * @param {import('./contract').Model} model Model.
 * @param {Array<Object>}              rows  Rows.
 * @return {import('./contract').Model} Model.
 */
export function upsertUnits( model, rows ) {
	const want = 'archived' === model.view ? ARCHIVED : ACTIVE;
	const byId = new Map( rows.map( ( r ) => [ r.id, cleanUnit( r ) ] ) );
	const units = [];
	model.units.forEach( ( u ) => {
		if ( ! byId.has( u.id ) ) {
			units.push( u );
			return;
		}
		const row = byId.get( u.id );
		byId.delete( u.id );
		if ( 0 === row.depth || ! row.parent_id || row.state === want ) {
			units.push( row );
		}
	} );
	byId.forEach( ( row ) => {
		if ( row.state === want ) {
			units.push( row );
		}
	} );
	return normalize( { ...model, units } );
}

/**
 * Replaces the tree, organisation, types / levels and rev by a whole R134 tree (a poll, a conflict, a behind answer).
 *
 * @param {import('./contract').Model} model Model.
 * @param {Object}                     tree  {rev, org?, units, types?|levels?, types_next?}.
 * @return {import('./contract').Model} Model.
 */
export function replaceTree( model, tree ) {
	const org =
		tree.org && 'object' === typeof tree.org
			? { ...model.org, ...tree.org }
			: model.org;
	return normalize( {
		...model,
		rev: 'string' === typeof tree.rev ? tree.rev : model.rev,
		org,
		structure: 'levels' === org.mode ? 'levels' : 'types',
		levels: levelsOf( tree, org, model ),
		types: typesOf( tree, org, model ),
		typesNext:
			undefined !== tree.types_next
				? Number( tree.types_next )
				: model.typesNext,
		units: Array.isArray( tree.units )
			? tree.units.map( cleanUnit )
			: model.units,
	} );
}

/**
 * The levels of a replaced tree (kept from the model in levels mode when the tree has none).
 *
 * @param {Object} tree  Tree.
 * @param {Object} org   Organisation.
 * @param {Object} model Model.
 * @return {Array} Levels.
 */
function levelsOf( tree, org, model ) {
	if ( Array.isArray( tree.levels ) ) {
		return tree.levels;
	}
	return 'levels' === org.mode ? model.levels : [];
}

/**
 * The types of a replaced tree (kept from the model in type mode when the tree has none).
 *
 * @param {Object} tree  Tree.
 * @param {Object} org   Organisation.
 * @param {Object} model Model.
 * @return {Array} Types.
 */
function typesOf( tree, org, model ) {
	if ( Array.isArray( tree.types ) ) {
		return tree.types.map( ( t ) => ( {
			...t,
			children: [ ...( t.children || [] ) ],
		} ) );
	}
	return 'types' === org.mode ? model.types : [];
}

/**
 * The IDs whose rows differ between two models (added, removed or changed in a field the tree shows).
 *
 * @param {import('./contract').Model} before Before.
 * @param {import('./contract').Model} after  After.
 * @return {Set<*>} IDs.
 */
export function changedIds( before, after ) {
	const out = new Set();
	const fields = [
		'parent_id',
		'position',
		'state',
		'name',
		'address',
		'type_id',
		'seat_limit',
		'ui_template',
	];
	const a = new Map( before.units.map( ( u ) => [ u.id, u ] ) );
	const b = new Map( after.units.map( ( u ) => [ u.id, u ] ) );
	a.forEach( ( u, id ) => {
		const v = b.get( id );
		if ( ! v ) {
			out.add( id );
			return;
		}
		if (
			fields.some( ( f ) => ( u[ f ] ?? null ) !== ( v[ f ] ?? null ) ) ||
			managerKey( u ) !== managerKey( v )
		) {
			out.add( id );
		}
	} );
	b.forEach( ( v, id ) => {
		if ( ! a.has( id ) ) {
			out.add( id );
		}
	} );
	const ta = new Map(
		( before.types || [] ).map( ( t ) => [ t.id, JSON.stringify( t ) ] )
	);
	const tb = new Map(
		( after.types || [] ).map( ( t ) => [ t.id, JSON.stringify( t ) ] )
	);
	new Set( [ ...ta.keys(), ...tb.keys() ] ).forEach( ( id ) => {
		if ( ta.get( id ) !== tb.get( id ) ) {
			out.add( 'type:' + id );
		}
	} );
	const orgKey = ( m ) =>
		JSON.stringify( [
			m.structure,
			m.levels,
			m.org && m.org.words,
			m.org && m.org.presets,
			m.org && m.org.ui_template,
			m.org && m.org.managers,
		] );
	if ( orgKey( before ) !== orgKey( after ) ) {
		out.add( 'org' );
	}
	return out;
}

/**
 * A comparable key of a unit's managers.
 *
 * @param {Object} u Unit.
 * @return {string} Key.
 */
function managerKey( u ) {
	return ( u.managers || [] )
		.map( ( m ) => m.assignment_id || m.user_id )
		.join( ',' );
}

/** The fields of an op that may name a unit, a type or a tmp. */
const REF_FIELDS = [ 'id', 'parent', 'unit', 'type_id' ];

/**
 * Ops with tmp references replaced by IDs (after an earlier step's answer).
 *
 * @param {Array<import('./contract').Op>} ops Ops.
 * @param {Object<string, number>}         ids tmp → id.
 * @return {Array<import('./contract').Op>} Ops.
 */
export function remapOps( ops, ids ) {
	if ( ! ids || ! Object.keys( ids ).length ) {
		return ops;
	}
	const map = ( v ) =>
		'string' === typeof v && Object.prototype.hasOwnProperty.call( ids, v )
			? ids[ v ]
			: v;
	return ops.map( ( op ) => {
		const out = { ...op };
		REF_FIELDS.forEach( ( f ) => {
			if ( undefined !== out[ f ] ) {
				out[ f ] = map( out[ f ] );
			}
		} );
		[ 'ids', 'parents', 'children' ].forEach( ( f ) => {
			if ( Array.isArray( out[ f ] ) ) {
				out[ f ] = out[ f ].map( map );
			}
		} );
		if ( out.expect && 'object' === typeof out.expect ) {
			const expect = { ...out.expect };
			[ 'parent', 'type_id' ].forEach( ( f ) => {
				if ( undefined !== expect[ f ] ) {
					expect[ f ] = map( expect[ f ] );
				}
			} );
			if ( Array.isArray( expect.ids ) ) {
				expect.ids = expect.ids.map( map );
			}
			out.expect = expect;
		}
		return out;
	} );
}

/**
 * The node IDs an op list touches (units and types), for the undo stack (SB-D15).
 *
 * @param {Array<import('./contract').Op>} ops Ops.
 * @return {Array<*>} IDs.
 */
export function touchedBy( ops ) {
	const out = new Set();
	( ops || [] ).forEach( ( op ) => {
		const name = String( op.op || '' );
		if ( name.startsWith( 'type.' ) ) {
			[ op.id, op.tmp ]
				.concat( op.ids || [], op.parents || [] )
				.forEach( ( id ) => {
					if ( undefined !== id && null !== id ) {
						out.add( 'type:' + id );
					}
				} );
			return;
		}
		if ( ! name.startsWith( 'unit.' ) && ! name.startsWith( 'role.' ) ) {
			out.add( 'org' );
			return;
		}
		[ 'id', 'parent', 'unit', 'tmp' ].forEach( ( f ) => {
			if ( undefined !== op[ f ] && null !== op[ f ] ) {
				out.add( op[ f ] );
			}
		} );
		if ( Array.isArray( op.ids ) ) {
			op.ids.forEach( ( id ) => out.add( id ) );
		}
		if ( op.expect && undefined !== op.expect.parent ) {
			out.add( op.expect.parent );
		}
	} );
	return Array.from( out );
}
