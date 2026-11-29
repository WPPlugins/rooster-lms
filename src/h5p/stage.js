/**
 * The stage an H5P content keeps before it starts (Part D, 27 Nov 2026; H5P\Stage). The server prints the height
 * visitors agreed on as the box's min-height (data-rl-stage). A content draws out of sight (rooster-admin-d2: the
 * owner's FE-F5, the first paint is the final paint): while the box carries data-rl-drawing, h5p-core.css lets the
 * content's own box fill the stage, its ground showing, and hides what it holds; the content is shown once it stands
 * (no change for SETTLE_MS after it started), and at the latest HIDDEN_MAX_MS after it started, so a content that
 * keeps resizing is never hidden long. Then the min-height goes, so it never holds a shorter content, and the box's
 * height is reported when it is more than 8 px off what was reserved (24 px where a height was learned), as Rooster
 * One's deferred regions report theirs: once per content and page view, the page's address, its device class and the
 * heights.
 */

export const SETTLE_MS = 1200;
export const HIDDEN_MAX_MS = 3000;
const SEND_MS = 1500;
const MIN = 80;
const MAX = 4000;
const INNER = '.h5p-content, .h5p-iframe-wrapper';
// The boxes: an H5P content's (H5P\Player) and a quiz question's H5P widget (H5P\QuestionWidgets).
const BOXES =
	'.rooster-lms-h5p[data-rooster-h5p], .rooster-lms-quiz__widget[data-rl-widget]';

/**
 * A box's part, as the server keys its height (H5P\Stage::PART): the content's id, or the widget's (q-<uuid>).
 *
 * @param {Element} box The box.
 * @return {string} Part, '' when none.
 */
export function partOf( box ) {
	if ( box.dataset.roosterH5p ) {
		return box.dataset.roosterH5p;
	}
	const content = box.querySelector( '[data-content-id]' );
	return content ? String( content.dataset.contentId || '' ) : '';
}

/**
 * Whether a settled height is worth reporting: off the reserved height by more than 8 px, or 24 px where it was learned.
 *
 * @param {number}  height   The box's height.
 * @param {?number} reserved The learned height, or null.
 * @return {boolean} Report it.
 */
export function worthReporting( height, reserved ) {
	if ( height < MIN || height > MAX ) {
		return false;
	}
	return null === reserved ? height > 8 : Math.abs( height - reserved ) > 24;
}

/**
 * Whether a box's content has started: drawn by the core, not held until it nears the view (lazy-start.js).
 *
 * @param {Element} box .rooster-lms-h5p.
 * @return {boolean} Started.
 */
export function started( box ) {
	const content = box.querySelector( '.h5p-content' );
	if ( content ) {
		return (
			content.classList.contains( 'h5p-initialized' ) &&
			! content.dataset.rlWaiting
		);
	}
	const frame = box.querySelector( 'iframe.h5p-iframe' );
	return !! frame && frame.getBoundingClientRect().height > 1;
}

/**
 * Watches the page's H5P boxes, shows each content once it stands and reports its settled height.
 *
 * @param {Window} win    Window.
 * @param {Object} config {url, nonce, rest, device} (H5PIntegration.rooster.stage), or empty for staff.
 * @return {boolean} Whether it watches.
 */
export function watchStages( win, config ) {
	const doc = win && win.document;
	if (
		! doc ||
		'function' !== typeof win.ResizeObserver ||
		'function' !== typeof win.MutationObserver
	) {
		return false;
	}
	const report = !! ( config && config.url && config.nonce );
	const seen = new WeakSet();
	const timers = new Map(); // box => the settle timer
	const caps = new Map(); // box => the timer that shows it at the latest
	const owners = new Map(); // element whose size is watched => its box
	const watchers = new Map(); // box => the MutationObserver on its content
	const pending = {};
	let sendTimer = null;

	const send = () => {
		sendTimer = null;
		const ids = Object.keys( pending );
		if ( ! ids.length ) {
			return;
		}
		const body = new win.FormData();
		body.set( 'nonce', config.nonce );
		body.set( 'device', config.device );
		body.set( 'path', win.location.pathname + win.location.search );
		body.set( 'h', JSON.stringify( pending ) );
		ids.forEach( ( id ) => delete pending[ id ] );
		win.fetch( config.url, {
			method: 'POST',
			body,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': config.rest || '' },
			keepalive: true,
		} ).catch( () => {} );
	};

	let resizes = null;

	const settle = ( box ) => {
		win.clearTimeout( timers.get( box ) );
		win.clearTimeout( caps.get( box ) );
		timers.delete( box );
		caps.delete( box );
		if ( watchers.has( box ) ) {
			watchers.get( box ).disconnect();
			watchers.delete( box );
		}
		owners.forEach( ( owner, el ) => {
			if ( owner === box ) {
				resizes.unobserve( el );
				owners.delete( el );
			}
		} );
		delete box.dataset.rlDrawing; // Shown as drawn: what it holds moves no more.
		const reserved = box.dataset.rlStage
			? Number( box.dataset.rlStage )
			: null;
		box.style.minHeight = '';
		const height = Math.round( box.getBoundingClientRect().height );
		const part = partOf( box );
		if ( report && '' !== part && worthReporting( height, reserved ) ) {
			pending[ part ] = height;
			win.clearTimeout( sendTimer );
			sendTimer = win.setTimeout( send, SEND_MS );
		}
	};

	// Each change of a started content puts its settling off; the first one also sets the latest moment it shows.
	const arm = ( box ) => {
		if ( ! started( box ) ) {
			return;
		}
		win.clearTimeout( timers.get( box ) );
		timers.set(
			box,
			win.setTimeout( () => settle( box ), SETTLE_MS )
		);
		if ( ! caps.has( box ) ) {
			caps.set(
				box,
				win.setTimeout( () => settle( box ), HIDDEN_MAX_MS )
			);
		}
	};

	const watchSize = ( el, box ) => {
		if ( el && ! owners.has( el ) ) {
			owners.set( el, box );
			resizes.observe( el );
		}
	};

	// The box, its content and what the content holds: a content that fills the reserved stage resizes only inside.
	resizes = new win.ResizeObserver( ( entries ) =>
		entries.forEach( ( entry ) => {
			const box = owners.get( entry.target );
			if ( box ) {
				arm( box );
			}
		} )
	);

	const scan = () =>
		doc.querySelectorAll( BOXES ).forEach( ( box ) => {
			if ( seen.has( box ) ) {
				return;
			}
			seen.add( box );
			const inner = box.querySelector( INNER );
			if ( inner && ! started( box ) ) {
				box.dataset.rlDrawing = '';
			}
			watchSize( box, box );
			watchSize( inner, box );
			if ( inner ) {
				[ ...inner.children ].forEach( ( child ) =>
					watchSize( child, box )
				);
				const watcher = new win.MutationObserver( () => {
					[ ...inner.children ].forEach( ( child ) =>
						watchSize( child, box )
					);
					arm( box );
				} );
				watcher.observe( inner, {
					childList: true,
					attributes: true,
					attributeFilter: [ 'class' ],
				} );
				watchers.set( box, watcher );
			}
			arm( box );
		} );
	scan();
	// A content that starts later (held until it nears the view, or a quiz question brought in) is looked for again.
	doc.addEventListener( 'rooster-lms:h5p-started', scan, true );
	doc.addEventListener( 'rooster-lms:question:shown', scan, true );
	win.addEventListener( 'pagehide', send );
	return true;
}
