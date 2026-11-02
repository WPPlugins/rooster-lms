/**
 * The curriculum's model (W2 cb1; COURSE-BUILDER-PLAN §5.1): pure functions over the Curriculum tab's data (R65's
 * shape, enriched by CB-1: kind and availability per item). Every move, section change and removal returns a new
 * state; `layoutBody()` turns a state into R65 PUT's body, and `undoBody()` the body that puts an earlier state back
 * (a section deleted meanwhile comes back as a new section with its items).
 *
 * State: { rev, sections: [{id, key?, title, position}], items: [{id, unit_id, section_id, kind, title, …}] }.
 * Items keep their display order in `items`: the ones without a section first, then section by section.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * The key a section is referred to by in R65 PUT ('s<id>' for a stored one, its own key for a new one).
 *
 * @param {Object} section Section.
 * @return {string} Key.
 */
export function sectionKey( section ) {
	return section.id ? 's' + section.id : String( section.key );
}

/**
 * The section ID of an item, null for none.
 *
 * @param {Object} item Item.
 * @return {number|null} Section.
 */
function sectionOf( item ) {
	return item.section_id || null;
}

/**
 * The groups shown: the items without a section (when there are some), then each section with its items.
 *
 * @param {Object}  state      State.
 * @param {boolean} [withNone] Always list the "no section" group.
 * @return {Array<{section: Object|null, items: Array}>} Groups.
 */
export function groups( state, withNone = false ) {
	const out = [];
	const none = state.items.filter( ( i ) => null === sectionOf( i ) );
	if ( none.length || withNone || ! state.sections.length ) {
		out.push( { section: null, items: none } );
	}
	state.sections.forEach( ( s ) => {
		out.push( {
			section: s,
			items: state.items.filter( ( i ) => sectionOf( i ) === s.id ),
		} );
	} );
	return out;
}

/**
 * Items in display order (no section first, then by section order).
 *
 * @param {Array} sections Sections.
 * @param {Array} items    Items.
 * @return {Array} Items.
 */
export function ordered( sections, items ) {
	const rank = new Map( [ [ null, -1 ] ] );
	sections.forEach( ( s, i ) => rank.set( s.id, i ) );
	return items
		.map( ( item, i ) => ( { item, i } ) )
		.sort(
			( a, b ) =>
				( rank.get( sectionOf( a.item ) ) ?? 1e9 ) -
					( rank.get( sectionOf( b.item ) ) ?? 1e9 ) || a.i - b.i
		)
		.map( ( x ) => x.item );
}

/**
 * The state with one item moved to an index of a section.
 *
 * @param {Object}      state   State.
 * @param {number}      itemId  Item.
 * @param {number|null} section Target section (null = none).
 * @param {number}      index   Index among the target section's items (the moved one not counted).
 * @return {Object} State (the same object when nothing changes).
 */
export function moveItem( state, itemId, section, index ) {
	const item = state.items.find( ( i ) => i.id === itemId );
	if ( ! item ) {
		return state;
	}
	const target = section || null;
	const rest = state.items.filter( ( i ) => i.id !== itemId );
	const siblings = rest.filter( ( i ) => sectionOf( i ) === target );
	const at = Math.max( 0, Math.min( index, siblings.length ) );
	const before = siblings[ at ];
	const moved = { ...item, section_id: target };
	let items;
	if ( before ) {
		const pos = rest.indexOf( before );
		items = [ ...rest.slice( 0, pos ), moved, ...rest.slice( pos ) ];
	} else {
		items = [ ...rest, moved ];
	}
	items = ordered( state.sections, items );
	const same =
		items.length === state.items.length &&
		items.every(
			( x, i ) =>
				x.id === state.items[ i ].id &&
				sectionOf( x ) === sectionOf( state.items[ i ] )
		);
	return same ? state : { ...state, items };
}

/**
 * The state with one section moved to an index.
 *
 * @param {Object} state     State.
 * @param {number} sectionId Section.
 * @param {number} index     New index.
 * @return {Object} State.
 */
export function moveSection( state, sectionId, index ) {
	const from = state.sections.findIndex( ( s ) => s.id === sectionId );
	const to = Math.max( 0, Math.min( index, state.sections.length - 1 ) );
	if ( from < 0 || from === to ) {
		return state;
	}
	const sections = state.sections.slice();
	const [ s ] = sections.splice( from, 1 );
	sections.splice( to, 0, s );
	return {
		...state,
		sections,
		items: ordered( sections, state.items ),
	};
}

/**
 * Where Alt+↑ / Alt+↓ takes an item: one place up or down in its section; past the edge, the end of the previous
 * section (or the start of the next one). Null at the very top or bottom.
 *
 * @param {Object} state  State.
 * @param {number} itemId Item.
 * @param {number} dir    -1 up, +1 down.
 * @return {{section: number|null, index: number}|null} Target.
 */
export function stepTarget( state, itemId, dir ) {
	const item = state.items.find( ( i ) => i.id === itemId );
	if ( ! item ) {
		return null;
	}
	const list = groups( state, true );
	const g = list.findIndex(
		( x ) => ( x.section ? x.section.id : null ) === sectionOf( item )
	);
	const siblings = list[ g ].items;
	const at = siblings.findIndex( ( i ) => i.id === itemId );
	const next = at + dir;
	if ( next >= 0 && next < siblings.length ) {
		return { section: sectionOf( item ), index: next };
	}
	const other = list[ g + dir ];
	if ( ! other ) {
		return null;
	}
	return {
		section: other.section ? other.section.id : null,
		index: dir < 0 ? other.items.length : 0,
	};
}

/**
 * A new section (id null until R65 answers; `key` refers to it meanwhile): appended, or inserted at an index.
 *
 * @param {Object} state   State.
 * @param {string} key     Its key ('n…').
 * @param {string} title   Title.
 * @param {number} [index] Index among the sections (none: the end).
 * @return {Object} State.
 */
export function addSection( state, key, title, index ) {
	const fresh = {
		id: null,
		key,
		title,
		position: state.sections.length + 1,
	};
	// Owner 2026-10-20: "New section before / after" inserts at an index (the end without one).
	if (
		'number' !== typeof index ||
		index < 0 ||
		index >= state.sections.length
	) {
		return { ...state, sections: [ ...state.sections, fresh ] };
	}
	const sections = state.sections.slice();
	sections.splice( index, 0, fresh );
	return {
		...state,
		sections: sections.map( ( s, i ) => ( { ...s, position: i + 1 } ) ),
		items: ordered( sections, state.items ),
	};
}

/**
 * A section renamed.
 *
 * @param {Object}        state State.
 * @param {number|string} ref   Section ID, or the key of a new one.
 * @param {string}        title Title.
 * @return {Object} State.
 */
export function renameSection( state, ref, title ) {
	return {
		...state,
		sections: state.sections.map( ( s ) =>
			( s.id || s.key ) === ref ? { ...s, title } : s
		),
	};
}

/**
 * A section removed: its items go to "no section", after the ones there (as CurriculumService does).
 *
 * @param {Object} state     State.
 * @param {number} sectionId Section.
 * @return {Object} State.
 */
export function removeSection( state, sectionId ) {
	const moved = state.items
		.filter( ( i ) => sectionOf( i ) === sectionId )
		.map( ( i ) => ( { ...i, section_id: null } ) );
	const others = state.items.filter( ( i ) => sectionOf( i ) !== sectionId );
	const sections = state.sections.filter( ( s ) => s.id !== sectionId );
	const none = others.filter( ( i ) => null === sectionOf( i ) );
	const rest = others.filter( ( i ) => null !== sectionOf( i ) );
	return {
		...state,
		sections,
		items: ordered( sections, [ ...none, ...moved, ...rest ] ),
	};
}

/**
 * An item removed from the course.
 *
 * @param {Object} state  State.
 * @param {number} itemId Item.
 * @return {Object} State.
 */
export function removeItem( state, itemId ) {
	return { ...state, items: state.items.filter( ( i ) => i.id !== itemId ) };
}

/**
 * One item's fields changed.
 *
 * @param {Object} state  State.
 * @param {number} itemId Item.
 * @param {Object} patch  Fields.
 * @return {Object} State.
 */
export function patchItem( state, itemId, patch ) {
	return {
		...state,
		items: state.items.map( ( i ) =>
			i.id === itemId ? { ...i, ...patch } : i
		),
	};
}

/**
 * R65 PUT's body for a state.
 *
 * @param {Object} state            State.
 * @param {Object} [opts]           Options.
 * @param {Array}  [opts.removed]   Items to remove.
 * @param {string} [opts.textLang]  Language section titles are written in ('' = default).
 * @param {Object} [opts.recreated] Section ID → true: sections to send as new (deleted since).
 * @return {Object} Body (rev added by the caller).
 */
export function layoutBody( state, opts = {} ) {
	const recreated = opts.recreated || {};
	const sections = state.sections.map( ( s ) => ( {
		id: s.id && ! recreated[ s.id ] ? s.id : null,
		key: sectionKey( s ),
		title: s.title || '',
	} ) );
	const counters = {};
	const items = ordered( state.sections, state.items ).map( ( i ) => {
		const sec = state.sections.find(
			( s ) => s.id === sectionOf( i ) && null !== s.id
		);
		const key = sec ? sectionKey( sec ) : '';
		counters[ key ] = ( counters[ key ] || 0 ) + 1;
		return { id: i.id, section_key: key, position: counters[ key ] };
	} );
	const body = { sections, items, removed_items: opts.removed || [] };
	if ( opts.textLang ) {
		body.text_lang = opts.textLang;
	}
	return body;
}

/**
 * The body that puts an earlier state back after a change to `now`: sections deleted since are sent as new ones (their
 * items follow them by key); items added since are removed.
 *
 * @param {Object} before   Earlier state.
 * @param {Object} now      State after the change.
 * @param {string} textLang Language of the titles ('' = default).
 * @return {Object} Body.
 */
export function undoBody( before, now, textLang = '' ) {
	const alive = new Set( now.sections.map( ( s ) => s.id ) );
	const recreated = {};
	before.sections.forEach( ( s ) => {
		if ( s.id && ! alive.has( s.id ) ) {
			recreated[ s.id ] = true;
		}
	} );
	const had = new Set( before.items.map( ( i ) => i.id ) );
	const live = new Set( now.items.map( ( i ) => i.id ) );
	return layoutBody(
		{
			...before,
			// Items removed since cannot come back through R65 (they come back through R274).
			items: before.items.filter( ( i ) => live.has( i.id ) ),
		},
		{
			recreated,
			textLang,
			removed: now.items
				.filter( ( i ) => ! had.has( i.id ) )
				.map( ( i ) => i.id ),
		}
	);
}

/**
 * Merges R65's answer (sections, items, rev) with what the client knows of each item (kind, availability), keyed by
 * item ID: R65 answers lessons and quizzes only by type.
 *
 * @param {Object} prev   Previous state.
 * @param {Object} answer R65 answer, or an R273 / R274 `curriculum`.
 * @return {Object} State.
 */
export function mergeAnswer( prev, answer ) {
	const known = new Map(
		( prev ? prev.items : [] ).map( ( i ) => [ i.id, i ] )
	);
	const items = ( answer.items || [] ).map( ( i ) => {
		const was = known.get( i.id );
		return was && ! i.kind
			? {
					...i,
					kind: was.kind,
					unlock: was.unlock,
					days: was.days,
					at: was.at,
					flags_rev: was.flags_rev,
			  }
			: i;
	} );
	return {
		...( prev || {} ),
		...answer,
		sections: answer.sections || [],
		items,
	};
}

/**
 * The plain-language availability of an item ("After the previous one", "Day 3", the local date).
 *
 * @param {Object}   item   Item.
 * @param {Function} format ( utc ) → local text.
 * @return {string} Text ('' when always open).
 */
export function availabilityText( item, format ) {
	switch ( item.unlock ) {
		case 'after_previous':
			return __( 'After the previous one', 'rooster-lms' );
		case 'days':
			return sprintf(
				/* translators: %d: days after enrolment. */
				__( 'Day %d', 'rooster-lms' ),
				item.days || 0
			);
		case 'date':
			return item.at ? format( item.at ) : '';
		default:
			return '';
	}
}

/**
 * W2 review C-1: a curriculum step as an intent, applied to any state. "Keep mine" after a conflict and every Undo
 * re-apply only the user's own step to the newest state this page knows (the server's after a 409), never a layout
 * snapshot that would delete another editor's new sections or put their renames and moves back.
 *
 * Steps: {op: 'moveItem', item, section, index}, {op: 'moveSection', section, index}, {op: 'renameSection', section,
 * title} (section: ID, or the key of a new one), {op: 'addSection', key, title}, {op: 'removeSection', section},
 * {op: 'removeItems', items}, {op: 'restoreSection', section: {id, title}, index, items} (the Undo of a delete: the
 * section back at its place with its items, sent as a new section when it is gone).
 *
 * @param {Object} state State.
 * @param {Object} step  Step.
 * @return {{state: Object, removed: Array, recreated: Object}|null} The state after it, the items it removes and the
 *                                                                  sections it sends as new; null when it no longer
 *                                                                  applies (its item or section is gone).
 */
export function applyStep( state, step ) {
	const out = ( next, extra = {} ) => ( {
		state: next,
		removed: [],
		recreated: {},
		...extra,
	} );
	const hasItem = ( id ) => state.items.some( ( i ) => i.id === id );
	const hasSection = ( ref ) =>
		state.sections.some( ( s ) => ( s.id || s.key ) === ref );
	switch ( step && step.op ) {
		case 'moveItem':
			if (
				! hasItem( step.item ) ||
				( null !== ( step.section || null ) &&
					! hasSection( step.section ) )
			) {
				return null;
			}
			return out(
				moveItem( state, step.item, step.section || null, step.index )
			);
		case 'moveSection':
			return hasSection( step.section )
				? out( moveSection( state, step.section, step.index ) )
				: null;
		case 'renameSection':
			return hasSection( step.section )
				? out( renameSection( state, step.section, step.title ) )
				: null;
		case 'addSection':
			return state.sections.some( ( s ) => s.key === step.key )
				? out( state )
				: out( addSection( state, step.key, step.title, step.index ) );
		case 'removeSection':
			return hasSection( step.section )
				? out( removeSection( state, step.section ) )
				: null;
		case 'removeItems': {
			const ids = ( step.items || [] ).filter( hasItem );
			if ( ! ids.length ) {
				return null;
			}
			let next = state;
			ids.forEach( ( id ) => {
				next = removeItem( next, id );
			} );
			return out( next, { removed: ids } );
		}
		case 'restoreSection': {
			const sid = step.section.id;
			let sections = state.sections;
			const recreated = {};
			if ( ! hasSection( sid ) ) {
				const at = Math.max(
					0,
					Math.min( step.index, sections.length )
				);
				sections = [
					...sections.slice( 0, at ),
					{ id: sid, title: step.section.title, position: at + 1 },
					...sections.slice( at ),
				];
				recreated[ sid ] = true;
			}
			const back = new Set( step.items || [] );
			const moved = ( step.items || [] )
				.map( ( id ) => state.items.find( ( i ) => i.id === id ) )
				.filter( Boolean )
				.map( ( i ) => ( { ...i, section_id: sid } ) );
			const rest = state.items.filter( ( i ) => ! back.has( i.id ) );
			return out(
				{
					...state,
					sections,
					items: ordered( sections, [ ...moved, ...rest ] ),
				},
				{ recreated }
			);
		}
		default:
			return null;
	}
}

/**
 * The step that undoes a step made on `before` (W2 review C-1); null for one that is undone another way (removing
 * items comes back through R274 with the learners' progress).
 *
 * @param {Object} before State before the step.
 * @param {Object} step   Step.
 * @return {Object|null} Inverse step.
 */
export function inverseStep( before, step ) {
	switch ( step && step.op ) {
		case 'moveItem': {
			const item = before.items.find( ( i ) => i.id === step.item );
			if ( ! item ) {
				return null;
			}
			const from = sectionOf( item );
			return {
				op: 'moveItem',
				item: item.id,
				section: from,
				index: before.items
					.filter( ( i ) => sectionOf( i ) === from )
					.findIndex( ( i ) => i.id === item.id ),
			};
		}
		case 'moveSection':
			return {
				op: 'moveSection',
				section: step.section,
				index: before.sections.findIndex(
					( s ) => s.id === step.section
				),
			};
		case 'renameSection': {
			const s = before.sections.find(
				( x ) => ( x.id || x.key ) === step.section
			);
			return s
				? {
						op: 'renameSection',
						section: step.section,
						title: s.title,
				  }
				: null;
		}
		case 'addSection':
			return { op: 'removeSection', section: step.key };
		case 'removeSection': {
			const at = before.sections.findIndex(
				( s ) => s.id === step.section
			);
			if ( at < 0 ) {
				return null;
			}
			return {
				op: 'restoreSection',
				section: {
					id: step.section,
					title: before.sections[ at ].title,
				},
				index: at,
				items: before.items
					.filter( ( i ) => sectionOf( i ) === step.section )
					.map( ( i ) => i.id ),
			};
		}
		default:
			return null;
	}
}

/**
 * A step with its section references mapped (a new section's key, or a recreated section's old ID → its ID now).
 *
 * @param {Object}   step Step.
 * @param {Function} map  ( ref ) → ref.
 * @return {Object} Step.
 */
export function resolveStep( step, map ) {
	if ( ! step ) {
		return step;
	}
	const out = { ...step };
	if ( 'restoreSection' === step.op ) {
		out.section = { ...step.section, id: map( step.section.id ) };
	} else if ( undefined !== step.section && null !== step.section ) {
		out.section = map( step.section );
	}
	return out;
}
