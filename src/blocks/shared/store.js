/**
 * The Rooster LMS Interactivity API store, shared by the enrol-button and mark-complete view modules (their
 * definitions merge). Server state (state.progress) comes from the blocks' render callbacks; the REST nonce in the
 * configuration exists only for logged-in users and is CSRF protection only.
 */
import {
	store,
	getContext,
	getElement,
	getConfig,
	withSyncEvent,
} from '@wordpress/interactivity';
import { markOutline } from './outline-mark';

const NAMESPACE = 'rooster-lms';

/**
 * POSTs JSON to a rooster-lms/v1 route with the cookie and the REST nonce.
 *
 * @param {string} path Route path relative to the namespace.
 * @param {Object} body Request body.
 * @return {Promise<{ok: boolean, data: Object|null}>} Response status and JSON body.
 */
async function post( path, body ) {
	const config = getConfig( NAMESPACE ) || {};
	const response = await fetch( ( config.restUrl || '' ) + path, {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/json',
			'X-WP-Nonce': config.nonce || '',
		},
		body: JSON.stringify( { ...body, lang: config.lang } ),
	} );
	let data = null;
	try {
		data = await response.json();
	} catch ( e ) {
		data = null;
	}
	return { ok: response.ok, data };
}

/**
 * The message to show for a failed request: an expired nonce (a tab or a back/forward-cache page that outlived
 * it) asks for a reload; anything else is the generic error. Both are translated on the server.
 *
 * @param {Object}      ctx  Block context.
 * @param {Object|null} data Response body.
 * @return {string} Message.
 */
function message( ctx, data ) {
	if ( data && data.code === 'rest_cookie_invalid_nonce' ) {
		return ctx.messages.expired;
	}
	return ctx.messages.error;
}

/**
 * FB6: the button turned disabled, so the focus goes to what replaced it (the word, or the course's completion).
 *
 * @param {Element|null} button The pressed button.
 * @param {boolean}      course Whether the course was completed.
 */
function focusResult( button, course ) {
	const root = button && button.closest( '[data-wp-interactive]' );
	const target =
		root &&
		root.querySelector(
			course
				? '.rooster-lms-mark-complete__course'
				: '.rooster-lms-mark-complete__said'
		);
	if ( target ) {
		target.hidden = false;
		target.focus();
	}
}

const { state } = store( NAMESPACE, {
	state: {
		progress: {},
	},
	actions: {
		*enrol() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			ctx.busy = true;
			ctx.error = '';
			try {
				const res = yield post( 'enrolments', {
					course_id: ctx.courseId,
				} );
				if ( res.ok ) {
					window.location.assign(
						ctx.startUrl || window.location.href
					);
					return;
				}
				ctx.error = message( ctx, res.data );
			} catch ( e ) {
				ctx.error = ctx.messages.error;
			}
			ctx.busy = false;
		},
		// The front-end review of 28 Oct 2026: busy on the button at once (FB12), the bar, the outline's count and mark
		// in the same response (FB2), the word in a live region with the focus on it (FB1, FB6), the course's completion
		// with its certificate (FB13). The owner, 2 Nov 2026: "Mark as complete" only marks; the learner stays.
		*complete() {
			const ctx = getContext();
			if ( ctx.busy || ctx.done ) {
				return;
			}
			// The element is read before the first yield (the API gives it synchronously only); used after the answer.
			// eslint-disable-next-line @wordpress/no-unused-vars-before-return
			const { ref } = getElement();
			ctx.busy = true;
			ctx.error = '';
			ctx.said = '';
			try {
				const res = yield post( `items/${ ctx.itemId }/complete`, {} );
				if ( res.ok && res.data ) {
					const finished = !! res.data.course_completed_now;
					ctx.done = true;
					ctx.state = 'done';
					ctx.view = null;
					if ( res.data.progress ) {
						state.progress[ 'c' + ctx.courseId ] =
							res.data.progress;
					}
					markOutline( document, ctx.itemId, ctx.messages.flag );
					if ( finished ) {
						ctx.courseDone = true;
						ctx.certificateUrl = res.data.certificate_url || '';
					} else {
						ctx.said = ctx.messages.lessonDone;
					}
					focusResult( ref, finished );
				} else {
					ctx.error = message( ctx, res.data );
				}
			} catch ( e ) {
				ctx.error = ctx.messages.error;
			}
			ctx.busy = false;
		},
		// The owner, 2 Nov 2026: Next completes the lesson first when the setting says so (nextCompletes), then opens
		// the next page with the word for it (nextUrl; Blocks\Said says it there, FB1). Busy on the link at once (FB12).
		// A refused completion stays with its word when the next lesson waits for this one (nextNeeds); otherwise the
		// link leads on. Without the setting, or once the lesson is done, the link is followed as it is.
		next: withSyncEvent( function* ( event ) {
			const ctx = getContext();
			if ( ! ctx.nextCompletes || ctx.done ) {
				return;
			}
			event.preventDefault();
			if ( ctx.busy ) {
				return;
			}
			const { ref } = getElement();
			const href = ref && ref.href ? ref.href : '';
			ctx.busy = true;
			ctx.error = '';
			ctx.said = '';
			try {
				const res = yield post( `items/${ ctx.itemId }/complete`, {} );
				if ( res.ok ) {
					ctx.done = true;
					ctx.said = ctx.messages.opening;
					window.location.assign( ctx.nextUrl || href );
					return;
				}
				if ( ! ctx.nextNeeds && href ) {
					window.location.assign( href );
					return;
				}
				ctx.error = message( ctx, res.data );
			} catch ( e ) {
				ctx.error = ctx.messages.error;
			}
			ctx.busy = false;
		} ),
	},
} );
