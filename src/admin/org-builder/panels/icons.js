/**
 * SB-P: the 22 unit-type icons (the Dashicons slugs of Pro's OrgTemplatesPage::ICONS, §2.1) drawn as our own small
 * inline SVGs (no icon font, no remote asset; works on the portal where Dashicons are not loaded). 20 × 20, stroke in
 * currentColor so every look colours them.
 */

/**
 * Slug → the shapes ([tag, attributes]) of its glyph.
 *
 * @type {Object<string, Array<Array>>}
 */
const GLYPHS = {
	'admin-multisite': [
		[ 'path', { d: 'M2 9.5 5.5 6 9 9.5V15H2z' } ],
		[ 'path', { d: 'M11 9.5 14.5 6 18 9.5V15h-7z' } ],
		[ 'path', { d: 'M6.5 6 10 2.5 13.5 6' } ],
		[ 'path', { d: 'M1 17.5h18' } ],
	],
	building: [
		[ 'rect', { x: 4, y: 2, width: 12, height: 16, rx: 1 } ],
		[
			'path',
			{
				d: 'M7 5.5h2M11 5.5h2M7 9h2M11 9h2M7 12.5h2M11 12.5h2M9 18v-3h2v3',
			},
		],
	],
	bank: [
		[ 'path', { d: 'M2 7 10 2.5 18 7z' } ],
		[ 'path', { d: 'M4.5 9v6M8.2 9v6M11.8 9v6M15.5 9v6M2 17.5h16' } ],
	],
	location: [
		[
			'path',
			{
				d: 'M10 18s-5.5-5.4-5.5-9.5a5.5 5.5 0 0 1 11 0C15.5 12.6 10 18 10 18z',
			},
		],
		[ 'circle', { cx: 10, cy: 8.5, r: 2 } ],
	],
	'admin-home': [
		[ 'path', { d: 'M2.5 9.5 10 3l7.5 6.5' } ],
		[ 'path', { d: 'M4.5 8v9.5h11V8M8.5 17.5v-5h3v5' } ],
	],
	store: [
		[ 'path', { d: 'M3 3h14l1.5 4.5h-17z' } ],
		[
			'path',
			{
				d: 'M1.5 7.5a2.4 2.4 0 0 0 4.3 1.4 2.6 2.6 0 0 0 4.2 0 2.6 2.6 0 0 0 4.2 0 2.4 2.4 0 0 0 4.3-1.4',
			},
		],
		[ 'path', { d: 'M3.5 10.5v7h13v-7M8 17.5v-4h4v4' } ],
	],
	palmtree: [
		[ 'path', { d: 'M10 8c-.5 3.5-.2 6.8 1 10' } ],
		[
			'path',
			{
				d: 'M10 8C8 5 5 4.5 2.5 6 5 6.5 7 7 10 8zM10 8c2-3 5-3.5 7.5-2-2.5.5-4.5 1-7.5 2zM10 8c0-3 1.5-5 4-6-1 2-2 4-4 6zM10 8C8.5 6 6 4.5 4 4.5 6 5.5 8 6.5 10 8z',
			},
		],
		[ 'path', { d: 'M6 18h9' } ],
	],
	networking: [
		[ 'circle', { cx: 10, cy: 4, r: 2 } ],
		[ 'circle', { cx: 4, cy: 16, r: 2 } ],
		[ 'circle', { cx: 16, cy: 16, r: 2 } ],
		[ 'path', { d: 'M10 6v4M4 14v-2h12v2M10 10v2' } ],
	],
	category: [
		[
			'path',
			{
				d: 'M2 5.5A1.5 1.5 0 0 1 3.5 4H8l2 2h6.5A1.5 1.5 0 0 1 18 7.5v8a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 2 15.5z',
			},
		],
	],
	groups: [
		[ 'circle', { cx: 10, cy: 6, r: 2.5 } ],
		[ 'circle', { cx: 4.5, cy: 8, r: 2 } ],
		[ 'circle', { cx: 15.5, cy: 8, r: 2 } ],
		[
			'path',
			{
				d: 'M5.5 17v-1.5a4.5 4.5 0 0 1 9 0V17M1 16v-1a3.5 3.5 0 0 1 4-3.4M19 16v-1a3.5 3.5 0 0 0-4-3.4',
			},
		],
	],
	'admin-users': [
		[ 'circle', { cx: 7.5, cy: 6.5, r: 3 } ],
		[ 'path', { d: 'M2 17v-1a5.5 5.5 0 0 1 11 0v1' } ],
		[
			'path',
			{ d: 'M13 3.8a3 3 0 0 1 0 5.4M15.5 11.3A5.5 5.5 0 0 1 18.5 16v1' },
		],
	],
	businessperson: [
		[ 'circle', { cx: 10, cy: 5.5, r: 3 } ],
		[ 'path', { d: 'M3.5 18v-2a6.5 6.5 0 0 1 13 0v2' } ],
		[ 'path', { d: 'm10 10.5-1 1.5 1 4 1-4z' } ],
	],
	'welcome-learn-more': [
		[ 'path', { d: 'M1.5 7.5 10 3.5l8.5 4-8.5 4z' } ],
		[
			'path',
			{ d: 'M5 9.2v4.3c0 1.2 2.2 2.5 5 2.5s5-1.3 5-2.5V9.2M18.5 7.5v5' },
		],
	],
	book: [
		[
			'path',
			{
				d: 'M10 5C8.5 3.8 6 3.3 2.5 3.5v12.5c3.5-.2 6 .3 7.5 1.5 1.5-1.2 4-1.7 7.5-1.5V3.5C14 3.3 11.5 3.8 10 5z',
			},
		],
		[ 'path', { d: 'M10 5v12.5' } ],
	],
	portfolio: [
		[ 'rect', { x: 2, y: 6, width: 16, height: 11, rx: 1.5 } ],
		[
			'path',
			{
				d: 'M7 6V4.5A1.5 1.5 0 0 1 8.5 3h3A1.5 1.5 0 0 1 13 4.5V6M2 11h16',
			},
		],
	],
	clipboard: [
		[ 'rect', { x: 4, y: 3.5, width: 12, height: 15, rx: 1.5 } ],
		[ 'path', { d: 'M7.5 3.5V2h5v1.5M7 9h6M7 12h6M7 15h4' } ],
	],
	awards: [
		[ 'circle', { cx: 10, cy: 7, r: 4.5 } ],
		[ 'path', { d: 'm7 10.5-1.5 7.5L10 15.5l4.5 2.5-1.5-7.5' } ],
	],
	flag: [
		[ 'path', { d: 'M4 18.5V2.5' } ],
		[
			'path',
			{ d: 'M4 3.5c3-1.5 5 1 8 0s3.5-1 4-1v8c-.5 0-1 0-4 1s-5-1.5-8 0' },
		],
	],
	shield: [
		[
			'path',
			{
				d: 'M10 2 3.5 4.5v5c0 4 2.8 7 6.5 8.5 3.7-1.5 6.5-4.5 6.5-8.5v-5z',
			},
		],
	],
	'star-filled': [
		[
			'path',
			{
				d: 'm10 2 2.4 5 5.4.7-4 3.8 1 5.4L10 14.3 5.2 16.9l1-5.4-4-3.8 5.4-.7z',
				fill: 'currentColor',
			},
		],
	],
	'admin-site': [
		[ 'circle', { cx: 10, cy: 10, r: 8 } ],
		[
			'path',
			{
				d: 'M2 10h16M10 2c2.2 2.2 3.3 4.8 3.3 8s-1.1 5.8-3.3 8c-2.2-2.2-3.3-4.8-3.3-8S7.8 4.2 10 2z',
			},
		],
	],
	'universal-access': [
		[ 'circle', { cx: 10, cy: 10, r: 8 } ],
		[ 'circle', { cx: 10, cy: 6, r: 1.2, fill: 'currentColor' } ],
		[ 'path', { d: 'M5.5 8.5 10 9.5l4.5-1M10 9.5V12l-2 3.5M10 12l2 3.5' } ],
	],
};

/**
 * The icon slugs in Pro's order.
 *
 * @type {Array<string>}
 */
export const ICONS = Object.freeze( Object.keys( GLYPHS ) );

/**
 * One icon (decorative: aria-hidden). Unknown slugs draw a neutral square.
 *
 * @param {Object} props        Props.
 * @param {string} props.slug   Dashicons slug.
 * @param {number} [props.size] Pixels.
 * @return {Element} SVG.
 */
export function Icon( { slug, size = 18 } ) {
	const shapes = GLYPHS[ slug ] || [
		[ 'rect', { x: 4, y: 4, width: 12, height: 12, rx: 2 } ],
	];
	return (
		<svg
			className="rl-obp-icon"
			width={ size }
			height={ size }
			viewBox="0 0 20 20"
			fill="none"
			stroke="currentColor"
			strokeWidth="1.6"
			strokeLinecap="round"
			strokeLinejoin="round"
			aria-hidden="true"
			focusable="false"
		>
			{ shapes.map( ( [ Tag, attrs ], i ) => (
				<Tag key={ i } { ...attrs } />
			) ) }
		</svg>
	);
}
