/**
 * The lesson players (Learn\MediaPlayer): resume at the last position, count the seconds really played while the tab
 * is visible, send the heartbeat (R224 POST /items/{item}/media-progress) every `beat` seconds while the media plays
 * (a PDF: while it is shown), flush on pause, end and when the tab is hidden, and show the progress the server
 * accepted. A completion answered by the server turns the "Mark as complete" guard into "Completed".
 */
import { call, readConfig, say } from '../shared/learn-api';
import {
	PageTracker,
	PlayTracker,
	beatBody,
	beatDue,
	clampPage,
	parseVimeo,
	parseYouTube,
	statusText,
	trustedOrigin,
} from './lib';

/**
 * One player.
 *
 * @param {Element} root The block's root.
 */
function player( root ) {
	const el = root.querySelector( '[data-rl-media-el]' );
	if ( ! el ) {
		return;
	}
	const cfg = readConfig( root, 'data-rl-media' );
	const statusEl = root.querySelector( '[data-rl-media-status]' );
	const bar = root.querySelector( '[data-rl-media-bar]' );
	const live = root.querySelector( '[data-rl-media-say]' );
	const plays = new PlayTracker();
	const pages = new PageTracker();
	const isPdf = cfg.kind === 'pdf';
	const state = {
		playing: false,
		position: cfg.position || 0,
		lastBeat: 0,
		sending: false,
		started: false,
		percent: cfg.percent || 0,
		pagesSeen: cfg.pagesSeen || 0,
		done: !! cfg.done,
		failedOnce: false,
	};

	const visible = () => document.visibilityState !== 'hidden';

	function render() {
		if ( statusEl && cfg.lengthKnown ) {
			statusEl.textContent = statusText( cfg, state );
		}
		if ( bar ) {
			bar.setAttribute( 'aria-valuenow', String( state.percent ) );
			const fill = bar.querySelector( '.rooster-lms-progress__fill' );
			if ( fill ) {
				fill.style.width = state.percent + '%';
			}
			bar.hidden = state.done;
		}
		root.setAttribute( 'data-state', state.done ? 'done' : 'ready' );
		// The view beside it (the vocabulary's data-view): ready is a view, done what the script did.
		if ( state.done ) {
			root.removeAttribute( 'data-view' );
		} else {
			root.setAttribute( 'data-view', 'ready' );
		}
	}

	function completed() {
		state.done = true;
		render();
		say( live, ( cfg.i18n && cfg.i18n.completed ) || '' );
		document
			.querySelectorAll( '[data-rl-media-guard="' + cfg.item + '"]' )
			.forEach( ( guard ) => {
				const button = guard.querySelector( 'button' );
				if ( button ) {
					button.textContent = ( cfg.i18n && cfg.i18n.done ) || '';
				}
				const why = guard.querySelector(
					'.rooster-lms-mark-complete__why'
				);
				if ( why ) {
					why.textContent = ( cfg.i18n && cfg.i18n.completed ) || '';
				}
				guard.setAttribute( 'data-state', 'done' );
				guard.removeAttribute( 'data-view' );
			} );
		// The lesson bar's Next, held because the next lesson waited for this one: it leads there now.
		document
			.querySelectorAll( '[data-rl-media-next="' + cfg.item + '"]' )
			.forEach( ( next ) => {
				const why = next.getAttribute( 'aria-describedby' );
				next.setAttribute(
					'href',
					next.getAttribute( 'data-href' ) || ''
				);
				[
					'role',
					'aria-disabled',
					'tabindex',
					'aria-describedby',
				].forEach( ( name ) => next.removeAttribute( name ) );
				const reason = why && document.getElementById( why );
				if ( reason ) {
					reason.hidden = true;
				}
			} );
	}

	/**
	 * Sends a beat now (or nothing when there is nothing to say and the clock already started).
	 *
	 * @param {boolean} force Send even without new seconds or pages.
	 */
	async function beat( force ) {
		if ( ! cfg.track || state.sending ) {
			return;
		}
		const played = isPdf ? 0 : plays.take();
		const viewed = isPdf ? pages.take() : [];
		if ( ! force && state.started && played === 0 && viewed.length === 0 ) {
			return;
		}
		state.sending = true;
		state.lastBeat = Date.now();
		try {
			const res = await call(
				cfg,
				'items/' + cfg.item + '/media-progress',
				{
					method: 'POST',
					json: beatBody( {
						played,
						position: state.position,
						page: isPdf ? pages.current : 0,
						viewed,
					} ),
				}
			);
			state.started = true;
			state.percent = Math.max( state.percent, res.max_percent || 0 );
			state.pagesSeen = Math.max( state.pagesSeen, res.pages_seen || 0 );
			if ( res.heartbeat_sec ) {
				cfg.beat = res.heartbeat_sec;
			}
			render();
			if ( res.completed && ! state.done ) {
				completed();
			}
		} catch ( e ) {
			plays.giveBack( played );
			pages.giveBack( viewed );
			if ( ! state.failedOnce ) {
				state.failedOnce = true;
				say( live, ( cfg.i18n && cfg.i18n.failed ) || '' );
			}
		}
		state.sending = false;
	}

	/**
	 * The last beat of a page that goes away: a keep-alive POST (it outlives the page, as a beacon does) with the REST
	 * nonce in its header. W2 gaps 4: never the nonce in an address, which a beacon would need.
	 */
	function farewell() {
		if ( ! cfg.track || ! window.fetch ) {
			return;
		}
		const played = isPdf ? 0 : plays.take();
		const viewed = isPdf ? pages.take() : [];
		if ( played === 0 && viewed.length === 0 ) {
			return;
		}
		const body = beatBody( {
			played,
			position: state.position,
			page: isPdf ? pages.current : 0,
			viewed,
		} );
		const data = new window.FormData();
		Object.keys( body ).forEach( ( key ) => {
			if ( Array.isArray( body[ key ] ) ) {
				body[ key ].forEach( ( v ) => data.append( key + '[]', v ) );
			} else {
				data.append( key, body[ key ] );
			}
		} );
		data.append( 'lang', cfg.lang || '' );
		window
			.fetch( cfg.rest + 'items/' + cfg.item + '/media-progress', {
				method: 'POST',
				body: data,
				keepalive: true,
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce || '' },
			} )
			.catch( () => {} );
	}

	function onPlay( position ) {
		state.playing = true;
		plays.reset( position );
		if ( ! state.started ) {
			// The first beat starts the server's clock (it accepts nothing yet).
			beat( true );
		}
	}

	function onPause() {
		state.playing = false;
		plays.reset( null );
		beat( false );
	}

	function onEnded() {
		onPause();
		if ( cfg.nextUrl ) {
			window.setTimeout( () => {
				if ( state.done ) {
					window.location.assign( cfg.nextUrl );
				}
			}, 1500 );
		}
	}

	// The players.
	if ( el.tagName === 'VIDEO' || el.tagName === 'AUDIO' ) {
		el.addEventListener( 'loadedmetadata', () => {
			if (
				cfg.position > 0 &&
				( ! el.duration || cfg.position < el.duration - 5 )
			) {
				el.currentTime = cfg.position;
			}
		} );
		el.addEventListener( 'play', () => onPlay( el.currentTime ) );
		el.addEventListener( 'pause', onPause );
		el.addEventListener( 'ended', onEnded );
		el.addEventListener( 'seeking', () => plays.reset( null ) );
		el.addEventListener( 'seeked', () => plays.reset( el.currentTime ) );
		el.addEventListener( 'timeupdate', () => {
			state.position = el.currentTime;
			plays.tick(
				el.currentTime,
				state.playing && visible(),
				el.playbackRate
			);
		} );
	} else if ( el.getAttribute( 'data-rl-media-el' ) === 'youtube' ) {
		const target = el;
		const hello = () => {
			if ( target.contentWindow ) {
				target.contentWindow.postMessage(
					JSON.stringify( {
						event: 'listening',
						id: 'rl-' + cfg.item,
						channel: 'widget',
					} ),
					'*'
				);
			}
		};
		target.addEventListener( 'load', hello );
		window.setTimeout( hello, 1500 );
		window.addEventListener( 'message', ( event ) => {
			if (
				event.source !== target.contentWindow ||
				! trustedOrigin( event.origin, 'youtube' )
			) {
				return;
			}
			const r = parseYouTube( event.data );
			if ( ! r ) {
				return;
			}
			if ( r.state === 1 && ! state.playing ) {
				onPlay( r.time !== null ? r.time : state.position );
			} else if ( r.state === 2 && state.playing ) {
				onPause();
			} else if ( r.state === 0 && state.playing ) {
				onEnded();
			}
			if ( r.time !== null ) {
				state.position = r.time;
				plays.tick( r.time, state.playing && visible() );
			}
		} );
	} else if ( el.getAttribute( 'data-rl-media-el' ) === 'vimeo' ) {
		const target = el;
		const send = ( method, value ) => {
			if ( target.contentWindow ) {
				target.contentWindow.postMessage(
					JSON.stringify( { method, value } ),
					'https://player.vimeo.com'
				);
			}
		};
		window.addEventListener( 'message', ( event ) => {
			if (
				event.source !== target.contentWindow ||
				! trustedOrigin( event.origin, 'vimeo' )
			) {
				return;
			}
			const r = parseVimeo( event.data );
			if ( ! r ) {
				return;
			}
			if ( r.event === 'ready' ) {
				[ 'play', 'pause', 'ended', 'timeupdate', 'seeked' ].forEach(
					( name ) => send( 'addEventListener', name )
				);
				return;
			}
			if ( r.event === 'play' ) {
				onPlay( r.time !== null ? r.time : state.position );
			} else if ( r.event === 'pause' ) {
				onPause();
			} else if ( r.event === 'ended' ) {
				onEnded();
			} else if ( r.event === 'seeked' ) {
				plays.reset( r.time );
			} else if ( r.event === 'timeupdate' && r.time !== null ) {
				state.position = r.time;
				plays.tick( r.time, state.playing && visible() );
			}
		} );
	} else if ( isPdf ) {
		const input = root.querySelector( '[data-rl-pdf="page"]' );
		const max = cfg.pages || 0;
		const go = ( page ) => {
			const n = clampPage( page, max );
			if ( input ) {
				input.value = String( n );
			}
			el.src = el.getAttribute( 'data-src' ) + '#page=' + n;
			pages.open( n );
		};
		root.querySelectorAll( '[data-rl-pdf]' ).forEach( ( control ) => {
			const what = control.getAttribute( 'data-rl-pdf' );
			if ( what === 'prev' || what === 'next' ) {
				control.addEventListener( 'click', () =>
					go( pages.current + ( what === 'next' ? 1 : -1 ) )
				);
			}
		} );
		if ( input ) {
			input.addEventListener( 'change', () => go( input.value ) );
		}
		pages.open( 1 );
		state.playing = true; // A shown PDF is "being read".
		beat( true );
	}

	// The periodic beat.
	window.setInterval( () => {
		if (
			beatDue( {
				active: state.playing,
				visible: visible(),
				now: Date.now(),
				lastBeat: state.lastBeat,
				beatSec: cfg.beat,
			} )
		) {
			beat( ! state.started );
		}
	}, 1000 );
	document.addEventListener( 'visibilitychange', () => {
		if ( ! visible() ) {
			plays.reset( null );
			beat( false );
		} else if ( state.playing && ! isPdf ) {
			plays.reset( state.position );
		}
	} );
	window.addEventListener( 'pagehide', farewell );
	render();
}

function init() {
	document.querySelectorAll( '[data-rl-media]' ).forEach( player );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
