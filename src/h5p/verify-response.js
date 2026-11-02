/**
 * QT S13: the response the server verifies (H5P\Verify) for the three content types whose own statement carries
 * none, read from the content's instance when the quiz takes its answer: Single Choice Set the original answer
 * index per question (0 is right; its getXAPIData() children), Find the Hotspot the click `x[.]y` in percent of
 * the image (getCurrentState().position), Find Multiple Hotspots the chosen hotspot indexes (getCurrentState()).
 * Every other library keeps its statement's response. An empty result leaves the browser's score (origin CLIENT).
 */

const SEPARATOR = '[,]';
const BUILT = [
	'H5P.SingleChoiceSet',
	'H5P.ImageHotspotQuestion',
	'H5P.ImageMultipleHotspotQuestion',
];
const PAIR = '[.]';

/**
 * A coordinate with four decimals at most.
 *
 * @param {number} value Percent.
 * @return {string} Text.
 */
function coordinate( value ) {
	return String( Math.round( value * 10000 ) / 10000 );
}

/**
 * The response to post with an H5P question's answer.
 *
 * @param {string} library  The content's library ("Name major.minor" or the machine name).
 * @param {Object} instance The content's H5P instance (may be missing).
 * @param {string} response The statement's own response.
 * @return {string} Response.
 */
export function verifyResponse( library, instance, response ) {
	const name = String( library || '' ).split( ' ' )[ 0 ];
	const own = response ? String( response ) : '';
	// Review (stage 2+3): the three libraries below always build theirs (Single Choice Set's own statements carry the
	// shuffled position); every other library keeps its statement's response.
	if ( ! BUILT.includes( name ) ) {
		return own;
	}
	if ( ! instance ) {
		return '';
	}
	try {
		if (
			'H5P.SingleChoiceSet' === name &&
			'function' === typeof instance.getXAPIData
		) {
			const children = ( instance.getXAPIData() || {} ).children || [];
			return children
				.map( ( child ) => {
					const result =
						child && child.statement && child.statement.result;
					return result && undefined !== result.response
						? String( result.response )
						: '';
				} )
				.join( SEPARATOR );
		}
		if (
			'H5P.ImageHotspotQuestion' === name &&
			'function' === typeof instance.getCurrentState
		) {
			const state = instance.getCurrentState();
			const position = state && state.position;
			return position &&
				Number.isFinite( position.x ) &&
				Number.isFinite( position.y )
				? coordinate( position.x ) + PAIR + coordinate( position.y )
				: '';
		}
		if (
			'H5P.ImageMultipleHotspotQuestion' === name &&
			'function' === typeof instance.getCurrentState
		) {
			const state = instance.getCurrentState();
			return Array.isArray( state )
				? state
						.filter( ( index ) => Number.isInteger( index ) )
						.join( SEPARATOR )
				: '';
		}
	} catch ( e ) {
		return '';
	}
	return '';
}
