/**
 * Kit (W2 cb0; COURSE-BUILDER-PLAN §5.5): the date-time field. The server stores UTC ('Y-m-d H:i:s'); people see and
 * type the SITE's time zone (Settings → General, the boot's `time.zone`: an IANA name or a fixed offset "+02:00"),
 * whatever their computer's zone is. The control is the native `datetime-local` input (keyboard and screen-reader
 * friendly in every browser, no date library); the zone is named beside it.
 */
import { __, sprintf } from '@wordpress/i18n';
import { FieldRow } from './fields';
import { kitClass } from './chrome-kit';

const pad = ( n ) => String( n ).padStart( 2, '0' );

/**
 * The offset (minutes east of UTC) of a zone at a moment.
 *
 * @param {string} zone IANA name, 'UTC' or '+hh:mm' / '-hh:mm'.
 * @param {number} ms   The moment (epoch ms).
 * @return {number} Minutes.
 */
export function zoneOffset( zone, ms ) {
	const fixed = /^([+-])(\d{1,2}):?(\d{2})$/.exec( String( zone || '' ) );
	if ( fixed ) {
		return (
			( '-' === fixed[ 1 ] ? -1 : 1 ) *
			( Number( fixed[ 2 ] ) * 60 + Number( fixed[ 3 ] ) )
		);
	}
	if ( ! zone || 'UTC' === zone ) {
		return 0;
	}
	try {
		const parts = {};
		new Intl.DateTimeFormat( 'en-US', {
			timeZone: zone,
			hourCycle: 'h23',
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
			second: '2-digit',
		} )
			.formatToParts( new Date( ms ) )
			.forEach( ( p ) => {
				parts[ p.type ] = Number( p.value );
			} );
		const asUtc = Date.UTC(
			parts.year,
			parts.month - 1,
			parts.day,
			parts.hour % 24,
			parts.minute,
			parts.second
		);
		return Math.round( ( asUtc - Math.floor( ms / 1000 ) * 1000 ) / 60000 );
	} catch ( e ) {
		return 0;
	}
}

/**
 * Epoch ms of a 'Y-m-d H:i(:s)' or 'Y-m-dTH:i(:s)' wall time read as UTC; NaN when it is not one.
 *
 * @param {string} text Text.
 * @return {number} ms.
 */
function wallMs( text ) {
	const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/.exec(
		String( text || '' ).trim()
	);
	if ( ! m ) {
		return NaN;
	}
	return Date.UTC(
		+m[ 1 ],
		+m[ 2 ] - 1,
		+m[ 3 ],
		+m[ 4 ],
		+m[ 5 ],
		+( m[ 6 ] || 0 )
	);
}

/**
 * The 'YYYY-MM-DDTHH:mm' (datetime-local) value of a UTC 'Y-m-d H:i:s' in the zone; '' for none.
 *
 * @param {string|null} utc  UTC.
 * @param {string}      zone Site zone.
 * @return {string} Local value.
 */
export function utcToLocal( utc, zone ) {
	const ms = wallMs( utc );
	if ( Number.isNaN( ms ) ) {
		return '';
	}
	const d = new Date( ms + zoneOffset( zone, ms ) * 60000 );
	return (
		d.getUTCFullYear() +
		'-' +
		pad( d.getUTCMonth() + 1 ) +
		'-' +
		pad( d.getUTCDate() ) +
		'T' +
		pad( d.getUTCHours() ) +
		':' +
		pad( d.getUTCMinutes() )
	);
}

/**
 * The UTC 'Y-m-d H:i:s' of a wall time in the zone ('' for none). Across a DST change the second guess wins.
 *
 * @param {string} local 'YYYY-MM-DDTHH:mm'.
 * @param {string} zone  Site zone.
 * @return {string} UTC.
 */
export function localToUtc( local, zone ) {
	const wall = wallMs( local );
	if ( Number.isNaN( wall ) ) {
		return '';
	}
	let utc = wall - zoneOffset( zone, wall ) * 60000;
	const again = wall - zoneOffset( zone, utc ) * 60000;
	if ( again !== utc ) {
		utc = again;
	}
	const d = new Date( utc );
	return (
		d.getUTCFullYear() +
		'-' +
		pad( d.getUTCMonth() + 1 ) +
		'-' +
		pad( d.getUTCDate() ) +
		' ' +
		pad( d.getUTCHours() ) +
		':' +
		pad( d.getUTCMinutes() ) +
		':' +
		pad( d.getUTCSeconds() )
	);
}

/**
 * The date-time field: saved (as UTC) on change, '' clears it (null).
 *
 * @param {Object}      props          Props of FieldRow, plus:
 * @param {string|null} props.value    UTC 'Y-m-d H:i:s'.
 * @param {string}      props.zone     Site time zone (boot time.zone).
 * @param {Function}    props.onCommit ( utc|null ) → Promise|void.
 * @return {Element} Field.
 */
export function DateTimeField( props ) {
	const { value, zone, onCommit } = props;
	const shown = utcToLocal( value, zone );
	return (
		<FieldRow { ...props }>
			{ ( { id, describedBy, invalid, readOnly } ) => (
				<span className="rl-kit-datetime">
					<input
						id={ id }
						className={ kitClass( 'rooster-lms-input' ) }
						type="datetime-local"
						defaultValue={ shown }
						key={ shown }
						readOnly={ readOnly || props.readOnly }
						aria-invalid={ invalid || undefined }
						aria-describedby={ describedBy }
						onBlur={ ( e ) => {
							const next = e.target.value;
							if ( next === shown ) {
								return;
							}
							Promise.resolve(
								onCommit(
									next ? localToUtc( next, zone ) : null
								)
							).catch( () => {
								e.target.value = shown;
							} );
						} }
					/>
					<span className="rl-kit-datetime__zone">
						{ sprintf(
							/* translators: %s: the site's time zone ("Europe/Athens"). */
							__( 'Site time (%s)', 'rooster-lms' ),
							zone || 'UTC'
						) }
					</span>
				</span>
			) }
		</FieldRow>
	);
}
