/**
 * Rooster LMS front-end boot (RX1, the Rooster Zero brief of 2026-10-21): a small script module that fetches the real
 * scripts on the visitor's first intent, so no first view pays for them: front.js (menu, search, account dialog,
 * carousel, summaries, auto-submitting selects; a press made before it came is replayed) and select.js with combo.css
 * (the combobox the server drew, UI\ComboShell). Data: #rooster-lms-boot-data (UI\Assets::print_boot_data()).
 */
const DATA_ID = 'rooster-lms-boot-data';
const FRONT = '[data-rl-menu],[data-rl-search],[data-rl-account],[data-rl-carousel],[data-rl-summaries],select[data-rl-autosubmit]';
const INTENT = [ 'pointerdown', 'pointerover', 'focusin', 'keydown', 'touchstart' ];
const loads = {};

function data() {
	try {
		const el = document.getElementById( DATA_ID );
		return el ? JSON.parse( el.textContent || '{}' ) : {};
	} catch ( e ) {
		return {};
	}
}

function script( id, src ) {
	if ( ! loads[ id ] ) {
		loads[ id ] = new Promise( ( resolve, reject ) => {
			if ( document.getElementById( id ) ) {
				resolve();
				return;
			}
			const s = document.createElement( 'script' );
			s.id = id;
			s.src = src;
			s.async = true;
			s.onload = () => resolve();
			s.onerror = () => reject( new Error( src ) );
			document.head.appendChild( s );
		} );
	}
	return loads[ id ];
}

function style( id, href ) {
	return new Promise( ( resolve ) => {
		if ( ! href || document.getElementById( id ) ) {
			resolve();
			return;
		}
		const l = document.createElement( 'link' );
		l.id = id;
		l.rel = 'stylesheet';
		l.href = href;
		l.onload = () => resolve();
		l.onerror = () => resolve();
		document.head.appendChild( l );
	} );
}

// Item 16: the account menu's and login dialog's sheets come with front.js, so a dialog never opens unstyled.
function accountStyles( d ) {
	const css = d.accountCss && typeof d.accountCss === 'object' ? d.accountCss : {};
	if ( ! document.querySelector( '[data-rl-account]' ) ) {
		return [];
	}
	const out = Object.keys( css ).map( ( handle ) => style( handle + '-css', css[ handle ] ) );
	// Item 27: the tokens' inline block right after tokens.css, as the page prints it.
	const tokens = document.getElementById( 'rooster-lms-tokens-css' );
	if ( d.accountTokens && tokens && ! document.getElementById( 'rooster-lms-tokens-inline-css' ) ) {
		const inline = document.createElement( 'style' );
		inline.id = 'rooster-lms-tokens-inline-css';
		inline.textContent = d.accountTokens;
		tokens.after( inline );
	}
	return out;
}

function front( target ) {
	const d = data();
	if ( ! d.front ) {
		return;
	}
	if ( d.frontL10n && ! window.roosterLmsFrontL10n ) {
		window.roosterLmsFrontL10n = d.frontL10n;
	}
	const pressed = target && target.closest( 'button' );
	if ( pressed && ! pressed.closest( '[data-rl-ready]' ) ) {
		pressed.setAttribute( 'data-rl-pending', '' );
	}
	Promise.all( [ script( 'rooster-lms-front-js', d.front ), ...accountStyles( d ) ] ).then( () => {
		if ( window.roosterLmsFront ) {
			window.roosterLmsFront.init( document );
		}
		// A press that came before the script is replayed once (the first tap on a phone).
		document.querySelectorAll( 'button[data-rl-missed], a[data-rl-missed]' ).forEach( ( b ) => {
			b.removeAttribute( 'data-rl-missed' );
			b.click();
		} );
	} ).catch( () => {
		// The script did not come: a held Log in link goes where it points, as without any script.
		document.querySelectorAll( 'a[data-rl-missed]' ).forEach( ( a ) => {
			a.removeAttribute( 'data-rl-missed' );
			window.location.assign( a.href );
		} );
	} );
}

// A held click is ours alone (taken at the window and stopped), so a theme's own replay does not press it twice.
window.addEventListener(
	'click',
	( event ) => {
		const t = event.target && event.target.closest ? event.target : null;
		if ( ! t ) {
			return;
		}
		// Item 16: the guest's Log in link pressed early waits for the dialog instead of leaving.
		const a = t.closest( '[data-rl-account] a.rooster-lms-account__button, [data-rl-account] a[data-rl-open]' );
		if ( a && ! a.closest( '[data-rl-ready]' ) && data().front && event.button === 0 && ! ( event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) ) {
			event.preventDefault();
			event.stopImmediatePropagation();
			a.setAttribute( 'data-rl-missed', '' );
			front( null );
			return;
		}
		const b = t.closest( 'button[data-rl-pending]' );
		if ( ! b ) {
			return;
		}
		b.removeAttribute( 'data-rl-pending' );
		if ( ! b.closest( '[data-rl-ready]' ) ) {
			event.stopImmediatePropagation();
			b.setAttribute( 'data-rl-missed', '' );
		}
	},
	{ capture: true }
);

// Item 22 (C11@1): rooster:account:open presses the visible account button through the replay above.
window.addEventListener( 'rooster:account:open', ( event ) => {
	const buttons = Array.from(
		document.querySelectorAll( '[data-rl-account] .rooster-lms-account__button' )
	);
	const button =
		buttons.find( ( b ) => b.getClientRects().length > 0 ) || buttons[ 0 ];
	if ( ! button || ! data().front ) {
		return;
	}
	event.preventDefault();
	button.setAttribute( 'data-rl-missed', '' );
	front( null );
} );

function combo( select, open = false ) {
	const d = data();
	if ( ! d.select ) {
		return;
	}
	if ( d.selectL10n && ! window.roosterLmsSelectL10n ) {
		window.roosterLmsSelectL10n = d.selectL10n;
	}
	style( 'rooster-lms-combo-shell-css', d.comboShell );
	style( 'rooster-lms-combo-css', d.combo );
	script( 'rooster-lms-select-js', d.select ).then( () => {
		if ( window.roosterLmsSelect && window.roosterLmsSelect.init ) {
			window.roosterLmsSelect.init( document );
		}
		// A combobox drawn on the server that was pressed before the script came: it opens, as the press asked.
		const made = select.roosterLmsCombo;
		if ( open && made ) {
			made.input.focus();
			made.show();
			return;
		}
		if ( document.activeElement === select ) {
			select.blur();
			const made = select.previousElementSibling;
			if ( made && made.matches && made.matches( '[role="combobox"], .rooster-lms-combo' ) ) {
				( made.querySelector( 'button, input, [tabindex]' ) || made ).focus();
			}
		}
	} ).catch( () => {} );
}

function onIntent( event ) {
	const t = event.target;
	if ( ! t || ! t.closest ) {
		return;
	}
	const widget = t.closest( FRONT );
	if ( widget ) {
		if ( event.type === 'pointerdown' || event.type === 'touchstart' || event.type === 'keydown' ) {
			front( t );
		} else {
			front( null );
		}
	}
	// A server-drawn combobox (owner 2026-10-28): select.js on its first intent; an early press opens it.
	const shell = t.closest( '.rooster-lms-combo[data-rl-shell]' );
	const native = shell && shell.previousElementSibling;
	if ( native && native.tagName === 'SELECT' && ! native.roosterLmsCombo ) {
		combo( native, event.type === 'pointerdown' || event.type === 'touchstart' );
		return;
	}
	if ( event.type === 'focusin' && t instanceof HTMLSelectElement && t.closest( '.rooster-lms' ) && ! t.hasAttribute( 'data-rl-native' ) && ! t.closest( '[data-rl-native]' ) ) {
		const min = Number( data().comboMin ) || 12;
		if ( t.options.length >= min ) {
			combo( t );
		}
	}
}

INTENT.forEach( ( type ) => document.addEventListener( type, onIntent, { capture: true, passive: true } ) );

// A multiple select is a bare list box until the combobox takes it: upgraded at once, not on intent.
const listbox = document.querySelector(
	'.rooster-lms select[multiple]:not([data-rl-ready]):not([data-rl-native]):not([data-rl-native] select)'
);
if ( listbox ) {
	combo( listbox );
}

export { front, combo };
