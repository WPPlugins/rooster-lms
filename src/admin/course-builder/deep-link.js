/**
 * W2 DSQ: the Designer's documentation deep links (BRIEF item 3: "deep links open the view"). Besides `tab` and
 * `section` (app.js), a link may name what the Curriculum tab opens:
 *
 * - `kind=<lesson kind>`: the first lesson of that kind in the lesson pane (text, video, audio, pdf, stream, live, quiz,
 *   assignment, scorm, external);
 * - `pane=lesson|files|qa`: the lesson pane's part (with no lesson chosen, the first lesson);
 * - `open=picker|search`: the "Select lesson type" or "Search materials" dialog (nothing is created until a choice).
 *
 * `kind` and `open` are consumed (taken out of the URL once used, so a reload does not open them again); `pane`
 * follows the pane's part while it is open. Registry rows of data/cards/course_builder.php carry these arguments.
 */

/** The lesson pane's parts. */
export const PANE_PARTS = Object.freeze( [
	'lesson',
	'files',
	'qa',
	'questions',
] ); // QD: a quiz's questions.

/** The dialogs a link may open. */
export const OPEN_DIALOGS = Object.freeze( [ 'picker', 'search' ] );

/** A lesson kind in a link. */
const KIND = /^[a-z][a-z0-9_-]{0,31}$/;

/**
 * The Curriculum tab's part of a link.
 *
 * @param {string} href URL.
 * @return {{kind: string, pane: string, open: string}} The valid parts ('' when absent or invalid).
 */
export function readDeepLink( href ) {
	let params;
	try {
		params = new URL( href ).searchParams;
	} catch ( e ) {
		return { kind: '', pane: '', open: '' };
	}
	const kind = params.get( 'kind' ) || '';
	const pane = params.get( 'pane' ) || '';
	const open = params.get( 'open' ) || '';
	return {
		kind: KIND.test( kind ) ? kind : '',
		pane: PANE_PARTS.includes( pane ) ? pane : '',
		open: OPEN_DIALOGS.includes( open ) ? open : '',
	};
}

/**
 * The unit a link opens: the first item of the kind asked, else (a pane part asked without a kind) the first item.
 *
 * @param {Array<Object>} items Curriculum items ({unit_id, kind}), outline order.
 * @param {Object}        link  readDeepLink().
 * @return {number} Unit ID, 0 when none.
 */
export function pickUnit( items, link ) {
	const list = Array.isArray( items ) ? items : [];
	if ( link && link.kind ) {
		const found = list.find( ( i ) => i && i.kind === link.kind );
		return found ? Number( found.unit_id ) || 0 : 0;
	}
	if ( link && link.pane && list.length ) {
		return Number( list[ 0 ].unit_id ) || 0;
	}
	return 0;
}

/**
 * A URL without some query arguments.
 *
 * @param {string}        href  URL.
 * @param {Array<string>} names Arguments.
 * @return {string} URL.
 */
export function withoutParams( href, names ) {
	const url = new URL( href );
	names.forEach( ( n ) => url.searchParams.delete( n ) );
	return url.toString();
}

/**
 * A URL with the lesson pane's part (`pane`; none for the default part, Lesson).
 *
 * @param {string} href URL.
 * @param {string} part Part.
 * @return {string} URL.
 */
export function paneUrl( href, part ) {
	const url = new URL( href );
	if ( part && 'lesson' !== part && PANE_PARTS.includes( part ) ) {
		url.searchParams.set( 'pane', part );
	} else {
		url.searchParams.delete( 'pane' );
	}
	return url.toString();
}

/** Whether the page's link already gave its pane part (only the first pane of a page load takes it). */
let paneTaken = false;

/**
 * The pane part the page's link asks for, once per page load ('' afterwards, and when none).
 *
 * @param {string} href URL.
 * @return {string} Part.
 */
export function takePaneLink( href ) {
	if ( paneTaken ) {
		return '';
	}
	paneTaken = true;
	return readDeepLink( href ).pane;
}

/**
 * Tests: the next pane takes the link again.
 */
export function resetPaneLink() {
	paneTaken = false;
}
