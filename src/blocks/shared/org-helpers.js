/**
 * Pure helpers of the manager portal's store (rooster-lms/org): the matrix diff, the answer of a REST call
 * (saved, waiting for a confirmation, failed), message templates and the run status. No DOM, no fetch: unit-tested
 * with jest (org-helpers.test.js).
 */

/**
 * The key of a matrix rule.
 *
 * @param {number} jobRoleId Job role.
 * @param {number} courseId  Course.
 * @param {number} itemId    Item (0 = the whole course).
 * @return {string} "jobRole:course:item".
 */
export function ruleKey( jobRoleId, courseId, itemId ) {
	return `${ Number( jobRoleId ) }:${ Number( courseId ) }:${ Number(
		itemId
	) }`;
}

/**
 * A rule from its key; null for anything else.
 *
 * @param {string} key "jobRole:course:item".
 * @return {{job_role_id: number, course_id: number, item_id: number}|null} The rule.
 */
export function parseRuleKey( key ) {
	const parts = String( key ).split( ':' );
	if ( parts.length !== 3 ) {
		return null;
	}
	const [ role, course, item ] = parts.map( ( part ) =>
		/^\d+$/.test( part ) ? Number( part ) : NaN
	);
	if ( ! ( role > 0 ) || ! ( course > 0 ) || ! ( item >= 0 ) ) {
		return null;
	}
	return { job_role_id: role, course_id: course, item_id: item };
}

/**
 * Orders rules by job role, course, item.
 *
 * @param {{job_role_id: number, course_id: number, item_id: number}} a Rule.
 * @param {{job_role_id: number, course_id: number, item_id: number}} b Rule.
 * @return {number} Comparison.
 */
function byRule( a, b ) {
	return (
		a.job_role_id - b.job_role_id ||
		a.course_id - b.course_id ||
		a.item_id - b.item_id
	);
}

/**
 * The diff of the matrix checkboxes: rules ticked now and not before (add), unticked now and ticked before
 * (remove). Invalid keys are ignored; the lists are sorted, so the same change always sends the same body (the
 * server's confirmation token binds the diff).
 *
 * @param {Array<{key: string, initial: boolean, checked: boolean}>} boxes The checkboxes.
 * @return {{add: Array<Object>, remove: Array<Object>}} The diff.
 */
export function ruleDiff( boxes ) {
	const add = [];
	const remove = [];
	const seen = new Set();
	for ( const box of boxes || [] ) {
		if ( ! box || seen.has( box.key ) ) {
			continue;
		}
		const rule = parseRuleKey( box.key );
		if ( ! rule || Boolean( box.initial ) === Boolean( box.checked ) ) {
			continue;
		}
		seen.add( box.key );
		( box.checked ? add : remove ).push( rule );
	}
	add.sort( byRule );
	remove.sort( byRule );
	return { add, remove };
}

/**
 * Whether a diff changes anything.
 *
 * @param {{add: Array, remove: Array}} diff The diff.
 * @return {boolean} Whether it is empty.
 */
export function isEmptyDiff( diff ) {
	return ! diff || ( diff.add.length === 0 && diff.remove.length === 0 );
}

/**
 * What a REST answer means for the store: 'ok' (2xx), 'queued' (202 with a run), 'confirm' (409
 * rooster_lms_needs_confirmation: show the counts, send again with the token), 'expired' (the REST nonce
 * expired: reload), 'error' (anything else; the server's translated message when it sent one).
 *
 * @param {{ok: boolean, status: number, data: Object|null}} res The answer.
 * @return {{kind: string, runId: number, confirm: string, learners: number, grantsRemoved: number, message: string}} Meaning.
 */
export function outcomeOf( res ) {
	const data = ( res && res.data ) || {};
	const status = ( res && res.status ) || 0;
	const out = {
		kind: 'error',
		runId: 0,
		confirm: '',
		learners: 0,
		grantsRemoved: 0,
		message: '',
	};
	if ( res && res.ok ) {
		out.runId = Number( data.run_id || 0 );
		out.kind = status === 202 || out.runId > 0 ? 'queued' : 'ok';
		return out;
	}
	if ( data.code === 'rest_cookie_invalid_nonce' ) {
		out.kind = 'expired';
		return out;
	}
	const extra = data.data || {};
	if ( data.code === 'rooster_lms_needs_confirmation' || status === 409 ) {
		if ( extra.confirm ) {
			out.kind = 'confirm';
			out.confirm = String( extra.confirm );
			out.learners = Number( extra.learners || 0 );
			out.grantsRemoved = Number( extra.grants_removed || 0 );
			return out;
		}
	}
	out.message = typeof data.message === 'string' ? data.message : '';
	return out;
}

/**
 * The same body with the confirmation token of a 409 answer.
 *
 * @param {Object} body  Request body.
 * @param {string} token The token.
 * @return {Object} A new body.
 */
export function withConfirm( body, token ) {
	return { ...( body || {} ), confirm: String( token || '' ) };
}

/**
 * A number in the page language.
 *
 * @param {number} n    Number.
 * @param {string} lang BCP 47 code.
 * @return {string} Formatted number.
 */
export function formatNumber( n, lang ) {
	const value = Number( n ) || 0;
	try {
		return new Intl.NumberFormat( lang || undefined ).format( value );
	} catch ( e ) {
		return String( value );
	}
}

/**
 * Fills a translated template: %s, %d and numbered %1$s / %2$s placeholders, in order.
 *
 * @param {string}        template Template.
 * @param {Array<string>} values   Values.
 * @return {string} Text.
 */
export function fill( template, values ) {
	let next = 0;
	return String( template || '' ).replace(
		/%(?:(\d+)\$)?([sd])/g,
		( match, position ) => {
			const index = position ? Number( position ) - 1 : next++;
			return index < values.length ? String( values[ index ] ) : match;
		}
	);
}

/**
 * The confirmation text of a 409 answer.
 *
 * @param {string} template Message with %1$s (grants removed) and %2$s (learners).
 * @param {Object} outcome  outcomeOf().
 * @param {string} lang     Page language.
 * @return {string} Text.
 */
export function confirmText( template, outcome, lang ) {
	return fill( template, [
		formatNumber( outcome.grantsRemoved, lang ),
		formatNumber( outcome.learners, lang ),
	] );
}

/**
 * Where a run is: 'running', 'done' or 'failed' (R41 status as a slug or as RunStatus's number).
 *
 * @param {string|number} status Status.
 * @return {string} State.
 */
export function runState( status ) {
	const value = typeof status === 'string' ? status.toLowerCase() : status;
	if ( value === 'done' || value === 3 ) {
		return 'done';
	}
	if (
		[ 'failed', 'cancelled', 'undone', 'paused', 5, 7, 6, 4 ].includes(
			value
		)
	) {
		return 'failed';
	}
	return 'running';
}

/**
 * The rows of a staff-import preview with their labels. HC (HC-PLAN 5.7, 17.3): the row's unit (unit_label, else its
 * unit_path joined with " / ", else the sheet's first-level cell values.location) and the units it manages and teaches
 * ({id, label} lists, their labels joined with ", "); rows without them (before HC-1b) show the sheet's cell or nothing.
 * HC-1 review H-B3: the organisation-wide roles an existing member gains and loses (roles: {added, removed} role slugs)
 * follow the outcome: "Member updated (+Instructor, −Manager)".
 *
 * HC-1.1 a2 (HC11-D08, CT-10): a row's other units (unit_ids after the first, in the viewer's scope) follow its unit:
 * "Hotel Blue / Kitchen + Hotel Red" ($also: {names: unit ID => label, template: "+ %s"}).
 *
 * HC-1.1 b1 (HC11-D25, FO-9): a moved row states how many memberships the move ends (row.ends, with the template
 * problems.ends: "Moved here from another organisation (memberships ended elsewhere: 2)"); an added row has its own
 * outcome label (outcomes.added).
 *
 * @param {Array<Object>}         rows     Preview rows {sheet_row, email, outcome, problems, roles?, unit_label?, unit_path?, manages?, teaches?, values?, unit_ids?}.
 * @param {Object<string,string>} outcomes Outcome labels.
 * @param {Object<string,string>} problems Problem labels.
 * @param {Object<string,string>} roles    Role labels by slug (optional).
 * @param {Object|null}           also     HC-1.1 a2: {names, template} for the other units (optional).
 * @return {Array<Object>} Rows for the table.
 */
export function previewRows( rows, outcomes, problems, roles, also = null ) {
	const labelsOf = ( list ) =>
		( Array.isArray( list ) ? list : [] )
			.map( ( entry ) => {
				if ( 'string' === typeof entry ) {
					return entry;
				}
				return entry && entry.label ? String( entry.label ) : '';
			} )
			.filter( Boolean )
			.join( ', ' );
	const unitOf = ( row ) => {
		if ( row.unit_label ) {
			return String( row.unit_label );
		}
		const path = ( Array.isArray( row.unit_path ) ? row.unit_path : [] )
			.map( String )
			.filter( Boolean );
		if ( path.length ) {
			return path.join( ' / ' );
		}
		return String( ( row.values && row.values.location ) || '' );
	};
	const othersOf = ( row ) => {
		if ( ! also || ! Array.isArray( row.unit_ids ) ) {
			return '';
		}
		const names = row.unit_ids
			.slice( 1 )
			.map( ( id ) => ( also.names && also.names[ id ] ) || '' )
			.filter( Boolean );
		return names.length
			? ' ' + fill( also.template || '+ %s', [ names.join( ', ' ) ] )
			: '';
	};
	// HC-1.1 b1 (FO-9): Move's count of the memberships it ends.
	const endsOf = ( row ) =>
		'moved' === row.outcome &&
		Number( row.ends ) > 0 &&
		problems &&
		problems.ends
			? ` (${ fill( problems.ends, [ String( Number( row.ends ) ) ] ) })`
			: '';
	const changesOf = ( row ) => {
		const change = row.roles || {};
		const name = ( slug ) => ( roles && roles[ slug ] ) || String( slug );
		return [
			...( Array.isArray( change.added ) ? change.added : [] ).map(
				( slug ) => '+' + name( slug )
			),
			...( Array.isArray( change.removed ) ? change.removed : [] ).map(
				( slug ) => '−' + name( slug )
			),
		].join( ', ' );
	};
	return ( Array.isArray( rows ) ? rows : [] ).map( ( row, index ) => ( {
		key: `${ row.sheet_row || 0 }-${ index }`,
		sheet_row: Number( row.sheet_row || 0 ),
		email: String( row.email || '' ),
		outcome: String( row.outcome || '' ),
		outcomeLabel:
			( ( outcomes && outcomes[ row.outcome ] ) ||
				String( row.outcome || '' ) ) +
			( changesOf( row ) ? ` (${ changesOf( row ) })` : '' ) +
			endsOf( row ),
		problemsLabel: ( Array.isArray( row.problems ) ? row.problems : [] )
			.map( ( code ) => ( problems && problems[ code ] ) || code )
			.join( ', ' ),
		unit: unitOf( row ) + othersOf( row ),
		manages: labelsOf( row.manages ),
		teaches: labelsOf( row.teaches ),
	} ) );
}

/**
 * "Label: n" lines of a totals object, in the order of the labels, skipping zeros.
 *
 * @param {Object<string,number>} totals   Totals by key.
 * @param {Object<string,string>} labels   Labels by key.
 * @param {string}                template Template with %1$s (label) and %2$s (number).
 * @param {string}                lang     Page language.
 * @return {Array<string>} Lines.
 */
export function totalsLines( totals, labels, template, lang ) {
	const out = [];
	for ( const key of Object.keys( labels || {} ) ) {
		const n = Number( ( totals || {} )[ key ] || 0 );
		if ( n > 0 ) {
			out.push(
				fill( template, [ labels[ key ], formatNumber( n, lang ) ] )
			);
		}
	}
	return out;
}

/**
 * The location order after moving one location up (-1) or down (+1).
 *
 * @param {Array<number>} order Order.
 * @param {number}        id    Location.
 * @param {number}        delta -1 or 1.
 * @return {Array<number>} New order (the same order when the move is not possible).
 */
export function moveId( order, id, delta ) {
	const list = ( order || [] ).map( Number );
	const from = list.indexOf( Number( id ) );
	const to = from + ( delta < 0 ? -1 : 1 );
	if ( from < 0 || to < 0 || to >= list.length ) {
		return list;
	}
	[ list[ from ], list[ to ] ] = [ list[ to ], list[ from ] ];
	return list;
}

/**
 * Positive unique integers of a list of values (checkbox values), ascending.
 *
 * @param {Array<string|number>} values Values.
 * @return {Array<number>} IDs.
 */
export function ids( values ) {
	return [
		...new Set(
			( values || [] )
				.map( ( v ) => Number( v ) )
				.filter( ( v ) => Number.isInteger( v ) && v > 0 )
		),
	].sort( ( a, b ) => a - b );
}

// ---------------------------------------------------------------------------------------------------------------
// The structure block (HC-PLAN 6): units of the block's context.units ({id, parent, depth, index}, by ID).
// ---------------------------------------------------------------------------------------------------------------

/**
 * Units as a list in tree order: a map by ID is ordered by each unit's index (its place in the preorder; an
 * object's integer keys would come out by ascending ID), a list keeps its order.
 *
 * @param {Object|Array} units Units by ID, or a list.
 * @return {Array<Object>} Units.
 */
function unitList( units ) {
	if ( Array.isArray( units ) ) {
		return units.slice();
	}
	return Object.values( units || {} ).sort(
		( a, b ) => ( Number( a.index ) || 0 ) - ( Number( b.index ) || 0 )
	);
}

/**
 * A unit's subtree among the units given: the unit itself first, then its descendants level by level ([] for a
 * unit not given).
 *
 * @param {Object|Array} units Units ({id, parent}) by ID, or a list.
 * @param {number}       id    Unit.
 * @return {Array<number>} IDs.
 */
export function subtreeIds( units, id ) {
	const list = unitList( units );
	const start = Number( id );
	if ( ! list.some( ( unit ) => Number( unit.id ) === start ) ) {
		return [];
	}
	const children = new Map();
	for ( const unit of list ) {
		const parent = Number( unit.parent );
		if ( ! children.has( parent ) ) {
			children.set( parent, [] );
		}
		children.get( parent ).push( Number( unit.id ) );
	}
	const out = [];
	const seen = new Set();
	const queue = [ start ];
	while ( queue.length ) {
		const next = queue.shift();
		if ( ! seen.has( next ) ) {
			seen.add( next );
			out.push( next );
			queue.push( ...( children.get( next ) || [] ) );
		}
	}
	return out;
}

/**
 * Where a unit may move to (the dialog's "Move to" list), in tree order: the root and the units outside its subtree
 * under which the whole subtree still fits the organisation's levels (the place's depth + 1 + the subtree's height
 * ≤ maxDepth). Its current parent is among them. The units given are those the viewer may change (a move needs the
 * right on the new parent).
 *
 * @param {Object|Array} units    Units ({id, parent, depth, index}) by ID, or a list.
 * @param {number}       id       The unit to move.
 * @param {number}       maxDepth The deepest depth a unit may have.
 * @return {Array<Object>} Units.
 */
export function moveTargets( units, id, maxDepth ) {
	const list = unitList( units );
	const self = list.find( ( unit ) => Number( unit.id ) === Number( id ) );
	if ( ! self ) {
		return [];
	}
	const inside = new Set( subtreeIds( list, id ) );
	let height = 0;
	for ( const unit of list ) {
		if ( inside.has( Number( unit.id ) ) ) {
			height = Math.max(
				height,
				Number( unit.depth ) - Number( self.depth )
			);
		}
	}
	return list.filter(
		( unit ) =>
			! inside.has( Number( unit.id ) ) &&
			Number( unit.depth ) + 1 + height <= Number( maxDepth )
	);
}

/**
 * The order of a unit's sibling group after moving it up (-1) or down (+1): R121's parent and IDs; null when it
 * cannot move (first up, last down, a unit not listed).
 *
 * @param {Array<{id: number, parent: number}>} rows  Rows in their order (data-unit, data-parent).
 * @param {number}                              id    Unit.
 * @param {number}                              delta -1 or 1.
 * @return {{parent: number, ids: Array<number>}|null} The new order.
 */
export function siblingOrder( rows, id, delta ) {
	const list = ( rows || [] ).map( ( row ) => ( {
		id: Number( row.id ),
		parent: Number( row.parent ),
	} ) );
	const self = list.find( ( row ) => row.id === Number( id ) );
	if ( ! self ) {
		return null;
	}
	const group = list
		.filter( ( row ) => row.parent === self.parent )
		.map( ( row ) => row.id );
	const order = moveId( group, self.id, delta );
	return order.join( ',' ) === group.join( ',' )
		? null
		: { parent: self.parent, ids: order };
}

/**
 * A seat pool typed in the dialog (HC-D06): null for an empty field (no pool of its own), else a whole number ≥ 0.
 *
 * @param {string|number|null} value Field value.
 * @return {number|null} Seats.
 */
export function poolValue( value ) {
	const text = String( value ?? '' ).trim();
	if ( '' === text ) {
		return null;
	}
	const n = Number( text );
	return Number.isFinite( n ) ? Math.max( 0, Math.floor( n ) ) : null;
}
