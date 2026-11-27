/**
 * Front-end script module of the upcoming events showcase (LS2-D19) and of the calendar menus:
 *
 * - every <time data-rl-ev-time> printed by the server in the SESSION's zone (said explicitly) is rewritten in the
 *   visitor's own zone (the browser's), with "Your time · 18:00 in Athens" beside it when the zones differ;
 * - "Copy link" of a calendar subscription (the read-only field stays as the fallback);
 * - the month calendar's arrow keys, Home and End between days (a roving tabindex; Tab still reaches every link);
 * - what happened, said to a look's own script (announcements()).
 *
 * Without this script the page stays complete: times in the session's zone, links and forms that work.
 */
import {
	cellTime,
	city,
	countWords,
	localTime,
	matches,
	moveIndex,
	viewerZone,
} from './helpers';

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
		// Prospectus's timetable: the day, or the time from start to end, in the visitor's zone; the session's own
		// day or time with its city in the title.
		const kind = el.getAttribute( 'data-rl-ev-format' );
		if ( kind ) {
			const host = el.closest( '[data-rl-ev-range]' );
			const tz = el.getAttribute( 'data-tz' ) || 'UTC';
			const cell = cellTime(
				el.getAttribute( 'datetime' ),
				el.getAttribute( 'data-end' ),
				tz,
				zone,
				kind,
				lang,
				host ? host.getAttribute( 'data-rl-ev-range' ) : ''
			);
			if ( cell ) {
				el.setAttribute(
					'title',
					labels( el )
						.at.replace( '%1$s', cell.there )
						.replace( '%2$s', city( tz ) )
				);
				el.textContent = cell.text;
			}
			return;
		}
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

/**
 * The filter bar (2 Nov 2026, the owner: "our own filter technique … extremely fast", and an option to apply each
 * choice at once). Where every event is on the page (data-rl-ev-local), Show, or with data-rl-ev-instant each choice,
 * filters the cards in the browser with no request: a card hides by its data, the address follows (a link to share),
 * Clear shows while a filter holds a value, and the count is said politely. Elsewhere data-rl-ev-instant submits the
 * form on each choice. Without this script the form is a GET form, as before.
 */
function filterBars() {
	document
		.querySelectorAll( 'form[data-rl-ev-filters]' )
		.forEach( ( form ) => {
			const instant = form.hasAttribute( 'data-rl-ev-instant' );
			if ( ! form.hasAttribute( 'data-rl-ev-local' ) ) {
				if ( instant ) {
					form.addEventListener( 'change', () =>
						form.requestSubmit
							? form.requestSubmit()
							: form.submit()
					);
				}
				return;
			}
			const host = form.closest( '[data-rl-events]' ) || document;
			const selects = Array.from(
				form.querySelectorAll( 'select[data-rl-ev-f]' )
			);
			const clear = form.querySelector( '[data-rl-ev-clear]' );
			const none = host.querySelector( '[data-rl-ev-none]' );
			const say = host.querySelector( '[data-rl-ev-count]' );
			const list = ( li, name ) =>
				( li.getAttribute( name ) || '' )
					.split( ' ' )
					.filter( Boolean );
			const cards = Array.from(
				host.querySelectorAll( '.rooster-lms-events__item' )
			).map( ( li ) => [
				li,
				{
					category: list( li, 'data-f-category' ),
					trainer: list( li, 'data-f-trainer' ),
					city: [ li.getAttribute( 'data-f-city' ) || '' ],
					month: [ li.getAttribute( 'data-f-month' ) || '' ],
					delivery: [ li.getAttribute( 'data-delivery' ) || '' ],
				},
			] );
			const apply = () => {
				const chosen = {};
				selects.forEach( ( select ) => {
					chosen[ select.getAttribute( 'data-rl-ev-f' ) ] =
						select.value;
				} );
				let shown = 0;
				cards.forEach( ( [ li, card ] ) => {
					const on = matches( chosen, card );
					li.hidden = ! on;
					shown += on ? 1 : 0;
				} );
				if ( none ) {
					none.hidden = shown > 0;
				}
				if ( say ) {
					say.textContent = countWords(
						shown,
						say.getAttribute( 'data-rl-ev-one' ),
						say.getAttribute( 'data-rl-ev-many' )
					);
				}
				if ( clear ) {
					clear.hidden = ! selects.some(
						( select ) => '' !== select.value
					);
				}
				const url = new URL( window.location.href );
				selects.forEach( ( select ) => {
					if ( select.value ) {
						url.searchParams.set( select.name, select.value );
					} else {
						url.searchParams.delete( select.name );
					}
				} );
				url.searchParams.delete( 'rl_ev_page' );
				window.history.replaceState(
					window.history.state,
					'',
					url.toString()
				);
			};
			form.addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				apply();
			} );
			if ( instant ) {
				form.addEventListener( 'change', apply );
			}
			if ( clear ) {
				clear.addEventListener( 'click', ( event ) => {
					event.preventDefault();
					selects.forEach( ( select ) => {
						select.value = '';
					} );
					apply();
					// Clear hides itself: the focus goes to the first filter, not to the page.
					if ( selects[ 0 ] ) {
						selects[ 0 ].focus();
					}
				} );
			}
		} );
}

/**
 * The block fixes' second round (27 Nov 2026): what happened, said to a look's own script as bubbling events on the
 * block's root ([data-rl-events]), with the event's occurrence and nothing personal:
 *
 * - rooster-lms:event:opened {occurrence}: a fold of the accordion (cardStyle accordion) opened; the fold open at
 *   render says nothing;
 * - rooster-lms:event:action-started {occurrence, action}: the visitor followed an event's action (a link or a form in
 *   its action's place, never the calendar's menu), before the page leaves; action is the item's data-cta (enrol,
 *   buy, apply, rsvp, join, lesson, notify).
 */
const announced = new WeakSet();

function announcements() {
	document.querySelectorAll( '[data-rl-events]' ).forEach( ( block ) => {
		if ( announced.has( block ) ) {
			return;
		}
		announced.add( block );
		const say = ( name, item, more ) =>
			block.dispatchEvent(
				new window.CustomEvent( name, {
					bubbles: true,
					detail: Object.assign(
						{
							occurrence:
								Number(
									item.getAttribute( 'data-occurrence' )
								) || 0,
						},
						more
					),
				} )
			);
		// A fold's toggle does not bubble: heard on its way down. Each fold's last state, so the toggle a browser fires
		// for a fold printed open says nothing.
		const open = new WeakMap();
		block
			.querySelectorAll( 'details.rooster-lms-events__fold' )
			.forEach( ( fold ) => open.set( fold, fold.open ) );
		block.addEventListener(
			'toggle',
			( event ) => {
				const fold = event.target;
				if (
					! fold.matches ||
					! fold.matches( 'details.rooster-lms-events__fold' )
				) {
					return;
				}
				const was = open.get( fold );
				open.set( fold, fold.open );
				const item = fold.closest( '[data-occurrence]' );
				if ( fold.open && ! was && item ) {
					say( 'rooster-lms:event:opened', item, {} );
				}
			},
			true
		);
		const PLACES =
			'.rooster-lms-events__actions, .rooster-lms-events__action, .rooster-lms-events__act';
		const started = ( target ) => {
			if (
				! target.closest( PLACES ) ||
				target.closest( '.rooster-lms-calmenu' )
			) {
				return;
			}
			const item = target.closest( '[data-occurrence]' );
			if ( item ) {
				say( 'rooster-lms:event:action-started', item, {
					action: item.getAttribute( 'data-cta' ) || '',
				} );
			}
		};
		block.addEventListener( 'click', ( event ) => {
			const link =
				event.target && event.target.closest
					? event.target.closest( 'a[href]' )
					: null;
			if ( link ) {
				started( link );
			}
		} );
		block.addEventListener( 'submit', ( event ) => {
			if ( event.target && event.target.closest ) {
				started( event.target );
			}
		} );
	} );
}

function boot() {
	rewriteTimes();
	filterBars();
	copyLinks();
	calendarKeys();
	liveCalendars();
	announcements();
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', boot );
} else {
	boot();
}
