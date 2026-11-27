/**
 * The quiz store (rooster-lms/quiz, M4-PLAN 6.1), shared by the quiz and grading-queue view modules (their
 * definitions merge). The REST configuration exists for logged-in users only and is read when a request is sent
 * (the nonce is CSRF protection only; AC-08). Answers of an open attempt are drafted in localStorage per attempt
 * token (try/catch: storage can be missing or full); a time limit counts down and submits on its own at zero.
 * Labels come from PHP in each block's context (WP-14). Field names: Blocks\QuizMarkup. DEMO-D11: a quiz tried
 * without an enrolment (state `try`, guests included) posts its answers to the try route and shows the result; a guest
 * has no nonce, so none is sent.
 */
import * as interactivity from '@wordpress/interactivity';
import {
	answerBody,
	applyOrder,
	buildAnswers,
	countdownEnd,
	countdownTick,
	deadlineFrom,
	deviceOf,
	draftFromFields,
	dropIndex,
	draftKey,
	draftValue,
	dueWarning,
	emit,
	EVENTS,
	finishMeasure,
	gradesFromFields,
	missingRequired,
	moveEntry,
	moveTo,
	navigateOrReload,
	noteHelp,
	noteInput,
	noteValue,
	noteVisibility,
	outcomeOf,
	startMeasure,
	stepDetail,
	stepOutcome,
	submitQuestion,
	tick,
	timeoutPlan,
	tzOffset,
	unansweredCount,
	valueKey,
} from './quiz-helpers';
import { ask } from './ask';
import { redrawZones } from './quiz-zones'; // QT S17: the Hotspot's clicks (store rooster-lms/quiz-zones).

const { store, getContext, getElement, getConfig } = interactivity;

// withSyncEvent (WordPress 6.8+) lets an action call preventDefault(); older versions pass the event directly. Read
// by a computed name so that a version without the export does not stop the module (as the portal store does).
const SYNC_EVENT = [ 'with', 'Sync', 'Event' ].join( '' );
const withSyncEvent = interactivity[ SYNC_EVENT ] || ( ( action ) => action );
// withScope keeps the context for the document listeners of a drag.
const withScope = interactivity.withScope || ( ( fn ) => fn );
// getServerContext (WordPress 6.7+): the server's context of a region the router re-rendered (the client's is kept).
const getServerContext =
	interactivity[ [ 'get', 'Server', 'Context' ].join( '' ) ] || null;
// AQ T2: a layout effect runs after the DOM is updated and before the browser paints (data-wp-run, WordPress 6.5+).
const useLayoutEffect = interactivity.useLayoutEffect || null;

const NAMESPACE = 'rooster-lms/quiz';

/**
 * A monotonic clock in milliseconds (no device date).
 *
 * @return {number} Milliseconds.
 */
function now() {
	return window.performance && window.performance.now
		? window.performance.now()
		: Date.now();
}

// AQ T2 (plan §4.5): the measures of the served question on screen ({key, question, m}; one step at a time) and the
// step elements already announced (the `step` event fires once per step, from the layout effect when it runs).
let measured = null;
const announced = new WeakSet();

/**
 * POSTs JSON to a rooster-lms/v1 route with the cookie and the REST nonce (read now, at use).
 *
 * @param {string} path Route path relative to the namespace.
 * @param {Object} body Request body.
 * @return {Promise<{ok: boolean, status: number, data: Object|null}>} The answer.
 */
async function post( path, body ) {
	const cfg = getConfig( NAMESPACE ) || {};
	const response = await fetch( ( cfg.restUrl || '' ) + path, {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/json',
			// An empty nonce would be refused (rest_cookie_invalid_nonce): a guest sends none.
			...( cfg.nonce ? { 'X-WP-Nonce': cfg.nonce } : {} ),
		},
		body: JSON.stringify( { ...body, lang: cfg.lang } ),
	} );
	let data = null;
	try {
		data = await response.json();
	} catch ( e ) {
		data = null;
	}
	return { ok: response.ok, status: response.status, data };
}

/**
 * The named fields of a form, as plain objects.
 *
 * @param {HTMLFormElement|null} form Form.
 * @return {Array<Object>} Fields.
 */
function fieldsOf( form ) {
	if ( ! form || ! form.elements ) {
		return [];
	}
	return Array.from( form.elements )
		.filter( ( el ) => el.name )
		.map( ( el ) => ( {
			name: el.name,
			type: el.type,
			value: el.value,
			checked: !! el.checked,
			disabled: !! el.disabled,
			max: el.max,
		} ) );
}

/**
 * localStorage, or null where it is unavailable.
 *
 * @return {Storage|null} Storage.
 */
function storage() {
	try {
		return window.localStorage || null;
	} catch ( e ) {
		return null;
	}
}

/**
 * Saves the draft of an open attempt.
 *
 * @param {Object}               ctx  Block context.
 * @param {HTMLFormElement|null} form The answer form.
 */
function saveDraftOf( ctx, form ) {
	const s = storage();
	if ( ! s || ! ctx.token || ! form ) {
		return;
	}
	try {
		s.setItem(
			draftKey( ctx.token ),
			JSON.stringify( draftFromFields( fieldsOf( form ), ctx.order ) )
		);
	} catch ( e ) {
		// Storage full or blocked: the answers stay in the form.
	}
}

/**
 * Removes the draft of an attempt.
 *
 * @param {Object} ctx Block context.
 */
function clearDraft( ctx ) {
	const s = storage();
	if ( ! s || ! ctx.token ) {
		return;
	}
	try {
		s.removeItem( draftKey( ctx.token ) );
	} catch ( e ) {
		// Nothing to do.
	}
}

/**
 * Puts a saved draft back into the form and the ordering lists.
 *
 * @param {Object}          ctx  Block context.
 * @param {HTMLFormElement} form The answer form.
 */
function restoreDraft( ctx, form ) {
	const s = storage();
	if ( ! s || ! ctx.token || ! form ) {
		return;
	}
	let draft = null;
	try {
		const raw = s.getItem( draftKey( ctx.token ) );
		draft = raw ? JSON.parse( raw ) : null;
	} catch ( e ) {
		draft = null;
	}
	if ( ! draft || typeof draft !== 'object' ) {
		return;
	}
	for ( const el of Array.from( form.elements ) ) {
		if ( ! el.name ) {
			continue;
		}
		const state = draftValue( draft, {
			name: el.name,
			type: el.type,
			value: el.value,
		} );
		if ( ! state ) {
			continue;
		}
		if ( 'checked' in state ) {
			el.checked = state.checked;
		} else if (
			el.type !== 'hidden' ||
			el.classList.contains( 'rooster-lms-zones__points' )
		) {
			// QT S17: a Hotspot's clicks live in a hidden field; they come back with the draft too.
			el.value = state.value;
		}
	}
	redrawZones( form );
	if ( draft.order && ctx.order ) {
		for ( const [ question, sequence ] of Object.entries( draft.order ) ) {
			if ( Array.isArray( ctx.order[ question ] ) ) {
				ctx.order[ question ] = applyOrder(
					ctx.order[ question ],
					sequence
				);
			}
		}
	}
}

/**
 * Submits an open attempt (R49) and reloads the page with the result. Used by the Submit button and the timer.
 *
 * @param {Object}          ctx  Block context.
 * @param {HTMLFormElement} form The answer form.
 * @param {boolean}         auto Whether the time limit submits it.
 * @return {Promise<void>} Done.
 */
async function submitAnswers( ctx, form, auto ) {
	if ( ctx.busy || ctx.submitted ) {
		return;
	}
	ctx.submitted = true;
	ctx.busy = true;
	ctx.error = '';
	ctx.notice = auto ? ctx.messages.timeUp : ctx.messages.submitting;
	try {
		const res = await post( `attempts/${ ctx.attemptId }/submit`, {
			token: ctx.token,
			answers: buildAnswers( fieldsOf( form ) ),
		} );
		const out = outcomeOf( res );
		if ( out.kind === 'ok' ) {
			announce( form, 'rooster-lms:quiz:finished', {
				attempt: Number( ctx.attemptId ) || 0,
				auto: !! auto,
			} );
		}
		if ( out.kind === 'ok' || out.kind === 'reload' ) {
			clearDraft( ctx );
			// FB6: the reloaded page's result takes the focus (Quiz::RESULT_FOCUS).
			reloadPage();
			return;
		}
		ctx.error =
			out.kind === 'expired'
				? ctx.messages.expired
				: out.message || ctx.messages.error;
	} catch ( e ) {
		ctx.error = ctx.messages.error;
	}
	ctx.busy = false;
	ctx.notice = '';
	ctx.submitted = false;
}

/**
 * QH (owner 2026-10-21): the review's sheet (handle rooster-lms-review) the first time the page shows a review it did
 * not print, so a quiz page does not load it before any review. The URL comes from the store's configuration.
 */
function ensureReviewStyles() {
	if (
		document.getElementById( 'rooster-lms-review-css' ) ||
		! document.querySelector( '[class*="rooster-lms-review"]' )
	) {
		return;
	}
	const href = ( getConfig( NAMESPACE ) || {} ).reviewCss;
	if ( typeof href !== 'string' || ! href ) {
		return;
	}
	const link = document.createElement( 'link' );
	link.rel = 'stylesheet';
	link.id = 'rooster-lms-review-css';
	link.href = href;
	document.head.appendChild( link );
}

/**
 * Shows a try's result (DEMO-D11): the server's review under the form, each question's verdict at its end, the focus
 * on the result's heading; "Try again" reloads the page.
 *
 * A practice question's "Try again" clears the result and gives the form back, the focus on its first field.
 *
 * @param {HTMLFormElement} form     The answer form.
 * @param {Object}          data     The try route's answer {html, verdicts}.
 * @param {boolean}         practice A practice question (the page stays).
 */
function showTry( form, data, practice = false ) {
	const root = form.closest( '[data-wp-interactive]' ) || form.parentNode;
	const region = root ? root.querySelector( '[data-rl-try-result]' ) : null;
	if ( ! region ) {
		return;
	}
	region.innerHTML = data.html; // Rendered and escaped by the server (Assessment\QuizTry::check()).
	ensureReviewStyles();
	region.hidden = false;
	form.querySelectorAll( '.rooster-lms-quiz__try-verdict' ).forEach( ( el ) =>
		el.remove()
	);
	const verdicts =
		data.verdicts && typeof data.verdicts === 'object' ? data.verdicts : {};
	form.querySelectorAll( 'fieldset[data-question]' ).forEach( ( box ) => {
		const v = verdicts[ box.getAttribute( 'data-question' ) ];
		if ( ! v || typeof v.label !== 'string' ) {
			return;
		}
		const mark = document.createElement( 'p' );
		mark.className = 'rooster-lms-quiz__try-verdict';
		mark.setAttribute( 'data-verdict', String( v.verdict || '' ) );
		mark.textContent = v.label;
		box.appendChild( mark );
	} );
	const again = region.querySelector( '[data-rl-try-again]' );
	if ( again && practice ) {
		again.addEventListener( 'click', () => {
			region.hidden = true;
			region.innerHTML = '';
			form.querySelectorAll( '.rooster-lms-quiz__try-verdict' ).forEach(
				( el ) => el.remove()
			);
			const first = form.querySelector(
				'input:not([type="hidden"]), select, textarea, button'
			);
			if ( first ) {
				first.focus();
			}
		} );
	} else if ( again ) {
		again.addEventListener( 'click', () => window.location.reload() );
	}
	const heading = region.querySelector( '.rooster-lms-quiz__try-heading' );
	if ( heading ) {
		heading.focus();
	}
}

/**
 * A try (DEMO-D11): the answers checked on the server, nothing saved.
 *
 * @param {Object}          ctx  Block context.
 * @param {HTMLFormElement} form The answer form.
 * @return {Promise<void>} Done.
 */
async function tryAnswers( ctx, form ) {
	ctx.busy = true;
	ctx.error = '';
	ctx.notice = ctx.messages.checking || '';
	try {
		const res = await post( `items/${ ctx.itemId }/try`, {
			answers: buildAnswers( fieldsOf( form ) ),
		} );
		const out = outcomeOf( res );
		if (
			out.kind === 'ok' &&
			res.data &&
			typeof res.data.html === 'string'
		) {
			showTry( form, res.data );
		} else {
			ctx.error = out.message || ctx.messages.error;
		}
	} catch ( e ) {
		ctx.error = ctx.messages.error;
	}
	ctx.busy = false;
	ctx.notice = '';
}

/**
 * A practice question (a question block placed outside a quiz; owner 2 Nov 2026): the answer checked on the server
 * against the block's key in the page's content, nothing saved; the review appears under the form.
 *
 * @param {Object}          ctx  Block context (postId, question).
 * @param {HTMLFormElement} form The answer form.
 * @return {Promise<void>} Done.
 */
async function checkPractice( ctx, form ) {
	ctx.busy = true;
	ctx.error = '';
	ctx.notice = ctx.messages.checking || '';
	try {
		const res = await post( 'practice/check', {
			post: ctx.postId,
			question: ctx.question,
			answers: buildAnswers( fieldsOf( form ) ),
		} );
		const out = outcomeOf( res );
		if (
			out.kind === 'ok' &&
			res.data &&
			typeof res.data.html === 'string'
		) {
			showTry( form, res.data, true );
		} else {
			ctx.error = out.message || ctx.messages.error;
		}
	} catch ( e ) {
		ctx.error = ctx.messages.error;
	}
	ctx.busy = false;
	ctx.notice = '';
}

// One question at a time (M4C-PLAN 6, 10): the key of the next step's focus, kept over a router navigation (module
// state) and over a full reload (sessionStorage), so the question heading gets the focus only after a step.
const FOCUS_KEY = 'rooster-lms-quiz:focus';
let focusNext = false;

/**
 * sessionStorage, or null where it is unavailable.
 *
 * @return {Storage|null} Storage.
 */
function session() {
	try {
		return window.sessionStorage || null;
	} catch ( e ) {
		return null;
	}
}

/**
 * Asks the next rendered step to take the focus.
 */
function markFocus() {
	focusNext = true;
	const s = session();
	if ( s ) {
		try {
			s.setItem( FOCUS_KEY, '1' );
		} catch ( e ) {
			// Nothing to do.
		}
	}
}

/**
 * Whether this step takes the focus (it follows a step of the learner); consumes the flag.
 *
 * @return {boolean} Whether it does.
 */
function takeFocus() {
	let wanted = focusNext;
	focusNext = false;
	const s = session();
	if ( s ) {
		try {
			wanted = wanted || s.getItem( FOCUS_KEY ) === '1';
			s.removeItem( FOCUS_KEY );
		} catch ( e ) {
			// Nothing to do.
		}
	}
	return wanted;
}

/**
 * Reloads the page (the server renders the attempt's state).
 */
function reloadPage() {
	markFocus();
	window.location.reload();
}

/**
 * Shows the next step: the Interactivity router re-renders the quiz's region from the server (the stored state; the
 * page GET writes nothing), so every question type has one renderer; a full reload when the router cannot load or the
 * region it brought is not the expected step.
 *
 * @param {string} expected The step's key ("attempt-seq"), or '' to accept any.
 * @return {Promise<void>} Done.
 */
async function showStep( expected ) {
	markFocus();
	await navigateOrReload( expected, {
		loadRouter: () => import( '@wordpress/interactivity-router' ),
		find: ( key ) =>
			!! document.querySelector(
				key
					? `.rooster-lms-quiz__step[data-step="${ key }"]`
					: '.rooster-lms-quiz__step'
			),
		reload: () => window.location.reload(),
		href: window.location.href,
	} );
	ensureReviewStyles(); // A step's after-each feedback, brought by the router.
}

/**
 * Sends a sequential request (R71 answer, R72 position, R49 finish) and shows what follows.
 *
 * @param {Object} ctx  Block context.
 * @param {string} path Route path.
 * @param {Object} body Body (the token is added).
 * @return {Promise<{kind: string, step: string, message: string}>} The outcome.
 */
async function sendStep( ctx, path, body ) {
	let out;
	try {
		const res = await post( path, { ...body, token: ctx.token } );
		// AQ T2: the answer's data travels with the outcome (the `done` event's summary).
		out = { ...stepOutcome( res ), data: res.data };
	} catch ( e ) {
		out = { kind: 'error', step: '', message: '', data: null };
	}
	return out;
}

/**
 * AQ T2: the attempt finished: rooster-lms:quiz:done {summary} on window, before the page shows the result. The
 * summary is the finishing response's data (R71's or R72's step, or R49's outcome for a Finish).
 *
 * @param {Object|null} data The response's data.
 */
function announceDone( data ) {
	emit( null, EVENTS.done, {
		summary: data && typeof data === 'object' ? data : {},
	} );
}

/**
 * The block fixes' second round (27 Nov 2026): what happened, said to a look's own script as a bubbling event on the
 * quiz block's root ([data-wp-interactive="rooster-lms/quiz"]), nothing personal in it, beside
 * rooster-lms:question:shown (on the step) and the adaptive engine's rooster-lms:quiz:step, :answer and :done on window:
 *
 * - rooster-lms:question:answered {attempt, seq, total, question}: the server saved the served question's answer (one
 *   question at a time; a whole-form quiz sends its answers at the end);
 * - rooster-lms:quiz:finished {attempt, auto}: the server took the attempt's answers (auto: the time ran out), before
 *   the page shows the result.
 *
 * @param {Element|null} el     An element in the block.
 * @param {string}       name   The event's name.
 * @param {Object}       detail Its detail.
 */
function announce( el, name, detail ) {
	const root =
		el && el.closest
			? el.closest( '[data-wp-interactive="rooster-lms/quiz"]' )
			: null;
	if ( root ) {
		root.dispatchEvent(
			new window.CustomEvent( name, { bubbles: true, detail } )
		);
	}
}

/**
 * The served question, as rooster-lms:question:shown and rooster-lms:question:answered say it.
 *
 * @param {Object} ctx Block context.
 * @return {{attempt: number, seq: number, total: number, question: string}} Detail.
 */
function servedOf( ctx ) {
	return {
		attempt: Number( ctx.attemptId ) || 0,
		seq: Number( ctx.seq ) || 0,
		total: Number( ctx.total ) || 0,
		question: String( ctx.question || '' ),
	};
}

/**
 * Acts on a sequential outcome: the next step, a reload, or the error in the block.
 *
 * @param {Object}       ctx  Block context.
 * @param {Object}       out  stepOutcome().
 * @param {Element|null} el   An element in the block (the finished attempt's event), or null.
 * @param {boolean}      auto Whether the time ran out.
 * @return {Promise<void>} Done.
 */
async function follow( ctx, out, el = null, auto = false ) {
	if ( out.kind === 'next' ) {
		await showStep( out.step );
		return;
	}
	if ( out.kind === 'done' || out.kind === 'refresh' ) {
		if ( out.kind === 'done' ) {
			announceDone( out.data );
			announce( el, 'rooster-lms:quiz:finished', {
				attempt: Number( ctx.attemptId ) || 0,
				auto: !! auto,
			} );
		}
		reloadPage();
		return;
	}
	ctx.busy = false;
	ctx.notice = '';
	ctx.error =
		out.kind === 'expired'
			? ctx.messages.expired
			: out.message || ctx.messages.error;
}

/**
 * AQ T2: the served question's answer in a form, as buildAnswers() reads it (undefined = none).
 *
 * @param {HTMLFormElement|null} form     The step's form.
 * @param {string}               question The question's UUID.
 * @return {Object|undefined} Answer.
 */
function answerOf( form, question ) {
	return buildAnswers( fieldsOf( form ) )[ question ];
}

/**
 * AQ T2: the measure state of the step a context shows, or null.
 *
 * @param {Object} ctx Block context.
 * @return {Object|null} startMeasure().
 */
function measureOf( ctx ) {
	return measured &&
		measured.key === ctx.stepKey &&
		measured.question === ctx.question
		? measured.m
		: null;
}

/**
 * AQ T2 (plan §4.5): R71's body: the `answer` event first (synchronous; listeners add to `ext` and may set the
 * confidence), then {question, value, measure, confidence, ext}.
 *
 * @param {Object}               ctx  Block context.
 * @param {HTMLFormElement|null} form The step's form.
 * @return {Object} Body (the token is added by sendStep()).
 */
function answerRequest( ctx, form ) {
	const answer = answerOf( form, ctx.question );
	const measure = finishMeasure(
		measureOf( ctx ),
		valueKey( answer ),
		now()
	);
	return answerBody( null, ctx.question, answer || {}, measure );
}

/**
 * AQ T2: an ordering move is a committed change of the answer (its value from the context's order, which the list's
 * fields follow; the same shape as buildAnswers()).
 *
 * @param {Object} ctx      Block context.
 * @param {string} question The ordering question's UUID.
 */
function noteOrder( ctx, question ) {
	const m = measureOf( ctx );
	if (
		! m ||
		question !== ctx.question ||
		! Array.isArray( ctx.order[ question ] )
	) {
		return;
	}
	noteValue(
		m,
		valueKey( { o: ctx.order[ question ].map( ( entry ) => entry.uuid ) } ),
		now(),
		true
	);
}

/**
 * Whether a field takes typed text (its input events change the value; its change event commits it).
 *
 * @param {Element|null} el Field.
 * @return {boolean} Whether it does.
 */
function typed( el ) {
	if ( ! el || ! el.tagName ) {
		return false;
	}
	if ( el.tagName === 'TEXTAREA' ) {
		return true;
	}
	return (
		el.tagName === 'INPUT' &&
		[ 'text', 'search', 'number', 'email', 'url', 'tel' ].includes(
			String( el.type || 'text' ).toLowerCase()
		)
	);
}

/**
 * Takes the server's context of a step the router brought (WordPress 7 keeps the region and the client's context).
 *
 * @param {Object} ctx Block context.
 */
function takeServerContext( ctx ) {
	const server = getServerContext ? getServerContext() : null;
	if ( server && typeof server === 'object' ) {
		const fresh = JSON.parse( JSON.stringify( server ) );
		for ( const key of Object.keys( fresh ) ) {
			ctx[ key ] = fresh[ key ];
		}
	}
}

/**
 * AQ T2 (plan §4.8): a served step mounts. Its measures start (a question to answer only), the listeners that feed
 * them are attached, and rooster-lms:quiz:step {step, mount} is dispatched on window at once: from the layout effect
 * (stepPaint) this is before the step paints, so what an add-on renders into `mount` is in the step's first paint.
 * Once per step element. Returns the cleanup.
 *
 * @param {Object}      ctx Block context.
 * @param {HTMLElement} ref The step element.
 * @return {Function|undefined} Cleanup.
 */
function announceStep( ctx, ref ) {
	if ( ! ref || announced.has( ref ) ) {
		return undefined;
	}
	announced.add( ref );
	takeServerContext( ctx );
	const form = ref.querySelector( 'form' );
	const question = String( ctx.question || '' );
	const doc = ref.ownerDocument || document;
	const detach = [];
	if ( question && form ) {
		const m = startMeasure(
			now(),
			valueKey( answerOf( form, question ) ),
			!! doc.hidden
		);
		measured = { key: ctx.stepKey, question, m };
		const area = ( el ) =>
			!! (
				el &&
				el.closest &&
				el.closest( 'fieldset[data-question]' ) &&
				! el.closest( '.rooster-lms-quiz__hint-box' )
			);
		const listen = ( target, type, fn, capture ) => {
			target.addEventListener( type, fn, !! capture );
			detach.push( () =>
				target.removeEventListener( type, fn, !! capture )
			);
		};
		listen( doc, 'visibilitychange', () =>
			noteVisibility( m, !! doc.hidden, now() )
		);
		const input = ( event ) => {
			// The step's own focus on its heading (tabindex -1) is not the learner's.
			if (
				area( event.target ) &&
				( event.type !== 'focusin' || event.target.tabIndex >= 0 )
			) {
				noteInput( m, now() );
			}
		};
		listen( ref, 'pointerdown', input, true );
		listen( ref, 'keydown', input, true );
		listen( ref, 'focusin', input, true );
		const change = ( event ) =>
			noteValue(
				m,
				valueKey( answerOf( form, question ) ),
				now(),
				event.type === 'change' || ! typed( event.target )
			);
		listen( form, 'input', change );
		listen( form, 'change', change );
		// Help: the hint opened (toggle does not bubble: listened in capture), or any [data-rl-help] control pressed.
		listen(
			ref,
			'toggle',
			( event ) => {
				const el = event.target;
				if (
					el &&
					el.matches &&
					el.matches( 'details.rooster-lms-quiz__hint-box' ) &&
					el.open
				) {
					noteHelp( m );
				}
			},
			true
		);
		listen( ref, 'click', ( event ) => {
			if (
				event.target &&
				event.target.closest &&
				event.target.closest( '[data-rl-help]' )
			) {
				noteHelp( m );
			}
		} );
	}
	emit( null, EVENTS.step, {
		step: stepDetail( ctx ),
		mount: ref.querySelector( '[data-rl-ext]' ),
	} );
	return () => detach.forEach( ( fn ) => fn() );
}

/**
 * AQ T2: the device and timezone of a start (R48): what the browser says of its device (deviceOf()) and its offset.
 *
 * @return {{device: number, tz_offset: number}} Body fields.
 */
function startFacts() {
	let coarse;
	try {
		coarse = window.matchMedia
			? window.matchMedia( '(pointer: coarse)' ).matches
			: undefined;
	} catch ( e ) {
		coarse = undefined;
	}
	const ua = window.navigator && window.navigator.userAgentData;
	const screen = window.screen || {};
	const side =
		Math.min( Number( screen.width ) || 0, Number( screen.height ) || 0 ) ||
		Math.min( window.innerWidth || 0, window.innerHeight || 0 );
	return {
		device: deviceOf( {
			mobile:
				ua && typeof ua.mobile === 'boolean' ? ua.mobile : undefined,
			coarse,
			shortSide: side,
		} ),
		tz_offset: tzOffset( new Date() ),
	};
}

/**
 * Sends the served question's answer (R71); a back-navigation attempt's last question then finishes the attempt
 * (R49 with no answers: the stored ones count).
 *
 * @param {Object}               ctx    Block context.
 * @param {HTMLFormElement|null} form   The question's form.
 * @param {boolean}              finish Whether to finish after it (back navigation, last question).
 * @return {Promise<void>} Done.
 */
async function sendAnswer( ctx, form, finish ) {
	ctx.busy = true;
	ctx.error = '';
	ctx.notice = ctx.messages.sending;
	const served = servedOf( ctx );
	const out = await sendStep(
		ctx,
		`attempts/${ ctx.attemptId }/answers`,
		answerRequest( ctx, form )
	);
	if ( out.kind === 'next' || out.kind === 'done' ) {
		announce( form, 'rooster-lms:question:answered', served );
	}
	if ( finish && out.kind === 'next' ) {
		let res;
		try {
			res = await post( `attempts/${ ctx.attemptId }/submit`, {
				token: ctx.token,
				answers: {},
			} );
		} catch ( e ) {
			res = null;
		}
		const done = outcomeOf( res );
		if ( done.kind === 'ok' || done.kind === 'reload' ) {
			if ( done.kind === 'ok' ) {
				announceDone( res.data );
				announce( form, 'rooster-lms:quiz:finished', {
					attempt: Number( ctx.attemptId ) || 0,
					auto: false,
				} );
			}
			reloadPage();
			return;
		}
		await follow( ctx, {
			kind: done.kind === 'expired' ? 'expired' : 'error',
			step: '',
			message: done.message,
		} );
		return;
	}
	await follow( ctx, out, form );
}

/**
 * Time is up on the served question (OQ-2): the chosen answer is sent within the grace; with nothing chosen the
 * server is asked for the next question after the grace, and records the timeout. The message stays two seconds.
 *
 * @param {Object}           ctx  Block context.
 * @param {HTMLElement|null} step The step element.
 * @return {Promise<void>} Done.
 */
async function timeUp( ctx, step ) {
	if ( ctx.busy || ctx.submitted ) {
		return;
	}
	ctx.submitted = true;
	ctx.timeUp = true;
	ctx.announce = ctx.messages.questionUp;
	const form = step ? step.querySelector( 'form' ) : null;
	const chosen = buildAnswers( fieldsOf( form ) )[ ctx.question ];
	const plan = timeoutPlan( !! chosen, ctx.graceMs );
	const shown = Date.now();
	ctx.busy = true;
	let out;
	if ( plan.kind === 'answer' ) {
		const served = servedOf( ctx );
		out = await sendStep(
			ctx,
			`attempts/${ ctx.attemptId }/answers`,
			answerRequest( ctx, form )
		);
		if ( out.kind === 'next' || out.kind === 'done' ) {
			announce( step, 'rooster-lms:question:answered', served );
		}
	} else {
		await new Promise( ( resolve ) => setTimeout( resolve, plan.delay ) );
		out = await sendStep( ctx, `attempts/${ ctx.attemptId }/position`, {} );
	}
	const wait = 2000 - ( Date.now() - shown );
	if ( wait > 0 ) {
		await new Promise( ( resolve ) => setTimeout( resolve, wait ) );
	}
	await follow( ctx, out, step, true );
}

/**
 * Moves the current ordering entry and saves the draft.
 *
 * @param {number} step -1 (up) or +1 (down).
 */
function move( step ) {
	const ctx = getContext();
	const entry = ctx.entry;
	if ( ! entry || ! ctx.order || ! Array.isArray( ctx.order[ entry.q ] ) ) {
		return;
	}
	ctx.order[ entry.q ] = moveEntry( ctx.order[ entry.q ], entry.uuid, step );
	noteOrder( ctx, entry.q );
	const { ref } = getElement();
	saveDraftOf( ctx, ref ? ref.closest( 'form' ) : null );
}

store( NAMESPACE, {
	actions: {
		*start() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			ctx.busy = true;
			ctx.error = '';
			try {
				// AQ T2: the device class and the clock's offset, pinned on the new attempt.
				const res = yield post(
					`items/${ ctx.itemId }/attempts`,
					startFacts()
				);
				const out = outcomeOf( res );
				if ( out.kind === 'ok' || out.kind === 'reload' ) {
					// A sequential attempt's first question takes the focus.
					reloadPage();
					return;
				}
				ctx.error =
					out.kind === 'expired'
						? ctx.messages.expired
						: out.message || ctx.messages.error;
			} catch ( e ) {
				ctx.error = ctx.messages.error;
			}
			ctx.busy = false;
		},
		submit: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const form = event.target;
			if ( ctx.busy ) {
				return;
			}
			// MA (MQ-1): required questions need an answer before the submit (the server refuses it too).
			const missing = missingRequired(
				Array.from(
					form.querySelectorAll( 'fieldset[data-required="1"]' )
				).map( ( el ) => el.getAttribute( 'data-question' ) ),
				buildAnswers( fieldsOf( form ) )
			);
			if ( missing.length > 0 ) {
				ctx.error = ctx.messages.requiredQuiz;
				const first = form.querySelector(
					`fieldset[data-question="${ missing[ 0 ] }"] [data-rl-widget] [tabindex="0"], fieldset[data-question="${ missing[ 0 ] }"] .rooster-lms-quiz__h5p [tabindex="0"], fieldset[data-question="${ missing[ 0 ] }"] .rooster-lms-quiz__h5p iframe, fieldset[data-question="${ missing[ 0 ] }"] input:not([type="hidden"]):not(.rooster-lms-quiz__widget-fields input):not(.rooster-lms-quiz__print input), fieldset[data-question="${ missing[ 0 ] }"] textarea, fieldset[data-question="${ missing[ 0 ] }"] select:not(.rooster-lms-quiz__print select)`
				);
				if ( first ) {
					first.focus();
				}
				return;
			}
			if ( ctx.state === 'try' ) {
				// DEMO-D11: checked, nothing final, so nothing to confirm.
				yield tryAnswers( ctx, form );
				return;
			}
			if ( ctx.state === 'practice' ) {
				yield checkPractice( ctx, form );
				return;
			}
			// A last check before answers are final, in the site's dialog with the answered count and the attempt it
			// uses (owner R5, 28 Oct 2026); the timer's own submit asks nothing.
			const asked = Array.from(
				form.querySelectorAll( 'fieldset[data-question]' )
			).map( ( el ) => el.getAttribute( 'data-question' ) );
			const open = missingRequired(
				asked,
				buildAnswers( fieldsOf( form ) )
			).length;
			const sure = yield ask(
				submitQuestion( ctx.messages, {
					answered: asked.length - open,
					total: asked.length,
					attempt: ctx.attemptNo,
					max: ctx.attemptsMax,
				} )
			);
			if ( ! sure || ctx.busy ) {
				return;
			}
			yield submitAnswers( ctx, form, false );
		} ),
		saveDraft() {
			const ctx = getContext();
			const { ref } = getElement();
			saveDraftOf( ctx, ref );
		},
		// One question at a time (M4C-PLAN 10): "Next" answers the served question; it asks only when nothing is
		// chosen. On the last question of a back-navigation attempt it finishes the attempt.
		answer: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy || ctx.submitted || ! ctx.question ) {
				return;
			}
			const form = event.target;
			const chosen = buildAnswers( fieldsOf( form ) )[ ctx.question ];
			// MA (MQ-1): a required question is not passed without an answer.
			if (
				! chosen &&
				form.querySelector(
					`fieldset[data-question="${ ctx.question }"][data-required="1"]`
				)
			) {
				ctx.error = ctx.messages.requiredQuiz;
				return;
			}
			if (
				! chosen &&
				! ( yield ask( {
					question: ctx.messages.confirmEmpty,
					confirm: ctx.messages.skipLabel,
					cancel: ctx.messages.keepGoing,
				} ) )
			) {
				return;
			}
			const finish = !! ( ctx.canBack && ctx.last );
			if ( finish ) {
				const open = unansweredCount( ctx.answered, ctx.total );
				const left =
					chosen && ! ctx.answered[ String( ctx.seq ) ]
						? open - 1
						: open;
				const sure = yield ask(
					submitQuestion( ctx.messages, {
						answered: ( Number( ctx.total ) || 0 ) - left,
						total: ctx.total,
						attempt: ctx.attemptNo,
						max: ctx.attemptsMax,
					} )
				);
				if ( ! sure ) {
					return;
				}
			}
			ctx.submitted = true;
			yield sendAnswer( ctx, form, finish );
			ctx.submitted = false;
		} ),
		*previous() {
			const ctx = getContext();
			if ( ctx.busy || ! ctx.canBack || ctx.seq <= 1 ) {
				return;
			}
			const { ref } = getElement();
			ctx.busy = true;
			ctx.error = '';
			const out = yield sendStep(
				ctx,
				`attempts/${ ctx.attemptId }/position`,
				{ seq: ctx.seq - 1 }
			);
			yield follow( ctx, out, ref );
		},
		*resume() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const { ref } = getElement();
			ctx.busy = true;
			ctx.error = '';
			const out = yield sendStep(
				ctx,
				`attempts/${ ctx.attemptId }/position`,
				{}
			);
			yield follow( ctx, out, ref );
		},
		// A feedback questionnaire (M4C-PLAN 8): R84 with the form's answers; the page then shows the thank-you line.
		sendFeedback: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const form = event.target;
			if ( ctx.busy || ! form || ! form.dataset ) {
				return;
			}
			const answers = buildAnswers( fieldsOf( form ) );
			const missing = missingRequired(
				Array.from(
					form.querySelectorAll( 'fieldset[data-required="1"]' )
				).map( ( el ) => el.getAttribute( 'data-question' ) ),
				answers
			);
			if ( missing.length > 0 ) {
				ctx.error = ctx.messages.required;
				const first = form.querySelector(
					`fieldset[data-question="${ missing[ 0 ] }"] input, fieldset[data-question="${ missing[ 0 ] }"] textarea`
				);
				if ( first ) {
					first.focus();
				}
				return;
			}
			if ( Object.keys( answers ).length === 0 ) {
				ctx.error = ctx.messages.empty;
				return;
			}
			ctx.busy = true;
			ctx.error = '';
			ctx.notice = ctx.messages.sending;
			try {
				const res = yield post( `courses/${ ctx.courseId }/feedback`, {
					form_id: parseInt( form.dataset.form, 10 ) || 0,
					section: parseInt( form.dataset.section, 10 ) || 0,
					// Programmes (owner 2026-10-27): a module's or programme's end.
					category: parseInt( form.dataset.category, 10 ) || 0,
					answers,
				} );
				const out = outcomeOf( res );
				if ( out.kind === 'ok' ) {
					window.location.reload();
					return;
				}
				ctx.error =
					out.kind === 'expired'
						? ctx.messages.expired
						: out.message || ctx.messages.error;
			} catch ( e ) {
				ctx.error = ctx.messages.error;
			}
			ctx.busy = false;
			ctx.notice = '';
		} ),
		// QT S8 (N5): a Numeric question's slider moves its number field (the posted field); the field's input
		// event saves the draft.
		slide() {
			const { ref } = getElement();
			const target =
				ref && ref.getAttribute
					? document.getElementById(
							ref.getAttribute( 'data-rl-for' )
					  )
					: null;
			if ( ! target ) {
				return;
			}
			target.value = ref.value;
			target.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		},
		moveUp() {
			move( -1 );
		},
		// Owner 2026-10-21: the ordering list is dragged too (the buttons stay for the keyboard). A mouse drags the
		// whole entry; touch and pen drag by the grip, so the page still scrolls over the list.
		dragStart: withSyncEvent( function ( event ) {
			const ctx = getContext();
			const entry = ctx.entry;
			const { ref } = getElement();
			if (
				! entry ||
				! ref ||
				! ctx.order ||
				! Array.isArray( ctx.order[ entry.q ] ) ||
				( typeof event.button === 'number' && event.button !== 0 ) ||
				( event.target &&
					event.target.closest &&
					event.target.closest( 'button, input, select, a' ) )
			) {
				return;
			}
			const grip =
				event.target &&
				event.target.closest &&
				event.target.closest( '.rooster-lms-quiz__order-handle' );
			if (
				event.pointerType &&
				event.pointerType !== 'mouse' &&
				! grip
			) {
				return;
			}
			const list = ref.closest( '.rooster-lms-quiz__order' );
			if ( ! list ) {
				return;
			}
			event.preventDefault();
			const q = entry.q;
			const uuid = entry.uuid;
			ref.classList.add( 'is-dragging' );
			ref.setAttribute( 'data-state', 'dragging' );
			list.classList.add( 'is-sorting' );
			list.setAttribute( 'aria-busy', 'true' );
			const onMove = withScope( ( e ) => {
				const middles = Array.prototype.filter
					.call(
						list.querySelectorAll(
							'.rooster-lms-quiz__order-item'
						),
						( li ) => li !== ref
					)
					.map( ( li ) => {
						const r = li.getBoundingClientRect();
						return r.top + r.height / 2;
					} );
				const next = moveTo(
					ctx.order[ q ],
					uuid,
					dropIndex( middles, e.clientY )
				);
				if ( next !== ctx.order[ q ] ) {
					ctx.order[ q ] = next;
				}
			} );
			const onUp = withScope( () => {
				document.removeEventListener( 'pointermove', onMove );
				document.removeEventListener( 'pointerup', onUp );
				document.removeEventListener( 'pointercancel', onUp );
				ref.classList.remove( 'is-dragging' );
				ref.removeAttribute( 'data-state' );
				list.classList.remove( 'is-sorting' );
				list.removeAttribute( 'aria-busy' );
				noteOrder( ctx, q );
				saveDraftOf( ctx, list.closest( 'form' ) );
			} );
			document.addEventListener( 'pointermove', onMove );
			document.addEventListener( 'pointerup', onUp );
			document.addEventListener( 'pointercancel', onUp );
		} ),
		moveDown() {
			move( 1 );
		},
		saveGrades: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const grades = gradesFromFields( fieldsOf( event.target ) );
			if ( ! grades || grades.length === 0 ) {
				ctx.error = ctx.messages.invalid;
				return;
			}
			ctx.busy = true;
			ctx.error = '';
			ctx.notice = '';
			try {
				const res = yield post( `attempts/${ ctx.attemptId }/grades`, {
					grades,
				} );
				const out = outcomeOf( res );
				if ( out.kind === 'ok' ) {
					ctx.done = true;
					ctx.status = 'graded';
					ctx.notice = ctx.messages.saved;
				} else {
					ctx.error =
						out.kind === 'expired'
							? ctx.messages.expired
							: out.message || ctx.messages.error;
				}
			} catch ( e ) {
				ctx.error = ctx.messages.error;
			}
			ctx.busy = false;
		} ),
	},
	callbacks: {
		// AQ T2 (plan §4.8): data-wp-run on the step: its layout effect runs once the step is in the DOM and before
		// the browser paints it, and announces the step there (rooster-lms:quiz:step, the measures). A page load's
		// first step was painted by the server's HTML before any script: an add-on reserves its mount's space with its
		// own sheet (the mount's data-ext names the step's ext keys).
		stepPaint() {
			if ( ! useLayoutEffect ) {
				return;
			}
			// The Interactivity API runs a data-wp-run callback during the element's render, where hooks belong.
			// eslint-disable-next-line react-hooks/rules-of-hooks
			useLayoutEffect( () => {
				const { ref } = getElement();
				return announceStep( getContext(), ref );
			}, [] );
		},
		// A served question (M4C-PLAN 10): the focus to its heading after a step, the countdown from the server's
		// milliseconds (monotonic clock, no device date), polite warnings at 60, 20 and 10 seconds, and the event
		// rooster-lms:question:shown for integrations (Pro's engagement sections, M4C-PLAN 13.3).
		step() {
			const { ref } = getElement();
			if ( ! ref ) {
				return undefined;
			}
			const ctx = getContext();
			// QT S7: WordPress 7's router keeps the region element and the client's context; the server's context of
			// this step (its question, timers, order and a quiet store) replaces it when the step mounts.
			takeServerContext( ctx );
			// AQ T2: a runtime without layout effects announces the step here (after its paint).
			const unannounce = announceStep( ctx, ref );
			if ( takeFocus() ) {
				const target =
					ref.querySelector( '.rooster-lms-quiz__heading' ) ||
					ref.querySelector( '.rooster-lms-quiz__actions button' );
				if ( target ) {
					target.focus();
				}
				const feedback = ref.querySelector(
					'.rooster-lms-quiz__feedback-title'
				);
				if ( feedback ) {
					ctx.announce = feedback.textContent.trim();
				}
			}
			ref.dispatchEvent(
				new CustomEvent( 'rooster-lms:question:shown', {
					bubbles: true,
					detail: {
						attempt: ctx.attemptId,
						seq: ctx.seq,
						total: ctx.total,
						question: ctx.question,
					},
				} )
			);
			const clock =
				window.performance && window.performance.now
					? () => window.performance.now()
					: () => Date.now();
			const end = countdownEnd( ctx.remainingMs, clock() );
			if ( end === null || ! ctx.question ) {
				return unannounce;
			}
			const initial = Math.ceil( ctx.remainingMs / 1000 );
			let warned = [];
			let timer = null;
			const update = () => {
				const t = countdownTick( end, clock(), ctx.limitMs );
				if ( ctx.timeText !== t.text ) {
					ctx.timeText = t.text;
				}
				ctx.barWidth = t.width;
				ctx.low = t.low;
				const warning = dueWarning( t.seconds, initial, warned );
				warned = warning.announced;
				if ( warning.threshold !== null ) {
					ctx.announce =
						ctx.messages[ `warn${ warning.threshold }` ] || '';
				}
				if ( t.expired ) {
					window.clearInterval( timer );
					timeUp( ctx, ref );
				}
			};
			timer = window.setInterval( update, 250 );
			update();
			return () => {
				window.clearInterval( timer );
				if ( unannounce ) {
					unannounce();
				}
			};
		},
		init() {
			const ctx = getContext();
			const { ref } = getElement();
			restoreDraft( ctx, ref );
			const deadline = deadlineFrom( ctx.remaining, Date.now() );
			if ( deadline === null ) {
				return undefined;
			}
			const timer = window.setInterval( () => {
				const t = tick( deadline, Date.now(), ctx.submitted );
				ctx.timeText = t.text;
				if ( t.autoSubmit ) {
					window.clearInterval( timer );
					submitAnswers( ctx, ref, true );
				}
			}, 1000 );
			return () => window.clearInterval( timer );
		},
	},
} );
