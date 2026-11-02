/**
 * The calendar's JS contract (Track H, CONTRACT step; design/CALENDAR-CONTRACT.md §6, §9): the constants and the
 * pure helpers the server (Live\Calendar\CalendarAssets, CalendarMarkup, CalendarPayload) and the client share.
 * FROZEN after the contract: H2 builds on it and never edits it; a missing helper goes into H2's own files.
 *
 * Nothing here touches FullCalendar: the library stays behind mount() in index.js (a swap stays inside src/calendar/).
 */

/** The contract's version (PHP Live\Calendar\CalendarPayload::API). */
export const API = 1;

/** The script module ID (PHP Live\Calendar\CalendarAssets::MODULE). */
export const MODULE_ID = '@rooster-lms/calendar';

/** The id of the JSON element WordPress prints for the module's data (script_module_data_{MODULE_ID}). */
export const DATA_ELEMENT_ID = 'wp-script-module-data-' + MODULE_ID;

/** The container's attribute (its value is the instance id, a key of the module data's `instances`). */
export const ATTR = 'data-rl-calendar';

/** The container's parts (PHP Live\Calendar\CalendarMarkup::container()). */
export const MOUNT_ATTR = 'data-rl-calendar-mount';
export const FALLBACK_ATTR = 'data-rl-calendar-fallback';
export const LIVE_ATTR = 'data-rl-calendar-live';
export const SKIP_ATTR = 'data-rl-calendar-skip';

/** Set on the container once mount() took it ('pending' while the library loads, '1' when rendered). */
export const MOUNTED_ATTR = 'data-rl-calendar-mounted';

/** The container's class names (assets/ui/calendar.css). */
export const CLASS = 'rooster-lms-calendar';
export const READY_CLASS = 'is-ready';
export const NARROW_CLASS = 'is-narrow';
export const SETTLING_CLASS = 'is-settling';

/** The surfaces a calendar renders on, the data scopes, the colour rules. */
export const SURFACES = [ 'admin', 'showcase', 'account' ];
export const SCOPES = [ 'admin', 'mine', 'public', 'org' ];
export const COLOUR_BY = [ 'category', 'provider', 'delivery' ];

/** Our view keys (the config's `views` / `view`) → FullCalendar's view names. The list view is always offered. */
export const VIEWS = {
	month: 'dayGridMonth',
	week: 'timeGridWeek',
	day: 'timeGridDay',
	list: 'listWeek',
};
export const VIEW_KEYS = Object.keys( VIEWS );

/** Below this container width (px) the calendar opens in `mobileView` and hides the time-grid buttons (K7). */
export const NARROW = 600;

/** localStorage key prefix of the remembered view (per surface); wrapped in try/catch, never user meta. */
export const STORAGE_KEY = 'rooster-lms-calendar:';

/** Provider and delivery slugs (PHP Live\ProviderKey::slug(), Content\Delivery::slug()). */
export const PROVIDERS = [
	'link',
	'zoom',
	'eroom',
	'in_person',
	'stream',
	'meet',
	'teams',
];
export const DELIVERIES = [ 'online', 'in_person', 'hybrid' ];

/**
 * FullCalendar's text options that are plain strings (PHP CalendarAssets::strings() hands them over; the library's
 * own locale files are never loaded).
 */
export const LIBRARY_TEXT_KEYS = [
	'todayText',
	'prevText',
	'nextText',
	'monthText',
	'weekTextLong',
	'weekTextShort',
	'dayText',
	'listText',
	'allDayText',
	'timedText',
	'noEventsText',
	'closeHint',
	'eventsHint',
	'viewChangeHint',
];

/**
 * FullCalendar's text options that take a function: the module data holds a template (`%s` the unit or date text,
 * `%d` the count) and toOptions() wraps it.
 */
export const LIBRARY_TEMPLATE_KEYS = [
	'prevHint',
	'nextHint',
	'todayHint',
	'navLinkHint',
	'moreLinkText',
	'moreLinkHint',
];

/** Our own strings (the module data's `strings`), beside the library's. */
export const OWN_STRING_KEYS = [
	'calendar', // the accessible name of the region
	'skip', // "Skip the calendar"
	'announce', // "%1$s: %2$d live sessions" (polite live region after navigation)
	'loading',
	'failed', // the fetch failed
	'truncated', // more dates than shown
	'horizon', // beyond the materialised dates
	'cancelled',
	'legend',
	'colourBy',
	'byCategory',
	'byProvider',
	'byDelivery',
	'noColour', // legend: sessions without a category colour
	'zoneSite', // "Site time (%s)"
	'zoneMine', // "My time zone (%s)"
	'timesIn', // "Times in %s"
	'open',
	'openLesson',
	'join',
	'edit',
	'roster',
	'addAt', // "Add a live session on %s"
	'addToCalendar',
	'details',
	'close',
	'online',
	'inPerson',
	'hybrid',
	'when', // the dialog's "When"
	'where', // the dialog's "Where"
	'course',
	'google', // "Google Calendar"
	'outlook', // "Outlook.com"
	'showMine', // "Show in my time zone" (K3, the admin switch)
	'provider_link',
	'provider_zoom',
	'provider_eroom',
	'provider_in_person',
	'provider_stream',
	'provider_meet',
	'provider_teams',
];

/** Every string key the module data must carry (CalendarAssets::strings(); Jest asserts the list). */
export const STRING_KEYS = [
	...LIBRARY_TEXT_KEYS,
	...LIBRARY_TEMPLATE_KEYS,
	...OWN_STRING_KEYS,
];

/** The keys of one event of the route's payload (PHP CalendarPayload::KEYS), in this order. */
export const EVENT_KEYS = [
	'id', // occurrence id (the FullCalendar event id is 'o' + id)
	'session',
	'title',
	'start', // UTC instant, ISO 8601 with Z
	'end',
	'allDay', // false in v1 (course runs later, K8)
	'zone', // the session's IANA zone
	'city', // its city ("Athens")
	'provider', // PROVIDERS
	'delivery', // DELIVERIES
	'placement', // standalone | lesson | activity
	'recurring',
	'cancelled', // the occurrence or its session
	'course', // { id, title, url } | null
	'category', // { id, colour } | null (the course's first coloured category by tree_rank)
	'venue', // { id, name, city } | null
	'url', // the detail link of the surface: edit screen (admin), lesson page (public, mine), roster (org); '' = none
	'edit', // the edit screen (admin scope only), else ''
	'cta', // { kind, label, url } | null (public and mine): join | lesson | rsvp | buy | enrol | notify
];

/** The keys of one instance's config (PHP CalendarMarkup::config()), merged over the module data's shared keys. */
export const CONFIG_KEYS = [
	'id', // the container's instance id
	'surface', // SURFACES
	'scope', // SCOPES
	'org', // the organisation of scope org (0 otherwise)
	'filters', // the route's filters: { course, provider, delivery, venue, category, categories, courses, city, trainer, cancelled, org }
	'views', // VIEW_KEYS subset, in order; list always present
	'view', // the default view (desktop)
	'mobileView', // the default below NARROW
	'date', // YYYY-MM-DD the calendar opens on
	'zone', // 'site' | 'viewer' | an IANA zone
	'zoneSwitch', // whether "Show in my time zone" is offered (admin)
	'colourBy', // COLOUR_BY
	'range', // { start, end } of the events below (ISO 8601 with offset)
	'events', // the initial range's events (EVENT_KEYS each): first paint never waits on REST
	'truncated',
	'window', // { from, to } YYYY-MM-DD the calendar may navigate within ('' = open)
	'create', // '' or the "Add live session" URL template with %1$s = date, %2$s = time (admin, K5)
	'detail', // 'link' (follow url) | 'dialog' (the native <dialog>)
	'urls', // { list } other links of the surface ('' = none)
	'headingLevel', // the library's title heading level (2..4)
	'remember', // whether the last view is remembered in the browser
];

/**
 * The module data WordPress printed (verbatim the pattern core recommends: a JSON element, parse errors ignored).
 *
 * @param {Document} [doc] Document.
 * @return {Object} The data ({} when absent).
 */
export function readModuleData( doc = document ) {
	const container = doc.querySelector(
		'script[id="' + DATA_ELEMENT_ID + '"]'
	);
	let data = {};
	if ( container && 'text' in container ) {
		try {
			data = JSON.parse( container.text );
		} catch ( e ) {
			data = {};
		}
	}
	return data && 'object' === typeof data ? data : {};
}

/**
 * One instance's config: the module data's `instances[id]` completed with every CONFIG_KEYS default.
 *
 * @param {Object} data Module data.
 * @param {string} id   Instance id.
 * @return {Object|null} The config, or null when the instance is unknown.
 */
export function instanceConfig( data, id ) {
	const raw = data && data.instances && id ? data.instances[ id ] : null;
	if ( ! raw || 'object' !== typeof raw ) {
		return null;
	}
	const views = Array.isArray( raw.views )
		? raw.views.filter( ( v ) => VIEW_KEYS.includes( v ) )
		: [];
	if ( ! views.includes( 'list' ) ) {
		views.push( 'list' );
	}
	return {
		id,
		surface: SURFACES.includes( raw.surface ) ? raw.surface : 'showcase',
		scope: SCOPES.includes( raw.scope ) ? raw.scope : 'public',
		org: Number( raw.org ) > 0 ? Number( raw.org ) : 0,
		filters:
			raw.filters && 'object' === typeof raw.filters ? raw.filters : {},
		views,
		view: views.includes( raw.view ) ? raw.view : views[ 0 ],
		mobileView: views.includes( raw.mobileView ) ? raw.mobileView : 'list',
		date: /^\d{4}-\d{2}-\d{2}$/.test( raw.date || '' ) ? raw.date : '',
		zone:
			'string' === typeof raw.zone && '' !== raw.zone
				? raw.zone
				: 'viewer',
		zoneSwitch: !! raw.zoneSwitch,
		colourBy: COLOUR_BY.includes( raw.colourBy )
			? raw.colourBy
			: 'category',
		range:
			raw.range && raw.range.start && raw.range.end
				? {
						start: String( raw.range.start ),
						end: String( raw.range.end ),
				  }
				: null,
		events: Array.isArray( raw.events ) ? raw.events : [],
		truncated: !! raw.truncated,
		window:
			raw.window && 'object' === typeof raw.window
				? { from: raw.window.from || '', to: raw.window.to || '' }
				: { from: '', to: '' },
		create: 'string' === typeof raw.create ? raw.create : '',
		detail: 'dialog' === raw.detail ? 'dialog' : 'link',
		urls: raw.urls && 'object' === typeof raw.urls ? raw.urls : {},
		headingLevel: Math.min(
			4,
			Math.max( 2, Number( raw.headingLevel ) || 3 )
		),
		remember: false !== raw.remember,
	};
}

/**
 * FullCalendar's view name of one of our keys ('' when unknown).
 *
 * @param {string} key View key.
 * @return {string} View name.
 */
export function fcView( key ) {
	return VIEWS[ key ] || '';
}

/**
 * Our key of a FullCalendar view name ('' when unknown).
 *
 * @param {string} name View name.
 * @return {string} View key.
 */
export function viewKey( name ) {
	return VIEW_KEYS.find( ( key ) => VIEWS[ key ] === name ) || '';
}

/**
 * A translated template filled in: `%1$s` / `%2$d` by position, `%s` / `%d` in order (the subset of sprintf our
 * strings use). Everything is text: the result is set with textContent, never innerHTML.
 *
 * @param {string}    text Template.
 * @param {...string} args Values.
 * @return {string} Text.
 */
export function template( text, ...args ) {
	let next = 0;
	return String( text || '' ).replace(
		/%(?:(\d+)\$)?[sd]/g,
		( match, position ) => {
			const index = position ? Number( position ) - 1 : next++;
			return index < args.length ? String( args[ index ] ) : '';
		}
	);
}

/**
 * The FullCalendar event id of a payload event.
 *
 * @param {Object} event Payload event.
 * @return {string} 'o' + occurrence id.
 */
export function eventId( event ) {
	return 'o' + String( event && event.id ? event.id : 0 );
}

/**
 * The memo key of a range request (the route answers one range per scope, filters and language).
 *
 * @param {string} start ISO start.
 * @param {string} end   ISO end.
 * @return {string} Key.
 */
export function rangeKey( start, end ) {
	return String( start ) + '|' + String( end );
}
