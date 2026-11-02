/**
 * Pure helpers of the category grid's level targets (rows { level, pageId }): the same rules as the server's
 * CategoryGrid::level_targets() when reading, and the editor's add / change / remove steps.
 */

export const MAX_TARGETS = 20;
export const MAX_LEVEL = 100;

/**
 * Valid rows only: level 1..MAX_LEVEL, pageId ≥ 0 (0 = not chosen yet, kept while editing), whole numbers.
 *
 * @param {Array} targets Attribute value.
 * @return {Array<{level: number, pageId: number}>} Rows.
 */
export function normalizeTargets( targets ) {
	if ( ! Array.isArray( targets ) ) {
		return [];
	}
	return targets
		.filter( ( row ) => row && typeof row === 'object' )
		.map( ( row ) => ( {
			level: Math.min(
				MAX_LEVEL,
				Math.max( 1, parseInt( row.level, 10 ) || 1 )
			),
			pageId: Math.max( 0, parseInt( row.pageId, 10 ) || 0 ),
		} ) )
		.slice( 0, MAX_TARGETS );
}

/**
 * A new row for the first level without one.
 *
 * @param {Array} targets Rows.
 * @return {Array} Rows with the new one, unchanged at MAX_TARGETS.
 */
export function addTarget( targets ) {
	const rows = normalizeTargets( targets );
	if ( rows.length >= MAX_TARGETS ) {
		return rows;
	}
	const used = new Set( rows.map( ( row ) => row.level ) );
	let level = 1;
	while ( used.has( level ) && level < MAX_LEVEL ) {
		level++;
	}
	return [ ...rows, { level, pageId: 0 } ];
}

/**
 * Changes one field of one row.
 *
 * @param {Array}  targets Rows.
 * @param {number} index   Row.
 * @param {string} key     'level' or 'pageId'.
 * @param {*}      value   New value.
 * @return {Array} Rows.
 */
export function updateTarget( targets, index, key, value ) {
	return normalizeTargets(
		normalizeTargets( targets ).map( ( row, i ) =>
			i === index ? { ...row, [ key ]: value } : row
		)
	);
}

/**
 * Removes one row.
 *
 * @param {Array}  targets Rows.
 * @param {number} index   Row.
 * @return {Array} Rows.
 */
export function removeTarget( targets, index ) {
	return normalizeTargets( targets ).filter( ( row, i ) => i !== index );
}

/**
 * Levels used by more than one row (the server keeps the first row of a level).
 *
 * @param {Array} targets Rows.
 * @return {Array<number>} Levels, ascending.
 */
export function duplicateLevels( targets ) {
	const seen = new Set();
	const twice = new Set();
	normalizeTargets( targets ).forEach( ( row ) => {
		if ( seen.has( row.level ) ) {
			twice.add( row.level );
		}
		seen.add( row.level );
	} );
	return [ ...twice ].sort( ( a, b ) => a - b );
}
