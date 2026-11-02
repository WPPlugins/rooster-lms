/**
 * SB-FIX UX-4 / BR-6 (SB-D02: capability-less columns are hidden): the tree's columns, from the adapter's
 * capabilities and the mode. A template holds no people, managers or seat pools, and add-ons count organisation
 * data: template mode shows Name, Type, Look (a template's default look) and the actions. The grid's columns follow
 * (`--rl-ob-cols` on `.rl-ob-grid`), and so do the header, `aria-colcount` and the cell mode's last cell.
 */

/** Every column in order, with its width in the wide grid. */
export const COLUMNS = [
	[ 'name', 'minmax(220px, 1fr)' ],
	[ 'type', '128px' ],
	[ 'people', '84px' ],
	[ 'managers', '112px' ],
	[ 'pool', '132px' ],
	[ 'look', '64px' ],
	[ 'addons', '128px' ],
	[ 'actions', '44px' ],
];

/**
 * The columns shown.
 *
 * @param {Object} model   Model (its mode).
 * @param {Object} adapter Adapter (its capabilities).
 * @return {Array<string>} Column keys, in order.
 */
export function columnsOf( model, adapter ) {
	const caps = ( adapter && adapter.capabilities ) || {};
	const template = !! model && 'template' === model.mode;
	return COLUMNS.map( ( [ key ] ) => key ).filter( ( key ) => {
		switch ( key ) {
			case 'people':
			case 'managers':
				return false !== caps.people;
			case 'pool':
				return false !== caps.seats;
			case 'look':
				return false !== caps.looks;
			case 'addons':
				return ! template;
			default:
				return true;
		}
	} );
}

/**
 * The grid's `grid-template-columns` for some columns.
 *
 * @param {Array<string>} cols Column keys.
 * @return {string} Value.
 */
export function columnsTemplate( cols ) {
	const widths = new Map( COLUMNS );
	return cols.map( ( key ) => widths.get( key ) ).join( ' ' );
}
