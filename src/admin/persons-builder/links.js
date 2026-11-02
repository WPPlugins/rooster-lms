/**
 * PE-B: the pure model of a target's persons as the builder panel edits them (PERSONS-PLAN §3.4; design/
 * PERSONS-CONTRACT.md §4.3). A set's links (R143 GET / PUT, R141 `members`, R142) are grouped into ITEMS, one per
 * person in the target's order ("one position per person and target, roles listed together"): {personId, person,
 * rows}. A row is one link: {role_id, label, starts_on, ends_on, state, current, role_name}. The panel edits the
 * CURRENT rows of an item as its set of roles (an empty set = one row with role 0, no badge); former rows (an ended
 * term or an archived link) are kept as they are and sent back unchanged, so a replace never loses history. toRows()
 * is the PUT body (`persons` of R143, `members` of R142) in the order shown.
 */

/**
 * Whether a link row is current (an answer's `current` when present; else active and not archived).
 *
 * @param {Object} row Row.
 * @return {boolean} Current.
 */
export function isCurrent( row ) {
	if ( ! row || 'archived' === row.state ) {
		return false;
	}
	return false !== row.current;
}

/**
 * A positive integer, or 0.
 *
 * @param {*} value Value.
 * @return {number} Integer.
 */
export function toId( value ) {
	const n = Number( value );
	return Number.isInteger( n ) && n > 0 ? n : 0;
}

/**
 * Groups a set's links into items, one per person, in the target's order (position, then the answer's order).
 *
 * @param {Array<Object>} links Links (person-link with `person`).
 * @return {Array<Object>} Items.
 */
export function groupLinks( links ) {
	const list = ( Array.isArray( links ) ? links : [] )
		.map( ( link, index ) => ( { link, index } ) )
		.filter( ( { link } ) => link && toId( link.person_id ) > 0 )
		.sort(
			( a, b ) =>
				( Number( a.link.position ) || 0 ) -
					( Number( b.link.position ) || 0 ) || a.index - b.index
		);
	const items = [];
	const byPerson = new Map();
	list.forEach( ( { link } ) => {
		const personId = toId( link.person_id );
		let item = byPerson.get( personId );
		if ( ! item ) {
			item = {
				personId,
				person: link.person || { id: personId, display_name: '' },
				rows: [],
			};
			byPerson.set( personId, item );
			items.push( item );
		}
		item.rows.push( {
			role_id: toId( link.role_id ),
			role_name: link.role_name || '',
			label: link.label || '',
			starts_on: link.starts_on || null,
			ends_on: link.ends_on || null,
			state: 'archived' === link.state ? 'archived' : 'active',
			current: isCurrent( link ),
		} );
	} );
	return items;
}

/**
 * The PUT rows of the items, in their order: [{person_id, role_id, label, starts_on, ends_on, state}].
 *
 * @param {Array<Object>} items Items.
 * @return {Array<Object>} Rows.
 */
export function toRows( items ) {
	const rows = [];
	( items || [] ).forEach( ( item ) => {
		item.rows.forEach( ( row ) => {
			rows.push( {
				person_id: item.personId,
				role_id: toId( row.role_id ),
				label: row.label || '',
				starts_on: row.starts_on || null,
				ends_on: row.ends_on || null,
				state: 'archived' === row.state ? 'archived' : 'active',
			} );
		} );
	} );
	return rows;
}

/**
 * The role IDs of an item's current rows (role 0 left out), in their order.
 *
 * @param {Object} item Item.
 * @return {Array<number>} Role IDs.
 */
export function currentRoles( item ) {
	return item.rows
		.filter( ( row ) => isCurrent( row ) && toId( row.role_id ) > 0 )
		.map( ( row ) => toId( row.role_id ) );
}

/**
 * Whether the item has a current row (else every link of the person here is former).
 *
 * @param {Object} item Item.
 * @return {boolean} Current.
 */
export function hasCurrent( item ) {
	return item.rows.some( isCurrent );
}

/**
 * A new current row.
 *
 * @param {number} roleId Role (0 = none).
 * @return {Object} Row.
 */
function newRow( roleId ) {
	return {
		role_id: toId( roleId ),
		role_name: '',
		label: '',
		starts_on: null,
		ends_on: null,
		state: 'active',
		current: true,
	};
}

/**
 * Moves the item at `index` by `delta` places (answers the same array when it cannot move).
 *
 * @param {Array<Object>} items Items.
 * @param {number}        index Index.
 * @param {number}        delta -1 up, 1 down.
 * @return {Array<Object>} Items.
 */
export function moveItem( items, index, delta ) {
	const to = index + delta;
	if ( index < 0 || index >= items.length || to < 0 || to >= items.length ) {
		return items;
	}
	const next = items.slice();
	const [ item ] = next.splice( index, 1 );
	next.splice( to, 0, item );
	return next;
}

/**
 * Removes the item at `index` (every link of that person to the target, former ones included).
 *
 * @param {Array<Object>} items Items.
 * @param {number}        index Index.
 * @return {Array<Object>} Items.
 */
export function removeItem( items, index ) {
	return items.filter( ( item, i ) => i !== index );
}

/**
 * Adds a person at the end with one current row (role or 0). A person already there gets the role on its item
 * instead (one position per person and target).
 *
 * @param {Array<Object>} items  Items.
 * @param {Object}        person {id, display_name, photo_url?, state?, url?}.
 * @param {number}        roleId Role (0 = none).
 * @return {Array<Object>} Items.
 */
export function addPerson( items, person, roleId ) {
	const personId = toId( person && person.id );
	if ( ! personId ) {
		return items;
	}
	const index = items.findIndex( ( item ) => item.personId === personId );
	if ( index >= 0 ) {
		if ( ! hasCurrent( items[ index ] ) ) {
			return items.map( ( item, i ) =>
				i === index
					? {
							...item,
							rows: item.rows.concat( [ newRow( roleId ) ] ),
					  }
					: item
			);
		}
		return toId( roleId ) ? setRole( items, index, roleId, true ) : items;
	}
	return items.concat( [ { personId, person, rows: [ newRow( roleId ) ] } ] );
}

/**
 * Adds (on = true) or removes (on = false) a role among the item's current rows. Adding fills a current role-0 row
 * first; removing the last role leaves one current role-0 row (the person stays, without a badge).
 *
 * @param {Array<Object>} items  Items.
 * @param {number}        index  Index.
 * @param {number}        roleId Role.
 * @param {boolean}       on     Add or remove.
 * @return {Array<Object>} Items.
 */
export function setRole( items, index, roleId, on ) {
	const id = toId( roleId );
	const item = items[ index ];
	if ( ! item || ! id ) {
		return items;
	}
	const has = currentRoles( item ).includes( id );
	if ( on === has ) {
		return items;
	}
	let rows;
	if ( on ) {
		const blank = item.rows.findIndex(
			( row ) => isCurrent( row ) && 0 === toId( row.role_id )
		);
		rows =
			blank >= 0
				? item.rows.map( ( row, i ) =>
						i === blank
							? { ...row, role_id: id, role_name: '', label: '' }
							: row
				  )
				: item.rows.concat( [ newRow( id ) ] );
	} else {
		rows = item.rows.filter(
			( row ) => ! ( isCurrent( row ) && toId( row.role_id ) === id )
		);
		if ( ! rows.some( isCurrent ) ) {
			rows = rows.concat( [ newRow( 0 ) ] );
		}
	}
	return items.map( ( it, i ) => ( i === index ? { ...it, rows } : it ) );
}

/**
 * Initials of a name for the photo placeholder (two letters, upper case).
 *
 * @param {string} name Name.
 * @return {string} Initials.
 */
export function initials( name ) {
	return String( name || '' )
		.trim()
		.split( /\s+/ )
		.filter( Boolean )
		.map( ( word ) => Array.from( word )[ 0 ] )
		.join( '' )
		.slice( 0, 2 )
		.toLocaleUpperCase();
}
