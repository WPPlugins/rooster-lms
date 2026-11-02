/**
 * Editor control: committees (R140 GET /person-groups; "Name (Owner)", alphabetical), an ordered list — the
 * committees source of the persons and Committees blocks (the given order is the sections' order).
 */
import { __ } from '@wordpress/i18n';
import { useDebounce } from '@wordpress/compose';
import { useEffect, useState } from '@wordpress/element';
import IdListControl from './id-list';
import { committeeOption, parseIds } from './persons-helpers';
import { editorLang, mergeOptions, useRouteOptions } from './persons-sources';

/**
 * @param {Object}   props
 * @param {string}   props.label    Label.
 * @param {string}   [props.help]   Help.
 * @param {string}   props.value    CSV of committee IDs.
 * @param {Function} props.onChange Receives the CSV.
 */
export default function CommitteeListControl( {
	label,
	help,
	value,
	onChange,
} ) {
	const [ search, setSearch ] = useState( '' );
	const debounced = useDebounce( setSearch, 300 );
	const ids = parseIds( value );
	const lang = editorLang();
	const found = useRouteOptions(
		`/rooster-lms/v1/person-groups?per_page=100&lang=${ lang }&search=${ encodeURIComponent(
			search
		) }`,
		committeeOption
	);
	const picked = useRouteOptions(
		ids.length > 0
			? `/rooster-lms/v1/person-groups?per_page=100&lang=${ lang }&ids=${ ids.join(
					','
			  ) }`
			: null,
		committeeOption
	);
	const [ known, setKnown ] = useState( [] );
	useEffect( () => {
		setKnown( ( previous ) => mergeOptions( previous, found, picked ) );
	}, [ found, picked ] );
	return (
		<IdListControl
			label={ label }
			help={ help }
			value={ value }
			onChange={ onChange }
			options={ known }
			onSearch={ debounced }
			placeholder={ __( 'Type a committee name', 'rooster-lms' ) }
		/>
	);
}
