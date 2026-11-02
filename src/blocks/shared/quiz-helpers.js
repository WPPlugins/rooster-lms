/**
 * Pure helpers of the quiz store (rooster-lms/quiz, M4-PLAN 6.1): the R49 answers built from the form's fields, the
 * localStorage draft of an attempt, the countdown, the ordering moves and the R53 grades of the grading queue. No DOM,
 * no fetch: unit-tested with jest (quiz-helpers.test.js). Field names are those Blocks\QuizMarkup prints. AQ T2: the
 * measures of a served question, the device and timezone of a start, and the player's events (emit() dispatches on
 * the target it is given, window by default; quiz-sequential.test.js).
 */

import { parsePoints } from './zone-geometry';

const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
const FIELD = new RegExp(
	`^q\\[(${ UUID })\\](?:\\[\\]|\\[(o)\\]\\[\\]|\\[(g|m)\\]\\[(${ UUID })\\]|\\[(t|r|h)\\]|\\[(z)\\]\\[(${ UUID })\\]|\\[(p|k)\\]|\\[(k|w)\\]\\[\\])?$`
);

/**
 * The thresholds of the polite time warnings of a timed question, in seconds (M4C-PLAN 10: 60, 20 and 10 only).
 */
export const WARNINGS = [ 60, 20, 10 ];

/**
 * AQ T2 (plan §4.8): the player's events, dispatched on `window`. `step` {step, mount} before a served step paints
 * (an add-on renders into `mount` in the same frame); `answer` {question, measure, ext, confidence} before the answer's
 * REST call (listeners add to `ext` and may set `confidence` 1..3; the request carries what they left); `done`
 * {summary} once the attempt finished, before the page shows the result.
 */
export const EVENTS = {
	step: 'rooster-lms:quiz:step',
	answer: 'rooster-lms:quiz:answer',
	done: 'rooster-lms:quiz:done',
};

/**
 * The most answer changes counted (attempt_answers.changes is a tinyint).
 */
export const CHANGES_MAX = 255;

/**
 * The largest timezone offset sent, in minutes either way (UTC−14 to UTC+14).
 */
export const TZ_MAX = 840;

/**
 * The parts of a field name: question UUID and kind ('one' radio, 'many' checkbox, 'order', 'gap', 'match', 'text',
 * 'rating'); null for any other name.
 *
 * @param {string} name Field name.
 * @return {{question: string, kind: string, key: string}|null} Parts.
 */
export function parseField( name ) {
	const m = FIELD.exec( String( name || '' ) );
	if ( ! m ) {
		return null;
	}
	const question = m[ 1 ];
	if ( m[ 2 ] === 'o' ) {
		return { question, kind: 'order', key: '' };
	}
	if ( m[ 3 ] === 'g' ) {
		return { question, kind: 'gap', key: m[ 4 ] };
	}
	if ( m[ 3 ] === 'm' ) {
		return { question, kind: 'match', key: m[ 4 ] };
	}
	if ( m[ 5 ] === 't' ) {
		return { question, kind: 'text', key: '' };
	}
	if ( m[ 5 ] === 'r' ) {
		return { question, kind: 'rating', key: '' };
	}
	if ( m[ 5 ] === 'h' ) {
		// QT S10: an H5P question's hidden field (the player's statement as JSON).
		return { question, kind: 'h5p', key: '' };
	}
	// QT S17 / S18: a Label question's label per zone, a Hotspot's clicks and its areas chosen from the list, a word
	// marked.
	if ( m[ 6 ] === 'z' ) {
		return { question, kind: 'zone', key: m[ 7 ] };
	}
	if ( m[ 8 ] === 'p' ) {
		return { question, kind: 'points', key: '' };
	}
	if ( m[ 8 ] === 'k' || m[ 9 ] === 'k' ) {
		return { question, kind: 'area', key: '' };
	}
	if ( m[ 9 ] === 'w' ) {
		return { question, kind: 'word', key: '' };
	}
	return {
		question,
		kind: String( name ).endsWith( '[]' ) ? 'many' : 'one',
		key: '',
	};
}

/**
 * The answers of R49 ({question uuid: response}) from the form's fields in DOM order. Radios and checkboxes count when
 * checked; ordering fields in their order; empty texts, gaps and match choices are left out; a question without any
 * answer is left out (the server stores {} for it).
 *
 * @param {Array<{name: string, type: string, value: string, checked: boolean, disabled: boolean}>} fields Fields.
 * @return {Object} Answers.
 */
export function buildAnswers( fields ) {
	const out = {};
	for ( const field of fields || [] ) {
		if ( ! field || field.disabled ) {
			continue;
		}
		const parts = parseField( field.name );
		if ( ! parts ) {
			continue;
		}
		const value = String( field.value === undefined ? '' : field.value );
		const q = parts.question;
		switch ( parts.kind ) {
			case 'one':
				if ( field.checked && value !== '' ) {
					out[ q ] = { o: value };
				}
				break;
			case 'many':
				if ( field.checked && value !== '' ) {
					out[ q ] =
						out[ q ] && Array.isArray( out[ q ].o )
							? out[ q ]
							: { o: [] };
					out[ q ].o.push( value );
				}
				break;
			case 'order':
				if ( value !== '' ) {
					out[ q ] =
						out[ q ] && Array.isArray( out[ q ].o )
							? out[ q ]
							: { o: [] };
					out[ q ].o.push( value );
				}
				break;
			case 'gap':
				if ( value.trim() !== '' ) {
					out[ q ] = out[ q ] && out[ q ].g ? out[ q ] : { g: {} };
					out[ q ].g[ parts.key ] = value;
				}
				break;
			case 'match':
				if ( value !== '' ) {
					out[ q ] = out[ q ] && out[ q ].m ? out[ q ] : { m: {} };
					out[ q ].m[ parts.key ] = value;
				}
				break;
			case 'text':
				if ( value.trim() !== '' ) {
					out[ q ] = { t: value };
				}
				break;
			case 'rating':
				if ( field.checked && /^\d{1,2}$/.test( value ) ) {
					out[ q ] = { r: parseInt( value, 10 ) };
				}
				break;
			case 'h5p':
				if ( value.trim() !== '' ) {
					try {
						const h = JSON.parse( value );
						if (
							h &&
							typeof h === 'object' &&
							! Array.isArray( h )
						) {
							out[ q ] = { h };
						}
					} catch ( e ) {
						// Not JSON: no answer.
					}
				}
				break;
			case 'zone':
				if ( value !== '' ) {
					out[ q ] = out[ q ] && out[ q ].z ? out[ q ] : { z: {} };
					out[ q ].z[ parts.key ] = value;
				}
				break;
			case 'points': {
				const points = parsePoints( value );
				if ( points.length ) {
					out[ q ] = { ...( out[ q ] || {} ), p: points };
				}
				break;
			}
			case 'area':
				if ( field.checked && value !== '' ) {
					out[ q ] = { ...( out[ q ] || {} ) };
					out[ q ].k = [ ...( out[ q ].k || [] ), value ];
				}
				break;
			case 'word':
				if ( field.checked && /^\d{1,4}$/.test( value ) ) {
					out[ q ] =
						out[ q ] && Array.isArray( out[ q ].w )
							? out[ q ]
							: { w: [] };
					out[ q ].w.push( parseInt( value, 10 ) );
				}
				break;
		}
	}
	return out;
}

/**
 * The countdown's end in the client's monotonic clock (performance.now()) from the milliseconds the server said were
 * left: no device date is involved, so a wrong device clock changes nothing (M4C-PLAN 6.2).
 *
 * @param {number} remainingMs Milliseconds left at render (negative = untimed).
 * @param {number} now         Monotonic time in ms.
 * @return {number|null} End in ms, or null when untimed.
 */
export function countdownEnd( remainingMs, now ) {
	const ms = Number( remainingMs );
	if ( ! Number.isFinite( ms ) || ms < 0 ) {
		return null;
	}
	return now + ms;
}

/**
 * One tick of a question's countdown: milliseconds and whole seconds left, the clock text, the bar's width (share of
 * the learner's limit), whether it is low (10 s or less) and whether time is up.
 *
 * @param {number|null} end     countdownEnd().
 * @param {number}      now     Monotonic time in ms.
 * @param {number}      limitMs The learner's limit in ms.
 * @return {{remainingMs: number, seconds: number, text: string, width: string, low: boolean, expired: boolean}} Tick.
 */
export function countdownTick( end, now, limitMs ) {
	if ( end === null || end === undefined ) {
		return {
			remainingMs: -1,
			seconds: -1,
			text: '',
			width: '0%',
			low: false,
			expired: false,
		};
	}
	const remainingMs = Math.max( 0, Math.round( end - now ) );
	const seconds = Math.ceil( remainingMs / 1000 );
	const limit = Number( limitMs ) || 0;
	const share =
		limit > 0
			? Math.max( 0, Math.min( 100, ( remainingMs * 100 ) / limit ) )
			: 0;
	return {
		remainingMs,
		seconds,
		text: formatClock( seconds ),
		width: `${ Math.round( share * 10 ) / 10 }%`,
		low: seconds <= 10,
		expired: remainingMs === 0,
	};
}

/**
 * The polite warning due at this second: the smallest threshold (60, 20, 10) the countdown has reached that was not
 * announced yet and is below the time the question started with (a 30-second question is not warned at 60). Larger
 * thresholds passed at the same time (a tab woken from sleep) count as announced. Nothing at zero (the time-up message
 * says it).
 *
 * @param {number}   seconds   Whole seconds left.
 * @param {number}   initial   Whole seconds left when the question was shown.
 * @param {number[]} announced Thresholds already announced.
 * @return {{threshold: number|null, announced: number[]}} The warning and the new list.
 */
export function dueWarning( seconds, initial, announced ) {
	const done = Array.isArray( announced ) ? announced.slice() : [];
	if ( ! ( seconds > 0 ) ) {
		return { threshold: null, announced: done };
	}
	const reached = WARNINGS.filter(
		( t ) => seconds <= t && t < initial && ! done.includes( t )
	);
	if ( reached.length === 0 ) {
		return { threshold: null, announced: done };
	}
	const threshold = Math.min( ...reached );
	return { threshold, announced: done.concat( reached ) };
}

/**
 * What the store does when a question's time is up (M4C-PLAN 6.1 point 6, OQ-2): the chosen answer is sent at once
 * (it arrives within the grace); with nothing chosen the server is asked for the next question once the grace has
 * passed, and it records the timeout.
 *
 * @param {boolean} hasAnswer Whether the learner chose something.
 * @param {number}  graceMs   The server's grace in ms.
 * @return {{kind: string, delay: number}} 'answer' now, or 'resume' after delay ms.
 */
export function timeoutPlan( hasAnswer, graceMs ) {
	if ( hasAnswer ) {
		return { kind: 'answer', delay: 0 };
	}
	const grace = Math.max( 0, Number( graceMs ) || 0 );
	return { kind: 'resume', delay: grace + 500 };
}

/**
 * What a sequential answer (R71) or position (R72) means for the store: 'next' (a step to show: its key in `step`),
 * 'done' (the attempt finished: reload), 'refresh' (the attempt moved on elsewhere or the question closed: show the
 * stored state), 'expired' (the REST nonce) or 'error' (with the server's message).
 *
 * @param {{ok: boolean, status: number, data: Object|null}} res The answer.
 * @return {{kind: string, step: string, message: string}} Meaning.
 */
export function stepOutcome( res ) {
	const data = ( res && res.data ) || {};
	if ( res && res.ok ) {
		if ( data.done ) {
			return { kind: 'done', step: '', message: '' };
		}
		const id = data.attempt && data.attempt.id;
		return {
			kind: 'next',
			step: id && data.seq ? `${ id }-${ data.seq }` : '',
			message: '',
		};
	}
	if ( data.code === 'rest_cookie_invalid_nonce' ) {
		return { kind: 'expired', step: '', message: '' };
	}
	if (
		[
			'rooster_lms_question_closed',
			'rooster_lms_not_current_question',
			'rooster_lms_attempt_closed',
		].includes( data.code )
	) {
		const done = !! ( data.data && data.data.done );
		return { kind: done ? 'done' : 'refresh', step: '', message: '' };
	}
	return {
		kind: 'error',
		step: '',
		message: typeof data.message === 'string' ? data.message : '',
	};
}

/**
 * Shows the next step through the Interactivity router (the server re-renders the quiz's region from the stored
 * state), with a full reload as the fallback: when the router cannot load or navigate, or the region it brought is not
 * the expected step. Dependencies are passed in (testable without a browser).
 *
 * @param {string}   expected        The step key ("attempt-seq"), '' = any step.
 * @param {Object}   deps            Dependencies.
 * @param {Function} deps.loadRouter Resolves to the router module ({actions: {navigate}}).
 * @param {Function} deps.find       Whether the page now shows the step (receives expected).
 * @param {Function} deps.reload     Reloads the page.
 * @param {string}   deps.href       The page URL.
 * @return {Promise<string>} 'router' or 'reload'.
 */
export async function navigateOrReload( expected, deps ) {
	try {
		const router = await deps.loadRouter();
		await router.actions.navigate( deps.href, {
			force: true,
			replace: true,
		} );
		if ( deps.find( expected ) ) {
			return 'router';
		}
	} catch ( e ) {
		// The fallback below.
	}
	deps.reload();
	return 'reload';
}

/**
 * The required questions of a feedback form left without an answer (M4C-PLAN 8: the block attribute `required`).
 *
 * @param {string[]} required UUIDs of the required questions.
 * @param {Object}   answers  buildAnswers() of the form.
 * @return {string[]} UUIDs without an answer, in the form's order.
 */
export function missingRequired( required, answers ) {
	return ( Array.isArray( required ) ? required : [] ).filter(
		( uuid ) => uuid && ! ( answers && answers[ uuid ] )
	);
}

/**
 * Positions of a back-navigation attempt that have no final answer yet (the answered map of the step).
 *
 * @param {Object} answered seq => whether answered.
 * @param {number} total    Questions in the attempt.
 * @return {number} Unanswered questions.
 */
export function unansweredCount( answered, total ) {
	let count = 0;
	for ( let seq = 1; seq <= ( Number( total ) || 0 ); seq++ ) {
		if ( ! ( answered && answered[ String( seq ) ] ) ) {
			count++;
		}
	}
	return count;
}

/**
 * Puts numbers into a translated sentence's %1$d and %2$d (or a lone %d).
 *
 * @param {string} text   Sentence.
 * @param {number} first  First number.
 * @param {number} second Second number.
 * @return {string} The sentence with its numbers.
 */
function fill( text, first, second ) {
	return String( text || '' )
		.replace( '%1$d', String( first ) )
		.replace( '%2$d', String( second ) )
		.replace( '%d', String( first ) );
}

/**
 * The question asked before answers are final (owner R5, 28 Oct 2026: before every submit, in the site's dialog, with
 * the answered count; FB11: the attempt it uses when attempts are limited), as ask()'s options.
 *
 * @param {Object} messages The quiz's messages (confirm, unanswered, answeredOf, attemptOf, final, submitLabel,
 *                          keepGoing).
 * @param {Object} facts    {answered, total, attempt, max}: questions answered and asked, this attempt's number and the
 *                          limit (0: none).
 * @return {Object} {question, details, confirm, cancel}.
 */
export function submitQuestion( messages, facts ) {
	const m = messages || {};
	const f = facts || {};
	const total = Math.max( 0, Number( f.total ) || 0 );
	const answered = Math.min(
		Math.max( 0, Number( f.answered ) || 0 ),
		total
	);
	const attempt = Number( f.attempt ) || 0;
	const max = Number( f.max ) || 0;
	const details = [];
	if ( total > 0 ) {
		details.push( fill( m.answeredOf, answered, total ) );
	}
	if ( max > 0 && attempt > 0 ) {
		details.push( fill( m.attemptOf, attempt, max ) );
	}
	details.push( m.final || '' );
	return {
		question: answered < total ? m.unanswered : m.confirm,
		details: details.filter( Boolean ).join( ' ' ),
		confirm: m.submitLabel,
		cancel: m.keepGoing,
	};
}

/**
 * The localStorage key of an attempt's draft.
 *
 * @param {string} token Attempt token.
 * @return {string} Key.
 */
export function draftKey( token ) {
	return `rooster-lms-quiz:${ String( token || '' ) }`;
}

/**
 * The draft of a form: {fields: {name: value | values[]}, order: {question: [uuids]}}. Radios and checkboxes keep
 * their checked values; other fields their value; ordering lists come from the store's context.
 *
 * @param {Array}  fields Fields (as buildAnswers()).
 * @param {Object} order  context.order ({question: [{uuid}]}).
 * @return {{fields: Object, order: Object}} Draft.
 */
export function draftFromFields( fields, order ) {
	const values = {};
	for ( const field of fields || [] ) {
		const parts = field ? parseField( field.name ) : null;
		if ( ! parts || parts.kind === 'order' ) {
			continue;
		}
		if ( field.type === 'radio' || field.type === 'checkbox' ) {
			values[ field.name ] = Array.isArray( values[ field.name ] )
				? values[ field.name ]
				: [];
			if ( field.checked ) {
				values[ field.name ].push( String( field.value ) );
			}
		} else {
			values[ field.name ] = String(
				field.value === undefined ? '' : field.value
			);
		}
	}
	const sequence = {};
	for ( const [ question, entries ] of Object.entries( order || {} ) ) {
		if ( Array.isArray( entries ) ) {
			sequence[ question ] = entries.map( ( entry ) => entry.uuid );
		}
	}
	return { fields: values, order: sequence };
}

/**
 * What a field should show from a draft: {checked} for radios and checkboxes, {value} for the rest; null when the
 * draft has nothing for it.
 *
 * @param {Object} draft Draft (draftFromFields()).
 * @param {Object} field {name, type, value}.
 * @return {{checked?: boolean, value?: string}|null} State.
 */
export function draftValue( draft, field ) {
	const saved =
		draft && draft.fields ? draft.fields[ field.name ] : undefined;
	if ( saved === undefined ) {
		return null;
	}
	if ( field.type === 'radio' || field.type === 'checkbox' ) {
		return {
			checked:
				Array.isArray( saved ) &&
				saved.includes( String( field.value ) ),
		};
	}
	return { value: typeof saved === 'string' ? saved : '' };
}

/**
 * An ordering list in a draft's sequence: entries named by the draft first (in its order), then the others in
 * their current order. Unknown UUIDs of the draft are ignored.
 *
 * @param {Array<{uuid: string}>} entries  Current entries.
 * @param {string[]}              sequence Saved UUIDs.
 * @return {Array} Entries.
 */
export function applyOrder( entries, sequence ) {
	const list = Array.isArray( entries ) ? entries : [];
	if ( ! Array.isArray( sequence ) ) {
		return list;
	}
	const byUuid = new Map( list.map( ( entry ) => [ entry.uuid, entry ] ) );
	const out = [];
	for ( const uuid of sequence ) {
		if ( byUuid.has( uuid ) ) {
			out.push( byUuid.get( uuid ) );
			byUuid.delete( uuid );
		}
	}
	for ( const entry of list ) {
		if ( byUuid.has( entry.uuid ) ) {
			out.push( entry );
		}
	}
	return out;
}

/**
 * An ordering list with one entry moved up (-1) or down (+1); the same list at either end.
 *
 * @param {Array<{uuid: string}>} entries Entries.
 * @param {string}                uuid    Entry to move.
 * @param {number}                step    -1 or +1.
 * @return {Array} Entries (a new array when something moved).
 */
export function moveEntry( entries, uuid, step ) {
	const list = Array.isArray( entries ) ? entries : [];
	const from = list.findIndex( ( entry ) => entry.uuid === uuid );
	const to = from + ( step < 0 ? -1 : 1 );
	if ( from < 0 || to < 0 || to >= list.length ) {
		return list;
	}
	const out = list.slice();
	const [ entry ] = out.splice( from, 1 );
	out.splice( to, 0, entry );
	return out;
}

/**
 * An ordering entry moved to a position (dragging; owner 2026-10-21). The same list when nothing moves, so a drag
 * re-renders only when the order changes.
 *
 * @param {Array}  entries Entries ({uuid}).
 * @param {string} uuid    The entry dragged.
 * @param {number} index   Its new position.
 * @return {Array} Entries.
 */
export function moveTo( entries, uuid, index ) {
	const list = Array.isArray( entries ) ? entries : [];
	const from = list.findIndex( ( entry ) => entry.uuid === uuid );
	const to = Math.max( 0, Math.min( list.length - 1, Math.floor( index ) ) );
	if ( from < 0 || to === from ) {
		return list;
	}
	const out = list.slice();
	const [ entry ] = out.splice( from, 1 );
	out.splice( to, 0, entry );
	return out;
}

/**
 * Where a dragged entry belongs: the number of the other entries whose middle is above the pointer.
 *
 * @param {number[]} middles The other entries' vertical middles, in list order.
 * @param {number}   y       The pointer's vertical position.
 * @return {number} Position.
 */
export function dropIndex( middles, y ) {
	return ( Array.isArray( middles ) ? middles : [] ).filter( ( m ) => m < y )
		.length;
}

/**
 * The deadline in client time from the seconds the server said were left (no clock skew between the two).
 *
 * @param {number} remaining Seconds left at render (-1 = no time limit).
 * @param {number} now       Client time in ms (Date.now()).
 * @return {number|null} Deadline in ms, or null without a limit.
 */
export function deadlineFrom( remaining, now ) {
	const seconds = Number( remaining );
	if ( ! Number.isFinite( seconds ) || seconds < 0 ) {
		return null;
	}
	return now + seconds * 1000;
}

/**
 * "m:ss" or "h:mm:ss".
 *
 * @param {number} seconds Seconds (negative counts as 0).
 * @return {string} Clock text.
 */
export function formatClock( seconds ) {
	const s = Math.max( 0, Math.floor( Number( seconds ) || 0 ) );
	const h = Math.floor( s / 3600 );
	const m = Math.floor( ( s % 3600 ) / 60 );
	const r = String( s % 60 ).padStart( 2, '0' );
	return h > 0
		? `${ h }:${ String( m ).padStart( 2, '0' ) }:${ r }`
		: `${ m }:${ r }`;
}

/**
 * One second of the countdown: the seconds left, the clock text and whether to submit now (time is up and nothing
 * was submitted yet).
 *
 * @param {number|null} deadline  Deadline in ms (deadlineFrom()).
 * @param {number}      now       Client time in ms.
 * @param {boolean}     submitted Whether a submit already started.
 * @return {{remaining: number, text: string, autoSubmit: boolean}} Tick.
 */
export function tick( deadline, now, submitted ) {
	if ( deadline === null || deadline === undefined ) {
		return { remaining: -1, text: '', autoSubmit: false };
	}
	const remaining = Math.max( 0, Math.ceil( ( deadline - now ) / 1000 ) );
	return {
		remaining,
		text: formatClock( remaining ),
		autoSubmit: remaining === 0 && ! submitted,
	};
}

/**
 * The grades of R53 from a grading form's fields (points[{question}], feedback[{question}]): one entry per question
 * with points; null when a points field is empty or not a number in 0..max.
 *
 * @param {Array<{name: string, value: string, max?: string}>} fields Fields.
 * @return {Array<{question_id: number, points: number, feedback: string}>|null} Grades.
 */
export function gradesFromFields( fields ) {
	const points = new Map();
	const feedback = new Map();
	for ( const field of fields || [] ) {
		const m = /^(points|feedback)\[(\d+)\]$/.exec(
			String( ( field && field.name ) || '' )
		);
		if ( ! m ) {
			continue;
		}
		const id = parseInt( m[ 2 ], 10 );
		if ( m[ 1 ] === 'feedback' ) {
			feedback.set( id, String( field.value || '' ) );
			continue;
		}
		const raw = String( field.value || '' )
			.trim()
			.replace( ',', '.' );
		const value = /^\d+(\.\d+)?$/.test( raw ) ? parseFloat( raw ) : NaN;
		const max =
			field.max !== undefined && field.max !== ''
				? parseFloat( field.max )
				: Infinity;
		if ( Number.isNaN( value ) || value < 0 || value > max ) {
			return null;
		}
		points.set( id, value );
	}
	const out = [];
	for ( const [ id, value ] of points ) {
		out.push( {
			question_id: id,
			points: value,
			feedback: feedback.get( id ) || '',
		} );
	}
	return out;
}

/**
 * AQ T2: a question's answer as one comparable string ('' = no answer), from buildAnswers()' entry.
 *
 * @param {Object|undefined} answer buildAnswers()[question].
 * @return {string} Key.
 */
export function valueKey( answer ) {
	return answer ? JSON.stringify( answer ) : '';
}

/**
 * AQ T2 (plan §4.5): the measures of one served question, started when the step is shown. Times are milliseconds
 * since the start on the caller's monotonic clock (performance.now()); the server clamps them to its own wall time.
 *
 * @param {number}  now    Monotonic time.
 * @param {string}  value  valueKey() of the answer shown (back navigation shows the stored one).
 * @param {boolean} hidden Whether the page is hidden now (Page Visibility API).
 * @return {Object} The measure state.
 */
export function startMeasure( now, value, hidden ) {
	return {
		start: Number( now ) || 0,
		hiddenSince: hidden ? Number( now ) || 0 : null,
		hiddenMs: 0,
		firstInput: null,
		lastChange: null,
		changes: 0,
		committed: String( value || '' ),
		live: String( value || '' ),
		help: false,
	};
}

/**
 * The page became hidden or visible: the hidden time adds up while the question is on screen.
 *
 * @param {Object|null} m      startMeasure().
 * @param {boolean}     hidden document.hidden.
 * @param {number}      now    Monotonic time.
 * @return {Object|null} The state.
 */
export function noteVisibility( m, hidden, now ) {
	if ( ! m ) {
		return m;
	}
	if ( hidden ) {
		if ( m.hiddenSince === null ) {
			m.hiddenSince = now;
		}
	} else if ( m.hiddenSince !== null ) {
		m.hiddenMs += Math.max( 0, now - m.hiddenSince );
		m.hiddenSince = null;
	}
	return m;
}

/**
 * The learner's first interaction with the answer (a pointer, a key or the focus inside the answer area).
 *
 * @param {Object|null} m   startMeasure().
 * @param {number}      now Monotonic time.
 * @return {Object|null} The state.
 */
export function noteInput( m, now ) {
	if ( m && m.firstInput === null ) {
		m.firstInput = Math.max( 0, now - m.start );
	}
	return m;
}

/**
 * The answer's value as it is now. Any difference from the last value seen is the last change (and a first input,
 * when none came before); a committed value (a choice picked, a text left, a widget's field written, an ordering move,
 * the send) that differs from the last committed one counts one change. Typing in a text field changes the value on
 * every key but commits once.
 *
 * @param {Object|null} m      startMeasure().
 * @param {string}      value  valueKey().
 * @param {number}      now    Monotonic time.
 * @param {boolean}     commit Whether the value is committed.
 * @return {Object|null} The state.
 */
export function noteValue( m, value, now, commit ) {
	if ( ! m ) {
		return m;
	}
	const key = String( value || '' );
	if ( key !== m.live ) {
		m.live = key;
		m.lastChange = Math.max( 0, now - m.start );
		if ( m.firstInput === null ) {
			m.firstInput = m.lastChange;
		}
	}
	if ( commit && key !== m.committed ) {
		m.committed = key;
		m.changes++;
	}
	return m;
}

/**
 * The learner opened the hint (or an explanation) before sending.
 *
 * @param {Object|null} m startMeasure().
 * @return {Object|null} The state.
 */
export function noteHelp( m ) {
	if ( m ) {
		m.help = true;
	}
	return m;
}

/**
 * The measure sent with an answer (R71's `measure`): the value at the send commits; whole milliseconds; changes
 * capped; blank when nothing is chosen. Without a state (the step was never measured): null measures.
 *
 * @param {Object|null} m     startMeasure().
 * @param {string}      value valueKey() of the answer sent.
 * @param {number}      now   Monotonic time.
 * @return {{hidden_ms: number|null, first_input_ms: number|null, last_change_ms: number|null, changes: number, help: boolean, blank: boolean}} Measure.
 */
export function finishMeasure( m, value, now ) {
	const blank = String( value || '' ) === '';
	if ( ! m ) {
		return {
			hidden_ms: null,
			first_input_ms: null,
			last_change_ms: null,
			changes: 0,
			help: false,
			blank,
		};
	}
	noteValue( m, value, now, true );
	const hidden =
		m.hiddenMs +
		( m.hiddenSince === null ? 0 : Math.max( 0, now - m.hiddenSince ) );
	const ms = ( v ) => ( v === null ? null : Math.max( 0, Math.round( v ) ) );
	return {
		hidden_ms: ms( hidden ),
		first_input_ms: ms( m.firstInput ),
		last_change_ms: ms( m.lastChange ),
		changes: Math.min( CHANGES_MAX, m.changes ),
		help: !! m.help,
		blank,
	};
}

/**
 * AQ T2: the device class sent at start (R48 `device`): 1 phone (navigator.userAgentData.mobile, or a coarse primary
 * pointer on a screen whose short side is under 600 CSS pixels), 2 tablet (a coarse pointer on a larger screen), 3
 * desktop (a fine pointer), 0 unknown (the server decides from the request).
 *
 * @param {{mobile?: boolean, coarse?: boolean, shortSide?: number}} env What the browser says.
 * @return {number} Class.
 */
export function deviceOf( env ) {
	const e = env || {};
	if ( e.mobile === true ) {
		return 1;
	}
	if ( e.coarse === true ) {
		const side = Number( e.shortSide ) || 0;
		return side > 0 && side < 600 ? 1 : 2;
	}
	if ( e.coarse === false ) {
		return 3;
	}
	return 0;
}

/**
 * AQ T2: the timezone offset sent at start (R48 `tz_offset`): Date.getTimezoneOffset() in minutes (UTC minus local
 * time: −120 for UTC+2), clamped to ±14 hours; 0 when unknown.
 *
 * @param {Date} date A date.
 * @return {number} Minutes.
 */
export function tzOffset( date ) {
	const minutes =
		date && typeof date.getTimezoneOffset === 'function'
			? Math.round( Number( date.getTimezoneOffset() ) )
			: 0;
	if ( ! Number.isFinite( minutes ) ) {
		return 0;
	}
	return Math.max( -TZ_MAX, Math.min( TZ_MAX, minutes ) );
}

/**
 * Dispatches one of the player's events synchronously on a target (window by default) and returns its detail, as the
 * listeners left it.
 *
 * @param {EventTarget|null} target Target (null: window).
 * @param {string}           name   EVENTS.*.
 * @param {Object}           detail Detail (listeners may change it).
 * @return {Object} The detail.
 */
export function emit( target, name, detail ) {
	const t = target || ( typeof window === 'undefined' ? null : window );
	if ( ! t || typeof t.dispatchEvent !== 'function' ) {
		return detail;
	}
	let event;
	try {
		event = new window.CustomEvent( name, { detail } );
	} catch ( e ) {
		return detail;
	}
	t.dispatchEvent( event );
	return detail;
}

/**
 * The served step as the `step` event describes it: the attempt, the step's key and position, the question's UUID,
 * the timers, back navigation and the step's `ext` (the server's, rooster_lms_question_step). Never the token.
 *
 * @param {Object} ctx The quiz block's context.
 * @return {Object} Step.
 */
export function stepDetail( ctx ) {
	const c = ctx || {};
	let ext = {};
	try {
		ext =
			c.ext && typeof c.ext === 'object'
				? JSON.parse( JSON.stringify( c.ext ) )
				: {};
	} catch ( e ) {
		ext = {};
	}
	return {
		attempt: Number( c.attemptId ) || 0,
		key: String( c.stepKey || '' ),
		seq: Number( c.seq ) || 0,
		total: Number( c.total ) || 0,
		question: String( c.question || '' ),
		limitMs: Number( c.limitMs ) || 0,
		remainingMs: Number( c.remainingMs ),
		canBack: !! c.canBack,
		last: !! c.last,
		ext: ext && ! Array.isArray( ext ) ? ext : {},
	};
}

/**
 * R71's body after the `answer` event (dispatched first, synchronously): {question, value, measure, confidence,
 * ext}. Listeners add to `ext` (an object) and may set `confidence` (0 not asked, 1 guessing, 2 think so, 3 sure).
 *
 * @param {EventTarget|null} target   Target (null: window).
 * @param {string}           question The question's UUID.
 * @param {*}                value    The answer (buildAnswers()' entry; {} = none).
 * @param {Object}           measure  finishMeasure().
 * @return {{question: string, value: *, measure: Object, confidence: number, ext: Object}} Body.
 */
export function answerBody( target, question, value, measure ) {
	const detail = emit( target, EVENTS.answer, {
		question,
		measure,
		ext: {},
		confidence: 0,
	} );
	const ext =
		detail.ext &&
		typeof detail.ext === 'object' &&
		! Array.isArray( detail.ext )
			? detail.ext
			: {};
	const confidence = Math.round( Number( detail.confidence ) || 0 );
	return {
		question,
		value,
		measure: detail.measure || measure,
		confidence: Math.max( 0, Math.min( 3, confidence ) ),
		ext,
	};
}

/**
 * What a REST answer means for the quiz store: 'ok' (2xx), 'expired' (the REST nonce expired: reload), 'reload' (the
 * attempt changed elsewhere: closed, already passed, no attempts left; the page shows why), 'error' (anything else,
 * with the server's translated message when it sent one).
 *
 * @param {{ok: boolean, status: number, data: Object|null}} res The answer.
 * @return {{kind: string, message: string}} Meaning.
 */
export function outcomeOf( res ) {
	const data = ( res && res.data ) || {};
	if ( res && res.ok ) {
		return { kind: 'ok', message: '' };
	}
	if ( data.code === 'rest_cookie_invalid_nonce' ) {
		return { kind: 'expired', message: '' };
	}
	if (
		[
			'rooster_lms_attempt_closed',
			'rooster_lms_already_passed',
			'rooster_lms_attempts_exhausted',
		].includes( data.code )
	) {
		return {
			kind: 'reload',
			message: typeof data.message === 'string' ? data.message : '',
		};
	}
	return {
		kind: 'error',
		message: typeof data.message === 'string' ? data.message : '',
	};
}
