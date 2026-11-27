/**
 * Rooster LMS live sessions (Blocks\LiveMarkup; LS-PLAN 4): every `[data-rl-live]` root with data-open, data-start
 * and data-end (epoch ms) switches its state in place, never reloading the page: the Join button is enabled when the
 * join window opens, "Live now" at the start, "Ended" at the end. The clock is the server's (data-now gives the skew).
 * The countdown ticks once per second only while a root is on screen and the tab is visible; otherwise one timer
 * waits for the next state change. State changes, and only they, are announced in the root's polite live region. The
 * viewer's local time is added next to the meeting's when their zones differ (Intl).
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}
	root.roosterLmsLive = api;
	if ( root.document ) {
		if ( root.document.readyState === 'loading' ) {
			root.document.addEventListener( 'DOMContentLoaded', () =>
				api.init( root.document )
			);
		} else {
			api.init( root.document );
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const MAX_SKEW = 432e5; // 12 h: beyond, the page is stale, not the clock wrong.
	const MAX_WAIT = 2147e6; // setTimeout's limit, about 24.8 days.

	/**
	 * Where an occurrence stands at t (Schedule::state()).
	 *
	 * @param {number} t     Now (ms).
	 * @param {Object} times {open, start, end} (ms).
	 * @return {string} upcoming|open|running|ended.
	 */
	function stateAt( t, times ) {
		if ( t >= times.end ) {
			return 'ended';
		}
		if ( t >= times.start ) {
			return 'running';
		}
		return t >= times.open ? 'open' : 'upcoming';
	}

	/**
	 * The next instant the state changes after t, or null.
	 *
	 * @param {number} t     Now (ms).
	 * @param {Object} times {open, start, end}.
	 * @return {?number} Instant (ms).
	 */
	function nextChange( t, times ) {
		const next = [ times.open, times.start, times.end ].filter(
			( x ) => x > t
		);
		return next.length ? Math.min.apply( null, next ) : null;
	}

	/**
	 * A count with its unit in the page's language ("2 days"), plain without Intl unit support.
	 *
	 * @param {number} n    Count.
	 * @param {string} name day|hour.
	 * @param {string} lang Language.
	 * @return {string} Text.
	 */
	function unit( n, name, lang ) {
		try {
			return new Intl.NumberFormat( lang, {
				style: 'unit',
				unit: name,
				unitDisplay: 'long',
			} ).format( n );
		} catch ( e ) {
			return n + ' ' + name + ( n === 1 ? '' : 's' );
		}
	}

	/**
	 * Time left in whole seconds (rounded up, so 12:00 shows until 11:59 is due), then floored like LiveMarkup::left():
	 * whole days, whole hours, else mm:ss.
	 *
	 * @param {number} ms   Milliseconds.
	 * @param {string} lang Language.
	 * @return {string} Text.
	 */
	function left( ms, lang ) {
		const s = Math.max( 0, Math.ceil( ms / 1000 ) );
		if ( s >= 86400 ) {
			return unit( Math.floor( s / 86400 ), 'day', lang );
		}
		if ( s >= 3600 ) {
			return unit( Math.floor( s / 3600 ), 'hour', lang );
		}
		const pad = ( x ) => ( x < 10 ? '0' : '' ) + x;
		return pad( Math.floor( s / 60 ) ) + ':' + pad( s % 60 );
	}

	/**
	 * The meeting's time in the viewer's zone ("17:00", "Mon 17:00" on another day), or '' when the two zones show
	 * the same wall time.
	 *
	 * @param {number} start  Instant (ms).
	 * @param {string} zone   The meeting's zone.
	 * @param {string} viewer The viewer's zone.
	 * @param {string} lang   Language.
	 * @return {string} Text.
	 */
	function localTime( start, zone, viewer, lang ) {
		if ( ! zone || ! viewer || zone === viewer ) {
			return '';
		}
		try {
			const at = new Date( start );
			const day = ( tz ) =>
				new Intl.DateTimeFormat( 'en', {
					timeZone: tz,
					year: 'numeric',
					month: '2-digit',
					day: '2-digit',
					hour: '2-digit',
					minute: '2-digit',
					hourCycle: 'h23',
				} ).format( at );
			const theirs = day( zone );
			const mine = day( viewer );
			if ( theirs === mine ) {
				return '';
			}
			const options = {
				timeZone: viewer,
				hour: '2-digit',
				minute: '2-digit',
			};
			if ( theirs.slice( 0, 10 ) !== mine.slice( 0, 10 ) ) {
				options.weekday = 'short';
			}
			return new Intl.DateTimeFormat( lang, options ).format( at );
		} catch ( e ) {
			return '';
		}
	}

	/**
	 * A state's text from the localised strings.
	 *
	 * @param {string} state State.
	 * @param {number} ms    Time to the start.
	 * @param {string} lang  Language.
	 * @return {string} Text.
	 */
	function text( state, ms, lang ) {
		const strings = root.roosterLmsLiveL10n || {};
		const t = strings[ state ] || '';
		return state === 'upcoming' ? t.replace( '%s', left( ms, lang ) ) : t;
	}

	/**
	 * Enables or disables a Join link in place.
	 *
	 * @param {Element} a  Link.
	 * @param {boolean} on Enabled.
	 */
	function toggleJoin( a, on ) {
		if ( on ) {
			a.setAttribute( 'href', a.getAttribute( 'data-href' ) || '' );
			[ 'aria-disabled', 'role', 'tabindex' ].forEach( ( n ) =>
				a.removeAttribute( n )
			);
		} else {
			a.removeAttribute( 'href' );
			a.setAttribute( 'aria-disabled', 'true' );
			a.setAttribute( 'role', 'link' );
			a.setAttribute( 'tabindex', '0' );
		}
		a.classList.toggle( 'is-disabled', ! on );
		// The line that says when the room opens (beside a disabled Join) goes once it is open.
		const opens = a.nextElementSibling;
		if ( opens && opens.hasAttribute( 'data-rl-live-opens' ) ) {
			opens.hidden = on;
		}
	}

	/**
	 * Brings a root up to date: the state (and its announcement when it changed) and, while visible, the countdown.
	 *
	 * @param {Object}  item     {el, times, state, visible}.
	 * @param {number}  now      Now (ms, server clock).
	 * @param {string}  lang     Language.
	 * @param {boolean} announce Announce a change.
	 */
	function apply( item, now, lang, announce ) {
		const el = item.el;
		const state = stateAt( now, item.times );
		const status = el.querySelector( '[data-rl-live-status]' );
		const line = text( state, item.times.start - now, lang );
		if ( state !== item.state ) {
			item.state = state;
			el.setAttribute( 'data-state', state );
			// Beside it, the vocabulary's status word or view where it names one.
			for ( const [ name, words ] of [
				[ 'data-status', [ 'upcoming', 'ended', 'cancelled' ] ],
				[ 'data-view', [ 'open', 'running', 'unscheduled' ] ],
			] ) {
				if ( words.includes( state ) ) {
					el.setAttribute( name, state );
				} else {
					el.removeAttribute( name );
				}
			}
			el.querySelectorAll( '[data-rl-live-join]' ).forEach( ( a ) =>
				toggleJoin( a, state === 'open' || state === 'running' )
			);
			const eyebrow = el.querySelector( '[data-rl-live-eyebrow]' );
			if ( eyebrow && state === 'running' ) {
				eyebrow.textContent = eyebrow.getAttribute( 'data-live' );
			}
			const say = el.querySelector( '[data-rl-live-say]' );
			if ( announce && say ) {
				say.textContent = line;
			}
		}
		// The countdown only on screen; quiet lines (the outline's flags) show the states after "upcoming" only.
		const counting =
			item.visible && ! status?.hasAttribute( 'data-rl-live-quiet' );
		if ( status && ( state !== 'upcoming' || counting ) ) {
			status.textContent = line;
		}
	}

	/**
	 * Sets up every live root of a scope.
	 *
	 * @param {Document|Element} scope Document or element.
	 * @return {Array} The items (tests).
	 */
	function init( scope ) {
		const doc = scope.ownerDocument || scope;
		const lang =
			( doc.documentElement && doc.documentElement.lang ) || undefined;
		let viewer = '';
		try {
			viewer = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
		} catch ( e ) {}
		let skew = 0;
		const items = [];
		scope
			.querySelectorAll( '[data-rl-live][data-start]' )
			.forEach( ( el ) => {
				const num = ( n ) => Number( el.getAttribute( 'data-' + n ) );
				const times = {
					open: num( 'open' ),
					start: num( 'start' ),
					end: num( 'end' ),
				};
				if ( ! times.start || ! times.end ) {
					return;
				}
				if ( ! items.length && num( 'now' ) ) {
					const s = num( 'now' ) - Date.now();
					skew = Math.abs( s ) < MAX_SKEW ? s : 0;
				}
				const local = el.querySelector( '[data-rl-live-local]' );
				const hint = localTime(
					times.start,
					el.getAttribute( 'data-tz' ),
					viewer,
					lang
				);
				const strings = root.roosterLmsLiveL10n || {};
				if ( local && hint && strings.local ) {
					local.textContent = strings.local.replace( '%s', hint );
				}
				items.push( {
					el,
					times,
					state: el.getAttribute( 'data-state' ),
					visible: true,
				} );
			} );
		if ( ! items.length ) {
			return items;
		}
		let timer = null;
		const tick = () => {
			const now = Date.now() + skew;
			items.forEach( ( item ) => apply( item, now, lang, true ) );
			schedule();
		};
		const schedule = () => {
			clearTimeout( timer );
			const now = Date.now() + skew;
			let wait = null;
			if (
				! doc.hidden &&
				items.some( ( i ) => i.visible && i.state !== 'ended' )
			) {
				wait = 1000 - ( now % 1000 );
			} else {
				items.forEach( ( i ) => {
					const at = nextChange( now, i.times );
					if ( at !== null && ( wait === null || at - now < wait ) ) {
						wait = at - now;
					}
				} );
			}
			if ( wait !== null ) {
				timer = setTimeout( tick, Math.min( wait + 5, MAX_WAIT ) );
			}
		};
		if ( typeof root.IntersectionObserver === 'function' ) {
			const seen = new root.IntersectionObserver( ( entries ) => {
				entries.forEach( ( entry ) => {
					items.forEach( ( i ) => {
						if ( i.el === entry.target ) {
							i.visible = entry.isIntersecting;
						}
					} );
				} );
				schedule();
			} );
			items.forEach( ( i ) => seen.observe( i.el ) );
		}
		doc.addEventListener( 'visibilitychange', tick );
		const now = Date.now() + skew;
		items.forEach( ( item ) => apply( item, now, lang, false ) );
		schedule();
		return items;
	}

	return { init, stateAt, nextChange, left, localTime };
} );
