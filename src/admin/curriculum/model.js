/**
 * The curriculum builder's state (A2-PLAN 8.2): pure functions over { rev, sections, items, removed, seq, dirty }.
 * Sections: { key, id, title } in order ("s{id}" for stored ones, "n{seq}" for new ones). Items: { key, id, unitId,
 * postId, type, title, sectionKey ('' = no section), required, preview, published, editUrl, pending } in curriculum
 * order (no section first, then by section). Pending items come from the Add panel and are placed by R66 on Save.
 */

/**
 * The state of an R65 GET body.
 *
 * @param {Object} body R65 body.
 * @return {Object} State.
 */
export function fromResponse( body ) {
	const sections = ( body.sections || [] ).map( ( s ) => ( {
		key: 's' + s.id,
		id: s.id,
		title: s.title,
	} ) );
	const items = ( body.items || [] ).map( ( i ) => ( {
		key: 'i' + i.id,
		id: i.id,
		unitId: i.unit_id,
		postId: i.post_id || 0,
		type: i.type,
		title: i.title,
		sectionKey: i.section_id ? 's' + i.section_id : '',
		required: !! i.required,
		preview: !! i.preview,
		published: false !== i.published,
		editUrl: i.edit_url || '',
		pending: null,
	} ) );
	return {
		rev: body.rev || '',
		sections,
		items,
		removed: [],
		seq: 0,
		dirty: false,
	};
}

/**
 * The groups shown: "no section" first (always, as a drop target), then the sections, each with its items.
 *
 * @param {Object} state     State.
 * @param {string} noneTitle Title of the "no section" group.
 * @return {Array<Object>} Groups { key, id, title, items, isNone }.
 */
export function groups( state, noneTitle ) {
	const out = [
		{ key: '', id: null, title: noneTitle, items: [], isNone: true },
	];
	state.sections.forEach( ( s ) =>
		out.push( {
			key: s.key,
			id: s.id,
			title: s.title,
			items: [],
			isNone: false,
		} )
	);
	const byKey = {};
	out.forEach( ( g ) => {
		byKey[ g.key ] = g;
	} );
	state.items.forEach( ( item ) => {
		( byKey[ item.sectionKey ] || out[ 0 ] ).items.push( item );
	} );
	return out;
}

/**
 * The items in curriculum order (no section, then each section), as groups() lists them.
 *
 * @param {Object} state State.
 * @return {Array<Object>} Items.
 */
function ordered( state ) {
	return groups( state, '' ).reduce(
		( all, g ) => all.concat( g.items ),
		[]
	);
}

/**
 * A copy of the state with changes, marked dirty.
 *
 * @param {Object} state  State.
 * @param {Object} change Changes.
 * @return {Object} State.
 */
function next( state, change ) {
	return { ...state, ...change, dirty: true };
}

/**
 * Moves an item to a section at an index of that section (clamped).
 *
 * @param {Object} state      State.
 * @param {string} itemKey    Item key.
 * @param {string} sectionKey Target section key ('' = no section).
 * @param {number} index      Index in the target section.
 * @return {Object} State.
 */
export function moveItem( state, itemKey, sectionKey, index ) {
	const item = state.items.find( ( i ) => i.key === itemKey );
	if ( ! item ) {
		return state;
	}
	const rest = ordered( state ).filter( ( i ) => i.key !== itemKey );
	const moved = { ...item, sectionKey };
	const target = rest.filter( ( i ) => i.sectionKey === sectionKey );
	const at = Math.max( 0, Math.min( index, target.length ) );
	const out = [];
	let placed = false;
	let seen = 0;
	const groupOrder = [ '' ].concat( state.sections.map( ( s ) => s.key ) );
	groupOrder.forEach( ( key ) => {
		rest.filter( ( i ) => i.sectionKey === key ).forEach( ( i ) => {
			if ( key === sectionKey && seen === at && ! placed ) {
				out.push( moved );
				placed = true;
			}
			if ( key === sectionKey ) {
				seen++;
			}
			out.push( i );
		} );
		if ( key === sectionKey && ! placed ) {
			out.push( moved );
			placed = true;
		}
	} );
	if ( ! placed ) {
		out.push( moved );
	}
	return next( state, { items: out } );
}

/**
 * Moves an item one place up or down inside its section; at the edge it goes to the end of the previous section or
 * the start of the next one (the keyboard path).
 *
 * @param {Object} state   State.
 * @param {string} itemKey Item key.
 * @param {number} delta   -1 or +1.
 * @return {Object} State.
 */
export function moveItemBy( state, itemKey, delta ) {
	const item = state.items.find( ( i ) => i.key === itemKey );
	if ( ! item ) {
		return state;
	}
	const siblings = ordered( state ).filter(
		( i ) => i.sectionKey === item.sectionKey
	);
	const index = siblings.findIndex( ( i ) => i.key === itemKey );
	const target = index + delta;
	if ( target >= 0 && target < siblings.length ) {
		return moveItem( state, itemKey, item.sectionKey, target );
	}
	const keys = [ '' ].concat( state.sections.map( ( s ) => s.key ) );
	const groupIndex = keys.indexOf( item.sectionKey ) + delta;
	if ( groupIndex < 0 || groupIndex >= keys.length ) {
		return state;
	}
	const otherKey = keys[ groupIndex ];
	const count = state.items.filter(
		( i ) => i.sectionKey === otherKey
	).length;
	return moveItem( state, itemKey, otherKey, delta < 0 ? count : 0 );
}

/**
 * Moves a section one place up or down.
 *
 * @param {Object} state      State.
 * @param {string} sectionKey Section key.
 * @param {number} delta      -1 or +1.
 * @return {Object} State.
 */
export function moveSection( state, sectionKey, delta ) {
	const index = state.sections.findIndex( ( s ) => s.key === sectionKey );
	const target = index + delta;
	if ( index < 0 || target < 0 || target >= state.sections.length ) {
		return state;
	}
	const sections = state.sections.slice();
	const [ moved ] = sections.splice( index, 1 );
	sections.splice( target, 0, moved );
	return next( state, { sections } );
}

/**
 * Moves a section to an index (drag and drop of sections).
 *
 * @param {Object} state      State.
 * @param {string} sectionKey Section key.
 * @param {number} index      Target index.
 * @return {Object} State.
 */
export function moveSectionTo( state, sectionKey, index ) {
	const from = state.sections.findIndex( ( s ) => s.key === sectionKey );
	if ( from < 0 ) {
		return state;
	}
	const sections = state.sections.slice();
	const [ moved ] = sections.splice( from, 1 );
	sections.splice(
		Math.max( 0, Math.min( index, sections.length ) ),
		0,
		moved
	);
	return next( state, { sections } );
}

/**
 * Appends a new section.
 *
 * @param {Object} state State.
 * @param {string} title Title.
 * @return {Object} State.
 */
export function addSection( state, title ) {
	const seq = state.seq + 1;
	return next( state, {
		seq,
		sections: state.sections.concat( [
			{ key: 'n' + seq, id: null, title },
		] ),
	} );
}

/**
 * Renames a section.
 *
 * @param {Object} state      State.
 * @param {string} sectionKey Section key.
 * @param {string} title      Title.
 * @return {Object} State.
 */
export function renameSection( state, sectionKey, title ) {
	return next( state, {
		sections: state.sections.map( ( s ) =>
			s.key === sectionKey ? { ...s, title } : s
		),
	} );
}

/**
 * Removes an empty section (a section with items is kept).
 *
 * @param {Object} state      State.
 * @param {string} sectionKey Section key.
 * @return {Object} State.
 */
export function removeSection( state, sectionKey ) {
	if ( state.items.some( ( i ) => i.sectionKey === sectionKey ) ) {
		return state;
	}
	return next( state, {
		sections: state.sections.filter( ( s ) => s.key !== sectionKey ),
	} );
}

/**
 * Removes an item from the course (stored items are sent as removed_items; pending ones are dropped).
 *
 * @param {Object} state   State.
 * @param {string} itemKey Item key.
 * @return {Object} State.
 */
export function removeItem( state, itemKey ) {
	const item = state.items.find( ( i ) => i.key === itemKey );
	if ( ! item ) {
		return state;
	}
	return next( state, {
		items: state.items.filter( ( i ) => i.key !== itemKey ),
		removed: item.id ? state.removed.concat( [ item.id ] ) : state.removed,
	} );
}

/**
 * Adds a pending item (an existing post, or a new draft to create) at the end of a section.
 *
 * @param {Object} state      State.
 * @param {Object} pending    { postId } or { create: { kind, title } }.
 * @param {string} type       lesson|quiz.
 * @param {string} title      Title shown.
 * @param {string} sectionKey Section key.
 * @return {Object} State.
 */
export function addPending( state, pending, type, title, sectionKey ) {
	const seq = state.seq + 1;
	const item = {
		key: 'p' + seq,
		id: null,
		unitId: 0,
		postId: pending.postId || 0,
		type,
		title,
		sectionKey,
		required: true,
		preview: false,
		published: !! pending.published,
		editUrl: '',
		pending,
	};
	const moved = moveItem(
		{ ...state, seq, items: state.items.concat( [ item ] ) },
		item.key,
		sectionKey,
		Number.MAX_SAFE_INTEGER
	);
	return { ...moved, seq };
}

/**
 * The post IDs already in the builder (stored and pending), so search results leave them out.
 *
 * @param {Object} state State.
 * @return {Array<number>} Post IDs.
 */
export function postIds( state ) {
	return state.items.map( ( i ) => i.postId ).filter( Boolean );
}

/**
 * Where an item is: its 1-based position, the count of its section and the section's title.
 *
 * @param {Object} state     State.
 * @param {string} itemKey   Item key.
 * @param {string} noneTitle Title of the "no section" group.
 * @return {Object|null} { position, count, section }.
 */
export function positionOf( state, itemKey, noneTitle ) {
	const group = groups( state, noneTitle ).find( ( g ) =>
		g.items.some( ( i ) => i.key === itemKey )
	);
	if ( ! group ) {
		return null;
	}
	return {
		position: group.items.findIndex( ( i ) => i.key === itemKey ) + 1,
		count: group.items.length,
		section: group.title,
	};
}

/**
 * The R65 PUT body (pending items must have their IDs by then).
 *
 * @param {Object} state State.
 * @return {Object} Body.
 */
export function toPayload( state ) {
	const position = {};
	return {
		rev: state.rev,
		sections: state.sections.map( ( s ) => ( {
			id: s.id,
			key: s.key,
			title: s.title,
		} ) ),
		items: ordered( state )
			.filter( ( i ) => i.id )
			.map( ( i ) => {
				position[ i.sectionKey ] =
					( position[ i.sectionKey ] || 0 ) + 1;
				return {
					id: i.id,
					section_key: i.sectionKey,
					position: position[ i.sectionKey ],
				};
			} ),
		removed_items: state.removed,
	};
}

/**
 * Counts for the panel: sections, lessons, quizzes.
 *
 * @param {Object} state State.
 * @return {Object} { sections, lessons, quizzes }.
 */
export function counts( state ) {
	return {
		sections: state.sections.length,
		lessons: state.items.filter( ( i ) => 'quiz' !== i.type ).length,
		quizzes: state.items.filter( ( i ) => 'quiz' === i.type ).length,
	};
}
