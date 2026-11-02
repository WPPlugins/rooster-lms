/**
 * From the merged config to FullCalendar's options (design/CALENDAR-CONTRACT.md §6.3): pure, so Jest tests it
 * without the library. H2 extends it (zone switch, URL state, dialog) and keeps the exported names.
 */
import {
	LIBRARY_TEMPLATE_KEYS,
	LIBRARY_TEXT_KEYS,
	NARROW,
	STORAGE_KEY,
	VIEW_KEYS,
	fcView,
	template,
} from './contract';

/**
 * Whether a container width counts as narrow (phones: the list view opens, the time grids hide).
 *
 * @param {number} width Container width in px.
 * @return {boolean} Narrow.
 */
export function isNarrow( width ) {
	return Number( width ) > 0 && Number( width ) < NARROW;
}

/**
 * The views offered at a width: every configured view, or, when narrow, month and list only (time grids need room).
 *
 * @param {Object}  config Config.
 * @param {boolean} narrow Narrow container.
 * @return {string[]} View keys.
 */
export function offeredViews( config, narrow ) {
	const views = ( config.views || [] ).filter( ( v ) =>
		VIEW_KEYS.includes( v )
	);
	return narrow
		? views.filter( ( v ) => 'month' === v || 'list' === v )
		: views;
}

/**
 * The view to open: the remembered one when offered, else the config's default for the width.
 *
 * @param {Object}  config     Config.
 * @param {boolean} narrow     Narrow container.
 * @param {string}  remembered The remembered view key ('' = none).
 * @return {string} View key.
 */
export function initialView( config, narrow, remembered ) {
	const views = offeredViews( config, narrow );
	if ( remembered && views.includes( remembered ) ) {
		return remembered;
	}
	const wanted = narrow ? config.mobileView : config.view;
	return views.includes( wanted ) ? wanted : views[ 0 ] || 'list';
}

/**
 * The localStorage key of a surface's remembered view.
 *
 * @param {Object} config Config.
 * @return {string} Key.
 */
export function storageKey( config ) {
	return STORAGE_KEY + String( config.surface || 'showcase' );
}

/**
 * The remembered view ('' when none or when storage is unavailable).
 *
 * @param {Object}  config  Config.
 * @param {Storage} storage window.localStorage (tests pass a stub).
 * @return {string} View key.
 */
export function rememberedView( config, storage ) {
	if ( ! config.remember ) {
		return '';
	}
	try {
		const value = storage.getItem( storageKey( config ) );
		return VIEW_KEYS.includes( value ) ? value : '';
	} catch ( e ) {
		return '';
	}
}

/**
 * Remembers a view (silently does nothing when storage is unavailable).
 *
 * @param {Object}  config  Config.
 * @param {string}  view    View key.
 * @param {Storage} storage window.localStorage.
 */
export function rememberView( config, view, storage ) {
	if ( ! config.remember ) {
		return;
	}
	try {
		storage.setItem( storageKey( config ), view );
	} catch ( e ) {
		// Private windows and blocked storage: the default view stays.
	}
}

/**
 * The library's zone option: 'local' for the viewer's own zone, the site's zone, or the IANA zone named.
 *
 * @param {Object} config Config.
 * @param {Object} data   Module data (siteZone).
 * @return {string} Zone.
 */
export function zoneOption( config, data ) {
	if ( 'viewer' === config.zone ) {
		return 'local';
	}
	if ( 'site' === config.zone ) {
		return data.siteZone || 'local';
	}
	return config.zone || 'local';
}

/**
 * FullCalendar's options from a config and the module data: views, toolbar, locale, first day, hour cycle, zone,
 * heading level, and every text through our strings (never the library's locale files). No plugins, events or
 * handlers here: mount() adds them.
 *
 * @param {Object} config Instance config (instanceConfig()).
 * @param {Object} data   Module data (locale, direction, firstDay, hourCycle, hour, meridiem, siteZone, strings).
 * @param {Object} [opts] { narrow: boolean, view: string (the view to open) }.
 * @return {Object} Options.
 */
export function toOptions( config, data, opts = {} ) {
	const strings = ( data && data.strings ) || {};
	const narrow = !! opts.narrow;
	const views = offeredViews( config, narrow );
	const view =
		opts.view && views.includes( opts.view )
			? opts.view
			: initialView( config, narrow, '' );
	// The site's time format: its hour cycle, its padding ("9:00" for g or G) and its am/pm case.
	const time = {
		hour: 'numeric' === data.hour ? 'numeric' : '2-digit',
		minute: '2-digit',
		hourCycle: 'h12' === data.hourCycle ? 'h12' : 'h23',
	};
	if ( 'lowercase' === data.meridiem ) {
		time.meridiem = 'lowercase';
	}
	const options = {
		initialView: fcView( view ),
		headerToolbar: {
			start: TOOLBAR_START,
			center: 'title',
			end: views.map( fcView ).join( ',' ),
		},
		firstDay: Number.isInteger( data.firstDay ) ? data.firstDay : 1,
		locale: data.locale || 'en',
		direction: 'rtl' === data.direction ? 'rtl' : 'ltr',
		timeZone: zoneOption( config, data ),
		headingLevel: config.headingLevel || 3,
		navLinks: views.includes( 'day' ),
		dayMaxEvents: true,
		// The view as tall as its content, no scroller; contentHeight leaves the root's height unwritten (height:
		// 'auto' wrote it as an inline style, which the UI consistency scan counts).
		contentHeight: 'auto',
		nowIndicator: true,
		eventTimeFormat: time,
		slotHeaderFormat: time,
		lazyFetching: true,
		buttonClass: 'rooster-lms-calendar__button',
		// A timed date in the month's grid is a dot event: calendar.css stacks its time over its title.
		eventClass: ( info ) =>
			'rooster-lms-calendar__event' +
			( /^dayGrid/.test( info.view.type ) && ! info.event.allDay
				? ' rooster-lms-calendar__event--dot'
				: '' ),
	};
	if ( config.date ) {
		options.initialDate = config.date;
	}
	if ( config.window && ( config.window.from || config.window.to ) ) {
		options.validRange = {};
		if ( config.window.from ) {
			options.validRange.start = config.window.from;
		}
		if ( config.window.to ) {
			options.validRange.end = config.window.to;
		}
	}
	LIBRARY_TEXT_KEYS.forEach( ( key ) => {
		if ( 'string' === typeof strings[ key ] ) {
			options[ key ] = strings[ key ];
		}
	} );
	LIBRARY_TEMPLATE_KEYS.forEach( ( key ) => {
		if ( 'string' === typeof strings[ key ] ) {
			options[ key ] = ( first ) =>
				template( strings[ key ], String( first ) );
		}
	} );
	if ( options.todayHint && strings.todayText ) {
		// The button shows "Today": its name must contain it (WCAG 2.5.3) → "Today (This month)".
		const hint = options.todayHint;
		options.todayHint = ( unit ) => {
			const text = hint( unit );
			return text.includes( strings.todayText )
				? text
				: strings.todayText + ' (' + text + ')';
		};
	}
	return options;
}

/*
 * ---- H2 additions (design/CALENDAR-CONTRACT.md §4, §6.3; ADMIN-UI-FOLLOWUP K3, K7): the zone switch, the URL state
 * of the admin tab, the toolbar at a width, and the date arithmetic of the neighbouring ranges (prefetch).
 */

/**
 * The toolbar's start (UI wave 2, the admin library's FR7: a disabled control says why): our Today (index.js
 * buttons.rlToday) for the library's, which is disabled while the view holds today; ours stays a button.
 */
export const TOOLBAR_START = 'prev,next rlToday';

/** The URL parameters of the admin tab's state (contract D12): the view key and the day shown. */
export const URL_VIEW = 'cal';
export const URL_DATE = 'date';

/**
 * The viewer's own IANA zone ('' when the browser does not tell it).
 *
 * @return {string} Zone.
 */
export function viewerZone() {
	try {
		return Intl.DateTimeFormat().resolvedOptions().timeZone || '';
	} catch ( e ) {
		return '';
	}
}

/**
 * The remembered zone choice of a surface with the switch: 'viewer' when the person asked for their own zone, else ''.
 *
 * @param {Object}  config  Config.
 * @param {Storage} storage window.localStorage.
 * @return {string} 'viewer' | ''.
 */
export function rememberedZone( config, storage ) {
	if ( ! config.zoneSwitch || ! config.remember ) {
		return '';
	}
	try {
		return 'viewer' === storage.getItem( storageKey( config ) + ':zone' )
			? 'viewer'
			: '';
	} catch ( e ) {
		return '';
	}
}

/**
 * Remembers the zone choice ('viewer' or '' = the surface's own zone).
 *
 * @param {Object}  config  Config.
 * @param {string}  choice  'viewer' | ''.
 * @param {Storage} storage window.localStorage.
 */
export function rememberZone( config, choice, storage ) {
	if ( ! config.remember ) {
		return;
	}
	try {
		if ( 'viewer' === choice ) {
			storage.setItem( storageKey( config ) + ':zone', 'viewer' );
		} else {
			storage.removeItem( storageKey( config ) + ':zone' );
		}
	} catch ( e ) {
		// Blocked storage: the choice lasts for the page.
	}
}

/**
 * The toolbar's view buttons at a width (FullCalendar's `headerToolbar.end`).
 *
 * @param {Object}  config Config.
 * @param {boolean} narrow Narrow container.
 * @return {string} Comma-joined view names.
 */
export function toolbarViews( config, narrow ) {
	return offeredViews( config, narrow ).map( fcView ).join( ',' );
}

/**
 * The state a URL carries: the view key (`cal`) and the day (`date`, YYYY-MM-DD); '' when absent or malformed.
 *
 * @param {string} search location.search (or a whole URL).
 * @return {{view: string, date: string}} State.
 */
export function urlState( search ) {
	const query = String( search || '' );
	const params = new URLSearchParams(
		query.includes( '?' ) ? query.slice( query.indexOf( '?' ) + 1 ) : query
	);
	const view = params.get( URL_VIEW ) || '';
	const date = params.get( URL_DATE ) || '';
	return {
		view: VIEW_KEYS.includes( view ) ? view : '',
		date: /^\d{4}-\d{2}-\d{2}$/.test( date ) ? date : '',
	};
}

/**
 * A URL with the state written into it (history.replaceState mirrors the view and the day, contract D12).
 *
 * @param {string} href The page URL.
 * @param {string} view View key.
 * @param {string} date YYYY-MM-DD.
 * @return {string} URL.
 */
export function withUrlState( href, view, date ) {
	const url = new URL( href, 'https://example.invalid/' );
	if ( view ) {
		url.searchParams.set( URL_VIEW, view );
	} else {
		url.searchParams.delete( URL_VIEW );
	}
	if ( date ) {
		url.searchParams.set( URL_DATE, date );
	} else {
		url.searchParams.delete( URL_DATE );
	}
	return url.href.startsWith( 'https://example.invalid' )
		? url.pathname + url.search + url.hash
		: url.href;
}

/**
 * A calendar day (YYYY-MM-DD) moved by whole days.
 *
 * @param {string} ymd  Day.
 * @param {number} days Days (negative = back).
 * @return {string} Day.
 */
export function addDays( ymd, days ) {
	const [ y, m, d ] = String( ymd ).split( '-' ).map( Number );
	return new Date( Date.UTC( y, m - 1, d + days ) )
		.toISOString()
		.slice( 0, 10 );
}

/**
 * The six-week grid of a month as FullCalendar asks for it (fixedWeekCount): from the week start on or before the
 * 1st, 42 days (PHP CalendarRange::month_grid()).
 *
 * @param {string} firstOfMonth YYYY-MM-01.
 * @param {number} firstDay     0 (Sunday) … 6.
 * @return {{start: string, end: string}} Days.
 */
export function monthGrid( firstOfMonth, firstDay ) {
	const [ y, m ] = String( firstOfMonth ).split( '-' ).map( Number );
	const first = new Date( Date.UTC( y, m - 1, 1 ) );
	const lead = ( first.getUTCDay() - ( firstDay % 7 ) + 7 ) % 7;
	const start = addDays( first.toISOString().slice( 0, 10 ), -lead );
	return { start, end: addDays( start, 42 ) };
}

/**
 * The ranges before and after the one shown, as calendar days: the month view moves by months (the neighbour's own
 * grid), the week and list views by seven days, the day view by one.
 *
 * @param {string} viewType     FullCalendar's view name.
 * @param {string} currentStart The view's current period start (YYYY-MM-DD; the 1st of the month in month view).
 * @param {string} start        The fetch range's start day.
 * @param {string} end          The fetch range's end day (exclusive).
 * @param {number} firstDay     0 … 6.
 * @return {Array<{start: string, end: string}>} [previous, next].
 */
export function neighbourRanges(
	viewType,
	currentStart,
	start,
	end,
	firstDay
) {
	if ( 'dayGridMonth' === viewType ) {
		const [ y, m ] = String( currentStart ).split( '-' ).map( Number );
		const prev = new Date( Date.UTC( y, m - 2, 1 ) )
			.toISOString()
			.slice( 0, 10 );
		const next = new Date( Date.UTC( y, m, 1 ) )
			.toISOString()
			.slice( 0, 10 );
		if (
			'01' === String( start ).slice( 8, 10 ) &&
			'01' === String( end ).slice( 8, 10 )
		) {
			// The month alone (showNonCurrentDates: false, the showcase): the neighbours are whole months too.
			const after = new Date( Date.UTC( y, m + 1, 1 ) )
				.toISOString()
				.slice( 0, 10 );
			return [
				{ start: prev, end: start },
				{ start: next, end: after },
			];
		}
		return [ monthGrid( prev, firstDay ), monthGrid( next, firstDay ) ];
	}
	const [ y1, m1, d1 ] = String( start ).split( '-' ).map( Number );
	const [ y2, m2, d2 ] = String( end ).split( '-' ).map( Number );
	const span =
		Math.round(
			( Date.UTC( y2, m2 - 1, d2 ) - Date.UTC( y1, m1 - 1, d1 ) ) /
				86400000
		) || 1;
	return [
		{ start: addDays( start, -span ), end: start },
		{ start: end, end: addDays( end, span ) },
	];
}

/**
 * The UTC instant of midnight of a day in a zone, as ISO 8601 with Z (what the route accepts; the memo keys are
 * day-based so the client's own later request for the same days is answered from it). 'local' = the browser's zone.
 *
 * @param {string} ymd  Day.
 * @param {string} zone IANA zone, 'local' or 'UTC'.
 * @return {string} ISO instant.
 */
export function zonedMidnight( ymd, zone ) {
	const [ y, m, d ] = String( ymd ).split( '-' ).map( Number );
	if ( 'local' === zone || ! zone ) {
		return new Date( y, m - 1, d, 0, 0, 0 ).toISOString();
	}
	if ( 'UTC' === zone ) {
		return new Date( Date.UTC( y, m - 1, d ) ).toISOString();
	}
	let guess = Date.UTC( y, m - 1, d );
	try {
		const fmt = new Intl.DateTimeFormat( 'en-US', {
			timeZone: zone,
			hourCycle: 'h23',
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
			second: '2-digit',
		} );
		for ( let i = 0; i < 2; i++ ) {
			const p = {};
			fmt.formatToParts( new Date( guess ) ).forEach( ( part ) => {
				p[ part.type ] = part.value;
			} );
			const wall = Date.UTC(
				Number( p.year ),
				Number( p.month ) - 1,
				Number( p.day ),
				Number( p.hour ) % 24,
				Number( p.minute ),
				Number( p.second )
			);
			guess -= wall - Date.UTC( y, m - 1, d );
		}
	} catch ( e ) {
		// An unknown zone: UTC midnight.
	}
	return new Date( guess ).toISOString();
}
