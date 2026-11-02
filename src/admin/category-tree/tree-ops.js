/**
 * Pure tree operations of the category tree screen (M2-PLAN 8.2, M2-D52). Every drop and every button maps to ONE
 * single-item request: R17 `{ id, parent_id, position }` for a category, R22 `position` for a course inside a
 * category. Positions are 1-based among the new siblings once the moved item is taken out (the service's meaning);
 * a move that changes nothing returns null, so no request is sent.
 *
 * A tree is a flat array of nodes `{ id, parent_id, position }` (R15's edit context, in any order).
 */

/**
 * The children of a parent, in sibling order (position, then id).
 *
 * @param {Array<{id:number,parent_id:number,position:number}>} tree     Nodes.
 * @param {number}                                              parentId Parent (0 = roots).
 * @return {Array<{id:number,parent_id:number,position:number}>} Children.
 */
export function childrenOf( tree, parentId ) {
	return tree
		.filter( ( node ) => node.parent_id === parentId )
		.sort( ( a, b ) => a.position - b.position || a.id - b.id );
}

/**
 * One node by ID.
 *
 * @param {Array<{id:number}>} tree Nodes.
 * @param {number}             id   ID.
 * @return {Object|undefined} The node.
 */
export function findNode( tree, id ) {
	return tree.find( ( node ) => node.id === id );
}

/**
 * Whether `id` is `ancestorId` or below it.
 *
 * @param {Array<{id:number,parent_id:number}>} tree       Nodes.
 * @param {number}                              ancestorId Ancestor.
 * @param {number}                              id         Node.
 * @return {boolean} In the subtree.
 */
export function isInSubtree( tree, ancestorId, id ) {
	const seen = new Set();
	let node = findNode( tree, id );
	while ( node && ! seen.has( node.id ) ) {
		if ( node.id === ancestorId ) {
			return true;
		}
		seen.add( node.id );
		node =
			node.parent_id > 0 ? findNode( tree, node.parent_id ) : undefined;
	}
	return false;
}

/**
 * The 1-based place of a node among its current siblings.
 *
 * @param {Array}  tree Nodes.
 * @param {Object} node Node.
 * @return {number} Place.
 */
function placeOf( tree, node ) {
	return (
		childrenOf( tree, node.parent_id ).findIndex(
			( sibling ) => sibling.id === node.id
		) + 1
	);
}

/**
 * The request for moving `id` under `parentId` at `position`, or null when that is where it already is.
 *
 * @param {Array}  tree     Nodes.
 * @param {Object} node     Moved node.
 * @param {number} parentId New parent.
 * @param {number} position 1-based position among the new siblings without the node.
 * @return {{id:number,parent_id:number,position:number}|null} Request.
 */
function request( tree, node, parentId, position ) {
	if ( parentId === node.parent_id && position === placeOf( tree, node ) ) {
		return null;
	}
	return { id: node.id, parent_id: parentId, position };
}

/**
 * A drop of `draggedId` on `targetId` in zone 'before', 'after' or 'inside' (inside = last child).
 * Dropping on itself or into its own subtree is a no-op.
 *
 * @param {Array}  tree      Nodes.
 * @param {number} draggedId Dragged category.
 * @param {number} targetId  Category it was dropped on.
 * @param {string} zone      'before' | 'after' | 'inside'.
 * @return {{id:number,parent_id:number,position:number}|null} R17 request or null.
 */
export function dropToRequest( tree, draggedId, targetId, zone ) {
	const dragged = findNode( tree, draggedId );
	const target = findNode( tree, targetId );
	if (
		! dragged ||
		! target ||
		draggedId === targetId ||
		isInSubtree( tree, draggedId, targetId )
	) {
		return null;
	}
	if ( 'inside' === zone ) {
		const children = childrenOf( tree, target.id ).filter(
			( node ) => node.id !== draggedId
		);
		return request( tree, dragged, target.id, children.length + 1 );
	}
	if ( 'before' !== zone && 'after' !== zone ) {
		return null;
	}
	const siblings = childrenOf( tree, target.parent_id ).filter(
		( node ) => node.id !== draggedId
	);
	const index = siblings.findIndex( ( node ) => node.id === target.id );
	return request(
		tree,
		dragged,
		target.parent_id,
		index + ( 'before' === zone ? 1 : 2 )
	);
}

/**
 * Indent: into the previous sibling, as its last child. No previous sibling: null.
 *
 * @param {Array}  tree Nodes.
 * @param {number} id   Category.
 * @return {{id:number,parent_id:number,position:number}|null} R17 request or null.
 */
export function indent( tree, id ) {
	const node = findNode( tree, id );
	if ( ! node ) {
		return null;
	}
	const siblings = childrenOf( tree, node.parent_id );
	const index = siblings.findIndex( ( sibling ) => sibling.id === id );
	if ( index < 1 ) {
		return null;
	}
	const parent = siblings[ index - 1 ];
	return request(
		tree,
		node,
		parent.id,
		childrenOf( tree, parent.id ).length + 1
	);
}

/**
 * Outdent: to the grandparent, right after the old parent. A root: null.
 *
 * @param {Array}  tree Nodes.
 * @param {number} id   Category.
 * @return {{id:number,parent_id:number,position:number}|null} R17 request or null.
 */
export function outdent( tree, id ) {
	const node = findNode( tree, id );
	const parent =
		node && node.parent_id > 0
			? findNode( tree, node.parent_id )
			: undefined;
	if ( ! node || ! parent ) {
		return null;
	}
	return request( tree, node, parent.parent_id, placeOf( tree, parent ) + 1 );
}

/**
 * Move up (-1) or down (+1) among the same siblings. At the edge: null.
 *
 * @param {Array}  tree  Nodes.
 * @param {number} id    Category.
 * @param {number} delta -1 or +1.
 * @return {{id:number,parent_id:number,position:number}|null} R17 request (same parent) or null.
 */
export function moveBy( tree, id, delta ) {
	const node = findNode( tree, id );
	if ( ! node || ( 1 !== delta && -1 !== delta ) ) {
		return null;
	}
	const count = childrenOf( tree, node.parent_id ).length;
	const position = placeOf( tree, node ) + delta;
	if ( position < 1 || position > count ) {
		return null;
	}
	return request( tree, node, node.parent_id, position );
}

/**
 * The rows to show, in tree order (preorder by sibling order), with their depth, skipping the descendants of
 * collapsed nodes.
 *
 * @param {Array}       tree      Nodes.
 * @param {Set<number>} collapsed Collapsed category IDs.
 * @return {Array<{node:Object,depth:number,hasChildren:boolean,setSize:number,posInSet:number}>} Rows.
 */
export function visibleRows( tree, collapsed = new Set() ) {
	const rows = [];
	const seen = new Set();
	const walk = ( parentId, depth ) => {
		const children = childrenOf( tree, parentId );
		children.forEach( ( node, index ) => {
			if ( seen.has( node.id ) ) {
				return;
			}
			seen.add( node.id );
			const hasChildren = tree.some(
				( other ) => other.parent_id === node.id
			);
			rows.push( {
				node,
				depth,
				hasChildren,
				setSize: children.length,
				posInSet: index + 1,
			} );
			if ( hasChildren && ! collapsed.has( node.id ) ) {
				walk( node.id, depth + 1 );
			}
		} );
	};
	walk( 0, 0 );
	return rows;
}

/**
 * Objects panel: the R22 position for a drop of `draggedId` before or after `targetId` in a category's manual
 * order (`items` = the loaded objects in that order, starting at the first). Null for a no-op.
 *
 * @param {Array<{object_id:number}>} items     Objects in manual order.
 * @param {number}                    draggedId Dragged object.
 * @param {number}                    targetId  Object it was dropped on.
 * @param {string}                    zone      'before' | 'after'.
 * @return {number|null} 1-based position or null.
 */
export function objectDropPosition( items, draggedId, targetId, zone ) {
	const current = items.findIndex( ( item ) => item.object_id === draggedId );
	if (
		current < 0 ||
		draggedId === targetId ||
		( 'before' !== zone && 'after' !== zone )
	) {
		return null;
	}
	const rest = items.filter( ( item ) => item.object_id !== draggedId );
	const index = rest.findIndex( ( item ) => item.object_id === targetId );
	if ( index < 0 ) {
		return null;
	}
	const position = index + ( 'before' === zone ? 1 : 2 );
	return position === current + 1 ? null : position;
}

/**
 * Objects panel: the R22 position for Move up (-1) / Move down (+1), or null at the edge. `total` is the number of
 * objects in the category (all pages), so the last loaded object can move down past the loaded page.
 *
 * @param {Array<{object_id:number}>} items Objects in manual order.
 * @param {number}                    id    Object.
 * @param {number}                    delta -1 or +1.
 * @param {number}                    total Objects in the category.
 * @return {number|null} 1-based position or null.
 */
export function objectMoveBy( items, id, delta, total = items.length ) {
	const current = items.findIndex( ( item ) => item.object_id === id );
	if ( current < 0 || ( 1 !== delta && -1 !== delta ) ) {
		return null;
	}
	const position = current + 1 + delta;
	return position < 1 || position > Math.max( total, items.length )
		? null
		: position;
}

/**
 * Objects panel: the R22 position for "Move to position N", clamped to 1..total; null when it is already there or
 * N is not a positive whole number.
 *
 * @param {Array<{object_id:number}>} items  Objects in manual order.
 * @param {number}                    id     Object.
 * @param {number}                    wanted Requested position.
 * @param {number}                    total  Objects in the category.
 * @return {number|null} 1-based position or null.
 */
export function objectMoveTo( items, id, wanted, total = items.length ) {
	const current = items.findIndex( ( item ) => item.object_id === id );
	if ( current < 0 || ! Number.isInteger( wanted ) || wanted < 1 ) {
		return null;
	}
	const position = Math.min( wanted, Math.max( total, items.length ) );
	return position === current + 1 ? null : position;
}

/**
 * Objects panel: the loaded list after a successful R22 move, without reloading it. After R22 every object of the
 * category holds a manual position 1..n (the service positions them all), so the loaded list (always the first
 * objects) is renumbered 1..k and the keyset cursor of the next page is rebuilt from its last object. An object
 * moved past the loaded objects leaves the list (it is on a later page now).
 *
 * @param {Array<{object_id:number,position:number}>} items    Loaded objects in manual order.
 * @param {string}                                    next     Cursor of the next page ('' = everything loaded).
 * @param {number}                                    objectId Moved object.
 * @param {number}                                    position Its resulting 1-based position (R22's answer).
 * @return {{items: Array<Object>, next: string}} The list and cursor to show.
 */
export function applyObjectMove( items, next, objectId, position ) {
	const moved = items.find( ( item ) => item.object_id === objectId );
	const rest = items.filter( ( item ) => item.object_id !== objectId );
	const index =
		Number.isInteger( position ) && position > 0
			? position - 1
			: rest.length;
	// Still among the loaded objects (its place is at most right after the last of them), or nothing is unloaded.
	if ( moved && ( index <= rest.length || ! next ) ) {
		rest.splice( Math.min( index, rest.length ), 0, moved );
	}
	const out = rest.map( ( item, i ) => ( { ...item, position: i + 1 } ) );
	if ( ! next ) {
		return { items: out, next: '' };
	}
	const last = out[ out.length - 1 ];
	return {
		items: out,
		next: last ? `${ out.length }:${ last.object_id }` : next,
	};
}

/**
 * A count formatted in the WordPress admin locale (WP-15), not the browser's: `locale` is the admin page's
 * `<html lang>` ('el', 'en-US'). Falls back to plain digits when the locale is unknown.
 *
 * @param {number} value  Count.
 * @param {string} locale BCP 47 locale ('' = the page's).
 * @return {string} Formatted count.
 */
export function formatCount( value, locale = '' ) {
	const number = Number( value ) || 0;
	const lang =
		locale ||
		( 'undefined' !== typeof document && document.documentElement
			? document.documentElement.lang
			: '' );
	try {
		return new Intl.NumberFormat( lang || undefined ).format( number );
	} catch ( error ) {
		return String( number );
	}
}

/**
 * The dashicon of an expand / collapse toggle: down when expanded; when collapsed it points to where the children
 * are indented, right in left-to-right screens and left in right-to-left ones.
 *
 * @param {boolean} collapsed Whether the row is collapsed.
 * @param {boolean} rtl       Whether the admin screen is right to left.
 * @return {string} Dashicon class.
 */
export function toggleIcon( collapsed, rtl ) {
	if ( ! collapsed ) {
		return 'dashicons-arrow-down';
	}
	return rtl ? 'dashicons-arrow-left' : 'dashicons-arrow-right';
}
