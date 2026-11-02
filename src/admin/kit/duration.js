/**
 * Kit (W2 cb0; COURSE-BUILDER-PLAN §5.5): the duration field, "1 h 30 min" ⇄ seconds. People type durations as they
 * say them; the field reads "1 h 30 min", "1h30", "90 min", "90" (minutes), "1:30" (h:mm), "1:30:15", "1.5 h",
 * "2 hours 5 minutes", "45 s", and the Greek "1 ώρα 30 λεπτά", "1 ω 30 λ", and shows the stored seconds back as
 * "1 h 30 min" in the site language. Empty = no duration (null).
 */
import { __, sprintf } from '@wordpress/i18n';
import { FieldRow, useCommit } from './fields';
import { kitClass } from './chrome-kit';

/** Longest duration accepted (seconds): 999 hours. */
export const MAX_DURATION = 999 * 3600;

const UNITS = [
	// [pattern of the unit word, seconds]; matched after a number, case- and accent-insensitive.
	[ /^(h|hr|hrs|hour|hours|ω|ωρ|ωρα|ωρες|ώ|ώρα|ώρες)$/, 3600 ],
	[
		/^(m|min|mins|minute|minutes|λ|λεπ|λεπτ|λεπτο|λεπτα|λεπτό|λεπτά|'|′)$/,
		60,
	],
	[
		/^(s|sec|secs|second|seconds|δ|δευτ|δευτερολεπτο|δευτερολεπτα|δευτερόλεπτο|δευτερόλεπτα|"|″)$/,
		1,
	],
];

/**
 * The seconds of a unit word, or 0 when it is not one.
 *
 * @param {string} word Word.
 * @return {number} Seconds per unit.
 */
function unitSeconds( word ) {
	const w = String( word )
		.normalize( 'NFD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.replace( /\.$/, '' );
	for ( const [ re, s ] of UNITS ) {
		if ( re.test( w ) ) {
			return s;
		}
	}
	return 0;
}

/**
 * Seconds from what someone typed; null for empty; NaN when it cannot be read.
 *
 * @param {string} text Text.
 * @return {number|null} Seconds.
 */
export function parseDuration( text ) {
	const s = String( text ?? '' )
		.trim()
		.replace( /,/g, '.' );
	if ( '' === s ) {
		return null;
	}
	// h:mm or h:mm:ss.
	const clock = /^(\d+):([0-5]?\d)(?::([0-5]?\d))?$/.exec( s );
	if ( clock ) {
		return clamp(
			Number( clock[ 1 ] ) * 3600 +
				Number( clock[ 2 ] ) * 60 +
				Number( clock[ 3 ] || 0 )
		);
	}
	// A bare number: minutes.
	if ( /^\d+(\.\d+)?$/.test( s ) ) {
		return clamp( Math.round( Number( s ) * 60 ) );
	}
	// Number + unit pairs ("1 h 30 min", "1h30", "2 hours 5 minutes").
	const re = /(\d+(?:\.\d+)?)\s*([^\d\s]*)/g;
	let total = 0;
	let found = false;
	let last = 3600;
	let m;
	let rest = s;
	while ( ( m = re.exec( s ) ) ) {
		const n = Number( m[ 1 ] );
		let unit = m[ 2 ] ? unitSeconds( m[ 2 ] ) : 0;
		if ( m[ 2 ] && ! unit ) {
			return NaN;
		}
		if ( ! unit ) {
			// A number without a unit after another one: the next smaller unit ("1h30" = 1 h 30 min).
			unit = found ? Math.max( 1, last / 60 ) : 60;
		}
		total += n * unit;
		last = unit;
		found = true;
		rest = rest.replace( m[ 0 ], '' );
	}
	if ( ! found || '' !== rest.replace( /[\s.]/g, '' ) ) {
		return NaN;
	}
	return clamp( Math.round( total ) );
}

/**
 * Seconds within 0 … MAX_DURATION.
 *
 * @param {number} n Seconds.
 * @return {number} Seconds.
 */
function clamp( n ) {
	return Math.max( 0, Math.min( MAX_DURATION, n ) );
}

/**
 * "1 h 30 min" from seconds ('' for null).
 *
 * @param {number|null} seconds Seconds.
 * @return {string} Text.
 */
export function formatDuration( seconds ) {
	if ( null === seconds || undefined === seconds || '' === seconds ) {
		return '';
	}
	const t = Math.max( 0, Math.round( Number( seconds ) ) );
	if ( ! Number.isFinite( t ) ) {
		return '';
	}
	const h = Math.floor( t / 3600 );
	const m = Math.floor( ( t % 3600 ) / 60 );
	const s = t % 60;
	const parts = [];
	if ( h ) {
		/* translators: %d: hours (short unit). */
		parts.push( sprintf( __( '%d h', 'rooster-lms' ), h ) );
	}
	if ( m ) {
		/* translators: %d: minutes (short unit). */
		parts.push( sprintf( __( '%d min', 'rooster-lms' ), m ) );
	}
	if ( s || ! parts.length ) {
		/* translators: %d: seconds (short unit). */
		parts.push( sprintf( __( '%d s', 'rooster-lms' ), s ) );
	}
	return parts.join( ' ' );
}

/**
 * The duration field: type freely, saved as seconds on blur, Enter or a typing pause; shown back normalised.
 *
 * @param {Object}      props          Props of FieldRow, plus:
 * @param {number|null} props.value    Seconds (null = none).
 * @param {Function}    props.onCommit ( seconds|null ) → Promise|void.
 * @return {Element} Field.
 */
export function DurationField( props ) {
	const { value, onCommit } = props;
	const c = useCommit( {
		value: formatDuration( value ),
		normal: ( v ) => {
			const n = parseDuration( v );
			return Number.isNaN( n ) ? String( v ) : formatDuration( n );
		},
		onCommit: ( text ) => {
			const n = parseDuration( text );
			if ( Number.isNaN( n ) ) {
				return Promise.reject(
					new Error(
						__(
							'Write it like 1 h 30 min, 90 min or 1:30.',
							'rooster-lms'
						)
					)
				);
			}
			return onCommit( n );
		},
		delay: 0,
	} );
	return (
		<FieldRow { ...props } error={ c.error || props.error }>
			{ ( { id, describedBy, invalid, readOnly } ) => (
				<input
					id={ id }
					className={ kitClass( 'rooster-lms-input rl-kit-duration', {
						short: true,
					} ) }
					type="text"
					inputMode="text"
					autoComplete="off"
					placeholder={ __( 'e.g. 1 h 30 min', 'rooster-lms' ) }
					value={ c.draft }
					readOnly={ readOnly || props.readOnly }
					aria-invalid={ invalid || undefined }
					aria-describedby={ describedBy }
					onChange={ ( e ) => c.change( e.target.value ) }
					onBlur={ c.commit }
					onKeyDown={ ( e ) => {
						if ( 'Enter' === e.key ) {
							e.preventDefault();
							c.commit();
						} else if ( 'Escape' === e.key ) {
							e.stopPropagation();
							c.reset();
						}
					} }
				/>
			) }
		</FieldRow>
	);
}
