/**
 * Pure helpers of the category picker: which ancestors are still unknown, and option labels that show each term
 * with its parent path ("Parent › Child"). No WordPress imports, so they run in unit tests as they are.
 */

/**
 * Longest parent chain followed (protects against loops in inconsistent data).
 */
const MAX_DEPTH = 100;

/**
 * Normalises a term list or map into a map by ID.
 *
 * @param {Array|Object|Map} terms Terms ({ id, name, parent }) as an array, a plain object or a Map keyed by ID.
 * @return {Map<number, Object>} Terms by ID.
 */
export function byId( terms ) {
	if ( terms instanceof Map ) {
		return terms;
	}
	const out = new Map();
	const list = Array.isArray( terms ) ? terms : Object.values( terms || {} );
	list.forEach( ( term ) => {
		if ( term && Number( term.id ) > 0 ) {
			out.set( Number( term.id ), term );
		}
	} );
	return out;
}

/**
 * The parent IDs that the labels of $ids need but that are not loaded yet, in ascending order.
 *
 * @param {Array|Object|Map} terms Loaded terms.
 * @param {number[]}         ids   Terms to label.
 * @return {number[]} Missing parent IDs.
 */
export function missingParents( terms, ids ) {
	const known = byId( terms );
	const missing = new Set();
	( ids || [] ).forEach( ( id ) => {
		const seen = new Set();
		let term = known.get( Number( id ) );
		while (
			term &&
			! seen.has( Number( term.id ) ) &&
			seen.size < MAX_DEPTH
		) {
			seen.add( Number( term.id ) );
			const parent = Number( term.parent ) || 0;
			if ( parent <= 0 ) {
				break;
			}
			if ( ! known.has( parent ) ) {
				missing.add( parent );
				break;
			}
			term = known.get( parent );
		}
	} );
	return Array.from( missing ).sort( ( a, b ) => a - b );
}

/**
 * The label of one term: its ancestors' names and its own, root first, joined by the separator. A chain that
 * ends in an ancestor not loaded yet starts with an ellipsis. '' for an unknown term.
 *
 * @param {Array|Object|Map} terms               Loaded terms.
 * @param {number}           id                  Term.
 * @param {Object}           [options]           Options.
 * @param {string}           [options.separator] Separator (default ' › ').
 * @param {Function}         [options.decode]    Decodes a raw name (default: none).
 * @return {string} Label.
 */
export function termLabel( terms, id, options = {} ) {
	const known = byId( terms );
	const separator = options.separator ?? ' › ';
	const decode = options.decode ?? ( ( name ) => name );
	const names = [];
	const seen = new Set();
	let term = known.get( Number( id ) );
	let truncated = false;
	while ( term && ! seen.has( Number( term.id ) ) ) {
		if ( seen.size >= MAX_DEPTH ) {
			truncated = true;
			break;
		}
		seen.add( Number( term.id ) );
		names.unshift( decode( String( term.name ?? '' ) ) );
		const parent = Number( term.parent ) || 0;
		if ( parent <= 0 ) {
			break;
		}
		term = known.get( parent );
		if ( ! term ) {
			truncated = true;
		}
	}
	if ( names.length === 0 ) {
		return '';
	}
	return ( truncated ? '…' + separator : '' ) + names.join( separator );
}

/**
 * Options of a select control: one per term ID (unknown IDs left out, duplicates once), in the given order.
 *
 * @param {Array|Object|Map} terms     Loaded terms.
 * @param {number[]}         ids       Terms to offer.
 * @param {Object}           [options] Options of termLabel().
 * @return {Array<{value: string, label: string}>} Options.
 */
export function termOptions( terms, ids, options = {} ) {
	const known = byId( terms );
	const out = [];
	const added = new Set();
	( ids || [] ).forEach( ( id ) => {
		const key = Number( id );
		if ( added.has( key ) || ! known.has( key ) ) {
			return;
		}
		added.add( key );
		out.push( {
			value: String( key ),
			label: termLabel( known, key, options ),
		} );
	} );
	return out;
}
