/**
 * Pure helpers of the quiz editor's impact warning (M4B-PLAN 10; R59, R60): the sentences of the "Learners' answers"
 * panel and of the block notices, the post-save snackbar from two R60 answers, and a debounced, aborting runner of
 * R59. No DOM and no WordPress data (only @wordpress/i18n): unit-tested with jest (impact-helpers.test.js).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { problemText, reasonText, typeLabel } from './question-texts';

/**
 * Milliseconds between the last edit and the R59 request.
 */
export const DELAY = 1500;

/**
 * A count as text.
 *
 * @param {number} n Count.
 * @return {string} Text.
 */
function num( n ) {
	return String( Number( n ) || 0 );
}

/**
 * The sentence of a question that a save would version (R59 entry with change 'version'): "Saving creates version N
 * of question n. K learners answered earlier versions: saving re-aligns their attempts to it. …" (the owner,
 * 2 Nov 2026: a save re-aligns past attempts to the new rules, Assessment\Realign), what a re-alignment cannot map,
 * and the attempts in progress.
 *
 * @param {Object} entry R59 question.
 * @return {string} Sentence.
 */
export function versionSentence( entry ) {
	const parts = [];
	const n = ( Number( entry.index ) || 0 ) + 1;
	parts.push(
		sprintf(
			/* translators: 1: the new version number, 2: the question's number in the quiz. */
			__(
				'Saving creates version %1$s of question %2$s.',
				'rooster-lms'
			),
			num( entry.next_version_no ),
			num( n )
		)
	);
	const answers = entry.earlier_answers;
	const learners = Number( entry.learners ) || 0;
	if ( answers === null || answers === undefined ) {
		parts.push(
			__(
				'Saving re-aligns its earlier answers to the new version.',
				'rooster-lms'
			)
		);
	} else if ( Number( answers ) === 0 ) {
		parts.push( __( 'No learner has answered it yet.', 'rooster-lms' ) );
	} else if ( entry.learners_capped ) {
		parts.push(
			sprintf(
				/* translators: %s: number of learners (a lower bound). */
				__(
					'More than %s learners answered earlier versions: saving re-aligns their attempts to the new version (their scores, results and points follow).',
					'rooster-lms'
				),
				num( learners )
			)
		);
	} else {
		parts.push(
			sprintf(
				/* translators: %s: number of learners. */
				_n(
					'%s learner answered earlier versions: saving re-aligns their attempt to the new version (score, result and points follow).',
					'%s learners answered earlier versions: saving re-aligns their attempts to the new version (their scores, results and points follow).',
					learners,
					'rooster-lms'
				),
				num( learners )
			)
		);
	}
	if ( answers !== 0 ) {
		const regrade = regradeSentence( entry );
		if ( regrade !== '' ) {
			parts.push( regrade );
		}
	}
	const open = Number( entry.open ) || 0;
	if ( open > 0 ) {
		parts.push( openSentence( open ) );
	}
	if ( entry.translations_markers ) {
		parts.push( translationMarkersSentence() );
	}
	return parts.join( ' ' );
}

/**
 * The warning of a question whose gap markers change while the quiz has translations (R59 translations_markers).
 *
 * @return {string} Sentence.
 */
export function translationMarkersSentence() {
	return __(
		'Its gap markers change: update them in the translations of the quiz too. Until then those translations show this question in the main language.',
		'rooster-lms'
	);
}

/**
 * What the save's re-alignment cannot map: '' when it maps every answer; "Re-aligned in part: …" / "Not re-aligned
 * because …: earlier answers keep their grades." (TypeConversion's verdict, R59).
 *
 * @param {Object} entry R59 question (regrade, reason, from_type, to_type).
 * @return {string} Sentence ('' for none).
 */
export function regradeSentence( entry ) {
	switch ( entry.regrade ) {
		case 'possible':
			return '';
		case 'partly':
			if ( entry.reason === 'several_options' ) {
				return __(
					'Re-aligned in part: answers with several options keep their grades.',
					'rooster-lms'
				);
			}
			if ( entry.reason === 'option_removed' ) {
				return __(
					'Re-aligned in part: answers that chose a removed option keep their grades (Regrade can give them full points).',
					'rooster-lms'
				);
			}
			return __(
				'Re-aligned in part: some answers keep their grades.',
				'rooster-lms'
			);
		case 'impossible':
			return sprintf(
				/* translators: %s: why, e.g. "the type changed from Ordering to Matching". */
				__(
					'Not re-aligned because %s: earlier answers keep their grades.',
					'rooster-lms'
				),
				reasonText( entry.reason, entry.from_type, entry.to_type )
			);
		default:
			return '';
	}
}

/**
 * "{n} attempts in progress keep the version they started with."
 *
 * @param {number} open Attempts in progress.
 * @return {string} Sentence.
 */
export function openSentence( open ) {
	return sprintf(
		/* translators: %s: number of attempts in progress. */
		_n(
			'%s attempt in progress keeps the version it started with.',
			'%s attempts in progress keep the version they started with.',
			Number( open ) || 0,
			'rooster-lms'
		),
		num( open )
	);
}

/**
 * The sentence of a question a save would remove.
 *
 * @param {Object} entry R59 question with change 'removed'.
 * @return {string} Sentence.
 */
export function removedSentence( entry ) {
	return entry.from_type
		? sprintf(
				/* translators: %s: the question type, e.g. Ordering. */
				__(
					'Saving removes a question (%s): earlier attempts keep it.',
					'rooster-lms'
				),
				typeLabel( entry.from_type )
		  )
		: __(
				'Saving removes a question: earlier attempts keep it.',
				'rooster-lms'
		  );
}

/**
 * The sentence of a block a save would skip, with the server's reason (problemText()).
 *
 * @param {{code: string, index: number, message?: string}} problem R59 problem.
 * @return {string} Sentence.
 */
export function problemSentence( problem ) {
	return sprintf(
		/* translators: 1: the question's number in the quiz, 2: what is wrong. */
		__(
			'Question %1$s is not saved as it is: %2$s The version in use stays until it is fixed.',
			'rooster-lms'
		),
		num( ( Number( problem.index ) || 0 ) + 1 ),
		problemText( problem )
	);
}

/**
 * Whether R59 runs for the edited post (R60's answer): the home post of a saved quiz, and a quiz not saved yet (no
 * unit: its first save creates one, and R59 lists the blocks that save would skip, so a rating block pasted into a
 * new graded quiz is flagged before the first save, not after it; C3's gap 2, 8 Nov 2026). Another language's post
 * is not analysed: its answer keys come from the main language.
 *
 * @param {Object|null} quiz   R60 answer.
 * @param {number}      postId Edited post.
 * @return {boolean} Whether to analyse.
 */
export function canAnalyse( quiz, postId ) {
	if ( ! quiz || typeof quiz !== 'object' || ! ( Number( postId ) > 0 ) ) {
		return false;
	}
	return ( Number( quiz.unit_id ) || 0 ) === 0 || quiz.is_home !== false;
}

/**
 * The message of a translation post.
 *
 * @return {string} Sentence.
 */
export function translationText() {
	return __(
		'Translations change only texts; answer keys come from the main language.',
		'rooster-lms'
	);
}

/**
 * The lines of the "Learners' answers" panel from an R59 answer: one per question a save would version, one per
 * question it would remove, one per block it would skip, a count of wording-only changes, and the translation
 * message.
 *
 * @param {Object|null} impact R59 answer.
 * @return {{status: string, lines: Array<{kind: string, uuid: string, index: number|null, text: string}>, versioned: number, wording: number, open: number}} Summary.
 */
export function impactSummary( impact ) {
	const out = { status: '', lines: [], versioned: 0, wording: 0, open: 0 };
	if ( ! impact || typeof impact !== 'object' ) {
		return out;
	}
	out.status = String( impact.status || '' );
	if ( out.status === 'translation' ) {
		out.lines.push( {
			kind: 'translation',
			uuid: '',
			index: null,
			text: translationText(),
		} );
		return out;
	}
	for ( const entry of Array.isArray( impact.questions )
		? impact.questions
		: [] ) {
		if ( entry.change === 'version' ) {
			out.versioned++;
			out.open += Number( entry.open ) || 0;
			out.lines.push( {
				kind: 'version',
				uuid: entry.uuid,
				index: entry.index,
				text: versionSentence( entry ),
			} );
		} else if ( entry.change === 'removed' ) {
			out.lines.push( {
				kind: 'removed',
				uuid: entry.uuid,
				index: null,
				text: removedSentence( entry ),
			} );
		} else if ( entry.change === 'wording' ) {
			out.wording++;
		}
	}
	for ( const problem of Array.isArray( impact.problems )
		? impact.problems
		: [] ) {
		out.lines.push( {
			kind: 'problem',
			uuid: '',
			index: problem.index,
			text: problemSentence( problem ),
		} );
	}
	if ( out.wording > 0 ) {
		out.lines.push( {
			kind: 'wording',
			uuid: '',
			index: null,
			text: sprintf(
				/* translators: %s: number of questions. */
				_n(
					'%s question has wording changes only: no new version; reviews show the corrected wording and grades stay.',
					'%s questions have wording changes only: no new version; reviews show the corrected wording and grades stay.',
					out.wording,
					'rooster-lms'
				),
				num( out.wording )
			),
		} );
	}
	return out;
}

/**
 * Whether a re-evaluation has something to do (ReevaluateService::pending()).
 *
 * @param {Object|null} pending {upgradable, practice, completable, released, kept_passed, survey}.
 * @return {boolean} Whether it has.
 */
export function hasPending( pending ) {
	if ( ! pending || typeof pending !== 'object' ) {
		return false;
	}
	return (
		( Number( pending.upgradable ) || 0 ) +
			( Number( pending.practice ) || 0 ) +
			( Number( pending.completable ) || 0 ) +
			( Number( pending.released ) || 0 ) >
		0
	);
}

/**
 * The Regrade screen of the whole quiz from a question's regrade URL (its `question` argument removed).
 *
 * @param {string} url A question's regrade_url.
 * @return {string} URL.
 */
export function quizRegradeUrl( url ) {
	return String( url || '' ).replace(
		/([?&])question=\d+(&|$)/,
		( m, sep, end ) => ( end === '&' ? sep : '' )
	);
}

/**
 * The snackbar after a save, from the R60 answers before and after it: the questions that got a new version and had
 * earlier answers or attempts in progress; null when there are none.
 *
 * @param {Object|null} before R60 before the save.
 * @param {Object|null} after  R60 after it.
 * @return {{count: number, text: string, regradeUrl: string, reevaluateUrl: string}|null} The snackbar.
 */
export function savedSnackbar( before, after ) {
	if ( ! before || ! after || ! Array.isArray( after.questions ) ) {
		return null;
	}
	const old = {};
	for ( const q of Array.isArray( before.questions )
		? before.questions
		: [] ) {
		old[ q.id ] = q;
	}
	const versioned = after.questions.filter( ( q ) => {
		const was = old[ q.id ];
		if (
			! was ||
			! ( Number( q.version_no ) > Number( was.version_no ) )
		) {
			return false;
		}
		const e = q.earlier || {};
		const earlier =
			( Number( e.regradable ) || 0 ) +
			( Number( e.partly ) || 0 ) +
			( Number( e.kept ) || 0 ) +
			( Number( e.awarded ) || 0 );
		return earlier + ( Number( q.open ) || 0 ) > 0;
	} );
	if ( versioned.length === 0 ) {
		return null;
	}
	const count = versioned.length;
	return {
		count,
		text: sprintf(
			/* translators: %s: number of questions. */
			_n(
				'%s question got a new version; its past attempts were re-aligned to it.',
				'%s questions got a new version; their past attempts were re-aligned to them.',
				count,
				'rooster-lms'
			),
			num( count )
		),
		regradeUrl:
			count === 1
				? String( versioned[ 0 ].regrade_url || '' )
				: quizRegradeUrl( versioned[ 0 ].regrade_url ),
		reevaluateUrl: hasPending( after.pending )
			? String( after.reevaluate_url || '' )
			: '',
	};
}

/**
 * A debounced runner of R59: schedule() waits DELAY after the last edit, then sends the content (aborting the request
 * still running for older content); flush() sends what is waiting at once (before a manual save) and resolves when it
 * is answered. Content already answered is not sent again. Results of aborted requests are dropped.
 *
 * @param {Object}   args           Arguments.
 * @param {Function} args.request   (content, signal) => Promise of the R59 answer.
 * @param {Function} args.onResult  (result, content) => void.
 * @param {Function} args.onError   (error) => void.
 * @param {Function} args.onStart   (content) => void, when a request is sent.
 * @param {number}   args.delay     Milliseconds (DELAY).
 * @param {Object}   args.timers    {setTimeout, clearTimeout} (tests pass fake ones).
 * @param {Function} args.makeAbort () => AbortController-like {signal: {aborted}, abort()}.
 * @return {{schedule: Function, flush: Function, cancel: Function, reset: Function}} Runner.
 */
export function createImpactRunner( {
	request,
	onResult = () => {},
	onError = () => {},
	onStart = () => {},
	delay = DELAY,
	timers,
	makeAbort,
} ) {
	const t = timers || {
		setTimeout: ( f, ms ) => setTimeout( f, ms ),
		clearTimeout: ( id ) => clearTimeout( id ),
	};
	const abortable =
		makeAbort ||
		( () =>
			typeof AbortController === 'function'
				? new AbortController()
				: {
						signal: { aborted: false },
						abort() {
							this.signal.aborted = true;
						},
				  } );
	let timer = null;
	let controller = null;
	let sending = null;
	let inflight = null;
	let scheduled = null;
	let answered = null;

	const stopTimer = () => {
		if ( timer !== null ) {
			t.clearTimeout( timer );
			timer = null;
		}
	};
	const abort = () => {
		if ( controller ) {
			controller.abort();
		}
		controller = null;
		sending = null;
		inflight = null;
	};
	const run = () => {
		stopTimer();
		const content = scheduled;
		if ( content === null ) {
			return Promise.resolve( null );
		}
		abort();
		const mine = abortable();
		controller = mine;
		sending = content;
		onStart( content );
		inflight = Promise.resolve()
			.then( () => request( content, mine.signal ) )
			.then(
				( result ) => {
					if ( mine.signal.aborted ) {
						return null;
					}
					controller = null;
					sending = null;
					inflight = null;
					answered = content;
					onResult( result, content );
					return result;
				},
				( error ) => {
					if (
						mine.signal.aborted ||
						( error && error.name === 'AbortError' )
					) {
						return null;
					}
					controller = null;
					sending = null;
					inflight = null;
					onError( error );
					return null;
				}
			);
		return inflight;
	};

	return {
		schedule( content ) {
			if ( content === answered && sending === null ) {
				// Back to what was answered (an undo): nothing to send.
				stopTimer();
				scheduled = content;
				return;
			}
			if (
				content === sending ||
				( content === scheduled && timer !== null )
			) {
				return;
			}
			if ( sending !== null ) {
				abort();
			}
			scheduled = content;
			stopTimer();
			timer = t.setTimeout( run, delay );
		},
		flush() {
			if ( timer !== null ) {
				return run();
			}
			if ( inflight ) {
				return inflight;
			}
			if ( scheduled !== null && scheduled !== answered ) {
				return run();
			}
			return Promise.resolve( null );
		},
		cancel() {
			stopTimer();
			abort();
		},
		reset() {
			stopTimer();
			abort();
			scheduled = null;
			answered = null;
		},
	};
}
