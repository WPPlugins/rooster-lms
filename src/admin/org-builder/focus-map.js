/**
 * Focus across re-renders (SB-T; STRUCTURE-BUILDER-PLAN §7 "Focus"): after every re-render the focus returns to the
 * same node (tmp → real ID remap); after an archive or a delete it goes to the next sibling, else the previous one,
 * else the parent; menus and dialogs give it back to the row they came from.
 */
import { childrenOf, unitOf } from './model';

/**
 * The node to focus after units leave the tree.
 *
 * @param {import('./contract').Model} model     The model BEFORE the removal.
 * @param {Array<*>}                   removed   Removed unit IDs.
 * @param {*}                          focusedId The focused unit.
 * @return {*} ID to focus (the focused one when it stays).
 */
export function focusAfterRemoval( model, removed, focusedId ) {
	const gone = new Set( removed );
	let unit = unitOf( model, focusedId );
	// The focused unit may sit inside a removed subtree: start from the removed ancestor.
	let probe = unit;
	while ( probe && probe.parent_id ) {
		if ( gone.has( probe.id ) ) {
			unit = probe;
		}
		probe = unitOf( model, probe.parent_id );
	}
	if ( ! unit || ! gone.has( unit.id ) ) {
		return focusedId;
	}
	const siblings = childrenOf( model, unit.parent_id );
	const index = siblings.findIndex( ( u ) => u.id === unit.id );
	for ( let i = index + 1; i < siblings.length; i++ ) {
		if ( ! gone.has( siblings[ i ].id ) ) {
			return siblings[ i ].id;
		}
	}
	for ( let i = index - 1; i >= 0; i-- ) {
		if ( ! gone.has( siblings[ i ].id ) ) {
			return siblings[ i ].id;
		}
	}
	return unit.parent_id;
}

/**
 * An ID after a tmp → real remap.
 *
 * @param {*}                      id  ID.
 * @param {Object<string, number>} ids tmp → id.
 * @return {*} ID.
 */
export function remapId( id, ids ) {
	return 'string' === typeof id &&
		ids &&
		Object.prototype.hasOwnProperty.call( ids, id )
		? ids[ id ]
		: id;
}

/**
 * IDs after a remap.
 *
 * @param {Array<*>}               list IDs.
 * @param {Object<string, number>} ids  tmp → id.
 * @return {Array<*>} IDs.
 */
export function remapList( list, ids ) {
	return list.map( ( id ) => remapId( id, ids ) );
}

/**
 * Puts the DOM focus on a row (or one of its cells) of a tree element.
 *
 * @param {HTMLElement|null} root   Tree element.
 * @param {*}                id     Unit ID.
 * @param {number}           [cell] Cell index (-1 = the row).
 * @return {HTMLElement|null} The focused element.
 */
export function focusRow( root, id, cell = -1 ) {
	if ( ! root ) {
		return null;
	}
	const row = Array.from( root.querySelectorAll( '[data-node]' ) ).find(
		( el ) => el.getAttribute( 'data-node' ) === String( id )
	);
	if ( ! row ) {
		return null;
	}
	let target = row;
	if ( cell >= 0 ) {
		const cells = row.querySelectorAll( '[role="gridcell"]' );
		target = cells[ Math.min( cell, cells.length - 1 ) ] || row;
	}
	if (
		target.ownerDocument &&
		target.ownerDocument.activeElement !== target
	) {
		target.focus( { preventScroll: false } );
	}
	if ( 'function' === typeof target.scrollIntoView ) {
		target.scrollIntoView( { block: 'nearest' } );
	}
	return target;
}
