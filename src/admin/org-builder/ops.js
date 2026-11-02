/**
 * Step builders and pre-checks (SB-T; STRUCTURE-BUILDER-PLAN §2.3–§2.5, §4.2): every user action becomes ONE step
 * (one R135 request, one Undo entry) with the ops, the `expect` values the client saw (SB-D07), a label and the
 * sentence the live region says once saved. Drops and keyboard moves are pre-checked here from the model (cycle,
 * depth, type rules incl. "move and make it a X", level flags, pools, permissions); the server re-checks under the
 * lock. The paste-a-list parser lives here too. Pure functions.
 */
/* eslint-disable no-bitwise -- FLAGS are bit masks (Orgs\Level::ALLOWS_*). */
import { __, _n, sprintf } from '@wordpress/i18n';
import { FLAGS } from './contract';
import {
	ACTIVE,
	ancestorsOf,
	applyOps,
	childTypesOf,
	childrenOf,
	flagsOf,
	heightOf,
	holdsOf,
	isInSubtree,
	kindOf,
	levelOf,
	poolAbove,
	subtreeIds,
	typeOf,
	unitOf,
} from './model';

let tmpCount = 0;

/**
 * A new temporary ID, unique in the page (R135 `tmp`: /^[A-Za-z0-9_-]{1,32}$/).
 *
 * @param {string} [prefix] 'n' (unit) or 't' (type).
 * @return {string} tmp.
 */
export function newTmp( prefix = 'n' ) {
	tmpCount += 1;
	return (
		prefix +
		Date.now().toString( 36 ).slice( -6 ) +
		'_' +
		tmpCount.toString( 36 )
	);
}

/**
 * A unit's name for sentences (the organisation's for the root; "New unit" when empty).
 *
 * @param {import('./contract').Model}    model Model.
 * @param {import('./contract').UnitNode} unit  Unit.
 * @return {string} Name.
 */
export function nameOf( model, unit ) {
	if ( ! unit ) {
		return '';
	}
	if ( 0 === unit.depth ) {
		return (
			( model.org && model.org.name ) ||
			__( 'Organisation', 'rooster-lms' )
		);
	}
	return unit.name || __( '(no name)', 'rooster-lms' );
}

/**
 * The top-most of a set of units (a selected unit whose ancestor is also selected moves with it).
 *
 * @param {import('./contract').Model} model Model.
 * @param {Array<*>}                   ids   IDs.
 * @return {Array<*>} IDs in tree order.
 */
export function topMost( model, ids ) {
	const set = new Set(
		ids.filter( ( id ) => {
			const unit = unitOf( model, id );
			return unit && unit.depth > 0;
		} )
	);
	const order = new Map( model.units.map( ( u, i ) => [ u.id, i ] ) );
	return ids
		.filter( ( id ) => {
			const unit = unitOf( model, id );
			return (
				unit &&
				unit.depth > 0 &&
				! ancestorsOf( model, id ).some( ( a ) => set.has( a.id ) )
			);
		} )
		.filter( ( id, i, all ) => all.indexOf( id ) === i )
		.sort( ( a, b ) => order.get( a ) - order.get( b ) );
}

/* -------------------------------------------------------------------------------------------------------------
 * Messages.
 * ----------------------------------------------------------------------------------------------------------- */

/**
 * The sentence of a REST refusal reason (§2.10) or of a client pre-check.
 *
 * @param {string} reason Reason.
 * @param {Object} [data] {name, count, uses, …}.
 * @return {string} Message.
 */
export function reasonMessage( reason, data = {} ) {
	const name = data.name || __( 'this unit', 'rooster-lms' );
	switch ( reason ) {
		case 'name':
			return __( 'Give it a name.', 'rooster-lms' );
		case 'seats':
		case 'unit_seats':
			return __(
				'Not enough seats in the pool for that.',
				'rooster-lms'
			);
		case 'depth':
			return sprintf(
				/* translators: %d: deepest level allowed. */
				__(
					'The structure can be at most %d levels deep.',
					'rooster-lms'
				),
				data.max || 6
			);
		case 'level':
			return __(
				'Units at that level cannot hold its members, managers or seat pool.',
				'rooster-lms'
			);
		case 'root':
			return __(
				'The organisation itself cannot do that.',
				'rooster-lms'
			);
		case 'apparent_root':
			return __(
				'The top of this structure stays where it is: it is moved or archived only on the organisation screens.',
				'rooster-lms'
			);
		case 'parent':
			return __(
				'The unit above is not available any more.',
				'rooster-lms'
			);
		case 'cycle':
			return __( 'A unit cannot go inside itself.', 'rooster-lms' );
		case 'set_mismatch':
			return __(
				'The units changed meanwhile; the list was refreshed.',
				'rooster-lms'
			);
		case 'has_children':
			return __( 'It still has units below it.', 'rooster-lms' );
		case 'type':
			return __(
				'That unit type does not exist any more.',
				'rooster-lms'
			);
		case 'type_children':
			return __( 'That kind of unit cannot go there.', 'rooster-lms' );
		case 'type_flags':
			return __(
				'That type does not allow what this unit holds (members, managers or a seat pool).',
				'rooster-lms'
			);
		case 'type_in_use':
			return data.count
				? sprintf(
						/* translators: %d: number of units. */
						_n(
							'%d unit uses it: change its type first.',
							'%d units use it: change their type first.',
							data.count,
							'rooster-lms'
						),
						data.count
				  )
				: __(
						'Units use this type: change their type first.',
						'rooster-lms'
				  );
		case 'type_rule':
			return __(
				'The unit types would break their own rules.',
				'rooster-lms'
			);
		case 'pool':
			return __(
				'The seat pools would not fit in the pool above.',
				'rooster-lms'
			);
		case 'map':
			return __( 'Some units have no type to map to.', 'rooster-lms' );
		case 'chain':
			return __(
				'Levels need a single chain of unit types.',
				'rooster-lms'
			);
		case 'word':
			return __( 'That word is not valid.', 'rooster-lms' );
		case 'in_use':
			return data.uses
				? sprintf(
						/* translators: 1: unit name, 2: what it holds ("3 members"). */
						__(
							'%1$s now has %2$s — archive it instead?',
							'rooster-lms'
						),
						name,
						data.uses
				  )
				: sprintf(
						/* translators: %s: unit name. */
						__(
							'%s is in use now — archive it instead?',
							'rooster-lms'
						),
						name
				  );
		case 'conflict':
			return __(
				'Someone else changed this meanwhile; your step was not applied.',
				'rooster-lms'
			);
		case 'cascade_too_big':
			return sprintf(
				/* translators: %d: number of units. */
				__(
					'That branch has %d units: archive it branch by branch.',
					'rooster-lms'
				),
				data.count || 0
			);
		case 'not_a_member':
			return __(
				'That person is not a member of the organisation.',
				'rooster-lms'
			);
		case 'not_built':
			return __( 'This step is not available yet.', 'rooster-lms' );
		case 'forbidden':
			return __( 'You may not do that here.', 'rooster-lms' );
		case 'not_found':
			return __(
				'That unit is gone or outside what you manage; the tree was refreshed.',
				'rooster-lms'
			);
		case 'network':
			return __( 'No connection to the site.', 'rooster-lms' );
		default:
			return __( 'The step was refused.', 'rooster-lms' );
	}
}

/* -------------------------------------------------------------------------------------------------------------
 * Step builders.
 * ----------------------------------------------------------------------------------------------------------- */

/**
 * The default name of a new unit ("New Department"; "New unit" without a type or level word).
 *
 * @param {import('./contract').Model} model  Model.
 * @param {*}                          typeId Type (type mode).
 * @param {number}                     depth  Its depth (levels mode).
 * @return {string} Name.
 */
export function defaultName( model, typeId, depth ) {
	let word = '';
	if ( 'types' === model.structure ) {
		const type = typeOf( model, typeId );
		word = type ? type.singular : '';
	} else {
		const level = levelOf( model, depth );
		word = level ? level.singular : '';
	}
	return word
		? sprintf(
				/* translators: %s: unit type or level word ("Department"). */
				__( 'New %s', 'rooster-lms' ),
				word
		  )
		: __( 'New unit', 'rooster-lms' );
}

/**
 * The type a new child of `parentId` gets when none is chosen: the only allowed child type, else the first, else 0.
 *
 * @param {import('./contract').Model} model    Model.
 * @param {*}                          parentId Parent.
 * @return {*} Type ID (0 = none / levels mode).
 */
export function defaultChildType( model, parentId ) {
	const types = childTypesOf( model, parentId );
	return types.length ? types[ 0 ].id : 0;
}

/**
 * Create one unit.
 *
 * @param {import('./contract').Model} model    Model.
 * @param {*}                          parentId Parent.
 * @param {Object}                     fields   {name, type_id?, address?, position?, tmp?}.
 * @return {import('./contract').Step} Step.
 */
export function createStep( model, parentId, fields ) {
	const tmp = fields.tmp || newTmp();
	const op = { op: 'unit.create', tmp, parent: parentId, name: fields.name };
	if ( fields.type_id ) {
		op.type_id = fields.type_id;
	}
	if ( fields.address ) {
		op.address = fields.address;
	}
	if ( fields.position ) {
		op.position = fields.position;
	}
	const parent = unitOf( model, parentId );
	return {
		label: sprintf(
			/* translators: %s: unit name. */
			__( 'Add %s', 'rooster-lms' ),
			fields.name
		),
		ops: [ op ],
		tmp,
		announce: sprintf(
			/* translators: 1: unit name, 2: parent unit name. */
			__( '%1$s added under %2$s.', 'rooster-lms' ),
			fields.name,
			nameOf( model, parent )
		),
	};
}

/**
 * Rename a unit and/or change its address; null when nothing changes. Consecutive renames of one unit coalesce.
 *
 * @param {import('./contract').Model} model  Model.
 * @param {*}                          id     Unit.
 * @param {Object}                     fields {name?, address?}.
 * @return {import('./contract').Step|null} Step.
 */
export function renameStep( model, id, fields ) {
	const unit = unitOf( model, id );
	if ( ! unit ) {
		return null;
	}
	const op = { op: 'unit.rename', id };
	const expect = {};
	if ( 'string' === typeof fields.name && fields.name !== unit.name ) {
		op.name = fields.name;
		expect.name = unit.name;
	}
	if (
		'string' === typeof fields.address &&
		fields.address !== unit.address
	) {
		op.address = fields.address;
		expect.address = unit.address;
	}
	if ( undefined === op.name && undefined === op.address ) {
		return null;
	}
	op.expect = expect;
	const label =
		undefined !== op.name
			? sprintf(
					/* translators: %s: old unit name. */
					__( 'Rename %s', 'rooster-lms' ),
					unit.name
			  )
			: sprintf(
					/* translators: %s: unit name. */
					__( 'Edit the address of %s', 'rooster-lms' ),
					unit.name
			  );
	return {
		label,
		ops: [ op ],
		coalesce: 'rename:' + id,
		announce:
			undefined !== op.name
				? sprintf(
						/* translators: 1: old name, 2: new name. */
						__( '%1$s renamed to %2$s.', 'rooster-lms' ),
						unit.name,
						op.name
				  )
				: sprintf(
						/* translators: %s: unit name. */
						__( 'Address of %s saved.', 'rooster-lms' ),
						unit.name
				  ),
	};
}

/**
 * Move a unit up (-1) or down (+1) among its siblings (Alt+↑/↓): a reorder of the parent, coalescing with the
 * previous reorder of the same parent while it waits. Null at the edge.
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @param {number}                     delta -1 or +1.
 * @return {import('./contract').Step|null} Step.
 */
export function moveByStep( model, id, delta ) {
	const unit = unitOf( model, id );
	if ( ! unit || 0 === unit.depth || ! unit.can.move_out ) {
		return null;
	}
	const siblings = childrenOf( model, unit.parent_id ).filter(
		( u ) => u.state === ACTIVE
	);
	const index = siblings.findIndex( ( u ) => u.id === id );
	const to = index + delta;
	if ( index < 0 || to < 0 || to >= siblings.length ) {
		return null;
	}
	const old = siblings.map( ( u ) => u.id );
	const ids = [ ...old ];
	ids.splice( index, 1 );
	ids.splice( to, 0, id );
	const parent = unitOf( model, unit.parent_id );
	return {
		label:
			delta < 0
				? sprintf(
						/* translators: %s: unit name. */
						__( 'Move %s up', 'rooster-lms' ),
						unit.name
				  )
				: sprintf(
						/* translators: %s: unit name. */
						__( 'Move %s down', 'rooster-lms' ),
						unit.name
				  ),
		ops: [
			{
				op: 'unit.reorder',
				parent: unit.parent_id,
				ids,
				expect: { ids: old },
			},
		],
		coalesce: 'reorder:' + unit.parent_id,
		focus: id,
		announce: sprintf(
			/* translators: 1: unit name, 2: position, 3: number of siblings, 4: parent name. */
			__( '%1$s moved to position %2$d of %3$d in %4$s.', 'rooster-lms' ),
			unit.name,
			to + 1,
			siblings.length,
			nameOf( model, parent )
		),
	};
}

/**
 * Where a drop puts the moved units: the parent and, per unit, its position (sequentially simulated, so several units
 * keep their relative order right after one another).
 *
 * @param {import('./contract').Model} model    Model.
 * @param {*}                          targetId Row dropped on.
 * @param {string}                     zone     'before' | 'inside' | 'after'.
 * @return {{parentId: *, anchor: *, zone: string}|null} Placement.
 */
export function placementOf( model, targetId, zone ) {
	const target = unitOf( model, targetId );
	if ( ! target ) {
		return null;
	}
	if ( 'inside' === zone || 0 === target.depth ) {
		return { parentId: target.id, anchor: null, zone: 'inside' };
	}
	if ( 'before' !== zone && 'after' !== zone ) {
		return null;
	}
	return { parentId: target.parent_id, anchor: target.id, zone };
}

/**
 * The move ops for units into a placement, simulated one after another; units already in place are skipped.
 *
 * @param {import('./contract').Model} model     Model.
 * @param {Array<*>}                   ids       Top-most units.
 * @param {Object}                     placement placementOf().
 * @param {Object<*, *>}               [retype]  unit id → new type_id ("move and make it a X").
 * @return {Array<import('./contract').Op>} Ops.
 */
export function moveOps( model, ids, placement, retype = {} ) {
	let work = model;
	const ops = [];
	let previous = null;
	ids.forEach( ( id ) => {
		const unit = unitOf( work, id );
		if ( ! unit ) {
			return;
		}
		const siblings = childrenOf( work, placement.parentId ).filter(
			( u ) => u.id !== id && u.state === ACTIVE
		);
		let position;
		if ( null !== previous ) {
			position = siblings.findIndex( ( u ) => u.id === previous ) + 2;
		} else if ( 'inside' === placement.zone ) {
			position = siblings.length + 1;
		} else {
			const index = siblings.findIndex(
				( u ) => u.id === placement.anchor
			);
			position = index + ( 'before' === placement.zone ? 1 : 2 );
		}
		const current =
			childrenOf( work, unit.parent_id )
				.filter( ( u ) => u.state === ACTIVE )
				.findIndex( ( u ) => u.id === id ) + 1;
		const typeId = undefined !== retype[ id ] ? retype[ id ] : undefined;
		previous = id;
		if (
			unit.parent_id === placement.parentId &&
			current === position &&
			undefined === typeId
		) {
			return;
		}
		// expect = the values before the batch (the server checks every expect before it runs the ops).
		const before = unitOf( model, id );
		const op = {
			op: 'unit.move',
			id,
			parent: placement.parentId,
			position,
			expect: {
				parent: before.parent_id,
				position: before.position,
				type_id: before.type_id,
			},
		};
		if ( undefined !== typeId ) {
			op.type_id = typeId;
		}
		ops.push( op );
		work = applyOps( work, [ op ] );
	} );
	return ops;
}

/**
 * Whether units may go under a new parent, and how (§2.3): permissions, cycle, depth, the level flags (levels mode),
 * the type rules (type mode, with "move and make it a X" when exactly one allowed child type fits), the pools.
 *
 * @param {import('./contract').Model} model    Model.
 * @param {Array<*>}                   ids      Top-most units.
 * @param {*}                          parentId New parent.
 * @return {{ok: boolean, reason?: string, message?: string, retype?: Object, retypeLabel?: string}} Verdict.
 */
export function checkMove( model, ids, parentId ) {
	const parent = unitOf( model, parentId );
	if ( ! parent || ! ids.length ) {
		return {
			ok: false,
			reason: 'parent',
			message: reasonMessage( 'parent' ),
		};
	}
	if ( parent.context || ! parent.can.add ) {
		return {
			ok: false,
			reason: 'forbidden',
			message: sprintf(
				/* translators: %s: unit name. */
				__( 'You cannot add units under %s.', 'rooster-lms' ),
				nameOf( model, parent )
			),
		};
	}
	const retype = {};
	let retypeLabel = '';
	for ( const id of ids ) {
		const unit = unitOf( model, id );
		if ( ! unit ) {
			return {
				ok: false,
				reason: 'not_found',
				message: reasonMessage( 'not_found' ),
			};
		}
		const name = nameOf( model, unit );
		if ( 0 === unit.depth ) {
			return {
				ok: false,
				reason: 'root',
				message: reasonMessage( 'root' ),
			};
		}
		if ( ! unit.can.move_out ) {
			const above = unitOf( model, unit.parent_id );
			return {
				ok: false,
				reason: 'forbidden',
				message: sprintf(
					/* translators: 1: unit name, 2: the unit above it. */
					__(
						'Only the managers above %2$s can move %1$s.',
						'rooster-lms'
					),
					name,
					nameOf( model, above )
				),
			};
		}
		if ( id === parentId || isInSubtree( model, id, parentId ) ) {
			return {
				ok: false,
				reason: 'cycle',
				message: sprintf(
					/* translators: %s: unit name. */
					__( 'Cannot move %s into itself.', 'rooster-lms' ),
					name
				),
			};
		}
		const depth = parent.depth + 1;
		if ( depth + heightOf( model, id ) > model.maxDepth ) {
			return {
				ok: false,
				reason: 'depth',
				message: sprintf(
					/* translators: 1: unit name, 2: deepest level allowed. */
					__(
						'Cannot move %1$s there: the structure would be deeper than %2$d levels.',
						'rooster-lms'
					),
					name,
					model.maxDepth
				),
			};
		}
		if ( 'levels' === model.structure ) {
			const shift = depth - unit.depth;
			for ( const sub of subtreeIds( model, id ) ) {
				const node = unitOf( model, sub );
				const level = levelOf( model, node.depth + shift );
				if ( shift && model.levels.length && ! level ) {
					return {
						ok: false,
						reason: 'depth',
						message: sprintf(
							/* translators: %s: unit name. */
							__(
								'Cannot move %s there: there is no level that deep.',
								'rooster-lms'
							),
							name
						),
					};
				}
				if (
					shift &&
					level &&
					holdsOf( node ) & ~Number( level.flags )
				) {
					return {
						ok: false,
						reason: 'level',
						message: sprintf(
							/* translators: 1: unit name, 2: level word (plural). */
							__(
								'Cannot move %1$s there: %2$s cannot hold its members, managers or seat pool.',
								'rooster-lms'
							),
							name,
							level.plural || level.singular
						),
					};
				}
			}
		} else if ( unit.type_id ) {
			const allowed = childTypesOf( model, parentId );
			if ( ! allowed.some( ( t ) => t.id === unit.type_id ) ) {
				const fit = allowed.filter( ( t ) =>
					fitsType( model, unit, t )
				);
				const kind = kindOf( model, unit );
				if ( 1 !== fit.length ) {
					const parentKind =
						0 === parent.depth ? null : kindOf( model, parent );
					return {
						ok: false,
						reason: 'type_children',
						message:
							parentKind && parentKind.singular
								? sprintf(
										/* translators: 1: unit name, 2: parent name, 3: parent's type (singular), 4: unit's type (plural). */
										__(
											'Cannot move %1$s into %2$s: a %3$s cannot hold %4$s.',
											'rooster-lms'
										),
										name,
										nameOf( model, parent ),
										parentKind.singular,
										kind.plural || kind.singular
								  )
								: sprintf(
										/* translators: 1: unit name, 2: unit's type (plural). */
										__(
											'Cannot move %1$s to the top: %2$s cannot be at the top.',
											'rooster-lms'
										),
										name,
										kind.plural || kind.singular
								  ),
					};
				}
				retype[ id ] = fit[ 0 ].id;
				retypeLabel = fit[ 0 ].singular;
			}
		}
	}
	const pool = poolProblem( model, ids, parentId );
	if ( pool ) {
		return pool;
	}
	return Object.keys( retype ).length
		? { ok: true, retype, retypeLabel }
		: { ok: true };
}

/**
 * Whether a unit could become type `type` under its new parent: the type allows what it holds and holds its
 * children's types.
 *
 * @param {import('./contract').Model}    model Model.
 * @param {import('./contract').UnitNode} unit  Unit.
 * @param {import('./contract').TypeNode} type  Candidate.
 * @return {boolean} Whether.
 */
function fitsType( model, unit, type ) {
	if ( holdsOf( unit ) & ~Number( type.flags ) ) {
		return false;
	}
	return childrenOf( model, unit.id ).every(
		( c ) => ! c.type_id || type.children.includes( c.type_id )
	);
}

/**
 * A pool refusal the client can decide: units holding pools moved under another pool whose limit the pools below it
 * would then exceed. Null when it fits or the client cannot tell (the server decides).
 *
 * @param {import('./contract').Model} model    Model.
 * @param {Array<*>}                   ids      Units.
 * @param {*}                          parentId New parent.
 * @return {Object|null} Verdict.
 */
function poolProblem( model, ids, parentId ) {
	const host = poolAbove( model, parentId );
	if ( ! host ) {
		return null;
	}
	const moving = new Set( ids.flatMap( ( id ) => subtreeIds( model, id ) ) );
	if ( moving.has( host.id ) ) {
		return null;
	}
	const topPools = ( rootId, skip ) => {
		let sum = 0;
		const walk = ( id ) => {
			childrenOf( model, id ).forEach( ( c ) => {
				if ( skip.has( c.id ) ) {
					return;
				}
				if ( null !== c.seat_limit ) {
					sum += c.seat_limit;
				} else {
					walk( c.id );
				}
			} );
		};
		walk( rootId );
		return sum;
	};
	let incoming = 0;
	ids.forEach( ( id ) => {
		const unit = unitOf( model, id );
		if ( null !== unit.seat_limit ) {
			incoming += unit.seat_limit;
		} else {
			incoming += topPools( id, new Set() );
		}
	} );
	if ( ! incoming ) {
		return null;
	}
	const already = topPools( host.id, moving );
	if ( already + incoming > host.seat_limit ) {
		return {
			ok: false,
			reason: 'pool',
			message: sprintf(
				/* translators: 1: pool unit name, 2: its seat limit. */
				__(
					'Cannot move there: the seat pools inside %1$s would exceed its %2$d seats.',
					'rooster-lms'
				),
				nameOf( model, host ),
				host.seat_limit
			),
		};
	}
	return null;
}

/**
 * A drop (or a cut-paste, an indent, an outdent, "Move to…"): the verdict and, when allowed, the step.
 *
 * @param {import('./contract').Model} model    Model.
 * @param {Array<*>}                   ids      Units moved (any; the top-most are kept).
 * @param {*}                          targetId Row dropped on.
 * @param {string}                     zone     'before' | 'inside' | 'after'.
 * @return {{ok: boolean, reason?: string, message?: string, step?: import('./contract').Step, retypeLabel?: string, noop?: boolean}} Verdict.
 */
export function checkDrop( model, ids, targetId, zone ) {
	const moved = topMost( model, ids );
	const placement = placementOf( model, targetId, zone );
	if ( ! placement || ! moved.length ) {
		return {
			ok: false,
			reason: 'parent',
			message: reasonMessage( 'parent' ),
		};
	}
	if ( moved.includes( targetId ) ) {
		return { ok: false, noop: true, reason: 'cycle', message: '' };
	}
	const verdict = checkMove( model, moved, placement.parentId );
	if ( ! verdict.ok ) {
		return verdict;
	}
	const ops = moveOps( model, moved, placement, verdict.retype || {} );
	if ( ! ops.length ) {
		return { ok: false, noop: true, reason: '', message: '' };
	}
	return {
		ok: true,
		retypeLabel: verdict.retypeLabel || '',
		step: moveStepOf(
			model,
			moved,
			placement.parentId,
			ops,
			verdict.retypeLabel
		),
	};
}

/**
 * The step of moves (label, announcement, focus).
 *
 * @param {import('./contract').Model} model       Model.
 * @param {Array<*>}                   moved       Units.
 * @param {*}                          parentId    Parent.
 * @param {Array}                      ops         Ops.
 * @param {string}                     retypeLabel "Bar" when they become a Bar.
 * @return {import('./contract').Step} Step.
 */
function moveStepOf( model, moved, parentId, ops, retypeLabel ) {
	const after = applyOps( model, ops );
	const parent = unitOf( model, parentId );
	const first = unitOf( model, moved[ 0 ] );
	const siblings = childrenOf( after, parentId ).filter(
		( u ) => u.state === ACTIVE
	);
	const place = siblings.findIndex( ( u ) => u.id === moved[ 0 ] ) + 1;
	let label;
	let announce;
	if ( 1 === moved.length ) {
		label = sprintf(
			/* translators: %s: unit name. */
			__( 'Move %s', 'rooster-lms' ),
			first.name
		);
		announce = sprintf(
			/* translators: 1: unit name, 2: parent name, 3: position, 4: number of siblings. */
			__( '%1$s moved into %2$s, position %3$d of %4$d.', 'rooster-lms' ),
			first.name,
			nameOf( model, parent ),
			place,
			siblings.length
		);
	} else {
		label = sprintf(
			/* translators: %d: number of units. */
			_n( 'Move %d unit', 'Move %d units', moved.length, 'rooster-lms' ),
			moved.length
		);
		announce = sprintf(
			/* translators: 1: number of units, 2: parent name. */
			_n(
				'%1$d unit moved into %2$s.',
				'%1$d units moved into %2$s.',
				moved.length,
				'rooster-lms'
			),
			moved.length,
			nameOf( model, parent )
		);
	}
	if ( retypeLabel ) {
		announce +=
			' ' +
			sprintf(
				/* translators: %s: unit type ("Bar"). */
				__( 'It is a %s now.', 'rooster-lms' ),
				retypeLabel
			);
	}
	return { label, ops, announce, focus: moved[ 0 ], kind: 'move' };
}

/**
 * Indent (Alt+Shift+→): into the previous sibling as its last child.
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @return {Object} checkDrop() verdict.
 */
export function indentCheck( model, id ) {
	const unit = unitOf( model, id );
	if ( ! unit || 0 === unit.depth ) {
		return { ok: false, noop: true };
	}
	const siblings = childrenOf( model, unit.parent_id ).filter(
		( u ) => u.state === ACTIVE
	);
	const index = siblings.findIndex( ( u ) => u.id === id );
	if ( index < 1 ) {
		return {
			ok: false,
			noop: true,
			message: __(
				'There is no unit above it to go into.',
				'rooster-lms'
			),
		};
	}
	return checkDrop( model, [ id ], siblings[ index - 1 ].id, 'inside' );
}

/**
 * Outdent (Alt+Shift+←): right after its parent.
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @return {Object} checkDrop() verdict.
 */
export function outdentCheck( model, id ) {
	const unit = unitOf( model, id );
	const parent = unit ? unitOf( model, unit.parent_id ) : null;
	if ( ! unit || ! parent || 0 === parent.depth ) {
		return {
			ok: false,
			noop: true,
			message: __( 'It is already at the top.', 'rooster-lms' ),
		};
	}
	return checkDrop( model, [ id ], parent.id, 'after' );
}

/**
 * Seat pool of a unit (null clears).
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @param {number|null}                limit Seats.
 * @return {import('./contract').Step|null} Step.
 */
export function poolStep( model, id, limit ) {
	const unit = unitOf( model, id );
	if ( ! unit || unit.seat_limit === limit ) {
		return null;
	}
	return {
		label: sprintf(
			/* translators: %s: unit name. */
			__( 'Seat pool of %s', 'rooster-lms' ),
			unit.name
		),
		ops: [
			{
				op: 'unit.pool',
				id,
				seat_limit: limit,
				expect: { seat_limit: unit.seat_limit },
			},
		],
		coalesce: 'pool:' + id,
		announce:
			null === limit
				? sprintf(
						/* translators: %s: unit name. */
						__( 'Seat pool of %s removed.', 'rooster-lms' ),
						unit.name
				  )
				: sprintf(
						/* translators: 1: unit name, 2: seats. */
						__( 'Seat pool of %1$s set to %2$d.', 'rooster-lms' ),
						unit.name,
						limit
				  ),
	};
}

/**
 * Change the type of units (type mode).
 *
 * @param {import('./contract').Model} model  Model.
 * @param {Array<*>}                   ids    Units.
 * @param {*}                          typeId Type.
 * @return {import('./contract').Step|null} Step.
 */
export function typeStep( model, ids, typeId ) {
	const type = typeOf( model, typeId );
	const ops = ids
		.map( ( id ) => unitOf( model, id ) )
		.filter( ( u ) => u && u.depth > 0 && u.type_id !== typeId )
		.map( ( u ) => ( {
			op: 'unit.type',
			id: u.id,
			type_id: typeId,
			expect: { type_id: u.type_id },
		} ) );
	if ( ! ops.length || ! type ) {
		return null;
	}
	const first = unitOf( model, ops[ 0 ].id );
	return {
		label:
			1 === ops.length
				? sprintf(
						/* translators: %s: unit name. */
						__( 'Change the type of %s', 'rooster-lms' ),
						first.name
				  )
				: sprintf(
						/* translators: %d: number of units. */
						_n(
							'Change the type of %d unit',
							'Change the type of %d units',
							ops.length,
							'rooster-lms'
						),
						ops.length
				  ),
		ops,
		announce: sprintf(
			/* translators: 1: unit name or count, 2: type name. */
			__( '%1$s: now %2$s.', 'rooster-lms' ),
			1 === ops.length ? first.name : String( ops.length ),
			type.singular
		),
	};
}

/**
 * Archive units with their subtrees (the active view).
 *
 * @param {import('./contract').Model} model Model.
 * @param {Array<*>}                   ids   Units.
 * @return {import('./contract').Step|null} Step.
 */
export function archiveStep( model, ids ) {
	const top = topMost( model, ids ).filter(
		( id ) => unitOf( model, id ).can.archive
	);
	if ( ! top.length ) {
		return null;
	}
	const first = unitOf( model, top[ 0 ] );
	return {
		label:
			1 === top.length
				? sprintf(
						/* translators: %s: unit name. */
						__( 'Archive %s', 'rooster-lms' ),
						first.name
				  )
				: sprintf(
						/* translators: %d: number of units. */
						_n(
							'Archive %d unit',
							'Archive %d units',
							top.length,
							'rooster-lms'
						),
						top.length
				  ),
		ops: top.map( ( id ) => ( {
			op: 'unit.archive',
			id,
			cascade: true,
			expect: { state: 'active' },
		} ) ),
		kind: 'archive',
		removes: top,
		announce:
			1 === top.length
				? sprintf(
						/* translators: %s: unit name. */
						__( '%s archived.', 'rooster-lms' ),
						first.name
				  )
				: sprintf(
						/* translators: %d: number of units. */
						_n(
							'%d unit archived.',
							'%d units archived.',
							top.length,
							'rooster-lms'
						),
						top.length
				  ),
	};
}

/**
 * Restore an archived unit (the archived view), optionally as another type.
 *
 * @param {import('./contract').Model} model    Model.
 * @param {*}                          id       Unit.
 * @param {*}                          [typeId] Type.
 * @return {import('./contract').Step|null} Step.
 */
export function restoreStep( model, id, typeId ) {
	const unit = unitOf( model, id );
	if ( ! unit || ! unit.can.restore ) {
		return null;
	}
	const op = { op: 'unit.restore', id };
	if ( typeId ) {
		op.type_id = typeId;
	}
	return {
		label: sprintf(
			/* translators: %s: unit name. */
			__( 'Restore %s', 'rooster-lms' ),
			unit.name
		),
		ops: [ op ],
		removes: [ id ],
		announce: sprintf(
			/* translators: %s: unit name. */
			__( '%s restored.', 'rooster-lms' ),
			unit.name
		),
	};
}

/**
 * Delete an archived unit permanently (asks first; not undoable).
 *
 * @param {import('./contract').Model} model Model.
 * @param {*}                          id    Unit.
 * @return {import('./contract').Step|null} Step.
 */
export function deleteStep( model, id ) {
	const unit = unitOf( model, id );
	if ( ! unit || ! unit.can.delete ) {
		return null;
	}
	return {
		label: sprintf(
			/* translators: %s: unit name. */
			__( 'Delete %s permanently', 'rooster-lms' ),
			unit.name
		),
		ops: [ { op: 'unit.delete', id } ],
		removes: [ id ],
		announce: sprintf(
			/* translators: %s: unit name. */
			__( '%s deleted permanently.', 'rooster-lms' ),
			unit.name
		),
	};
}

/**
 * The look of units ('' = inherit).
 *
 * @param {import('./contract').Model} model Model.
 * @param {Array<*>}                   ids   Units.
 * @param {string}                     key   Look key.
 * @return {import('./contract').Step|null} Step.
 */
export function lookStep( model, ids, key ) {
	const ops = ids
		.map( ( id ) => unitOf( model, id ) )
		.filter( ( u ) => u && u.depth > 0 && ( u.ui_template || '' ) !== key )
		.map( ( u ) => ( {
			op: 'unit.look',
			id: u.id,
			ui_template: key,
			expect: { ui_template: u.ui_template || '' },
		} ) );
	if ( ! ops.length ) {
		return null;
	}
	const look = model.looks.find( ( l ) => l.key === key );
	const first = unitOf( model, ops[ 0 ].id );
	return {
		label: sprintf(
			/* translators: %s: unit name or a count. */
			__( 'Look of %s', 'rooster-lms' ),
			1 === ops.length ? first.name : String( ops.length )
		),
		ops,
		announce: look
			? sprintf(
					/* translators: 1: unit name, 2: look name. */
					__( '%1$s now uses the look %2$s.', 'rooster-lms' ),
					1 === ops.length ? first.name : String( ops.length ),
					look.label
			  )
			: sprintf(
					/* translators: %s: unit name. */
					__( '%s now inherits its look.', 'rooster-lms' ),
					1 === ops.length ? first.name : String( ops.length )
			  ),
	};
}

/**
 * The organisation's look.
 *
 * @param {import('./contract').Model} model Model.
 * @param {string}                     key   Look key ('' = the site's).
 * @return {import('./contract').Step|null} Step.
 */
export function orgLookStep( model, key ) {
	if ( ( model.org.ui_template || '' ) === key ) {
		return null;
	}
	return {
		label: __( 'Look of the organisation', 'rooster-lms' ),
		ops: [ { op: 'org.look', ui_template: key } ],
		announce: __( 'Look of the organisation saved.', 'rooster-lms' ),
	};
}

/**
 * Prepends `mode.types` when the organisation is in levels mode (SB-D16): a step that needs unit types switches by
 * itself; the server answers the undo with `mode.levels` when the shape allows.
 *
 * @param {import('./contract').Model} model Model.
 * @param {import('./contract').Step}  step  Step.
 * @return {import('./contract').Step} Step.
 */
export function withTypesMode( model, step ) {
	if (
		'levels' !== model.structure ||
		! step ||
		step.ops.some( ( o ) => 'mode.types' === o.op )
	) {
		return step;
	}
	return {
		...step,
		ops: [ { op: 'mode.types' } ].concat( step.ops ),
		switchesMode: true,
	};
}

/* -------------------------------------------------------------------------------------------------------------
 * Paste a list.
 * ----------------------------------------------------------------------------------------------------------- */

/**
 * Parses a pasted list: one unit per line; each leading tab or two spaces = one level deeper (never more than one
 * level below the line above); bullets ("-", "*", "•", "1.", "a)") and blank lines dropped.
 *
 * @param {string} text  Text.
 * @param {number} [max] Most lines (max_paste).
 * @return {{lines: Array<{name: string, depth: number}>, truncated: number}} Lines (depth 0 = directly under the parent).
 */
export function parsePasteList( text, max = 100 ) {
	const lines = [];
	let truncated = 0;
	let previous = -1;
	let base = null;
	String( text || '' )
		.replace( /\r\n?/g, '\n' )
		.split( '\n' )
		.forEach( ( raw ) => {
			const match = /^([\t ]*)(.*)$/.exec(
				raw.replace( /\u00a0/g, ' ' )
			);
			const indent = match[ 1 ]
				.replace( / {2}/g, '\t' )
				.replace( / /g, '' ).length;
			const name = match[ 2 ]
				.replace( /^(?:[-*•‣◦▪–]|\d{1,3}[.)]|[a-zA-Z][.)])\s+/u, '' )
				.replace( /\s+/g, ' ' )
				.trim();
			if ( '' === name ) {
				return;
			}
			if ( null === base ) {
				base = indent;
			}
			let depth = Math.max( 0, indent - base );
			depth = Math.min( depth, previous + 1 );
			if ( lines.length >= max ) {
				truncated += 1;
				return;
			}
			lines.push( { name, depth } );
			previous = depth;
		} );
	return { lines, truncated };
}

/**
 * The step of a pasted list under a parent: one create per line, parents as tmps of earlier lines, types per line
 * (given, else the parent's default child type).
 *
 * @param {import('./contract').Model}                        model    Model.
 * @param {*}                                                 parentId Parent.
 * @param {Array<{name: string, depth: number, type_id?: *}>} lines    Lines.
 * @return {{ok: boolean, step?: import('./contract').Step, message?: string}} Verdict.
 */
export function pasteStep( model, parentId, lines ) {
	const parent = unitOf( model, parentId );
	if ( ! parent || ! parent.can.add ) {
		return { ok: false, message: reasonMessage( 'forbidden' ) };
	}
	const list = ( lines || [] ).filter( ( l ) => l && l.name );
	if ( ! list.length ) {
		return {
			ok: false,
			message: __( 'The list is empty.', 'rooster-lms' ),
		};
	}
	if ( list.length > model.limits.max_paste ) {
		return {
			ok: false,
			message: sprintf(
				/* translators: %d: most lines. */
				__( 'Paste at most %d lines at a time.', 'rooster-lms' ),
				model.limits.max_paste
			),
		};
	}
	const deepest = list.reduce( ( m, l ) => Math.max( m, l.depth || 0 ), 0 );
	if ( parent.depth + 1 + deepest > model.maxDepth ) {
		return {
			ok: false,
			message: reasonMessage( 'depth', { max: model.maxDepth } ),
		};
	}
	const stack = [];
	const ops = [];
	let work = model;
	list.forEach( ( line ) => {
		const depth = Math.min( line.depth || 0, stack.length );
		const parentRef = 0 === depth ? parentId : stack[ depth - 1 ];
		const tmp = newTmp();
		const typeId =
			undefined !== line.type_id && null !== line.type_id
				? line.type_id
				: defaultChildType( work, parentRef );
		const op = {
			op: 'unit.create',
			tmp,
			parent: parentRef,
			name: line.name,
		};
		if ( typeId ) {
			op.type_id = typeId;
		}
		ops.push( op );
		work = applyOps( work, [ op ] );
		stack.length = depth;
		stack.push( tmp );
	} );
	return {
		ok: true,
		step: {
			label: sprintf(
				/* translators: %d: number of units. */
				_n( 'Add %d unit', 'Add %d units', ops.length, 'rooster-lms' ),
				ops.length
			),
			ops,
			announce: sprintf(
				/* translators: 1: number of units, 2: parent name. */
				_n(
					'%1$d unit added under %2$s.',
					'%1$d units added under %2$s.',
					ops.length,
					'rooster-lms'
				),
				ops.length,
				nameOf( model, parent )
			),
			focus: ops[ 0 ].tmp,
		},
	};
}

/**
 * Whether a FLAGS mask allows a bit.
 *
 * @param {number} flags Mask.
 * @param {number} bit   FLAGS bit.
 * @return {boolean} Whether.
 */
export function allows( flags, bit ) {
	return 0 !== ( Number( flags ) & bit );
}

/**
 * Whether a unit's type or level allows a seat pool (the "Seat pool…" item).
 *
 * @param {import('./contract').Model}    model Model.
 * @param {import('./contract').UnitNode} unit  Unit.
 * @return {boolean} Whether.
 */
export function allowsPool( model, unit ) {
	return allows( flagsOf( model, unit ), FLAGS.WALLET );
}
