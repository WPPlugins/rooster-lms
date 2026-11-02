/**
 * Pure helpers of the lesson players (view.js; tested by lib.test.js). The server decides what counts (anti-skip:
 * at most the wall-clock time since the last beat + 10 %; MediaProgressService); the client only reports what really
 * played while the tab was visible.
 */

/**
 * The longest gap between two position reports that still counts as playing (seconds). A larger jump is a seek.
 */
export const MAX_STEP = 2.5;

/**
 * Most pages one beat may report (MediaProgressService::MAX_BEAT_PAGES).
 */
export const MAX_BEAT_PAGES = 200;

/**
 * Counts the seconds really played: each position report adds the step since the previous one when the media plays,
 * the tab is visible and the step is a normal playback step (0 < step <= MAX_STEP at rate 1, scaled by the rate);
 * seeks, pauses and backwards jumps add nothing.
 */
export class PlayTracker {
	constructor() {
		this.last = null;
		this.pending = 0;
	}

	/**
	 * Forgets the last position (play started, a seek ended): the next report only sets it.
	 *
	 * @param {?number} position Position (seconds), or null.
	 */
	reset( position = null ) {
		this.last =
			typeof position === 'number' && isFinite( position )
				? position
				: null;
	}

	/**
	 * A position report.
	 *
	 * @param {number}  position Position (seconds).
	 * @param {boolean} counting Whether the media plays and the tab is visible.
	 * @param {number}  [rate]   Playback rate.
	 * @return {number} Seconds added.
	 */
	tick( position, counting, rate = 1 ) {
		if ( typeof position !== 'number' || ! isFinite( position ) ) {
			return 0;
		}
		const last = this.last;
		this.last = position;
		if ( ! counting || last === null ) {
			return 0;
		}
		const step = position - last;
		const max = MAX_STEP * Math.max( 1, Math.min( 4, rate || 1 ) );
		if ( step <= 0 || step > max ) {
			return 0;
		}
		this.pending += step;
		return step;
	}

	/**
	 * Whole seconds waiting to be reported.
	 *
	 * @return {number} Seconds.
	 */
	waiting() {
		return Math.floor( this.pending );
	}

	/**
	 * Takes the whole seconds to report (the fraction stays for the next beat).
	 *
	 * @return {number} Seconds.
	 */
	take() {
		const whole = Math.floor( this.pending );
		this.pending -= whole;
		return whole;
	}

	/**
	 * Gives seconds back after a failed beat.
	 *
	 * @param {number} seconds Seconds.
	 */
	giveBack( seconds ) {
		this.pending += Math.max( 0, seconds || 0 );
	}
}

/**
 * The PDF pages opened since the last beat (distinct, in the order opened).
 */
export class PageTracker {
	constructor() {
		this.pages = [];
		this.current = 1;
	}

	/**
	 * A page opened.
	 *
	 * @param {number} page Page (1-based).
	 */
	open( page ) {
		const n = Math.floor( Number( page ) );
		if ( ! isFinite( n ) || n < 1 ) {
			return;
		}
		this.current = n;
		if (
			this.pages.indexOf( n ) === -1 &&
			this.pages.length < MAX_BEAT_PAGES
		) {
			this.pages.push( n );
		}
	}

	/**
	 * Whether pages wait to be reported.
	 *
	 * @return {boolean} Waiting.
	 */
	waiting() {
		return this.pages.length > 0;
	}

	/**
	 * Takes the pages to report.
	 *
	 * @return {number[]} Pages.
	 */
	take() {
		const out = this.pages;
		this.pages = [];
		return out;
	}

	/**
	 * Gives pages back after a failed beat.
	 *
	 * @param {number[]} pages Pages.
	 */
	giveBack( pages ) {
		( pages || [] ).forEach( ( p ) => this.open( p ) );
	}
}

/**
 * Whether a periodic beat is due: the media plays (a PDF: is shown), the tab is visible and a beat interval passed.
 *
 * @param {Object}  s          State.
 * @param {boolean} s.active   Playing (a PDF: always).
 * @param {boolean} s.visible  Tab visible.
 * @param {number}  s.now      Now (ms).
 * @param {number}  s.lastBeat Time of the last beat (ms; 0 = none yet).
 * @param {number}  s.beatSec  Interval (s).
 * @return {boolean} Due.
 */
export function beatDue( s ) {
	if ( ! s.active || ! s.visible ) {
		return false;
	}
	if ( ! s.lastBeat ) {
		return true;
	}
	return s.now - s.lastBeat >= Math.max( 5, s.beatSec || 15 ) * 1000;
}

/**
 * The body of a beat (R224 POST): whole, non-negative numbers; a PDF's pages.
 *
 * @param {Object}   b          Beat.
 * @param {number}   b.played   Seconds played since the last beat.
 * @param {number}   b.position Position (s).
 * @param {number}   [b.page]   PDF page shown now.
 * @param {number[]} [b.viewed] PDF pages opened since the last beat.
 * @return {Object} Body.
 */
export function beatBody( b ) {
	const int = ( v, max ) =>
		Math.max( 0, Math.min( max, Math.floor( Number( v ) || 0 ) ) );
	const body = {
		played_sec: int( b.played, 86400 ),
		position_sec: int( b.position, 360000 ),
	};
	if ( b.page ) {
		body.page = int( b.page, 5000 );
	}
	if ( b.viewed && b.viewed.length ) {
		body.viewed = b.viewed
			.map( ( p ) => int( p, 5000 ) )
			.filter( ( p ) => p > 0 )
			.slice( 0, MAX_BEAT_PAGES );
	}
	return body;
}

/**
 * A YouTube iframe message ({event: infoDelivery|onStateChange|initialDelivery, info}) as {time, state, duration}, or
 * null. playerState: 1 playing, 2 paused, 0 ended, 3 buffering.
 *
 * @param {*} data Message data (a JSON string).
 * @return {?Object} Report.
 */
export function parseYouTube( data ) {
	let msg = data;
	if ( typeof data === 'string' ) {
		try {
			msg = JSON.parse( data );
		} catch ( e ) {
			return null;
		}
	}
	if ( ! msg || typeof msg !== 'object' ) {
		return null;
	}
	const out = { time: null, state: null, duration: null };
	if ( msg.event === 'onStateChange' && typeof msg.info === 'number' ) {
		out.state = msg.info;
		return out;
	}
	if (
		( msg.event === 'infoDelivery' || msg.event === 'initialDelivery' ) &&
		msg.info &&
		typeof msg.info === 'object'
	) {
		if ( typeof msg.info.currentTime === 'number' ) {
			out.time = msg.info.currentTime;
		}
		if ( typeof msg.info.playerState === 'number' ) {
			out.state = msg.info.playerState;
		}
		if ( typeof msg.info.duration === 'number' ) {
			out.duration = msg.info.duration;
		}
		return out;
	}
	return null;
}

/**
 * A Vimeo player message ({event, data: {seconds, duration}}) as {event, time, duration}, or null.
 *
 * @param {*} data Message data (an object or a JSON string).
 * @return {?Object} Report.
 */
export function parseVimeo( data ) {
	let msg = data;
	if ( typeof data === 'string' ) {
		try {
			msg = JSON.parse( data );
		} catch ( e ) {
			return null;
		}
	}
	if ( ! msg || typeof msg !== 'object' || typeof msg.event !== 'string' ) {
		return null;
	}
	const d = msg.data && typeof msg.data === 'object' ? msg.data : {};
	return {
		event: msg.event,
		time: typeof d.seconds === 'number' ? d.seconds : null,
		duration: typeof d.duration === 'number' ? d.duration : null,
	};
}

/**
 * Whether a message origin is the provider's player.
 *
 * @param {string} origin   Origin.
 * @param {string} provider youtube|vimeo.
 * @return {boolean} Trusted.
 */
export function trustedOrigin( origin, provider ) {
	const hosts =
		provider === 'vimeo'
			? [ 'https://player.vimeo.com' ]
			: [
					'https://www.youtube-nocookie.com',
					'https://www.youtube.com',
					'https://youtube.com',
			  ];
	return hosts.indexOf( origin ) !== -1;
}

/**
 * A percentage in the page's language ("35 %" / "35%").
 *
 * @param {number} n    0..100.
 * @param {string} lang BCP 47.
 * @return {string} Text.
 */
export function percent( n, lang ) {
	const value = Math.max( 0, Math.min( 100, Math.floor( n || 0 ) ) );
	try {
		return new Intl.NumberFormat( lang || undefined, {
			style: 'percent',
			maximumFractionDigits: 0,
		} ).format( value / 100 );
	} catch ( e ) {
		return value + '%';
	}
}

/**
 * The status line after a beat (the same texts as Learn\MediaPlayer::progress_text()).
 *
 * @param {Object} cfg   Player configuration (kind, required, pages, lang, i18n).
 * @param {Object} state {percent, pagesSeen, done}.
 * @return {string} Text.
 */
export function statusText( cfg, state ) {
	const t = cfg.i18n || {};
	if ( state.done ) {
		return t.completed || '';
	}
	const required = cfg.required || 0;
	if ( cfg.kind === 'pdf' ) {
		const total = cfg.pages || 0;
		let text = ( t.read || '' )
			.replace( '{n}', String( Math.min( state.pagesSeen || 0, total ) ) )
			.replace( '{t}', String( total ) );
		if ( required >= 100 ) {
			text += ' ' + ( t.readAll || '' );
		} else if ( required > 0 ) {
			text +=
				' ' +
				( t.readSome || '' ).replace(
					'{r}',
					percent( required, cfg.lang )
				);
		}
		return text;
	}
	let text = (
		( cfg.kind === 'audio' ? t.listened : t.watched ) || ''
	).replace( '{p}', percent( state.percent, cfg.lang ) );
	if ( required > 0 ) {
		text +=
			' ' +
			( t.needed || '' ).replace( '{r}', percent( required, cfg.lang ) );
	}
	return text;
}

/**
 * A page number kept within 1..max (max 0 = unknown: at least 1).
 *
 * @param {*}      value Value.
 * @param {number} max   Pages (0 = unknown).
 * @return {number} Page.
 */
export function clampPage( value, max ) {
	let n = Math.floor( Number( value ) );
	if ( ! isFinite( n ) || n < 1 ) {
		n = 1;
	}
	return max > 0 ? Math.min( n, max ) : n;
}
