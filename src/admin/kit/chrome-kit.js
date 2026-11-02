/**
 * The admin chrome kit's markup for the React kit and the admin apps (UI-PLAN Phase 4's tail; the library's "kit's
 * markup for scripts", 0.54.0, CONTRACT §7). On a chrome screen the library's script exposes `window.roosterAdmin.ui`:
 * the components then print the library's own markup (its class strings, its anatomy), which the library's stylesheet
 * draws, and need no CSS of their own (the owner's ruling: fix the HTML, never compensate with CSS). Where it is absent
 * (the portal on the front end, a screen without the chrome, the unit tests) they print the LMS's kit classes exactly as
 * before.
 *
 * Read at each call, never cached: the apps' bundles load before the chrome's script, and every app renders after
 * DOMContentLoaded, when the chrome's script has run.
 */

/**
 * The library's markup for scripts on a chrome screen, else null.
 *
 * @return {Object|null} window.roosterAdmin.ui ({classes, labels, icon, button, badge, notice, toggle, empty}).
 */
export function chromeUi() {
	const ra = 'undefined' === typeof window ? null : window.roosterAdmin;
	return ra && ra.ui && ra.ui.classes ? ra.ui : null;
}

/**
 * The LMS button variants on the kit's (secondary, the LMS's default, is the kit's outline, the default; dim is ghost).
 */
export const BUTTON_VARIANTS = {
	secondary: 'outline',
	outline: 'outline',
	primary: 'primary',
	ghost: 'ghost',
	dim: 'ghost',
	destructive: 'destructive',
	mono: 'mono',
};

/**
 * The LMS badge tones on the kit's (secondary is mono).
 */
export const BADGE_TONES = {
	primary: 'primary',
	success: 'success',
	warning: 'warning',
	destructive: 'destructive',
	info: 'info',
	secondary: 'mono',
	mono: 'mono',
};

/**
 * The LMS notice tones on the kit's (error is destructive; neutral and secondary are mono).
 */
export const NOTICE_TONES = {
	info: 'info',
	success: 'success',
	warning: 'warning',
	destructive: 'destructive',
	error: 'destructive',
	mono: 'mono',
	neutral: 'mono',
	secondary: 'mono',
};

/**
 * The icon of each kit notice tone (Ui::notice(); always in the page's sprite).
 */
export const NOTICE_ICONS = {
	info: 'info',
	success: 'circle-check',
	warning: 'triangle-alert',
	destructive: 'circle-alert',
	mono: 'message-square',
};

/**
 * The org builder's classes that only restyled a kit piece in its own look (panels.scss): not printed on a chrome
 * screen, where the kit's recipe draws the piece.
 */
const RESTYLES = [
	'rl-obp-btn',
	'rl-obp-notice',
	'rl-obp-field',
	'rl-obp-empty',
	'rl-pb-btn',
];

const FAMILIES = [
	'button',
	'badge',
	'notice',
	'input',
	'select',
	'textarea',
	'check',
	'empty',
];

/**
 * Words joined (falsy dropped).
 *
 * @param {...*} parts Parts.
 * @return {string} Classes.
 */
function words( ...parts ) {
	return parts.filter( Boolean ).join( ' ' );
}

/**
 * The class string of a kit piece: on a chrome screen the library's (`roosterAdmin.ui.classes`), the LMS's kit classes
 * translated (the family, the variant or tone, the size; the caller's own classes kept), elsewhere the LMS's string as
 * given, byte for byte.
 *
 * - `rooster-lms-button[--variant][--sm|--lg][--block]` → the kit's button (secondary → outline, dim → ghost).
 * - `rooster-lms-badge[--tone][--sm][--solid]` → the kit's badge (secondary → mono).
 * - `rooster-lms-notice[--tone]` → the kit's inline notice (its anatomy is Notice's).
 * - `rooster-lms-input` → the kit's input (`kit`: short, medium, code); `rooster-lms-select[--sm]` → its select;
 *   `rooster-lms-textarea` → its textarea (`kit.code`); `rooster-lms-check` → its check; `rooster-lms-empty` → its
 *   empty state (`kit.compact`).
 *
 * @param {string} lms   The LMS's classes, as printed off the chrome.
 * @param {Object} [kit] The kit's options the LMS's classes do not say (input: short, medium, code; button: iconOnly;
 *                       notice: inline (default true); empty: compact).
 * @return {string} Classes.
 */
export function kitClass( lms, kit = {} ) {
	const ui = chromeUi();
	if ( ! ui ) {
		return lms;
	}
	const tokens = String( lms || '' )
		.split( /\s+/ )
		.filter( Boolean );
	const family = FAMILIES.find( ( f ) =>
		tokens.includes( 'rooster-lms-' + f )
	);
	if ( ! family ) {
		return tokens.filter( ( t ) => ! RESTYLES.includes( t ) ).join( ' ' );
	}
	const base = 'rooster-lms-' + family;
	const mods = [];
	const rest = [];
	tokens.forEach( ( t ) => {
		if ( t === base || RESTYLES.includes( t ) ) {
			return;
		}
		if ( 0 === t.indexOf( base + '--' ) ) {
			mods.push( t.slice( base.length + 2 ) );
		} else {
			rest.push( t );
		}
	} );
	const has = ( m ) => mods.includes( m );
	const extra = rest.join( ' ' );
	const c = ui.classes;
	switch ( family ) {
		case 'button': {
			const variant =
				mods.map( ( m ) => BUTTON_VARIANTS[ m ] ).find( Boolean ) ||
				'outline';
			let size;
			if ( has( 'sm' ) ) {
				size = 'sm';
			} else if ( has( 'lg' ) ) {
				size = 'lg';
			}
			return c.button( variant, {
				size,
				block: has( 'block' ),
				iconOnly: !! kit.iconOnly,
				class: extra,
			} );
		}
		case 'badge': {
			const tone =
				mods.map( ( m ) => BADGE_TONES[ m ] ).find( Boolean ) || 'mono';
			return c.badge( tone, {
				sm: has( 'sm' ),
				lg: has( 'lg' ),
				solid: has( 'solid' ),
				class: extra,
			} );
		}
		case 'notice': {
			const tone =
				mods.map( ( m ) => NOTICE_TONES[ m ] ).find( Boolean ) ||
				'info';
			return words(
				c.notice( tone, { inline: false !== kit.inline } ),
				extra
			);
		}
		case 'input':
			return words( c.input( kit ), extra );
		case 'select':
			return words( c.select(), extra );
		case 'textarea':
			return words( c.textarea(), kit.code && 'is-code', extra );
		case 'check':
			return words( c.check(), extra );
		default:
			return words( c.empty( kit ), extra );
	}
}

/**
 * An icon of the page's sprite, as the library prints it (Icons::svg(): a reference to its symbol; decorative).
 *
 * @param {Object} props             Props.
 * @param {string} props.name        Lucide name (the notices' icons, x and inbox are always in the sprite).
 * @param {number} [props.size]      Size in px.
 * @param {string} [props.className] More classes.
 * @return {Element} Icon.
 */
export function KitIcon( { name, size = 16, className } ) {
	return (
		<svg
			className={ words( 'rooster-admin-ico', className ) }
			data-ra-icon={ name }
			width={ size }
			height={ size }
			aria-hidden="true"
			focusable="false"
		>
			<use href={ '#rooster-admin-i-' + name } />
		</svg>
	);
}
