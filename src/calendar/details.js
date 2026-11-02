/**
 * A date's details (design/CALENDAR-CONTRACT.md §4, `detail: 'dialog'`; ADMIN-UI-FOLLOWUP K2): a native <dialog>
 * in the Rooster One look (assets/ui/components.css .rooster-lms-dialog) with when (the viewer's zone and the
 * session's when they differ), the course, where (venue or online), the "Cancelled" mark, the card's own call to
 * action (the payload's `cta`), "Open the lesson", "Edit" (admin) and "Add to calendar" (Google Calendar,
 * Outlook.com: links built from the payload's facts, never a meeting link). Every text is set with textContent; every
 * link is the payload's URL. Focus returns to the opener on close.
 */
import { template } from './contract';

/** The dialog's class names. */
export const DIALOG_CLASS = 'rooster-lms-dialog rooster-lms-calendar__dialog';

/**
 * An element with text.
 *
 * @param {string} tag       Tag name.
 * @param {string} className Class.
 * @param {string} text      Text content.
 * @return {HTMLElement} Element.
 */
export function node( tag, className, text = '' ) {
	const el = document.createElement( tag );
	if ( className ) {
		el.className = className;
	}
	if ( '' !== text ) {
		el.textContent = text;
	}
	return el;
}

/**
 * A link button in the shared button look.
 *
 * @param {string} text    Label.
 * @param {string} href    URL.
 * @param {string} variant 'primary' | 'secondary' | 'ghost'.
 * @return {HTMLAnchorElement} Link.
 */
export function linkButton( text, href, variant = 'secondary' ) {
	const a = node(
		'a',
		'rooster-lms-button rooster-lms-button--' +
			variant +
			' rooster-lms-button--sm',
		text
	);
	a.href = href;
	return a;
}

/**
 * A date and time range in a zone, in the viewer's language, with the zone's city.
 *
 * @param {Object} event Payload event.
 * @param {string} zone  IANA zone ('local' = the browser's).
 * @param {Object} data  Module data (locale, hourCycle).
 * @return {string} Text ("Thursday 5 November 2026, 18:00–19:00").
 */
export function whenText( event, zone, data ) {
	const start = new Date( event.start );
	const end = new Date( event.end );
	if ( Number.isNaN( start.getTime() ) ) {
		return '';
	}
	const options = {
		hourCycle: 'h12' === data.hourCycle ? 'h12' : 'h23',
	};
	if ( zone && 'local' !== zone ) {
		options.timeZone = zone;
	}
	try {
		const day = new Intl.DateTimeFormat( data.locale || 'en', {
			...options,
			dateStyle: 'full',
		} ).format( start );
		const time = new Intl.DateTimeFormat( data.locale || 'en', {
			...options,
			hour: '2-digit',
			minute: '2-digit',
		} );
		return (
			day +
			', ' +
			time.format( start ) +
			( Number.isNaN( end.getTime() ) ? '' : '–' + time.format( end ) )
		);
	} catch ( e ) {
		return start.toISOString();
	}
}

/**
 * The "Add to calendar" links of a date: Google Calendar and Outlook.com, from the payload's facts (title, UTC
 * instants, the lesson page, the venue): the same rule as PHP Events\CalendarLinks (never a meeting link).
 *
 * @param {Object} event   Payload event.
 * @param {Object} strings Strings.
 * @return {Array<{label: string, href: string}>} Links.
 */
export function calendarLinks( event, strings ) {
	const compact = ( iso ) =>
		String( iso || '' )
			.replace( /[-:]/g, '' )
			.replace( /\.\d+Z$/, 'Z' );
	const location =
		event.venue && event.venue.name
			? [ event.venue.name, event.venue.city ]
					.filter( Boolean )
					.join( ', ' )
			: strings.online || '';
	const page = event.url || ( event.course && event.course.url ) || '';
	const google = new URL( 'https://calendar.google.com/calendar/render' );
	google.searchParams.set( 'action', 'TEMPLATE' );
	google.searchParams.set( 'text', event.title || '' );
	google.searchParams.set(
		'dates',
		compact( event.start ) + '/' + compact( event.end )
	);
	if ( location ) {
		google.searchParams.set( 'location', location );
	}
	if ( page ) {
		google.searchParams.set( 'details', page );
	}
	const outlook = new URL(
		'https://outlook.live.com/calendar/0/action/compose'
	);
	outlook.searchParams.set( 'rru', 'addevent' );
	outlook.searchParams.set( 'subject', event.title || '' );
	outlook.searchParams.set( 'startdt', String( event.start || '' ) );
	outlook.searchParams.set( 'enddt', String( event.end || '' ) );
	if ( location ) {
		outlook.searchParams.set( 'location', location );
	}
	if ( page ) {
		outlook.searchParams.set( 'body', page );
	}
	return [
		{ label: strings.google || 'Google Calendar', href: google.href },
		{ label: strings.outlook || 'Outlook.com', href: outlook.href },
	];
}

/**
 * The dialog's content for a date.
 *
 * @param {Object} event  Payload event (extendedProps).
 * @param {Object} config Instance config.
 * @param {Object} data   Module data.
 * @param {string} zone   The calendar's zone option ('local' or IANA).
 * @return {{header: HTMLElement, body: HTMLElement, footer: HTMLElement}} Parts.
 */
export function detailsContent( event, config, data, zone ) {
	const strings = data.strings || {};
	const header = node( 'div', 'rooster-lms-dialog__header' );
	const heading = node( 'h2', '', event.title || strings.details || '' );
	heading.id = config.id + '-dialog-title';
	header.appendChild( heading );
	if ( event.cancelled ) {
		header.appendChild(
			node(
				'span',
				'rooster-lms-badge rooster-lms-badge--sm rooster-lms-calendar__cancelled',
				strings.cancelled || 'Cancelled'
			)
		);
	}

	const body = node( 'div', 'rooster-lms-dialog__body' );
	const list = node( 'dl', 'rooster-lms-calendar__facts' );
	const fact = ( label, value ) => {
		if ( ! value ) {
			return;
		}
		list.appendChild( node( 'dt', '', label ) );
		const dd = node( 'dd', '' );
		if ( value instanceof Node ) {
			dd.appendChild( value );
		} else {
			dd.textContent = String( value );
		}
		list.appendChild( dd );
	};
	const when = node( 'span', '' );
	const viewerZone = 'local' === zone || ! zone ? '' : zone;
	when.appendChild(
		node(
			'span',
			'rooster-lms-calendar__when',
			whenText( event, zone, data )
		)
	);
	if ( event.zone && event.zone !== viewerZone ) {
		const own = whenText( event, event.zone, data );
		if ( own && own !== when.textContent ) {
			when.appendChild(
				node(
					'span',
					'rooster-lms-calendar__zone',
					template(
						strings.timesIn || '%s',
						event.city || event.zone
					) +
						': ' +
						own
				)
			);
		}
	}
	fact( strings.when || 'When', when );
	if ( event.course && event.course.title ) {
		if ( event.course.url ) {
			const a = node( 'a', '', event.course.title );
			a.href = event.course.url;
			fact( strings.course || 'Course', a );
		} else {
			fact( strings.course || 'Course', event.course.title );
		}
	}
	const providerLabel = strings[ 'provider_' + event.provider ] || '';
	let where = '';
	if ( event.venue && event.venue.name && 'online' !== event.delivery ) {
		where = [ event.venue.name, event.venue.city ]
			.filter( Boolean )
			.join( ', ' );
		if ( 'hybrid' === event.delivery ) {
			where = ( strings.hybrid || 'Hybrid' ) + ' · ' + where;
		}
	} else {
		where = [
			strings.online || 'Online',
			providerLabel && 'in_person' !== event.provider
				? providerLabel
				: '',
		]
			.filter( Boolean )
			.join( ' · ' );
	}
	fact( strings.where || 'Where', where );
	body.appendChild( list );

	const footer = node( 'div', 'rooster-lms-dialog__footer' );
	if ( event.cta && event.cta.url && event.cta.label ) {
		footer.appendChild(
			linkButton( event.cta.label, event.cta.url, 'primary' )
		);
	}
	if ( event.url && ! ( event.cta && 'lesson' === event.cta.kind ) ) {
		footer.appendChild(
			linkButton(
				'admin' === config.scope
					? strings.edit || 'Edit'
					: strings.openLesson || 'Open the lesson',
				event.url,
				'secondary'
			)
		);
	}
	if ( ! event.cancelled ) {
		const add = node( 'details', 'rooster-lms-calendar__add' );
		add.appendChild(
			node(
				'summary',
				'rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm',
				strings.addToCalendar || 'Add to calendar'
			)
		);
		const menu = node( 'ul', 'rooster-lms-calendar__add-list' );
		calendarLinks( event, strings ).forEach( ( link ) => {
			const li = node( 'li', '' );
			const a = node( 'a', '', link.label );
			a.href = link.href;
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			li.appendChild( a );
			menu.appendChild( li );
		} );
		add.appendChild( menu );
		footer.appendChild( add );
	}
	const close = node(
		'button',
		'rooster-lms-button rooster-lms-button--secondary rooster-lms-button--sm',
		strings.close || 'Close'
	);
	close.type = 'button';
	close.setAttribute( 'data-rl-calendar-close', '' );
	footer.appendChild( close );
	return { header, body, footer };
}

/**
 * The container's dialog (one per calendar, created on first use).
 *
 * @param {HTMLElement} container The calendar container.
 * @param {Object}      config    Config.
 * @return {HTMLDialogElement} Dialog.
 */
export function dialogOf( container, config ) {
	let dialog = container.querySelector( 'dialog[data-rl-calendar-dialog]' );
	if ( ! dialog ) {
		dialog = node( 'dialog', DIALOG_CLASS );
		dialog.setAttribute( 'data-rl-calendar-dialog', '' );
		dialog.setAttribute( 'aria-labelledby', config.id + '-dialog-title' );
		dialog.addEventListener( 'click', ( e ) => {
			if (
				e.target &&
				e.target.closest &&
				e.target.closest( '[data-rl-calendar-close]' )
			) {
				dialog.close();
			}
		} );
		container.appendChild( dialog );
	}
	return dialog;
}

/**
 * Opens the details of a date; focus returns to the opener when it closes.
 *
 * @param {HTMLElement} container The calendar container.
 * @param {Object}      event     Payload event.
 * @param {Object}      config    Config.
 * @param {Object}      data      Module data.
 * @param {string}      zone      The calendar's zone option.
 * @param {Element}     [opener]  The element to focus on close.
 * @return {HTMLDialogElement} The dialog.
 */
export function openDetails( container, event, config, data, zone, opener ) {
	const dialog = dialogOf( container, config );
	const parts = detailsContent( event, config, data, zone );
	dialog.replaceChildren( parts.header, parts.body, parts.footer );
	const back = () => {
		dialog.removeEventListener( 'close', back );
		if (
			opener &&
			'function' === typeof opener.focus &&
			document.contains( opener )
		) {
			opener.focus();
		}
	};
	dialog.addEventListener( 'close', back );
	if ( 'function' === typeof dialog.showModal ) {
		if ( ! dialog.open ) {
			dialog.showModal();
		}
	} else {
		dialog.setAttribute( 'open', '' );
	}
	return dialog;
}
