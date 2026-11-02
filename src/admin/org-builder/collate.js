/**
 * SB-FX (STRUCTURE-BUILDER-PLAN §1c "Alphabetical": the template gallery and every picker; the client's twin of
 * free's I18n\Collate): lists the viewer picks from sorted by the viewer's collation — Intl.Collator of the language
 * (CLDR: in Greek the Greek script before the Latin one; numbers as numbers, "Level 2" before "Level 10"; case and
 * accents ignored), ties kept in their given order. The language: the builder's editing language (the names are
 * shown in it), else the page's.
 *
 * Only what is shown for picking is sorted; the model's own orders (the types' order, the units' positions, which
 * type is first among the allowed children) stay as they are.
 */

const collators = new Map();

/**
 * The language to sort in.
 *
 * @param {Object} [model] Model (editingLang).
 * @return {string} BCP 47 code ('' = the browser's).
 */
export function sortLang( model ) {
	if ( model && model.editingLang ) {
		return String( model.editingLang );
	}
	if ( 'undefined' !== typeof document && document.documentElement ) {
		return document.documentElement.lang || '';
	}
	return '';
}

/**
 * The comparison of two names in a language.
 *
 * @param {string} lang BCP 47 code ('' = the browser's).
 * @return {Function} ( a, b ) → number.
 */
export function compareIn( lang ) {
	const key = lang || '';
	if ( ! collators.has( key ) ) {
		let compare;
		try {
			const collator = new Intl.Collator( key || undefined, {
				numeric: true,
				sensitivity: 'base',
			} );
			compare = collator.compare;
		} catch ( e ) {
			// An unknown tag: the browser's own collation.
			compare = ( a, b ) => String( a ).localeCompare( String( b ) );
		}
		collators.set( key, compare );
	}
	return collators.get( key );
}

/**
 * A copy of a list sorted by a name (stable: equal names keep their order).
 *
 * @param {Array}         list   Items.
 * @param {Function}      nameOf ( item ) → the name shown.
 * @param {Object|string} [lang] The model (its editing language) or a BCP 47 code.
 * @return {Array} Sorted copy.
 */
export function byName( list, nameOf, lang ) {
	const compare = compareIn(
		'string' === typeof lang ? lang : sortLang( lang )
	);
	return ( Array.isArray( list ) ? list : [] )
		.map( ( item, index ) => ( {
			item,
			index,
			name: String( nameOf( item ) || '' ),
		} ) )
		.sort( ( a, b ) => compare( a.name, b.name ) || a.index - b.index )
		.map( ( entry ) => entry.item );
}
