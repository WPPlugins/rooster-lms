/**
 * REGF (REG-FIELDS-RESEARCH §3.3.6; design/REGF-CONTRACT.md §1.1 RF-2): the type panel's read-only chip "Asked at
 * registration: Required" for the selected type or level. In template mode Pro's adapter gives each type its
 * `asked` mode (and `askedAbove`); in organisation mode the chip reads the organisation's Registration fields once
 * (R35 GET `registration`, the level rows) and links to the Registration fields tab in wp-admin. Nothing is shown
 * while the mode is unknown (no rights, an older server). R134 / R135 are unchanged.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import { rest } from './common';
import { kitClass } from '../../kit/chrome-kit';

/**
 * The organisations' registration views read in this page: org ID + rev → Promise<Array<Object>> (level rows).
 *
 * @type {Map<string, Promise<Array<Object>>>}
 */
const views = new Map();

/**
 * The level rows of an organisation's registration (R35 GET, once per organisation and rev).
 *
 * @param {number|string} orgId Organisation.
 * @param {string}        rev   The model's rev.
 * @return {Promise<Array<Object>>} Rows ({entry: 'level', type|depth, mode, above}).
 */
export function levelRows( orgId, rev ) {
	const memo = String( orgId ) + ':' + String( rev || '' );
	if ( ! views.has( memo ) ) {
		views.set(
			memo,
			rest( 'orgs/' + encodeURIComponent( orgId ) + '/settings' ).then(
				( answer ) => {
					const fields =
						answer &&
						answer.registration &&
						Array.isArray( answer.registration.fields )
							? answer.registration.fields
							: [];
					return fields.filter( ( f ) => f && 'level' === f.entry );
				},
				() => []
			)
		);
	}
	return views.get( memo );
}

/**
 * The words of the three modes.
 *
 * @return {Object<string, string>} Mode → word.
 */
export function modeWords() {
	return {
		off: _x( 'Off', 'registration mode', 'rooster-lms' ),
		optional: _x( 'Optional', 'registration mode', 'rooster-lms' ),
		required: _x( 'Required', 'registration mode', 'rooster-lms' ),
	};
}

/**
 * The wp-admin Registration fields tab of the organisation being edited (the builder's own address with
 * tab=registration), or '' outside wp-admin's organisation screen.
 *
 * @return {string} URL.
 */
export function registrationTabUrl() {
	try {
		const url = new window.URL( window.location.href );
		if (
			! url.searchParams.has( 'tab' ) ||
			! url.searchParams.has( 'org' )
		) {
			return '';
		}
		url.searchParams.set( 'tab', 'registration' );
		return url.toString();
	} catch ( e ) {
		return '';
	}
}

/**
 * The chip.
 *
 * @param {Object}  props         Props.
 * @param {Object}  props.model   The builder's model.
 * @param {Object}  props.data    The type (TypeNode) or the level.
 * @param {boolean} props.isLevel A level (depth mode).
 * @return {Element|null} Chip.
 */
export default function AskedChip( { model, data, isLevel } ) {
	const given =
		data && 'string' === typeof data.asked
			? { mode: data.asked, above: !! data.askedAbove }
			: null;
	const [ row, setRow ] = useState( null );
	const orgId = model && model.org ? model.org.id : 0;
	const rev = model ? model.rev : '';
	const id = isLevel ? Number( data && data.depth ) : data && data.id;
	const lookUp = ! given && model && 'org' === model.mode && !! orgId;
	useEffect( () => {
		if ( ! lookUp ) {
			return undefined;
		}
		let live = true;
		levelRows( orgId, rev ).then( ( rows ) => {
			const found = rows.find( ( r ) =>
				isLevel
					? Number( r.depth ) === id
					: String( r.type ) === String( id )
			);
			if ( live && found ) {
				setRow( { mode: found.mode, above: !! found.above } );
			}
		} );
		return () => {
			live = false;
		};
	}, [ lookUp, orgId, rev, id, isLevel ] );
	const asked = given || row;
	if ( ! asked || ! modeWords()[ asked.mode ] ) {
		return null;
	}
	const text = sprintf(
		/* translators: %s: Off, Optional or Required. */
		__( 'Asked at registration: %s', 'rooster-lms' ),
		modeWords()[ asked.mode ]
	);
	const link = 'org' === ( model && model.mode ) ? registrationTabUrl() : '';
	return (
		<p className="rl-obp-asked">
			<span
				className={ kitClass(
					'rooster-lms-badge rl-obp-asked__chip is-' + asked.mode
				) }
			>
				{ link ? <a href={ link }>{ text }</a> : text }
			</span>
			{ asked.above && 'required' === asked.mode && (
				<span className="rl-obp-help">
					{ ' ' }
					{ __(
						'People at the units above may stay there.',
						'rooster-lms'
					) }
				</span>
			) }
		</p>
	);
}
