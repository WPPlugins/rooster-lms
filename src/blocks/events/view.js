/**
 * Front-end script module of the upcoming events showcase (LS2-D19) and of the calendar menus:
 *
 * - every <time data-rl-ev-time> printed by the server in the SESSION's zone (said explicitly) is rewritten in the
 *   visitor's own zone (the browser's), with "Your time · 18:00 in Athens" beside it when the zones differ;
 * - "Copy link" of a calendar subscription (the read-only field stays as the fallback);
 * - the month calendar's arrow keys, Home and End between days (a roving tabindex; Tab still reaches every link).
 *
 * Without this script the page stays complete: times in the session's zone, links and forms that work.
 */
import { localTime, moveIndex, viewerZone } from './helpers';

const root = document.documentElement;
const lang = root.getAttribute( 'lang' ) || '';

function labels( el ) {
	const host = el.closest( '[data-rl-ev-yours]' );
	return {
		yours: host ? host.getAttribute( 'data-rl-ev-yours' ) : 'Your time',
		at: host ? host.getAttribute( 'data-rl-ev-at' ) : '%1$s in %2$s',
	};
}

function rewriteTimes() {
	const zone = viewerZone();
	if ( ! zone ) {
		return;
	}
	document.querySelectorAll( 'time[data-rl-ev-time]' ).forEach( ( el ) => {
		if ( el.hasAttribute( 'data-rl-ev-done' ) ) {
			return;
		}
		el.setAttribute( 'data-rl-ev-done', '' );
		const short = el.hasAttribute( 'data-rl-ev-short' );
		const out = localTime(
			el.getAttribute( 'datetime' ),
			el.getAttribute( 'data-tz' ) || 'UTC',
			zone,
			labels( el ),
			lang,
			short
		);
		if ( ! out ) {
			return;
		}
		el.setAttribute( 'title', el.textContent );
		el.textContent = out.text;
		const card = el.closest( '.rooster-lms-events__card' );
		const note =
			card && el.closest( '.rooster-lms-events__when' )
				? card.querySelector( '[data-rl-ev-zone]' )
				: null;
		if ( note ) {
			note.textContent = out.note;
			note.hidden = false;
		}
	} );
}

function copyLinks() {
	document.querySelectorAll( '[data-rl-copy]' ).forEach( ( button ) => {
		const field = document.getElementById(
			button.getAttribute( 'data-rl-copy' )
		);
		if ( ! field || ! window.navigator.clipboard ) {
			return;
		}
		button.hidden = false;
		button.addEventListener( 'click', () => {
			window.navigator.clipboard.writeText( field.value ).then( () => {
				button.textContent =
					button.getAttribute( 'data-rl-copied' ) ||
					button.textContent;
			} );
		} );
	} );
}

function calendarKeys() {
	document
		.querySelectorAll( '[data-rl-ev-calendar] table' )
		.forEach( ( table ) => {
			const cells = Array.from(
				table.querySelectorAll( 'td[data-date]' )
			);
			if ( ! cells.length ) {
				return;
			}
			const start =
				cells.find( ( c ) => c.classList.contains( 'is-today' ) ) ||
				cells.find( ( c ) => c.classList.contains( 'has-events' ) ) ||
				cells[ 0 ];
			cells.forEach( ( c ) => {
				c.tabIndex = c === start ? 0 : -1;
			} );
			table.addEventListener( 'keydown', ( event ) => {
				const cell = event.target.closest( 'td[data-date]' );
				if ( ! cell || event.target !== cell ) {
					return;
				}
				const next = moveIndex(
					cells.indexOf( cell ),
					event.key,
					cells.length,
					7
				);
				if ( next < 0 ) {
					return;
				}
				event.preventDefault();
				cell.tabIndex = -1;
				cells[ next ].tabIndex = 0;
				cells[ next ].focus();
			} );
		} );
}

/**
 * The calendar layout's live calendar (Track H; design/CALENDAR-CONTRACT.md §6.5): only when a block printed a
 * calendar container does the page load the calendar module (`@rooster-lms/calendar`, registered by PHP; a dynamic
 * dependency in this module's asset file, so WordPress puts it in the import map). The server month table stays
 * as the fallback until the module mounts over it; without the module the page is complete as it is.
 */
function liveCalendars() {
	if ( ! document.querySelector( '[data-rl-events] [data-rl-calendar]' ) ) {
		return;
	}
	import( '@rooster-lms/calendar' )
		.then( ( calendar ) => calendar.mountAll() )
		.catch( () => {} );
}

function boot() {
	rewriteTimes();
	copyLinks();
	calendarKeys();
	liveCalendars();
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', boot );
} else {
	boot();
}
