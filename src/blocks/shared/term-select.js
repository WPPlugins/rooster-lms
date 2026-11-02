/**
 * Editor control: pick a category term (any language) by searching as you type; 0 = from the page's context.
 * Options are labelled with their parent path (term-labels.js); the missing ancestors of the results are fetched
 * lazily. Under WPML or Polylang core's endpoint lists the editor's current-language terms, which is fine: a term
 * of any language resolves to the same category on the server (M2-D32).
 */
import { __ } from '@wordpress/i18n';
import { ComboboxControl } from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { byId, missingParents, termOptions } from './term-labels';

const FIELDS = 'id,name,parent';
const NONE = [];

/**
 * @param {Object}   props
 * @param {string}   props.taxonomy   Taxonomy name (rooster_course_category or rooster_lesson_category).
 * @param {string}   props.label      Control label.
 * @param {string}   props.emptyLabel Label of the "from context" choice (value 0).
 * @param {string}   [props.help]     Help text.
 * @param {number}   props.value      Selected term ID.
 * @param {Function} props.onChange   Receives the new term ID (0 = none).
 */
export default function TermSelect( {
	taxonomy,
	label,
	emptyLabel,
	help,
	value,
	onChange,
} ) {
	const [ search, setSearch ] = useState( '' );
	const debouncedSearch = useDebounce( setSearch, 300 );
	const [ cache, setCache ] = useState( () => new Map() );
	const selectedId = Number( value ) || 0;

	const { results, selected } = useSelect(
		( select ) => {
			const store = select( coreStore );
			return {
				results:
					store.getEntityRecords( 'taxonomy', taxonomy, {
						search,
						per_page: 20,
						hide_empty: false,
						_fields: FIELDS,
					} ) || NONE,
				selected:
					selectedId > 0
						? store.getEntityRecord(
								'taxonomy',
								taxonomy,
								selectedId,
								{ _fields: FIELDS }
						  )
						: null,
			};
		},
		[ taxonomy, search, selectedId ]
	);

	const ids = useMemo( () => {
		const list = results.map( ( term ) => term.id );
		if ( selected && selected.id ) {
			list.unshift( selected.id );
		}
		return list;
	}, [ results, selected ] );

	const known = useMemo( () => {
		const map = new Map( cache );
		byId( results ).forEach( ( term, id ) => map.set( id, term ) );
		if ( selected && selected.id ) {
			map.set( Number( selected.id ), selected );
		}
		return map;
	}, [ cache, results, selected ] );

	const missing = useMemo(
		() => missingParents( known, ids ),
		[ known, ids ]
	);
	const missingKey = missing.join( ',' );

	const ancestors = useSelect(
		( select ) =>
			missing.length > 0
				? select( coreStore ).getEntityRecords( 'taxonomy', taxonomy, {
						include: missing,
						per_page: 100,
						hide_empty: false,
						_fields: FIELDS,
				  } ) || NONE
				: NONE,
		// eslint-disable-next-line react-hooks/exhaustive-deps -- the key stands for the list.
		[ taxonomy, missingKey ]
	);

	useEffect( () => {
		if ( ancestors.length === 0 ) {
			return;
		}
		setCache( ( previous ) => {
			const next = new Map( previous );
			byId( ancestors ).forEach( ( term, id ) => next.set( id, term ) );
			return next;
		} );
	}, [ ancestors ] );

	const options = [
		{ value: '0', label: emptyLabel },
		...termOptions( known, ids, { decode: decodeEntities } ),
	];

	return (
		<ComboboxControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ label }
			help={ help }
			value={ String( selectedId ) }
			options={ options }
			onFilterValueChange={ debouncedSearch }
			onChange={ ( next ) => onChange( parseInt( next, 10 ) || 0 ) }
			placeholder={ __( 'Search categories', 'rooster-lms' ) }
		/>
	);
}
