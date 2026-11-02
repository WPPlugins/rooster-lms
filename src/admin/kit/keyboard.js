/**
 * The treegrid's key map (SB-T; STRUCTURE-BUILDER-PLAN §7, §2.3): a pure function from a keydown to an action, so
 * every key and every clash with a browser default is covered by a unit test. An action means the tree handles the key
 * and calls preventDefault(); null means the key stays the browser's (Ctrl+F, plain Alt+←/→ = Back/Forward, Tab, …).
 * Ctrl stands for Cmd on macOS (metaKey). Right-to-left screens swap ← and →.
 */
import { fold } from './fold';

/**
 * Whether the target of a key event is a text field (keys stay the field's: Ctrl+Z, arrows, …).
 *
 * @param {EventTarget|null} target Target.
 * @return {boolean} Whether.
 */
export function isTextField( target ) {
	if ( ! target || ! target.tagName ) {
		return false;
	}
	const tag = target.tagName.toLowerCase();
	if ( 'textarea' === tag || 'select' === tag || target.isContentEditable ) {
		return true;
	}
	if ( 'input' !== tag ) {
		return false;
	}
	const type = ( target.getAttribute( 'type' ) || 'text' ).toLowerCase();
	return ! [
		'checkbox',
		'radio',
		'button',
		'submit',
		'reset',
		'range',
		'color',
	].includes( type );
}

/**
 * SB-FIX I18N-1: the Latin letter of a Ctrl / Cmd shortcut — the key when it is one ASCII letter, else the letter of
 * the physical key (event.code "KeyZ"), so Ctrl+Z, X, V and Shift+M work with a Greek (or any non-Latin) layout, where
 * event.key is "ζ", "χ", "ω", "μ". '' when there is none.
 *
 * @param {{key?: string, code?: string}} event Key event.
 * @return {string} Lower-case letter, or ''.
 */
export function shortcutLetter( event ) {
	const key = String( ( event && event.key ) || '' );
	if ( /^[a-z]$/i.test( key ) ) {
		return key.toLowerCase();
	}
	const match = /^Key([A-Z])$/.exec(
		String( ( event && event.code ) || '' )
	);
	return match ? match[ 1 ].toLowerCase() : '';
}

/**
 * SB-FIX I18N-10: where a menu opened from the keyboard (Shift+F10, the Menu key, Ctrl+Enter's type menu) starts on a
 * row: near the row's start — its left edge in LTR, its right edge in RTL (the menu then grows towards the start).
 *
 * @param {{left: number, right?: number, bottom: number}} rect The row's box.
 * @param {boolean}                                        rtl  Right to left.
 * @return {{x: number, y: number, alignEnd?: boolean}} Position.
 */
export function keyMenuPoint( rect, rtl ) {
	if ( rtl ) {
		return {
			x: ( Number( rect.right ) || 0 ) - 32,
			y: rect.bottom,
			alignEnd: true,
		};
	}
	return { x: rect.left + 32, y: rect.bottom };
}

/**
 * The tree action of a keydown.
 *
 * @param {{key: string, code?: string, ctrlKey?: boolean, metaKey?: boolean, altKey?: boolean, shiftKey?: boolean}} event Key event (the real event: `code` gives the physical key's letter, I18N-1).
 * @param {{rtl?: boolean, cellMode?: boolean}}                                                                      [ctx] Context.
 * @return {{action: string, char?: string}|null} Action, or null (not the tree's key).
 */
export function keyAction( event, ctx = {} ) {
	const key = event.key;
	const ctrl = !! ( event.ctrlKey || event.metaKey );
	const alt = !! event.altKey;
	const shift = !! event.shiftKey;
	const rtl = !! ctx.rtl;
	// The reading direction: "forward" = into the children (→ in LTR, ← in RTL).
	const forward = rtl ? 'ArrowLeft' : 'ArrowRight';
	const backward = rtl ? 'ArrowRight' : 'ArrowLeft';
	const act = ( action, extra = {} ) => ( { action, ...extra } );

	if ( ctx.cellMode ) {
		if ( ! ctrl && ! alt && ! shift ) {
			if ( key === forward ) {
				return act( 'cell-next' );
			}
			if ( key === backward ) {
				return act( 'cell-prev' );
			}
			if ( 'Enter' === key || 'Escape' === key || 'F2' === key ) {
				return act( 'cell-exit' );
			}
			if ( 'Home' === key ) {
				return act( 'cell-first' );
			}
			if ( 'End' === key ) {
				return act( 'cell-last' );
			}
		}
		// ↑/↓ leave the cell mode and move between rows (handled below).
	}

	switch ( key ) {
		case 'ArrowDown':
		case 'ArrowUp': {
			const down = 'ArrowDown' === key;
			if ( alt && ! ctrl && ! shift ) {
				return act( down ? 'move-down' : 'move-up' );
			}
			if ( shift && ! alt && ! ctrl ) {
				return act( down ? 'extend-next' : 'extend-prev' );
			}
			if ( ! alt && ! ctrl && ! shift ) {
				return act( down ? 'next' : 'prev' );
			}
			return null;
		}
		case 'ArrowRight':
		case 'ArrowLeft': {
			const isForward = key === forward;
			if ( alt && shift && ! ctrl ) {
				return act( isForward ? 'indent' : 'outdent' );
			}
			if ( alt || ctrl || shift ) {
				// Plain Alt+←/→ is the browser's Back / Forward; Ctrl/Shift+arrows stay the browser's too.
				return null;
			}
			return act( isForward ? 'expand-or-child' : 'collapse-or-parent' );
		}
		case 'Home':
		case 'End':
			if ( alt || shift ) {
				return null;
			}
			return act( 'Home' === key ? 'first' : 'last' );
		case 'PageUp':
		case 'PageDown':
			if ( alt || ctrl || shift ) {
				return null;
			}
			return act( 'PageUp' === key ? 'page-up' : 'page-down' );
		case 'Enter':
			if ( ctrl && shift && ! alt ) {
				return act( 'add-several' );
			}
			if ( ctrl && ! alt ) {
				return act( 'add-child' );
			}
			if ( ! ctrl && ! alt && ! shift ) {
				return act( 'open' );
			}
			return null;
		case 'F2':
			return ctrl || alt ? null : act( 'rename' );
		case 'F10':
			return shift && ! ctrl && ! alt ? act( 'menu' ) : null;
		case 'ContextMenu':
			return act( 'menu' );
		case 'Delete':
			return ctrl || alt ? null : act( 'archive' );
		case 'Escape':
			return act( 'escape' );
		case ' ':
		case 'Spacebar':
			if ( ctrl || alt ) {
				return null;
			}
			return act( 'select-toggle' );
		case '*':
			return ctrl || alt ? null : act( 'expand-siblings' );
		case '/':
			return ctrl || alt ? null : act( 'search' );
		default:
			break;
	}

	if ( ctrl && ! alt && 1 === key.length ) {
		const k = shortcutLetter( event );
		if ( 'z' === k && ! shift ) {
			return act( 'undo' );
		}
		if ( 'x' === k && ! shift ) {
			return act( 'cut' );
		}
		if ( 'v' === k ) {
			return act( shift ? 'paste-after' : 'paste-inside' );
		}
		if ( 'm' === k && shift ) {
			return act( 'move-to' );
		}
		// Ctrl+F (find), Ctrl+M (Firefox: mute), Ctrl+C, Ctrl+A … stay the browser's.
		return null;
	}

	if ( ! ctrl && ! alt && 1 === key.length && /\S/.test( key ) ) {
		return act( 'typeahead', { char: key } );
	}
	return null;
}

/**
 * The type-ahead buffer: characters typed within 500 ms of each other form one prefix.
 *
 * @param {{text: string, at: number}} buffer Buffer.
 * @param {string}                     char   Typed character.
 * @param {number}                     now    Time (ms).
 * @return {{text: string, at: number}} Buffer.
 */
export function typeAhead( buffer, char, now ) {
	const text = buffer && now - buffer.at < 500 ? buffer.text + char : char;
	return { text: fold( text ), at: now }; // SB-FIX I18N-9: accents and case do not matter.
}

/**
 * The next label starting with a prefix, after the current index (wrapping); a repeated single letter cycles.
 *
 * @param {Array<string>} labels  Labels in order.
 * @param {number}        current Current index.
 * @param {string}        prefix  Prefix (lower case).
 * @return {number} Index, or -1.
 */
export function findByPrefix( labels, current, prefix ) {
	if ( ! prefix || ! labels.length ) {
		return -1;
	}
	prefix = fold( prefix ); // SB-FIX I18N-9: «ο» finds «Όροφος».
	const same = prefix.split( '' ).every( ( c ) => c === prefix[ 0 ] );
	const wanted = same && prefix.length > 1 ? prefix[ 0 ] : prefix;
	const start = same || prefix.length === 1 ? current + 1 : current;
	for ( let i = 0; i < labels.length; i++ ) {
		const index = ( start + i ) % labels.length;
		if ( fold( labels[ index ] ).startsWith( wanted ) ) {
			return index;
		}
	}
	return -1;
}
