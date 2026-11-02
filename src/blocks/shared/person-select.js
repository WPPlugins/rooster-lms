/**
 * Editor controls: persons (R137 GET /persons, searched on the server; alphabetical by family name, PE-D10) — an
 * ordered list of picked persons (the persons block's hand-picked source) and a single pick (the person block; 0 = the
 * person of the page).
 */
import { __ } from '@wordpress/i18n';
import { ComboboxControl } from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import { useEffect, useMemo, useState } from '@wordpress/element';
import IdListControl from './id-list';
import { parseIds, personOption } from './persons-helpers';
import { editorLang, mergeOptions, useRouteOptions } from './persons-sources';

/**
 * Persons found by a search and the IDs picked, as options.
 *
 * @param {string}   search Text typed.
 * @param {number[]} ids    Picked IDs.
 * @return {Array} Options, sorted by family name.
 */
export function usePersonOptions( search, ids ) {
	const lang = editorLang();
	const found = useRouteOptions(
		`/rooster-lms/v1/persons?per_page=50&state=published&lang=${ lang }&search=${ encodeURIComponent(
			search
		) }`,
		personOption
	);
	const picked = useRouteOptions(
		ids.length > 0
			? `/rooster-lms/v1/persons?per_page=50&lang=${ lang }&ids=${ ids.join(
					','
			  ) }`
			: null,
		personOption
	);
	const [ known, setKnown ] = useState( [] );
	useEffect( () => {
		setKnown( ( previous ) => mergeOptions( previous, found, picked ) );
	}, [ found, picked ] );
	return known;
}

/**
 * Picked persons, in the order shown.
 *
 * @param {Object}   props
 * @param {string}   props.label    Label.
 * @param {string}   [props.help]   Help.
 * @param {string}   props.value    CSV of person IDs.
 * @param {Function} props.onChange Receives the CSV.
 */
export default function PersonListControl( { label, help, value, onChange } ) {
	const [ search, setSearch ] = useState( '' );
	const debounced = useDebounce( setSearch, 300 );
	const ids = parseIds( value );
	const options = usePersonOptions( search, ids );
	return (
		<IdListControl
			label={ label }
			help={ help }
			value={ value }
			onChange={ onChange }
			options={ options }
			onSearch={ debounced }
			placeholder={ __( 'Type a name', 'rooster-lms' ) }
		/>
	);
}

/**
 * One person (0 = the person of the page).
 *
 * @param {Object}   props
 * @param {string}   props.label    Label.
 * @param {number}   props.value    Person ID (0 = the page's).
 * @param {Function} props.onChange Receives the ID.
 */
export function PersonPicker( { label, value, onChange } ) {
	const [ search, setSearch ] = useState( '' );
	const debounced = useDebounce( setSearch, 300 );
	const id = Number( value ) || 0;
	const known = usePersonOptions( search, id > 0 ? [ id ] : [] );
	const options = useMemo(
		() => [
			{
				value: '0',
				label: __( 'The person of the page', 'rooster-lms' ),
			},
			...known.map( ( o ) => ( {
				value: String( o.id ),
				label: o.hint ? `${ o.label } — ${ o.hint }` : o.label,
			} ) ),
		],
		[ known ]
	);
	return (
		<ComboboxControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ label }
			value={ String( id ) }
			options={ options }
			onFilterValueChange={ debounced }
			onChange={ ( next ) => onChange( parseInt( next, 10 ) || 0 ) }
			placeholder={ __( 'Type a name', 'rooster-lms' ) }
		/>
	);
}
