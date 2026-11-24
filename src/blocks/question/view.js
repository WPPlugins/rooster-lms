/**
 * Front-end script module of the question block: the practice item's own store (rooster-lms/question), loaded only
 * for a gaps question with tries or a word bank (Blocks\QuestionBank; the multi-look demo's Hilma, 21 Nov 2026). The
 * released practice item keeps the quiz's store.
 *
 * The word bank: a word fills the first empty gap in order and is then used (disabled; the focus moves on to the next
 * free word, or to Check once every gap is filled); a filled gap pressed gives its word back. Check sends the gaps in
 * the check's shape with the try it is; an empty gap is refused here, in the site's words, and spends no try. The
 * server's answer is the status line (a polite live region), and with the last wrong try the key, filled in and
 * locked (bank-helpers.js settle()). The REST configuration is the quiz's (Interactivity::quiz_config()); a guest
 * sends no nonce.
 */
import * as interactivity from '@wordpress/interactivity';
import {
	answersOf,
	emptyCount,
	firstEmpty,
	format,
	gapOf,
	holder,
	settle,
} from '../shared/bank-helpers';

const { store, getContext, getElement, getConfig } = interactivity;

// withSyncEvent (WordPress 6.8+) lets an action call preventDefault(); read by a computed name as the quiz store does.
const SYNC_EVENT = [ 'with', 'Sync', 'Event' ].join( '' );
const withSyncEvent = interactivity[ SYNC_EVENT ] || ( ( action ) => action );

/**
 * The fields of the form that are gaps (drop-down lists, text boxes).
 *
 * @param {HTMLFormElement} form Form.
 * @return {Array<HTMLInputElement|HTMLSelectElement>} Fields.
 */
function fieldsOf( form ) {
	return form && form.elements
		? Array.from( form.elements ).filter(
				( el ) => el.name && gapOf( el.name ) !== ''
		  )
		: [];
}

/**
 * POSTs the check to rooster-lms/v1/practice/check with the cookie and the REST nonce when there is one.
 *
 * @param {Object} body Request body.
 * @return {Promise<{ok: boolean, data: Object}>} The answer.
 */
async function post( body ) {
	const cfg = getConfig( 'rooster-lms/quiz' ) || {};
	const response = await fetch( ( cfg.restUrl || '' ) + 'practice/check', {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/json',
			...( cfg.nonce ? { 'X-WP-Nonce': cfg.nonce } : {} ),
		},
		body: JSON.stringify( { ...body, lang: cfg.lang } ),
	} );
	let data = {};
	try {
		data = ( await response.json() ) || {};
	} catch ( e ) {
		data = {};
	}
	return { ok: response.ok, data };
}

/**
 * Where the focus goes when the pressed word is used (FB6): the next free word while a gap stays empty, else Check.
 *
 * @param {HTMLElement} word     The pressed word.
 * @param {boolean}     moreGaps Whether a gap stays empty after this pick.
 * @return {HTMLElement|null} The element to focus.
 */
function nextFocus( word, moreGaps ) {
	const form = word.closest( 'form' );
	if ( ! form ) {
		return null;
	}
	const check = form.querySelector( 'button[type="submit"]' );
	if ( ! moreGaps ) {
		return check;
	}
	const words = Array.from(
		form.querySelectorAll( '.rooster-lms-bank__word' )
	);
	const at = words.indexOf( word );
	const free = ( el ) => el !== word && ! el.disabled;
	return (
		words.slice( at + 1 ).find( free ) ||
		words.slice( 0, at ).find( free ) ||
		check
	);
}

store( 'rooster-lms/question', {
	state: {
		get gapText() {
			const ctx = getContext();
			const g = ctx.gaps[ ctx.i ];
			if ( ! g ) {
				return '';
			}
			return g.word ? g.word : g.blank;
		},
		get gapLabel() {
			const ctx = getContext();
			const g = ctx.gaps[ ctx.i ];
			if ( ! g ) {
				return '';
			}
			if ( ! g.word ) {
				return format( ctx.messages.empty, g.n );
			}
			return format(
				ctx.done ? ctx.messages.filled : ctx.messages.clear,
				g.n,
				g.word
			);
		},
		get gapOff() {
			const ctx = getContext();
			const g = ctx.gaps[ ctx.i ];
			return ! g || ! g.word || ctx.done;
		},
		get wordHeld() {
			const ctx = getContext();
			return holder( ctx.gaps, ctx.w ) >= 0;
		},
		get wordLocked() {
			const ctx = getContext();
			return ctx.done || holder( ctx.gaps, ctx.w ) >= 0;
		},
		get wordOff() {
			const ctx = getContext();
			return firstEmpty( ctx.gaps ) < 0;
		},
		get wordLabel() {
			const ctx = getContext();
			const word = ctx.words[ ctx.w ];
			const held = holder( ctx.gaps, ctx.w );
			if ( held >= 0 ) {
				return format( ctx.messages.used, word, ctx.gaps[ held ].n );
			}
			const k = firstEmpty( ctx.gaps );
			return k >= 0
				? format( ctx.messages.put, word, ctx.gaps[ k ].n )
				: format( ctx.messages.putNone, word );
		},
	},
	actions: {
		pick() {
			const ctx = getContext();
			if ( ctx.done || ctx.busy || holder( ctx.gaps, ctx.w ) >= 0 ) {
				return;
			}
			const k = firstEmpty( ctx.gaps );
			if ( k < 0 ) {
				return;
			}
			const { ref } = getElement();
			const focused = ref && ref.ownerDocument.activeElement === ref;
			const next = focused
				? nextFocus(
						ref,
						ctx.gaps.some( ( g, i ) => i !== k && ! g.word )
				  )
				: null;
			ctx.gaps[ k ].word = ctx.words[ ctx.w ];
			ctx.gaps[ k ].w = ctx.w;
			if ( next ) {
				next.focus();
			}
		},
		clear() {
			const ctx = getContext();
			const g = ctx.gaps[ ctx.i ];
			if ( ctx.done || ctx.busy || ! g || ! g.word ) {
				return;
			}
			g.word = '';
			g.w = -1;
		},
		check: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const form = event.target;
			if ( ctx.busy || ctx.done ) {
				return;
			}
			const fields = fieldsOf( form );
			if ( emptyCount( ctx.gaps, fields ) > 0 ) {
				ctx.status = ctx.messages.fill;
				return;
			}
			ctx.busy = true;
			ctx.status = ctx.messages.checking;
			try {
				const res = yield post( {
					post: ctx.postId,
					question: ctx.question,
					try: ctx.try,
					answers: {
						[ ctx.question ]: { g: answersOf( ctx.gaps, fields ) },
					},
				} );
				const data = res.data || {};
				if ( res.ok && typeof data.status === 'string' ) {
					settle( ctx, fields, data );
					// A drop-down list drawn as the combobox (assets/ui/select.js) redraws on its select's change.
					fields.forEach( ( el ) =>
						el.dispatchEvent(
							new window.Event( 'change', { bubbles: true } )
						)
					);
				} else if ( data.code === 'rest_cookie_invalid_nonce' ) {
					ctx.status = ctx.messages.expired;
				} else {
					ctx.status =
						( typeof data.message === 'string' && data.message ) ||
						ctx.messages.error;
				}
			} catch ( e ) {
				ctx.status = ctx.messages.error;
			}
			ctx.busy = false;
		} ),
	},
} );
