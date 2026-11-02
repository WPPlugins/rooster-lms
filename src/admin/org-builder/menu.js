/**
 * The right-click menu (SB-T; STRUCTURE-BUILDER-PLAN §2.4, §7): opened by right-click, the Menu key, Shift+F10, a long
 * press (touch) or the row's "⋯" button. ARIA menu pattern: role menu / menuitem / menuitemcheckbox, submenus, roving
 * focus, type-ahead, Escape gives the focus back to the row; items the viewer may not do are shown disabled with the
 * reason as their description; items that cannot apply are hidden; shortcut hints at the right. Free's items per node
 * kind are built here and go through contract.js menuItems() (filter rooster_lms.builder.menu) so add-ons add theirs.
 */
/* eslint-disable no-bitwise -- FLAGS are bit masks (Orgs\Level::ALLOWS_*). */
import { __, _x, sprintf } from '@wordpress/i18n';
import { FLAGS, menuItems } from './contract';
import { childTypesOf, childrenOf, levelOf, lookOf, unitOf } from './model';
import { allowsPool, nameOf } from './ops';
import { Menu } from '../kit/menu';
import { byName } from './collate';
import { managerTitle, managersAndRoles } from './titles';

// SB-FX: the long press moved to long-press.js (the tree loads it with the main chunk); re-exported for callers.
export { createLongPress } from './long-press';
// W2 cb0: the menu component lives in the shared kit (src/admin/kit/menu.js), unchanged.
export { Menu, placeMenu } from '../kit/menu';

/* -------------------------------------------------------------------------------------------------------------
 * Free's items.
 * ----------------------------------------------------------------------------------------------------------- */

/**
 * Free's menu items for a node (before the filter). `api.actions` (app.js) runs them.
 *
 * @param {import('./contract').Node}       node Node.
 * @param {import('./contract').BuilderApi} api  Context.
 * @return {Array<import('./contract').MenuItem>} Items.
 */
export function freeMenu( node, api ) {
	if ( ! node || ! api || ! api.model ) {
		return [];
	}
	if ( 'type' === node.kind ) {
		return typeMenu( node, api );
	}
	if ( 'org' === node.kind ) {
		return orgMenu( node, api );
	}
	if ( 'unit' === node.kind ) {
		return 'archived' === api.model.view
			? archivedMenu( node, api )
			: unitMenu( node, api );
	}
	return [];
}

/**
 * "Add ▸" items for a parent: one per allowed child type (type mode), else one "Add <level>" / "Add unit".
 *
 * @param {import('./contract').Model}    model  Model.
 * @param {import('./contract').UnitNode} parent Parent.
 * @param {Object}                        api    Context.
 * @return {import('./contract').MenuItem|null} Item.
 */
function addItem( model, parent, api ) {
	const can = parent.can.add
		? true
		: sprintf(
				/* translators: %s: unit name. */
				__( 'You cannot add units under %s.', 'rooster-lms' ),
				nameOf( model, parent )
		  );
	if ( 'types' === model.structure && model.types.length ) {
		const types = childTypesOf( model, parent.id );
		if ( ! types.length ) {
			return null;
		}
		if ( 1 === types.length ) {
			return {
				id: 'add',
				section: 'add',
				label: sprintf(
					/* translators: %s: unit type ("Department"). */
					__( 'Add %s', 'rooster-lms' ),
					types[ 0 ].singular
				),
				shortcut: 'Ctrl+Enter',
				can: () => can,
				run: () => api.actions.addChild( parent.id, types[ 0 ].id ),
			};
		}
		return {
			id: 'add',
			section: 'add',
			label: __( 'Add', 'rooster-lms' ),
			shortcut: 'Ctrl+Enter',
			can: () => can,
			// SB-FX: every picker alphabetical in the viewer's language (plan §1c).
			children: byName( types, ( t ) => t.singular, model ).map(
				( t ) => ( {
					id: 'add-' + t.id,
					section: 'add',
					label: t.singular,
					can: () => can,
					run: () => api.actions.addChild( parent.id, t.id ),
				} )
			),
		};
	}
	if ( parent.depth + 1 > model.maxDepth ) {
		return null;
	}
	const level = levelOf( model, parent.depth + 1 );
	if ( 'levels' === model.structure && model.levels.length && ! level ) {
		return null;
	}
	return {
		id: 'add',
		section: 'add',
		label: level
			? sprintf(
					/* translators: %s: level word ("Department"). */
					__( 'Add %s', 'rooster-lms' ),
					level.singular
			  )
			: __( 'Add unit', 'rooster-lms' ),
		shortcut: 'Ctrl+Enter',
		can: () => can,
		run: () => api.actions.addChild( parent.id, 0 ),
	};
}

/**
 * The look submenu.
 *
 * @param {Object}   api          Context.
 * @param {string}   current      The node's own key ('' = inherits).
 * @param {string}   inherited    The label of what it inherits.
 * @param {*}        can          true or a reason.
 * @param {Function} pick         ( key ).
 * @param {string}   inheritLabel Label of the "inherit" item.
 * @return {import('./contract').MenuItem} Item.
 */
function lookItem( api, current, inherited, can, pick, inheritLabel ) {
	return {
		id: 'look',
		section: 'look',
		label: _x( 'Look', 'UI template', 'rooster-lms' ),
		capability: 'looks',
		can: () => can,
		children: [
			{
				id: 'look-inherit',
				section: 'look',
				label: sprintf( inheritLabel, inherited ),
				checked: ! current,
				can: () => can,
				run: () => pick( '' ),
			},
		].concat(
			byName( api.model.looks || [], ( l ) => l.label, api.model ).map(
				( l ) => ( {
					id: 'look-' + l.key,
					section: 'look',
					label: l.label,
					checked: current === l.key,
					can: () => can,
					run: () => pick( l.key ),
				} )
			)
		),
	};
}

/**
 * The label of a look key.
 *
 * @param {import('./contract').Model} model Model.
 * @param {string}                     key   Key ('' = the site's).
 * @return {string} Label.
 */
export function lookLabel( model, key ) {
	const look = ( model.looks || [] ).find( ( l ) => l.key === key );
	if ( look ) {
		return look.label;
	}
	return key || __( 'the site’s look', 'rooster-lms' );
}

/**
 * A unit's items (active view).
 *
 * @param {import('./contract').Node}       node Node.
 * @param {import('./contract').BuilderApi} api  Context.
 * @return {Array<import('./contract').MenuItem>} Items.
 */
function unitMenu( node, api ) {
	const model = api.model;
	const unit = unitOf( model, node.id );
	if ( ! unit || unit.context ) {
		return [];
	}
	const a = api.actions;
	const name = nameOf( model, unit );
	const above = unitOf( model, unit.parent_id );
	const multi = api.selection.length > 1 && api.selection.includes( unit.id );
	const ids = multi ? api.selection : [ unit.id ];
	const notAbove = sprintf(
		/* translators: 1: unit name, 2: the unit above it. */
		__( 'Only the managers above %2$s can move %1$s.', 'rooster-lms' ),
		name,
		nameOf( model, above )
	);
	const canMove = unit.can.move_out ? true : notAbove;
	const siblings = childrenOf( model, unit.parent_id );
	const index = siblings.findIndex( ( u ) => u.id === unit.id );
	const edge = ( ok, reason ) => {
		if ( true !== canMove ) {
			return canMove;
		}
		return ok ? true : reason;
	};
	const items = [];
	const add = addItem( model, unit, api );
	if ( add ) {
		items.push( add );
		items.push( {
			id: 'add-several',
			section: 'add',
			label: __( 'Add several…', 'rooster-lms' ),
			shortcut: 'Ctrl+Shift+Enter',
			capability: 'paste',
			can: add.can,
			run: () => a.addSeveral( unit.id ),
		} );
	}
	const canRename = unit.can.rename
		? true
		: __( 'Only the managers above it can rename it.', 'rooster-lms' );
	items.push(
		{
			id: 'rename',
			section: 'edit',
			label: __( 'Rename', 'rooster-lms' ),
			shortcut: 'F2',
			can: () => canRename,
			run: () => a.rename( unit.id, 'name' ),
		},
		// SB-FIX UX-4: a template's sections have no address.
		...( 'template' === model.mode
			? []
			: [
					{
						id: 'address',
						section: 'edit',
						label: __( 'Edit address', 'rooster-lms' ),
						can: () => canRename,
						run: () => a.rename( unit.id, 'address' ),
					},
			  ] ),
		{
			id: 'move-to',
			section: 'move',
			label: multi
				? sprintf(
						/* translators: %d: number of units. */
						__( 'Move %d units to…', 'rooster-lms' ),
						ids.length
				  )
				: __( 'Move to…', 'rooster-lms' ),
			shortcut: 'Ctrl+Shift+M',
			can: () => canMove,
			run: () => a.moveTo( ids ),
		},
		{
			id: 'move-up',
			section: 'move',
			label: __( 'Move up', 'rooster-lms' ),
			shortcut: 'Alt+↑',
			can: () =>
				edge( index > 0, __( 'It is already first.', 'rooster-lms' ) ),
			run: () => a.moveBy( unit.id, -1 ),
		},
		{
			id: 'move-down',
			section: 'move',
			label: __( 'Move down', 'rooster-lms' ),
			shortcut: 'Alt+↓',
			can: () =>
				edge(
					index < siblings.length - 1,
					__( 'It is already last.', 'rooster-lms' )
				),
			run: () => a.moveBy( unit.id, 1 ),
		},
		{
			id: 'indent',
			section: 'move',
			label: __( 'Move in', 'rooster-lms' ),
			shortcut: 'Alt+Shift+→',
			can: () =>
				edge(
					index > 0,
					__( 'There is no unit above it to go into.', 'rooster-lms' )
				),
			run: () => a.indent( unit.id ),
		},
		{
			id: 'outdent',
			section: 'move',
			label: __( 'Move out', 'rooster-lms' ),
			shortcut: 'Alt+Shift+←',
			can: () =>
				edge(
					above && above.depth > 0,
					__( 'It is already at the top.', 'rooster-lms' )
				),
			run: () => a.outdent( unit.id ),
		},
		{
			id: 'cut',
			section: 'move',
			label: __( 'Cut', 'rooster-lms' ),
			shortcut: 'Ctrl+X',
			can: () => canMove,
			run: () => a.cut( ids ),
		}
	);
	if ( api.clipboard && api.clipboard.length ) {
		items.push(
			{
				id: 'paste-inside',
				section: 'move',
				label: __( 'Paste inside', 'rooster-lms' ),
				shortcut: 'Ctrl+V',
				run: () => a.paste( unit.id, 'inside' ),
			},
			{
				id: 'paste-after',
				section: 'move',
				label: __( 'Paste after', 'rooster-lms' ),
				shortcut: 'Ctrl+Shift+V',
				run: () => a.paste( unit.id, 'after' ),
			}
		);
	}
	if ( 'types' === model.structure && model.types.length ) {
		const allowed = above ? childTypesOf( model, above.id ) : [];
		if (
			allowed.length > 1 ||
			( allowed.length &&
				! allowed.some( ( t ) => t.id === unit.type_id ) )
		) {
			const canType = unit.can.type
				? true
				: __(
						'Only the managers above it can change its type.',
						'rooster-lms'
				  );
			items.push( {
				id: 'type',
				section: 'edit',
				label: __( 'Change type', 'rooster-lms' ),
				can: () => canType,
				children: byName( allowed, ( t ) => t.singular, model ).map(
					( t ) => ( {
						id: 'type-' + t.id,
						section: 'edit',
						label: t.singular,
						checked: t.id === unit.type_id,
						can: () => canType,
						run: () => a.changeType( ids, t.id ),
					} )
				),
			} );
		}
	}
	items.push( {
		id: 'allows',
		section: 'allows',
		label: __( 'What it allows…', 'rooster-lms' ),
		run: () => a.openPanel( 'allows', unit.id ),
	} );
	const canRoles = unit.can.roles
		? true
		: __( 'Only its managers and those above can do that.', 'rooster-lms' );
	items.push(
		{
			id: 'people',
			section: 'people',
			// SB-SL (§1c): "Hotel managers and roles…" — the unit's type names its managers.
			label: managersAndRoles( managerTitle( model, unit ) ) + '…',
			capability: 'people',
			can: () => canRoles,
			run: () => a.openPanel( 'people', unit.id ),
		},
		{
			id: 'invite',
			section: 'people',
			label: __( 'Invite people…', 'rooster-lms' ),
			capability: 'invite',
			can: () => canRoles,
			run: () => a.invite( unit.id ),
		}
	);
	if ( api.boot && api.boot.links && api.boot.links.members ) {
		items.push( {
			id: 'members',
			section: 'people',
			label: __( 'View members', 'rooster-lms' ),
			capability: 'people',
			run: () => a.viewMembers( unit.id ),
		} );
	}
	if ( allowsPool( model, unit ) ) {
		items.push( {
			id: 'pool',
			section: 'seats',
			label: __( 'Seat pool…', 'rooster-lms' ),
			capability: 'seats',
			can: () =>
				unit.can.pool
					? true
					: __(
							'Only the managers above it can set its seat pool.',
							'rooster-lms'
					  ),
			run: () => a.openPanel( 'seats', unit.id ),
		} );
	}
	if ( 0 !== ( Number( flagsOfUnit( model, unit ) ) & FLAGS.CATALOGUE ) ) {
		items.push( {
			id: 'courses',
			section: 'courses',
			label: __( 'Courses here…', 'rooster-lms' ),
			capability: 'courses',
			run: () => a.openPanel( 'courses', unit.id ),
		} );
	}
	const look = lookOf( model, unit.parent_id );
	items.push(
		lookItem(
			api,
			unit.ui_template || '',
			lookLabel( model, look.key ),
			unit.can.look
				? true
				: __(
						'Only the organisation’s managers can change looks.',
						'rooster-lms'
				  ),
			( key ) => a.look( ids, key ),
			/* translators: %s: look name. */
			__( 'Inherit (%s)', 'rooster-lms' )
		)
	);
	items.push( {
		id: 'archive',
		section: 'danger',
		label: multi
			? sprintf(
					/* translators: %d: number of units. */
					__( 'Archive %d units…', 'rooster-lms' ),
					ids.length
			  )
			: __( 'Archive…', 'rooster-lms' ),
		shortcut: 'Delete',
		capability: 'archive',
		can: () =>
			unit.can.archive
				? true
				: sprintf(
						/* translators: %s: unit name. */
						__(
							'Only the managers above %s can archive it.',
							'rooster-lms'
						),
						name
				  ),
		run: () => a.archive( ids ),
	} );
	return items;
}

/**
 * Flags of a unit's type or level (FLAGS.ALL when unknown).
 *
 * @param {Object} model Model.
 * @param {Object} unit  Unit.
 * @return {number} Flags.
 */
function flagsOfUnit( model, unit ) {
	if ( 'types' === model.structure ) {
		const type = model.types.find( ( t ) => t.id === unit.type_id );
		return type ? type.flags : FLAGS.ALL;
	}
	const level = levelOf( model, unit.depth );
	return level ? level.flags : FLAGS.ALL;
}

/**
 * An archived unit's items.
 *
 * @param {import('./contract').Node}       node Node.
 * @param {import('./contract').BuilderApi} api  Context.
 * @return {Array<import('./contract').MenuItem>} Items.
 */
function archivedMenu( node, api ) {
	const model = api.model;
	const unit = unitOf( model, node.id );
	if ( ! unit || 0 === unit.depth || unit.context ) {
		return [];
	}
	const a = api.actions;
	const canRestore = unit.can.restore
		? true
		: __( 'Only the managers above it can restore it.', 'rooster-lms' );
	const items = [
		{
			id: 'restore',
			section: 'edit',
			label: __( 'Restore', 'rooster-lms' ),
			can: () => canRestore,
			run: () => a.restore( unit.id, 0 ),
		},
	];
	if ( 'types' === model.structure && model.types.length ) {
		items.push( {
			id: 'restore-as',
			section: 'edit',
			label: __( 'Restore as', 'rooster-lms' ),
			can: () => canRestore,
			children: byName( model.types, ( t ) => t.singular, model ).map(
				( t ) => ( {
					id: 'restore-as-' + t.id,
					section: 'edit',
					label: t.singular,
					checked: t.id === unit.type_id,
					can: () => canRestore,
					run: () => a.restore( unit.id, t.id ),
				} )
			),
		} );
	}
	items.push( {
		id: 'delete',
		section: 'danger',
		label: __( 'Delete permanently…', 'rooster-lms' ),
		shortcut: 'Delete',
		can: () =>
			unit.can.delete
				? true
				: __(
						'Only the managers above it can delete it.',
						'rooster-lms'
				  ),
		run: () => a.deletePermanently( unit.id ),
	} );
	return items;
}

/**
 * The organisation node's items.
 *
 * @param {import('./contract').Node}       node Node.
 * @param {import('./contract').BuilderApi} api  Context.
 * @return {Array<import('./contract').MenuItem>} Items.
 */
function orgMenu( node, api ) {
	const model = api.model;
	const a = api.actions;
	const root = model.units.find( ( u ) => 0 === u.depth );
	const can = model.org.can || {};
	const manage = can.words || can.types || can.template;
	const onlyOrg = __(
		'Only the organisation’s managers can do that.',
		'rooster-lms'
	);
	const items = [];
	if ( root && 'archived' !== model.view ) {
		const add = addItem( model, root, api );
		if ( add ) {
			items.push( add, {
				id: 'add-several',
				section: 'add',
				label: __( 'Add several…', 'rooster-lms' ),
				shortcut: 'Ctrl+Shift+Enter',
				capability: 'paste',
				can: add.can,
				run: () => a.addSeveral( root.id ),
			} );
		}
	}
	items.push(
		{
			id: 'org-rename',
			section: 'edit',
			label: __( 'Rename organisation…', 'rooster-lms' ),
			can: () => ( manage ? true : onlyOrg ),
			run: () => a.openPanel( 'org', root && root.id ),
		},
		{
			id: 'org-words',
			section: 'edit',
			label: __( 'Words…', 'rooster-lms' ),
			can: () => ( can.words ? true : onlyOrg ),
			run: () => a.openPanel( 'org', root && root.id ),
		},
		{
			id: 'template',
			section: 'allows',
			label: __( 'Apply another template…', 'rooster-lms' ),
			capability: 'template',
			can: () => ( can.template ? true : onlyOrg ),
			run: () => a.applyTemplate(),
		},
		{
			id: 'org-managers',
			section: 'people',
			// SB-SL (§1c): the organisation's own manager title ("Group directors…").
			label: managerTitle( model, null ).plural + '…',
			capability: 'people',
			can: () => ( can.managers ? true : onlyOrg ),
			run: () => a.openPanel( 'people', root && root.id ),
		},
		{
			id: 'org-seats',
			section: 'seats',
			label: __( 'Seats…', 'rooster-lms' ),
			capability: 'seats',
			run: () => a.openPanel( 'seats', root && root.id ),
		},
		lookItem(
			api,
			model.org.ui_template || '',
			lookLabel( model, '' ),
			can.look ? true : onlyOrg,
			( key ) => a.orgLook( key ),
			/* translators: %s: look name. */
			__( 'Site default (%s)', 'rooster-lms' )
		)
	);
	if ( 'types' === model.structure ) {
		items.push( {
			id: 'convert-levels',
			section: 'danger',
			label: __( 'Convert to levels…', 'rooster-lms' ),
			capability: 'template',
			can: () => ( can.template ? true : onlyOrg ),
			run: () => a.openPanel( 'template', root && root.id ),
		} );
	}
	return items;
}

/**
 * A unit type's items (Levels pane, type mode).
 *
 * @param {import('./contract').Node}       node Node.
 * @param {import('./contract').BuilderApi} api  Context.
 * @return {Array<import('./contract').MenuItem>} Items.
 */
function typeMenu( node, api ) {
	const model = api.model;
	const type = model.types.find( ( t ) => t.id === node.id );
	if ( ! type ) {
		return [];
	}
	const a = api.actions;
	const can =
		model.org.can && model.org.can.types
			? true
			: __(
					'Only the organisation’s managers can change unit types.',
					'rooster-lms'
			  );
	const index = model.types.indexOf( type );
	const flag = ( bit, label ) => ( {
		id: 'flag-' + bit,
		section: 'allows',
		label,
		checked: 0 !== ( type.flags & bit ),
		can: () => can,
		run: () => a.typeUpdate( type.id, { flags: type.flags ^ bit } ),
	} );
	return [
		{
			id: 'type-add-child',
			section: 'add',
			label: __( 'Add child type', 'rooster-lms' ),
			capability: 'types',
			can: () => can,
			run: () => a.addType( type.id ),
		},
		{
			id: 'type-add-top',
			section: 'add',
			label: __( 'Add type at top', 'rooster-lms' ),
			capability: 'types',
			can: () => can,
			run: () => a.addType( null ),
		},
		{
			id: 'type-rename',
			section: 'edit',
			label: __( 'Rename', 'rooster-lms' ),
			shortcut: 'F2',
			can: () => can,
			run: () => a.openTypePanel( type.id ),
		},
		{
			id: 'type-allows',
			section: 'allows',
			label: __( 'Allows', 'rooster-lms' ),
			can: () => can,
			children: [
				flag( FLAGS.MEMBERS, __( 'Members', 'rooster-lms' ) ),
				flag( FLAGS.MANAGERS, __( 'Managers', 'rooster-lms' ) ),
				flag( FLAGS.WALLET, __( 'Seat pool', 'rooster-lms' ) ),
				flag( FLAGS.CATALOGUE, __( 'Courses', 'rooster-lms' ) ),
			],
		},
		{
			id: 'type-children',
			section: 'allows',
			label: __( 'Child types', 'rooster-lms' ),
			can: () => can,
			children: byName( model.types, ( t ) => t.singular, model ).map(
				( t ) => ( {
					id: 'child-' + t.id,
					section: 'allows',
					label: t.singular,
					checked: type.children.includes( t.id ),
					can: () => can,
					run: () =>
						a.typeUpdate( type.id, {
							children: type.children.includes( t.id )
								? type.children.filter( ( c ) => c !== t.id )
								: type.children.concat( [ t.id ] ),
						} ),
				} )
			),
		},
		{
			id: 'type-top',
			section: 'allows',
			label: __( 'Top level', 'rooster-lms' ),
			checked: !! type.top,
			can: () => can,
			run: () => a.typeUpdate( type.id, { top: ! type.top } ),
		},
		{
			id: 'type-up',
			section: 'move',
			label: __( 'Move up', 'rooster-lms' ),
			can: () => {
				if ( true !== can ) {
					return can;
				}
				return index > 0
					? true
					: __( 'It is already first.', 'rooster-lms' );
			},
			run: () => a.typeMove( type.id, -1 ),
		},
		{
			id: 'type-down',
			section: 'move',
			label: __( 'Move down', 'rooster-lms' ),
			can: () => {
				if ( true !== can ) {
					return can;
				}
				return index < model.types.length - 1
					? true
					: __( 'It is already last.', 'rooster-lms' );
			},
			run: () => a.typeMove( type.id, 1 ),
		},
		{
			id: 'type-units',
			section: 'people',
			label: __( 'Units of this type', 'rooster-lms' ),
			run: () => a.filterType( type.id ),
		},
		{
			id: 'type-remove',
			section: 'danger',
			label: __( 'Remove type…', 'rooster-lms' ),
			shortcut: 'Delete', // SB-FIX BR-7: the Levels pane's Delete key.
			capability: 'types',
			can: () => {
				if ( true !== can ) {
					return can;
				}
				const used = model.units.filter(
					( u ) => u.type_id === type.id
				).length;
				return used
					? sprintf(
							/* translators: 1: number of units, 2: type plural ("Departments"). */
							__(
								'%1$d %2$s use it — change their type first.',
								'rooster-lms'
							),
							used,
							type.plural
					  )
					: true;
			},
			run: () => a.removeType( type.id ),
		},
	];
}

/**
 * SB-FX: the app's menu as one part of the lazy `org-builder-ui` chunk (parts.js): free's items for the node through
 * contract.js menuItems() (the add-ons' filter), then the menu — or nothing when no item applies.
 *
 * @param {Object} props      Menu's props without `items`.
 * @param {Object} props.node Node.
 * @param {Object} props.api  BuilderApi.
 * @return {Element|null} Menu.
 */
export function MenuHost( props ) {
	const { node, api } = props;
	const items = node ? menuItems( freeMenu( node, api ), node, api ) : [];
	return items.length ? <Menu { ...props } items={ items } /> : null;
}
