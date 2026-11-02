/**
 * The calendar's own controls around the library (ADMIN-UI-FOLLOWUP K3, K4; design/CALENDAR-CONTRACT.md §5, §6.3):
 * the "Show in my time zone" switch, the "Colour by" select, the legend of the colours in use, and the live region's
 * notices. Plain DOM with textContent; the shared Rooster One classes (components.css). Pure builders where possible,
 * so Jest asserts them without the library.
 */
import { template } from './contract';
import { eventColour } from './colours';
import { node } from './details';

/**
 * The controls bar of an instance (empty when the surface offers neither switch).
 *
 * @param {Object}                 config   Config.
 * @param {Object}                 data     Module data.
 * @param {Object}                 state    { zone: 'viewer' | '', colourBy }.
 * @param {Object}                 on       { zone( choice ), colourBy( rule ) } callbacks.
 * @param {string}                 viewer   The viewer's IANA zone ('' unknown).
 * @param {HTMLSelectElement|null} external The page's own "Colour by" select (admin form), bound instead of ours.
 * @return {HTMLElement|null} The bar.
 */
export function controlsBar(
	config,
	data,
	state,
	on,
	viewer,
	external = null
) {
	const strings = data.strings || {};
	const bar = node( 'div', 'rooster-lms-calendar__controls' );
	let any = false;
	if ( config.zoneSwitch && viewer && viewer !== data.siteZone ) {
		any = true;
		// On a screen under the Rooster admin chrome the switch is the chrome kit's (UI-PLAN Phase 4), elsewhere ours.
		const kit = document.body.classList.contains(
			'rooster-admin-has-chrome'
		);
		const label = node(
			'label',
			kit ? 'rooster-admin-switch' : 'rooster-lms-toggle'
		);
		const input = node(
			'input',
			kit ? 'rooster-admin-switch__input' : 'rooster-lms-toggle__input'
		);
		input.type = 'checkbox';
		input.setAttribute( 'role', 'switch' );
		input.setAttribute( 'data-rl-calendar-zone', '' );
		input.checked = 'viewer' === state.zone;
		input.addEventListener( 'change', () =>
			on.zone( input.checked ? 'viewer' : '' )
		);
		label.appendChild( input );
		if ( kit ) {
			const track = node( 'span', 'rooster-admin-switch__track' );
			track.setAttribute( 'aria-hidden', 'true' );
			track.appendChild( node( 'span', 'rooster-admin-switch__thumb' ) );
			label.appendChild( track );
		}
		label.appendChild(
			node(
				'span',
				kit ? 'rooster-admin-switch__label' : 'rooster-lms-toggle__label',
				strings.showMine || 'Show in my time zone'
			)
		);
		bar.appendChild( label );
		bar.appendChild(
			node( 'span', 'rooster-lms-calendar__zone-note', '' )
		);
	}
	if ( external ) {
		// The page's own "Colour by" select (the admin tab's GET form): recolour at once, no reload.
		external.addEventListener( 'change', () =>
			on.colourBy( external.value )
		);
	} else if ( 'admin' === config.surface ) {
		any = true;
		const wrap = node( 'label', 'rooster-lms-calendar__colour-by' );
		wrap.appendChild( node( 'span', '', strings.colourBy || 'Colour by' ) );
		const select = node( 'select', 'rooster-lms-select' );
		select.setAttribute( 'data-rl-calendar-colour-by', '' );
		[
			[ 'category', strings.byCategory || 'Course category' ],
			[ 'provider', strings.byProvider || 'Provider' ],
			[ 'delivery', strings.byDelivery || 'Delivery' ],
		].forEach( ( [ value, text ] ) => {
			const option = node( 'option', '', text );
			option.value = value;
			option.selected = value === state.colourBy;
			select.appendChild( option );
		} );
		select.addEventListener( 'change', () => on.colourBy( select.value ) );
		wrap.appendChild( select );
		bar.appendChild( wrap );
	}
	return any ? bar : null;
}

/**
 * The zone note under the switch: "Site time (Europe/Athens)" or "My time zone (America/New_York)".
 *
 * @param {HTMLElement} bar    The controls bar.
 * @param {Object}      data   Module data.
 * @param {string}      choice 'viewer' | ''.
 * @param {string}      viewer The viewer's zone.
 */
export function zoneNote( bar, data, choice, viewer ) {
	const note = bar && bar.querySelector( '.rooster-lms-calendar__zone-note' );
	if ( ! note ) {
		return;
	}
	const strings = data.strings || {};
	note.textContent =
		'viewer' === choice
			? template( strings.zoneMine || '%s', viewer )
			: template( strings.zoneSite || '%s', data.siteZone || '' );
}

/**
 * The legend's entries for the events shown under a colour rule: one per colour, labelled by what the colour means
 * (the provider, the delivery, or the course titles sharing a category colour; "No category colour" for the rest).
 *
 * @param {Object[]} events  Payload events (extendedProps) in view.
 * @param {Object}   palette Palette.
 * @param {string}   by      Colour rule.
 * @param {Object}   strings Strings.
 * @return {Array<{colour: string, label: string}>} Entries, in first-seen order.
 */
export function legendEntries( events, palette, by, strings ) {
	const entries = new Map();
	( events || [] ).forEach( ( event ) => {
		if ( ! event || event.cancelled ) {
			return;
		}
		const colour = eventColour( event, palette, by );
		let label = '';
		if ( 'provider' === by ) {
			label =
				strings[ 'provider_' + event.provider ] || event.provider || '';
		} else if ( 'delivery' === by ) {
			label =
				{
					online: strings.online,
					in_person: strings.inPerson,
					hybrid: strings.hybrid,
				}[ event.delivery ] ||
				event.delivery ||
				'';
		} else if ( event.category && event.category.colour ) {
			label =
				event.course && event.course.title ? event.course.title : '';
		} else {
			label = strings.noColour || '';
		}
		const entry = entries.get( colour ) || { colour, labels: [] };
		if (
			label &&
			! entry.labels.includes( label ) &&
			entry.labels.length < 3
		) {
			entry.labels.push( label );
		}
		entries.set( colour, entry );
	} );
	const cancelled = ( events || [] ).some( ( e ) => e && e.cancelled );
	const out = Array.from( entries.values() ).map( ( e ) => ( {
		colour: e.colour,
		label: e.labels.join( ', ' ),
	} ) );
	if ( cancelled && palette && palette.cancelled ) {
		out.push( {
			colour: palette.cancelled,
			label: strings.cancelled || 'Cancelled',
		} );
	}
	return out;
}

/**
 * Renders (or empties) the legend list.
 *
 * @param {HTMLElement}                            list    The <ul data-rl-calendar-legend>.
 * @param {Array<{colour: string, label: string}>} entries Entries.
 * @param {string}                                 title   The list's accessible name.
 */
export function renderLegend( list, entries, title ) {
	list.replaceChildren();
	list.setAttribute( 'aria-label', title );
	list.hidden = 0 === entries.length;
	entries.forEach( ( entry ) => {
		const li = node( 'li', 'rooster-lms-calendar__legend-item' );
		const swatch = node( 'span', 'rooster-lms-calendar__swatch' );
		swatch.style.setProperty( '--rl-swatch', entry.colour ); // A custom property, not an inline colour (calendar.css).
		swatch.setAttribute( 'aria-hidden', 'true' );
		li.appendChild( swatch );
		li.appendChild( node( 'span', '', entry.label || entry.colour ) );
		list.appendChild( li );
	} );
}

/**
 * The legend element of a container (created once, after the mount element).
 *
 * @param {HTMLElement} container Container.
 * @param {HTMLElement} after     The element to insert after.
 * @return {HTMLElement} The <ul>.
 */
export function legendOf( container, after ) {
	let list = container.querySelector( '[data-rl-calendar-legend]' );
	if ( ! list ) {
		list = node( 'ul', 'rooster-lms-calendar__legend' );
		list.setAttribute( 'data-rl-calendar-legend', '' );
		list.hidden = true;
		after.insertAdjacentElement( 'afterend', list );
	}
	return list;
}

/**
 * The notice line (failed / truncated / horizon) shown under the calendar and announced by the live region.
 *
 * @param {HTMLElement} container Container.
 * @param {HTMLElement} live      The live region.
 * @param {Object}      strings   Strings.
 * @param {string}      key       'failed' | 'truncated' | 'horizon' | ''.
 */
export function showNotice( container, live, strings, key ) {
	let line = container.querySelector( '[data-rl-calendar-notice]' );
	if ( ! line ) {
		line = node( 'p', 'rooster-lms-calendar__notice' );
		line.setAttribute( 'data-rl-calendar-notice', '' );
		line.setAttribute( 'role', 'status' );
		container
			.querySelector( '[data-rl-calendar-mount]' )
			.insertAdjacentElement( 'afterend', line );
	}
	const text = key ? strings[ key ] || '' : '';
	line.textContent = text;
	line.hidden = '' === text;
	line.classList.toggle( 'is-error', 'failed' === key );
	if ( live && text ) {
		live.textContent = text;
	}
}

/**
 * Prefills the screen's "Add live session" link with the day shown (contract D-H2-4: the header is the page's;
 * the link keeps its other arguments).
 *
 * @param {Document|HTMLElement} root The page.
 * @param {string}               date YYYY-MM-DD ('' = no preset).
 */
export function prefillAddLink( root, date ) {
	root.querySelectorAll( 'a[href*="action=new"]' ).forEach( ( a ) => {
		try {
			const url = new URL( a.href, window.location.href );
			if (
				! url.searchParams.has( 'page' ) ||
				! /rooster-lms-live/.test( url.searchParams.get( 'page' ) )
			) {
				return;
			}
			if ( date ) {
				url.searchParams.set( 'date', date );
			} else {
				url.searchParams.delete( 'date' );
			}
			a.href = url.href;
		} catch ( e ) {
			// Not a URL we can read: leave it.
		}
	} );
}

/**
 * Keeps the admin filter form's hidden `cal` and `date` fields on the view and day shown, so applying a filter keeps
 * them (the form is GET: the state lives in the URL, contract D12).
 *
 * @param {HTMLFormElement|null} form  The filter form.
 * @param {Object}               state { cal: view key, date: YYYY-MM-DD }.
 */
export function syncForm( form, state ) {
	if ( ! form ) {
		return;
	}
	Object.keys( state ).forEach( ( name ) => {
		let input = form.querySelector(
			'input[type="hidden"][name="' + name + '"]'
		);
		if ( ! input ) {
			input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = name;
			form.appendChild( input );
		}
		input.value = state[ name ] || '';
	} );
}
