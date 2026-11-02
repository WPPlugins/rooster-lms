/**
 * Pure helpers of the persons blocks' editors (PERSONS-PLAN §4; design/PERSONS-CONTRACT.md §7): the CSV ID lists of
 * the attributes, the order of picked items, the alphabetical order of the pickers (persons by family name, PE-D10),
 * the labels of committees and units. No WordPress import: unit-tested with jest.
 */

/**
 * Most IDs one list attribute keeps (Persons\Render\Attributes::MAX_IDS).
 */
export const MAX_IDS = 100;

/**
 * The IDs of a CSV attribute: positive unique integers in order, at most MAX_IDS.
 *
 * @param {string|number|Array} value Attribute value.
 * @return {number[]} IDs.
 */
export function parseIds( value ) {
	let parts = [];
	if ( Array.isArray( value ) ) {
		parts = value;
	} else if ( typeof value === 'number' ) {
		parts = [ value ];
	} else if ( typeof value === 'string' ) {
		parts = value.split( /[\s,]+/ );
	}
	const out = [];
	for ( const part of parts ) {
		const id = parseInt( part, 10 );
		if ( id > 0 && ! out.includes( id ) ) {
			out.push( id );
			if ( out.length >= MAX_IDS ) {
				break;
			}
		}
	}
	return out;
}

/**
 * The CSV of IDs ("3,1,2"), cleaned as parseIds() does.
 *
 * @param {Array} ids IDs.
 * @return {string} CSV.
 */
export function serializeIds( ids ) {
	return parseIds( ids ).join( ',' );
}

/**
 * IDs with one added at the end (no duplicates).
 *
 * @param {string} csv Attribute value.
 * @param {number} id  ID.
 * @return {string} CSV.
 */
export function addId( csv, id ) {
	return serializeIds( [ ...parseIds( csv ), id ] );
}

/**
 * IDs without one.
 *
 * @param {string} csv Attribute value.
 * @param {number} id  ID.
 * @return {string} CSV.
 */
export function removeId( csv, id ) {
	return serializeIds(
		parseIds( csv ).filter( ( one ) => one !== Number( id ) )
	);
}

/**
 * IDs with the one at `index` moved by `delta` places (−1 up, +1 down); unchanged at the ends.
 *
 * @param {string} csv   Attribute value.
 * @param {number} index Position.
 * @param {number} delta −1 or +1.
 * @return {string} CSV.
 */
export function moveId( csv, index, delta ) {
	const ids = parseIds( csv );
	const target = index + delta;
	if (
		index < 0 ||
		index >= ids.length ||
		target < 0 ||
		target >= ids.length
	) {
		return serializeIds( ids );
	}
	const [ item ] = ids.splice( index, 1 );
	ids.splice( target, 0, item );
	return serializeIds( ids );
}

/**
 * A collator of a language (numbers compared as numbers); falls back to the default locale.
 *
 * @param {string} lang BCP 47 code.
 * @return {Intl.Collator} Collator.
 */
export function collator( lang ) {
	try {
		return new Intl.Collator( lang || undefined, {
			numeric: true,
			sensitivity: 'base',
		} );
	} catch ( e ) {
		return new Intl.Collator( undefined, {
			numeric: true,
			sensitivity: 'base',
		} );
	}
}

/**
 * Options sorted alphabetically by their sort key (`sort`, else `label`) in a language; equal keys by ID.
 *
 * @param {Array<{id: number, label: string, sort?: string}>} options Options.
 * @param {string}                                            lang    BCP 47 code.
 * @return {Array} A new sorted array.
 */
export function sortOptions( options, lang ) {
	const coll = collator( lang );
	return [ ...options ].sort(
		( a, b ) =>
			coll.compare( a.sort || a.label || '', b.sort || b.label || '' ) ||
			a.id - b.id
	);
}

/**
 * The site's order of persons' names (Settings person_name_order, PE review I18N-9): 'family' (family name, then
 * given name) or 'written' (as written), from window.roosterLmsPersons (PersonsModule::editor_data()).
 *
 * @param {Object} [from] The global object (tests).
 * @return {string} 'family' | 'written'.
 */
export function nameOrder( from ) {
	const scope = from || ( typeof window !== 'undefined' ? window : {} );
	const data = scope.roosterLmsPersons;
	return data && data.nameOrder === 'written' ? 'written' : 'family';
}

/**
 * A person of R137 as an option: label "Honorific Given Family" (the display name), sorted as the site lists persons
 * (PE-D10; the PHP lists' Person::compare_names()): by family name then given name, or as written.
 *
 * @param {Object} item R137 item (id, display_name, given_name?, family_name?, headline?).
 * @return {{id: number, label: string, sort: string, hint: string}} Option.
 */
export function personOption( item ) {
	const family = item.family_name || '';
	const given = item.given_name || '';
	const label = item.display_name || [ given, family ].join( ' ' ).trim();
	const written = [ given, family ].join( ' ' ).trim();
	let sort = label;
	if ( family ) {
		sort =
			nameOrder() === 'written'
				? written
				: `${ family } ${ given }`.trim();
	}
	return {
		id: Number( item.id ),
		label: label || `#${ item.id }`,
		sort,
		hint: item.headline || '',
	};
}

/**
 * A committee of R140 as an option: "Name (Owner)".
 *
 * @param {Object} item R140 item (id, name, owner_name?).
 * @return {{id: number, label: string}} Option.
 */
export function committeeOption( item ) {
	const name = item.name || `#${ item.id }`;
	return {
		id: Number( item.id ),
		label: item.owner_name ? `${ name } (${ item.owner_name })` : name,
	};
}

/**
 * The options of the IDs picked, in the picked order; unknown IDs keep a "#ID" label until they load.
 *
 * @param {number[]} ids     Picked IDs.
 * @param {Array}    options Known options.
 * @return {Array<{id: number, label: string}>} Options.
 */
export function pickedOptions( ids, options ) {
	const byId = new Map( options.map( ( o ) => [ Number( o.id ), o ] ) );
	return ids.map(
		( id ) =>
			byId.get( id ) || {
				id,
				label: `#${ id }`,
			}
	);
}

/**
 * Options whose label (or hint) holds the search text, accents and case ignored (Greek final sigma too).
 *
 * @param {Array}  options Options.
 * @param {string} search  Text.
 * @return {Array} Matching options.
 */
export function filterOptions( options, search ) {
	const needle = fold( search );
	if ( ! needle ) {
		return options;
	}
	return options.filter(
		( o ) =>
			fold( o.label ).includes( needle ) ||
			fold( o.hint || '' ).includes( needle )
	);
}

/**
 * Lower case, no accents, final sigma as sigma (I18n\Fold's rules for search).
 *
 * @param {string} text Text.
 * @return {string} Folded text.
 */
export function fold( text ) {
	return String( text || '' )
		.normalize( 'NFD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.replace( /ς/g, 'σ' )
		.trim();
}

/**
 * The effective source of a block (Persons\Render\Query::source()): "context" with explicit lists follows the lists.
 *
 * @param {Object} attributes Block attributes.
 * @param {string} block      persons | person-groups.
 * @return {string} Source.
 */
export function effectiveSource( attributes, block ) {
	const source = attributes.source || 'context';
	if ( source !== 'context' ) {
		return source;
	}
	const has = ( key ) => parseIds( attributes[ key ] || '' ).length > 0;
	if ( block === 'persons' && has( 'persons' ) ) {
		return 'persons';
	}
	if ( has( 'committees' ) ) {
		return 'committees';
	}
	const owners =
		block === 'persons'
			? [ 'orgs', 'units', 'courses', 'lessons', 'categories' ]
			: [ 'orgs', 'units', 'courses', 'categories' ];
	if ( owners.some( has ) ) {
		return block === 'persons' ? 'targets' : 'owners';
	}
	return has( 'committeeTypes' ) ? 'all' : 'context';
}

/**
 * The attributes the server preview (ServerSideRender) needs (PE review PRESENTATION-9): without the colours,
 * typography, padding and margin that useBlockProps() already applies to the editor's wrapper (they would apply
 * twice), keeping what only the server applies: the border (skip-serialised, put on each card) with its preset
 * borderColor, and the Block spacing (blockGap: the cards' gaps).
 *
 * @param {Object} attributes Block attributes.
 * @return {Object} Attributes for ServerSideRender.
 */
export function previewAttributes( attributes ) {
	const {
		backgroundColor,
		textColor,
		linkColor,
		gradient,
		fontSize,
		fontFamily,
		style,
		...rest
	} = attributes || {};
	const kept = {};
	if ( style && style.border ) {
		kept.border = style.border;
	}
	if ( style && style.spacing && style.spacing.blockGap !== undefined ) {
		kept.spacing = { blockGap: style.spacing.blockGap };
	}
	if ( Object.keys( kept ).length ) {
		rest.style = kept;
	}
	return rest;
}

/**
 * The colour a colour attribute shows in a palette (PE review PRESENTATION-10): a theme preset's slug as its colour,
 * a #hex as it is.
 *
 * @param {string} value  Attribute value (a preset slug or #hex; '' = none).
 * @param {Array}  colors The theme palette ({slug, color}).
 * @return {string|undefined} CSS colour or undefined.
 */
export function colorShown( value, colors ) {
	if ( ! value ) {
		return undefined;
	}
	const preset = ( colors || [] ).find( ( c ) => c.slug === value );
	return preset ? preset.color : value;
}

/**
 * The attribute value of a picked colour: the preset's slug when it is a palette colour (the theme can change it),
 * else the #hex; '' when cleared.
 *
 * @param {string|undefined} color  Picked colour.
 * @param {Array}            colors The theme palette ({slug, color}).
 * @return {string} Attribute value.
 */
export function colorValue( color, colors ) {
	if ( ! color ) {
		return '';
	}
	const preset = ( colors || [] ).find(
		( c ) =>
			typeof c.color === 'string' &&
			c.color.toLowerCase() === String( color ).toLowerCase()
	);
	return preset ? preset.slug : color;
}

/**
 * The site's apparent root for the pickers (PE review CORRECT-7, AR-Q4.2): {kind, id, org_id, filters} from
 * window.roosterLmsApparentRoot (PersonsModule::editor_data()), or null.
 *
 * @param {Object} [from] The global object (tests).
 * @return {Object|null} Node.
 */
export function apparentRoot( from ) {
	const scope = from || ( typeof window !== 'undefined' ? window : {} );
	const node = scope.roosterLmsApparentRoot;
	return node &&
		( node.kind === 'org' || node.kind === 'unit' ) &&
		node.id > 0
		? node
		: null;
}

/**
 * The IDs of a unit and every unit below it among an organisation's units ({id, parent_id}).
 *
 * @param {Array}  items  Units.
 * @param {number} rootId Root unit.
 * @return {Set<number>} IDs.
 */
export function subtreeIds( items, rootId ) {
	const children = new Map();
	( items || [] ).forEach( ( item ) => {
		const parent = Number( item.parent_id ) || 0;
		if ( ! children.has( parent ) ) {
			children.set( parent, [] );
		}
		children.get( parent ).push( Number( item.id ) );
	} );
	const out = new Set( [ Number( rootId ) ] );
	const todo = [ Number( rootId ) ];
	while ( todo.length ) {
		const next = todo.pop();
		( children.get( next ) || [] ).forEach( ( id ) => {
			if ( ! out.has( id ) ) {
				out.add( id );
				todo.push( id );
			}
		} );
	}
	return out;
}

/**
 * The photo size in px of an attribute value (s 64, m 120, l 200, or 48–320).
 *
 * @param {string} size Attribute value.
 * @return {number} Pixels.
 */
export function photoPx( size ) {
	const named = { s: 64, m: 120, l: 200 };
	if ( named[ size ] ) {
		return named[ size ];
	}
	const n = parseInt( size, 10 );
	return n > 0 ? Math.max( 48, Math.min( 320, n ) ) : 120;
}
