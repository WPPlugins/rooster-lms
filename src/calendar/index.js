/**
 * The calendar script module `@rooster-lms/calendar` (Track H; design/CALENDAR-CONTRACT.md §6): FullCalendar 7
 * (MIT standard packages only: daygrid, timegrid, list, the classic theme, and the interaction plugin as a lazy chunk
 * for click-to-create in wp-admin) behind our own mount( el, config, data ), so a swap of the library stays inside
 * this folder. Everything the viewer reads comes from the module data (PHP Live\Calendar\CalendarAssets: strings
 * through __(), locale, first day, hour cycle, zone) and from the route; nothing from the library's locale files;
 * event content is built from DOM nodes with textContent.
 *
 * Registered like UI\Assets::ROUTER and enqueued only where a calendar renders (the admin Calendar tab, My account);
 * the events block's view module imports it dynamically when its calendar layout is on the page. On load it mounts
 * every `[data-rl-calendar]` container not mounted yet (idempotent: a second mountAll() does nothing).
 *
 * What mount() adds around the library (H2): the "Show in my time zone" switch (K3) and the "Colour by" select (K4)
 * with a legend, the native <dialog> of a date (showcase and My account) or the link to its screen (wp-admin; Enter
 * follows it, the day number opens Day), click-to-create on an empty slot (K5), the state in the URL (admin), the
 * remembered view and zone (localStorage), the phone layout (list view, no time grids below NARROW), an aria-label
 * per date, the polite live region, the notices (failed, truncated, horizon) and the idle prefetch of the
 * neighbouring ranges.
 */
import { Calendar } from 'fullcalendar';
import dayGridPlugin from 'fullcalendar/daygrid';
import timeGridPlugin from 'fullcalendar/timegrid';
import listPlugin from 'fullcalendar/list';
import classicTheme from 'fullcalendar/themes/classic';
import 'fullcalendar/skeleton.css';
import 'fullcalendar/themes/classic/theme.css';
import 'fullcalendar/themes/classic/palette.css';

import {
	API,
	ATTR,
	FALLBACK_ATTR,
	LIVE_ATTR,
	MOUNT_ATTR,
	MOUNTED_ATTR,
	NARROW_CLASS,
	READY_CLASS,
	SETTLING_CLASS,
	fcView,
	instanceConfig,
	readModuleData,
	template,
	viewKey,
} from './contract';
import {
	initialView,
	isNarrow,
	neighbourRanges,
	rememberView,
	rememberZone,
	rememberedView,
	rememberedZone,
	TOOLBAR_START,
	toOptions,
	toolbarViews,
	urlState,
	viewerZone,
	withUrlState,
	zoneOption,
	zonedMidnight,
} from './config';
import { createSource } from './source';
import { eventColours } from './colours';
import { openDetails } from './details';
import {
	controlsBar,
	legendEntries,
	legendOf,
	prefillAddLink,
	renderLegend,
	showNotice,
	syncForm,
	zoneNote,
} from './ui';

/** The contract's version. */
export const VERSION = API;

/**
 * The page background behind the calendar (the card's token), for the edge contrast; white when unknown.
 *
 * @param {HTMLElement} el Container.
 * @return {string} Hex colour.
 */
function background( el ) {
	try {
		const value = window
			.getComputedStyle( el )
			.getPropertyValue( '--rl-card' )
			.trim();
		return /^#[0-9a-f]{3,6}$/i.test( value ) ? value : '#ffffff';
	} catch ( e ) {
		return '#ffffff';
	}
}

/**
 * The event's content: time and title as text nodes (never HTML), and the "Cancelled" mark.
 *
 * @param {Object} arg     FullCalendar's EventDisplayInfo.
 * @param {Object} strings Module data strings.
 * @return {{domNodes: Node[]}} Content.
 */
export function eventContent( arg, strings ) {
	const props = arg.event.extendedProps || {};
	const nodes = [];
	const part = ( className, text ) => {
		if ( nodes.length ) {
			nodes.push( document.createTextNode( ' ' ) ); // The parts read as words (and as the accessible name).
		}
		const span = document.createElement( 'span' );
		span.className = className;
		span.textContent = text;
		nodes.push( span );
	};
	if ( arg.timeText ) {
		part( 'rooster-lms-calendar__time', arg.timeText );
	}
	part( 'rooster-lms-calendar__title', arg.event.title );
	if ( props.cancelled && strings.cancelled ) {
		part( 'rooster-lms-calendar__cancelled', strings.cancelled );
	}
	return { domNodes: nodes };
}

/**
 * The accessible name of a date: what it shows first (time, title, "Cancelled": WCAG 2.5.3, the visible label is
 * part of the name), then the provider and the venue's city.
 *
 * @param {Object} arg     FullCalendar's mount info ({ event, el, timeText }).
 * @param {Object} strings Strings.
 * @return {string} Label.
 */
export function eventLabel( arg, strings ) {
	const props = arg.event.extendedProps || {};
	const shown = [
		arg.timeText,
		arg.event.title,
		props.cancelled ? strings.cancelled : '',
	]
		.filter( Boolean )
		.join( ' ' );
	const parts = [ shown ];
	const provider = strings[ 'provider_' + props.provider ];
	if ( provider ) {
		parts.push( provider );
	}
	if ( props.venue && props.venue.city ) {
		parts.push( props.venue.city );
	}
	return parts.join( ', ' );
}

/**
 * Keeps the visible text of a labelled element inside its accessible name (WCAG 2.5.3): the week's column headers
 * show "Mon 11/2" and are named "November 2, 2026" by the library; they become "Mon 11/2, November 2, 2026".
 *
 * @param {HTMLElement} root The element FullCalendar mounted (a day header).
 */
export function keepTextInName( root ) {
	const els = [ root, ...root.querySelectorAll( '[aria-label]' ) ].filter(
		( e ) => e.hasAttribute && e.hasAttribute( 'aria-label' )
	);
	els.forEach( ( e ) => {
		const text = ( e.textContent || '' ).replace( /\s+/g, ' ' ).trim();
		const label = e.getAttribute( 'aria-label' ) || '';
		if ( text && ! label.toLowerCase().includes( text.toLowerCase() ) ) {
			e.setAttribute( 'aria-label', text + ', ' + label );
		}
	} );
}

/**
 * Mounts one calendar.
 *
 * @param {HTMLElement} el     The container ([data-rl-calendar]).
 * @param {Object}      config The merged instance config (instanceConfig()).
 * @param {Object}      data   The module data.
 * @return {Promise<Calendar>} The calendar.
 */
export async function mount( el, config, data ) {
	const strings = data.strings || {};
	const mountEl = el.querySelector( '[' + MOUNT_ATTR + ']' );
	const fallback = el.querySelector( '[' + FALLBACK_ATTR + ']' );
	const live = el.querySelector( '[' + LIVE_ATTR + ']' );
	if ( ! mountEl ) {
		throw new Error( 'No mount element.' );
	}
	el.setAttribute( MOUNTED_ATTR, 'pending' );
	const plugins = [ dayGridPlugin, timeGridPlugin, listPlugin, classicTheme ];
	if ( config.create ) {
		const { default: interactionPlugin } = await import(
			/* webpackChunkName: "calendar-interaction" */ 'fullcalendar/interaction'
		);
		plugins.push( interactionPlugin );
	}
	const storage = window.localStorage;
	const isAdmin = 'admin' === config.surface;
	const state = urlState( isAdmin ? window.location.search : '' );
	const viewer = viewerZone();
	let narrow = isNarrow( el.getBoundingClientRect().width );
	el.classList.toggle( NARROW_CLASS, narrow );
	const view =
		state.view ||
		initialView( config, narrow, rememberedView( config, storage ) );
	const zoneChoice = rememberedZone( config, storage );
	const zoneFor = ( choice ) =>
		'viewer' === choice && viewer ? 'local' : zoneOption( config, data );
	let zone = zoneFor( zoneChoice );
	let calendar = null;

	const source = createSource( config, data, {
		background: background( el ),
		onNotice: ( key ) => showNotice( el, live, strings, key ),
	} );

	// Our controls: the zone switch and the colour rule (admin), above the library's toolbar. The admin tab's GET
	// form already has "Colour by": the client binds it (instant recolour) rather than adding a second one.
	const form = isAdmin
		? document.querySelector( 'form.rooster-lms-calendar-filters' )
		: null;
	const formColour = form
		? form.querySelector( 'select[name="colour_by"]' )
		: null;
	const bar = controlsBar(
		config,
		data,
		{ zone: zoneChoice, colourBy: config.colourBy },
		{
			zone( choice ) {
				rememberZone( config, choice, storage );
				zone = zoneFor( choice );
				zoneNote( bar, data, choice, viewer );
				// The memo is keyed by days: the same days in another zone are other instants, so ask again.
				source.memo.clear();
				if ( calendar ) {
					calendar.setOption( 'timeZone', zone );
				}
			},
			colourBy( rule ) {
				config.colourBy = rule;
				if ( calendar ) {
					calendar.refetchEvents(); // Answered from the memo: no request.
				}
			},
		},
		viewer,
		formColour
	);
	if ( bar ) {
		mountEl.insertAdjacentElement( 'beforebegin', bar );
		zoneNote( bar, data, zoneChoice, viewer );
	}
	const legend = legendOf( el, mountEl );

	const options = {
		plugins,
		...toOptions( config, data, { narrow, view } ),
		timeZone: zone,
		events: source.events,
		eventContent: ( arg ) => eventContent( arg, strings ),
		eventDidMount: ( arg ) => {
			arg.el.setAttribute( 'aria-label', eventLabel( arg, strings ) );
			// The edge reads 3:1 against the page (WCAG 1.4.11) whatever the fill.
			arg.el.style.borderColor = eventColours(
				arg.event.extendedProps || {},
				data.palette || {},
				config.colourBy,
				background( el )
			).borderColor;
		},
		dayHeaderDidMount: ( arg ) => keepTextInName( arg.el ),
		eventsSet: ( events ) => {
			renderLegend(
				legend,
				legendEntries(
					events.map( ( e ) => e.extendedProps ),
					data.palette,
					config.colourBy,
					strings
				),
				strings.legend || 'Legend'
			);
		},
		datesSet: ( info ) => {
			const key = viewKey( info.view.type );
			if ( key ) {
				rememberView( config, key, storage );
			}
			const day = calendar
				? calendar.formatIso( calendar.getDate(), true ).slice( 0, 10 )
				: config.date;
			if ( isAdmin && window.history && window.history.replaceState ) {
				window.history.replaceState(
					null,
					'',
					withUrlState( window.location.href, key, day )
				);
				prefillAddLink( document, day );
				syncForm( form, { cal: key, date: day } );
			}
			if ( live && strings.announce && calendar ) {
				const shown = calendar
					.getEvents()
					.filter(
						( e ) =>
							e.start &&
							e.start < info.end &&
							( ! e.end || e.end > info.start )
					).length;
				live.textContent = template(
					strings.announce,
					info.view.title,
					String( shown )
				);
			}
			schedulePrefetch( info );
		},
	};
	if ( state.date ) {
		options.initialDate = state.date;
	}
	if ( 'showcase' === config.surface ) {
		// The month view shows the month alone, as the server's month table does: its first range is exactly the
		// dates the page already holds (the memo answers the first request).
		options.showNonCurrentDates = false;
	}
	if ( 'dialog' === config.detail ) {
		options.eventClick = ( info ) => {
			info.jsEvent.preventDefault();
			openDetails(
				el,
				info.event.extendedProps,
				config,
				data,
				zone,
				info.el
			);
		};
	}
	if ( config.create ) {
		options.dateClick = ( info ) => {
			const date = info.dateStr.slice( 0, 10 );
			const time = info.allDay ? '' : info.dateStr.slice( 11, 16 );
			window.location.href = template( config.create, date, time );
		};
	}

	/**
	 * Warms the memo with the ranges before and after the one shown, once the browser is idle.
	 *
	 * @param {Object} info FullCalendar's datesSet info.
	 */
	function schedulePrefetch( info ) {
		const zoneName = 'local' === zone ? 'local' : zone;
		const start = info.startStr.slice( 0, 10 );
		const end = info.endStr.slice( 0, 10 );
		const current = calendar
			? calendar.formatIso( info.view.currentStart, true ).slice( 0, 10 )
			: start;
		const ranges = neighbourRanges(
			info.view.type,
			current,
			start,
			end,
			Number.isInteger( data.firstDay ) ? data.firstDay : 1
		)
			.filter(
				( r ) => ! config.window.from || r.end > config.window.from
			)
			.filter( ( r ) => ! config.window.to || r.start < config.window.to )
			.map( ( r ) => ( {
				start: zonedMidnight( r.start, zoneName ),
				end: zonedMidnight( r.end, zoneName ),
			} ) );
		const run = () => source.prefetch( ranges );
		if ( 'function' === typeof window.requestIdleCallback ) {
			window.requestIdleCallback( run, { timeout: 2000 } );
		} else {
			window.setTimeout( run, 300 );
		}
	}

	// Today that stays a button (config.js TOOLBAR_START; FullCalendar 7 `buttons`): on today's view it does nothing.
	options.buttons = {
		rlToday: {
			text: strings.todayText || 'Today',
			click: () => calendar && calendar.today(),
		},
	};
	calendar = new Calendar( mountEl, options );
	mountEl.hidden = false;
	// The library paints a month's rows before it measures their dates and sets their heights, one frame later: the
	// grid stays invisible until then, so nothing is seen to move (the theme's report of 28 Oct 2026: a layout shift
	// of 0.15 on the account calendar, its rows from 30 to 122 px).
	el.classList.add( SETTLING_CLASS );
	el.setAttribute( 'aria-busy', 'true' );
	calendar.render();
	const frame =
		window.requestAnimationFrame ||
		( ( fn ) => window.setTimeout( fn, 16 ) );
	frame( () =>
		frame( () => {
			el.classList.remove( SETTLING_CLASS );
			el.removeAttribute( 'aria-busy' );
		} )
	);
	if ( fallback ) {
		fallback.hidden = true;
	}
	el.classList.add( READY_CLASS );
	el.setAttribute( MOUNTED_ATTR, '1' );

	// Phones: below NARROW the time grids go and the list opens (K7); back above, they return.
	if ( 'function' === typeof window.ResizeObserver ) {
		const observer = new window.ResizeObserver( ( entries ) => {
			const width = entries[ 0 ]
				? entries[ 0 ].contentRect.width
				: el.getBoundingClientRect().width;
			const now = isNarrow( width );
			if ( now === narrow ) {
				return;
			}
			narrow = now;
			el.classList.toggle( NARROW_CLASS, narrow );
			calendar.setOption( 'headerToolbar', {
				start: TOOLBAR_START,
				center: 'title',
				end: toolbarViews( config, narrow ),
			} );
			const current = viewKey( calendar.view.type );
			const offered = toolbarViews( config, narrow ).split( ',' );
			if ( ! offered.includes( fcView( current ) ) ) {
				calendar.changeView(
					fcView( initialView( config, narrow, '' ) )
				);
			}
		} );
		observer.observe( el );
	}
	return calendar;
}

/**
 * Mounts every calendar container of the page that is not mounted yet.
 *
 * @param {Document|HTMLElement} [root] Where to look.
 * @return {number} Containers taken.
 */
export function mountAll( root = document ) {
	const doc = root.ownerDocument || root;
	const data = readModuleData( doc );
	let count = 0;
	root.querySelectorAll( '[' + ATTR + ']' ).forEach( ( el ) => {
		if ( el.hasAttribute( MOUNTED_ATTR ) ) {
			return;
		}
		const config = instanceConfig( data, el.getAttribute( ATTR ) );
		if ( ! config ) {
			return;
		}
		count++;
		mount( el, config, data ).catch( () => {
			el.removeAttribute( MOUNTED_ATTR );
		} );
	} );
	return count;
}

if ( 'undefined' !== typeof document ) {
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', () => mountAll() );
	} else {
		mountAll();
	}
}
