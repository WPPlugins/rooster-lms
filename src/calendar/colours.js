/**
 * The colour rules (K4; design/CALENDAR-CONTRACT.md §5): by course category (the category tree's colour), else by
 * provider; switchable to provider or delivery; cancelled dates muted. Text and edge colours are computed HERE, on
 * the client, against the page's real background (light or dark), so WCAG 1.4.3 (4.5:1 text) and 1.4.11 (3:1 edge)
 * hold in both schemes. Pure functions; Jest tests them. The palette comes from the module data
 * (PHP Live\Calendar\CalendarColours::palette()). H2 may add helpers here, keeping the exported names.
 */

/**
 * The RGB channels of a hex colour, or null.
 *
 * @param {string} hex #rgb or #rrggbb.
 * @return {number[]|null} [r, g, b].
 */
export function rgb( hex ) {
	const m = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(
		String( hex || '' ).trim()
	);
	if ( ! m ) {
		return null;
	}
	let h = m[ 1 ];
	if ( 3 === h.length ) {
		h = h.replace( /./g, ( c ) => c + c );
	}
	return [
		parseInt( h.slice( 0, 2 ), 16 ),
		parseInt( h.slice( 2, 4 ), 16 ),
		parseInt( h.slice( 4, 6 ), 16 ),
	];
}

/**
 * The hex of RGB channels.
 *
 * @param {number[]} channels [r, g, b].
 * @return {string} #rrggbb.
 */
export function toHex( channels ) {
	return (
		'#' +
		channels
			.map( ( c ) =>
				Math.max( 0, Math.min( 255, Math.round( c ) ) )
					.toString( 16 )
					.padStart( 2, '0' )
			)
			.join( '' )
	);
}

/**
 * WCAG relative luminance.
 *
 * @param {string} colour Hex colour.
 * @return {number} 0..1 (0 when the colour is not a hex colour).
 */
export function luminance( colour ) {
	const c = rgb( colour );
	if ( ! c ) {
		return 0;
	}
	const lin = c.map( ( v ) => {
		const s = v / 255;
		return s <= 0.04045
			? s / 12.92
			: Math.pow( ( s + 0.055 ) / 1.055, 2.4 );
	} );
	return 0.2126 * lin[ 0 ] + 0.7152 * lin[ 1 ] + 0.0722 * lin[ 2 ];
}

/**
 * WCAG contrast ratio of two colours.
 *
 * @param {string} a Hex colour.
 * @param {string} b Hex colour.
 * @return {number} 1..21.
 */
export function contrast( a, b ) {
	const la = luminance( a );
	const lb = luminance( b );
	return ( Math.max( la, lb ) + 0.05 ) / ( Math.min( la, lb ) + 0.05 );
}

/**
 * Black or white, whichever reads better on a colour (always ≥ 4.5:1: the worse case of the two is 4.58:1).
 *
 * @param {string} colour Hex colour.
 * @return {string} '#000000' or '#ffffff'.
 */
export function textOn( colour ) {
	return contrast( colour, '#000000' ) >= contrast( colour, '#ffffff' )
		? '#000000'
		: '#ffffff';
}

/**
 * An edge (border) colour that reads ≥ 3:1 against the page background (WCAG 1.4.11): the colour itself when it
 * does, else darkened (light page) or lightened (dark page) in 10 % steps until it does.
 *
 * @param {string} colour     Hex colour.
 * @param {string} background The page background ('#ffffff' when unknown).
 * @return {string} Hex colour.
 */
export function edgeOn( colour, background = '#ffffff' ) {
	const c = rgb( colour );
	const bg = rgb( background ) || [ 255, 255, 255 ];
	const dark = luminance( toHex( bg ) ) <= 0.5;
	if ( ! c ) {
		return dark ? '#ffffff' : '#000000';
	}
	let current = c;
	for ( let step = 0; step < 10; step++ ) {
		if ( contrast( toHex( current ), toHex( bg ) ) >= 3 ) {
			return toHex( current );
		}
		current = current.map( ( v ) =>
			dark ? v + ( 255 - v ) * 0.1 : v * 0.9
		);
	}
	return dark ? '#ffffff' : '#000000';
}

/**
 * The colour of an event under a colour rule: category (its colour, else the provider's), provider, or delivery;
 * the palette's `cancelled` for cancelled dates whatever the rule.
 *
 * @param {Object} event   Payload event (EVENT_KEYS).
 * @param {Object} palette Module data `palette` ({ provider: {slug: hex}, delivery: {slug: hex}, brand, cancelled }).
 * @param {string} by      'category' | 'provider' | 'delivery'.
 * @return {string} Hex colour.
 */
export function eventColour( event, palette, by = 'category' ) {
	const p = palette || {};
	if ( event && event.cancelled && p.cancelled ) {
		return p.cancelled;
	}
	const provider =
		( p.provider && event && p.provider[ event.provider ] ) ||
		p.brand ||
		'#1e63ce';
	if ( 'delivery' === by ) {
		return (
			( p.delivery && event && p.delivery[ event.delivery ] ) || provider
		);
	}
	if (
		'category' === by &&
		event &&
		event.category &&
		rgb( event.category.colour )
	) {
		return event.category.colour;
	}
	return provider;
}

/**
 * The three colours FullCalendar takes for an event.
 *
 * @param {Object} event      Payload event.
 * @param {Object} palette    Palette.
 * @param {string} by         Colour rule.
 * @param {string} background The page background.
 * @return {{backgroundColor: string, borderColor: string, textColor: string}} Colours.
 */
export function eventColours( event, palette, by, background ) {
	const colour = eventColour( event, palette, by );
	return {
		backgroundColor: colour,
		borderColor: edgeOn( colour, background ),
		textColor: textOn( colour ),
	};
}
