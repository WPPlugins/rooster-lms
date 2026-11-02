/**
 * QT S17 (QT-PLAN §5 N8–N9): the geometry of a question's zones, the mirror of Assessment\Zones (the server grades;
 * the editors draw and check, the quiz records clicks). Coordinates run from 0 to 1 over the image's width (x) and
 * height (y): rect [x, y, w, h], circle [cx, cy, rx, ry] (rx of the width, ry of the height), polygon [x1, y1, …]
 * (3 to 32 points), rounded to 4 decimals. Pure: tests/fixtures/qt-zones.json holds the cases this file's Jest test
 * and the PHP suite both check.
 */

export const SHAPES = [ 'rect', 'circle', 'polygon' ];
export const MAX_ZONES = 30;
export const MAX_POINTS = 32;
export const MAX_CLICKS = 30;

/**
 * A number rounded to 4 decimals the way PHP's round() does (pre-rounded to 15 significant digits first).
 *
 * @param {number} value Value.
 * @return {number} Rounded.
 */
export function round4( value ) {
	const n = Number( value );
	if ( ! Number.isFinite( n ) ) {
		return 0;
	}
	const scaled = Number( ( Math.abs( n ) * 10000 ).toPrecision( 15 ) );
	const out = Math.round( scaled ) / 10000;
	return n < 0 ? -out : out;
}

/**
 * The value clamped to 0..1.
 *
 * @param {number} v Value.
 * @return {number} Clamped.
 */
function unit( v ) {
	return Math.max( 0, Math.min( 1, v ) );
}

/**
 * The signed area of a polygon's coordinates.
 *
 * @param {number[]} c Coordinates.
 * @return {number} Area.
 */
function area( c ) {
	const count = Math.floor( c.length / 2 );
	let sum = 0;
	for ( let i = 0, j = count - 1; i < count; j = i++ ) {
		sum += c[ 2 * j ] * c[ 2 * i + 1 ] - c[ 2 * i ] * c[ 2 * j + 1 ];
	}
	return sum / 2;
}

/**
 * A zone's shape and coordinates cleaned (Zones::clean()), or null when they make no zone.
 *
 * @param {string} shape  Shape.
 * @param {Array}  coords Coordinates.
 * @return {{shape: string, coords: number[]}|null} Zone geometry.
 */
export function cleanZone( shape, coords ) {
	if ( ! SHAPES.includes( shape ) || ! Array.isArray( coords ) ) {
		return null;
	}
	let n = [];
	for ( const value of coords ) {
		const v =
			typeof value === 'number' ||
			( typeof value === 'string' && value.trim() !== '' )
				? Number( value )
				: NaN;
		if ( ! Number.isFinite( v ) ) {
			return null;
		}
		n.push( unit( v ) );
	}
	if ( shape === 'rect' ) {
		if ( n.length !== 4 ) {
			return null;
		}
		const w = Math.min( n[ 2 ], 1 - n[ 0 ] );
		const h = Math.min( n[ 3 ], 1 - n[ 1 ] );
		n = [ n[ 0 ], n[ 1 ], w, h ];
		if ( round4( w ) <= 0 || round4( h ) <= 0 ) {
			return null;
		}
	} else if ( shape === 'circle' ) {
		if (
			n.length !== 4 ||
			round4( n[ 2 ] ) <= 0 ||
			round4( n[ 3 ] ) <= 0
		) {
			return null;
		}
	} else {
		if ( n.length % 2 !== 0 || n.length < 6 || n.length > 2 * MAX_POINTS ) {
			return null;
		}
		if ( Math.abs( area( n.map( round4 ) ) ) <= 1e-8 ) {
			return null;
		}
	}
	return { shape, coords: n.map( round4 ) };
}

/**
 * Whether a point lies in a zone (edge included; a polygon by the even-odd rule).
 *
 * @param {{shape: string, coords: number[]}} zone Zone.
 * @param {number}                            x    X.
 * @param {number}                            y    Y.
 * @return {boolean} Whether it does.
 */
export function contains( zone, x, y ) {
	const c = ( zone && Array.isArray( zone.coords ) ? zone.coords : [] ).map(
		Number
	);
	switch ( zone && zone.shape ) {
		case 'rect':
			return (
				c.length === 4 &&
				x >= c[ 0 ] - 1e-9 &&
				x <= c[ 0 ] + c[ 2 ] + 1e-9 &&
				y >= c[ 1 ] - 1e-9 &&
				y <= c[ 1 ] + c[ 3 ] + 1e-9
			);
		case 'circle': {
			if ( c.length !== 4 || c[ 2 ] <= 0 || c[ 3 ] <= 0 ) {
				return false;
			}
			const dx = ( x - c[ 0 ] ) / c[ 2 ];
			const dy = ( y - c[ 1 ] ) / c[ 3 ];
			return dx * dx + dy * dy <= 1 + 1e-9;
		}
		case 'polygon': {
			const count = Math.floor( c.length / 2 );
			let inside = false;
			for ( let i = 0, j = count - 1; i < count; j = i++ ) {
				const xi = c[ 2 * i ];
				const yi = c[ 2 * i + 1 ];
				const xj = c[ 2 * j ];
				const yj = c[ 2 * j + 1 ];
				if (
					yi > y !== yj > y &&
					x < ( ( xj - xi ) * ( y - yi ) ) / ( yj - yi ) + xi
				) {
					inside = ! inside;
				}
			}
			return inside;
		}
	}
	return false;
}

/**
 * A rounded point.
 *
 * @param {number} x X.
 * @param {number} y Y.
 * @return {{x: number, y: number}} Point.
 */
function point( x, y ) {
	return { x: round4( unit( x ) ), y: round4( unit( y ) ) };
}

/**
 * A point inside a zone (Zones::inside_point()): a rect's or circle's centre; a polygon's centroid when inside, else
 * the middle of the first inside stretch of the line through its middle height; a vertex at worst.
 *
 * @param {{shape: string, coords: number[]}} zone Zone.
 * @return {{x: number, y: number}} Point.
 */
export function insidePoint( zone ) {
	const c = ( zone && Array.isArray( zone.coords ) ? zone.coords : [] ).map(
		Number
	);
	if ( zone && zone.shape === 'rect' && c.length === 4 ) {
		return point( c[ 0 ] + c[ 2 ] / 2, c[ 1 ] + c[ 3 ] / 2 );
	}
	if ( zone && zone.shape === 'circle' && c.length === 4 ) {
		return point( c[ 0 ], c[ 1 ] );
	}
	const count = Math.floor( c.length / 2 );
	if ( count < 3 ) {
		return point( c[ 0 ] || 0, c[ 1 ] || 0 );
	}
	const a = area( c );
	let cx = 0;
	let cy = 0;
	for ( let i = 0, j = count - 1; i < count; j = i++ ) {
		const cross = c[ 2 * j ] * c[ 2 * i + 1 ] - c[ 2 * i ] * c[ 2 * j + 1 ];
		cx += ( c[ 2 * j ] + c[ 2 * i ] ) * cross;
		cy += ( c[ 2 * j + 1 ] + c[ 2 * i + 1 ] ) * cross;
	}
	if ( Math.abs( a ) > 1e-12 ) {
		const centre = point( cx / ( 6 * a ), cy / ( 6 * a ) );
		if ( contains( zone, centre.x, centre.y ) ) {
			return centre;
		}
	}
	const ys = [];
	for ( let i = 0; i < count; i++ ) {
		ys.push( c[ 2 * i + 1 ] );
	}
	const y = ( Math.min( ...ys ) + Math.max( ...ys ) ) / 2;
	const cross = [];
	for ( let i = 0, j = count - 1; i < count; j = i++ ) {
		const yi = c[ 2 * i + 1 ];
		const yj = c[ 2 * j + 1 ];
		if ( yi > y !== yj > y ) {
			cross.push(
				( ( c[ 2 * j ] - c[ 2 * i ] ) * ( y - yi ) ) / ( yj - yi ) +
					c[ 2 * i ]
			);
		}
	}
	cross.sort( ( p, q ) => p - q );
	if ( cross.length >= 2 ) {
		const mid = point( ( cross[ 0 ] + cross[ 1 ] ) / 2, y );
		if ( contains( zone, mid.x, mid.y ) ) {
			return mid;
		}
	}
	return point( c[ 0 ], c[ 1 ] );
}

/**
 * The zone a click hits (Zones::hit()): the topmost one containing it (the last drawn), else ''.
 *
 * @param {Array}  zones Zones {uuid, shape, coords} in authored order.
 * @param {number} x     X.
 * @param {number} y     Y.
 * @return {string} Zone UUID or ''.
 */
export function hit( zones, x, y ) {
	let found = '';
	for ( const zone of Array.isArray( zones ) ? zones : [] ) {
		if ( contains( zone, x, y ) ) {
			found = String( zone.uuid || '' );
		}
	}
	return found;
}

/**
 * The clicks of a Hotspot's field ("x,y;x,y"), the malformed ones left out.
 *
 * @param {string} value Field value.
 * @return {Array<{x: number, y: number}>} Points.
 */
export function parsePoints( value ) {
	const out = [];
	for ( const pair of String( value || '' ).split( ';' ) ) {
		const m = /^\s*([0-9.eE+-]+)\s*,\s*([0-9.eE+-]+)\s*$/.exec( pair );
		if ( ! m ) {
			continue;
		}
		const x = Number( m[ 1 ] );
		const y = Number( m[ 2 ] );
		if ( Number.isFinite( x ) && Number.isFinite( y ) ) {
			out.push( point( x, y ) );
		}
	}
	return out.slice( 0, MAX_CLICKS );
}

/**
 * A Hotspot's field value from its clicks.
 *
 * @param {Array<{x: number, y: number}>} points Points.
 * @return {string} Value.
 */
export function formatPoints( points ) {
	return ( Array.isArray( points ) ? points : [] )
		.map( ( p ) => `${ round4( p.x ) },${ round4( p.y ) }` )
		.join( ';' );
}

/**
 * The SVG element of a zone in a 0..1000 view box: [tag, attributes].
 *
 * @param {{shape: string, coords: number[]}} zone Zone.
 * @return {Array} [tag, attributes] or null.
 */
export function svgOf( zone ) {
	const c = ( zone && Array.isArray( zone.coords ) ? zone.coords : [] ).map(
		( v ) => Math.round( Number( v ) * 10000 ) / 10
	);
	switch ( zone && zone.shape ) {
		case 'rect':
			return [
				'rect',
				{ x: c[ 0 ], y: c[ 1 ], width: c[ 2 ], height: c[ 3 ] },
			];
		case 'circle':
			return [
				'ellipse',
				{ cx: c[ 0 ], cy: c[ 1 ], rx: c[ 2 ], ry: c[ 3 ] },
			];
		case 'polygon': {
			const points = [];
			for ( let i = 0; i + 1 < c.length; i += 2 ) {
				points.push( `${ c[ i ] },${ c[ i + 1 ] }` );
			}
			return [ 'polygon', { points: points.join( ' ' ) } ];
		}
	}
	return null;
}

/**
 * A new zone of a shape around a point (the editors' "Add area" and a click without a drag): a 20 % square, a circle
 * of 10 % of the width (ry from the image's aspect), a triangle.
 *
 * @param {string} shape  Shape.
 * @param {number} x      Centre x.
 * @param {number} y      Centre y.
 * @param {number} aspect Width / height of the image (1 when unknown).
 * @return {{shape: string, coords: number[]}} Zone geometry.
 */
export function defaultZone( shape, x = 0.5, y = 0.5, aspect = 1 ) {
	const ratio = aspect > 0 ? aspect : 1;
	if ( shape === 'circle' ) {
		return cleanZone( 'circle', [ x, y, 0.1, 0.1 * ratio ] );
	}
	if ( shape === 'polygon' ) {
		const dy = 0.1 * ratio;
		return cleanZone( 'polygon', [
			x,
			Math.max( 0, y - dy ),
			Math.min( 1, x + 0.1 ),
			Math.min( 1, y + dy ),
			Math.max( 0, x - 0.1 ),
			Math.min( 1, y + dy ),
		] );
	}
	const w = 0.2;
	const h = Math.min( 1, 0.2 * ratio );
	return cleanZone( 'rect', [
		Math.max( 0, Math.min( 1 - w, x - w / 2 ) ),
		Math.max( 0, Math.min( 1 - h, y - h / 2 ) ),
		w,
		h,
	] );
}
