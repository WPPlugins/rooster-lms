/**
 * The persons blocks' picker sources (PERSONS-PLAN §4; design/PERSONS-CONTRACT.md §4, §7): committee types, person
 * roles and specialities (R144-T, R144, R145), organisations and their units (R1 /orgs, /orgs/{id}/units), courses
 * and lessons (core posts, any language: the blocks resolve them to the canonical object) and categories (core terms
 * of both taxonomies). Every list is sorted alphabetically in the editor's language.
 */
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { SelectControl, ToggleControl } from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import IdListControl from './id-list';
import {
	apparentRoot,
	parseIds,
	sortOptions,
	subtreeIds,
} from './persons-helpers';

/**
 * The editor's language (the document's).
 *
 * @return {string} BCP 47 code.
 */
export function editorLang() {
	return ( document.documentElement.lang || 'en' ).split( '_' )[ 0 ];
}

/**
 * The items of a Rooster answer: a list, or {items: [...]}.
 *
 * @param {*} answer Answer.
 * @return {Array} Items.
 */
export function itemsOf( answer ) {
	if ( Array.isArray( answer ) ) {
		return answer;
	}
	return answer && Array.isArray( answer.items ) ? answer.items : [];
}

/**
 * Options read from a Rooster route (re-read when the path changes), mapped and sorted.
 *
 * @param {string|null} path  Route path with its query ('' or null = nothing to read).
 * @param {Function}    toOpt Item → option.
 * @return {Array} Options.
 */
export function useRouteOptions( path, toOpt ) {
	const [ options, setOptions ] = useState( [] );
	useEffect( () => {
		if ( ! path ) {
			setOptions( [] );
			return undefined;
		}
		let live = true;
		apiFetch( { path } )
			.then( ( answer ) => {
				if ( live ) {
					setOptions(
						sortOptions(
							itemsOf( answer ).map( toOpt ),
							editorLang()
						)
					);
				}
			} )
			.catch( () => live && setOptions( [] ) );
		return () => {
			live = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- toOpt is a pure mapper.
	}, [ path ] );
	return options;
}

/**
 * Options merged by ID (later lists win), sorted.
 *
 * @param {...Array} lists Option lists.
 * @return {Array} Options.
 */
export function mergeOptions( ...lists ) {
	const byId = new Map();
	lists.forEach( ( list ) =>
		list.forEach( ( o ) => byId.set( Number( o.id ), o ) )
	);
	return sortOptions( [ ...byId.values() ], editorLang() );
}

const vocabOption = ( item ) => ( {
	id: Number( item.id ),
	label: item.name || `#${ item.id }`,
} );

/**
 * A vocabulary's items (committee types, person roles, specialities).
 *
 * @param {Object}   props
 * @param {string}   props.route    person-group-types | person-roles | person-tags.
 * @param {string}   props.label    Label.
 * @param {string}   [props.help]   Help.
 * @param {string}   props.value    CSV.
 * @param {Function} props.onChange Receives the CSV.
 */
export function VocabListControl( { route, label, help, value, onChange } ) {
	const options = useRouteOptions(
		`/rooster-lms/v1/${ route }?lang=${ editorLang() }`,
		vocabOption
	);
	return (
		<IdListControl
			label={ label }
			help={ help }
			value={ value }
			onChange={ onChange }
			options={ options }
			ordered={ false }
		/>
	);
}

const orgOption = ( item ) => ( {
	id: Number( item.id ),
	label: item.name || `#${ item.id }`,
} );

/**
 * Organisations (searched on the server).
 *
 * @param {Object}   props
 * @param {string}   props.label     Label.
 * @param {string}   [props.help]    Help.
 * @param {string}   props.value     CSV.
 * @param {Function} props.onChange  Receives the CSV.
 * @param {boolean}  [props.ordered] Whether the order matters.
 */
export function OrgListControl( {
	label,
	help,
	value,
	onChange,
	ordered = true,
} ) {
	const [ search, setSearch ] = useState( '' );
	const debounced = useDebounce( setSearch, 300 );
	const found = useRouteOptions(
		`/rooster-lms/v1/orgs?per_page=100&lang=${ editorLang() }&search=${ encodeURIComponent(
			search
		) }`,
		orgOption
	);
	const [ known, setKnown ] = useState( [] );
	useEffect( () => {
		setKnown( ( previous ) => mergeOptions( previous, found ) );
	}, [ found ] );
	return (
		<IdListControl
			label={ label }
			help={ help }
			value={ value }
			onChange={ onChange }
			options={ known }
			onSearch={ debounced }
			ordered={ ordered }
		/>
	);
}

/**
 * Units of an organisation chosen first (the units' path in the label).
 *
 * @param {Object}   props
 * @param {string}   props.label    Label.
 * @param {string}   [props.help]   Help.
 * @param {string}   props.value    CSV.
 * @param {Function} props.onChange Receives the CSV.
 * @param {string}   props.orgs     The block's organisations (CSV): the first is offered first.
 */
export function UnitListControl( { label, help, value, onChange, orgs } ) {
	const root = apparentRoot();
	const orgOptions = useRouteOptions(
		`/rooster-lms/v1/orgs?per_page=100&lang=${ editorLang() }`,
		orgOption
	);
	// CORRECT-7 (AR-Q4.2): the apparent root's organisation first, its subtree only until widened.
	const [ org, setOrg ] = useState(
		parseIds( orgs )[ 0 ] || ( root ? root.org_id : 0 ) || 0
	);
	const [ all, setAll ] = useState( ! ( root && root.filters ) );
	const branch = !! root && root.kind === 'unit' && root.org_id === org;
	const units = useRouteOptions(
		org > 0
			? `/rooster-lms/v1/orgs/${ org }/units?lang=${ editorLang() }`
			: null,
		( item ) => ( {
			id: Number( item.id ),
			parent_id: Number( item.parent_id ) || 0,
			label: item.path || item.name || `#${ item.id }`,
		} )
	);
	const shown = useMemo( () => {
		if ( ! branch || all ) {
			return units;
		}
		const inside = subtreeIds( units, root.id );
		return units.filter( ( u ) => inside.has( u.id ) );
	}, [ units, branch, all, root ] );
	const [ known, setKnown ] = useState( [] );
	useEffect( () => {
		setKnown( ( previous ) => mergeOptions( previous, shown ) );
	}, [ shown ] );
	return (
		<>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Units of the organisation', 'rooster-lms' ) }
				value={ String( org ) }
				options={ [
					{ value: '0', label: __( 'Choose…', 'rooster-lms' ) },
					...orgOptions.map( ( o ) => ( {
						value: String( o.id ),
						label: o.label,
					} ) ),
				] }
				onChange={ ( next ) => setOrg( parseInt( next, 10 ) || 0 ) }
			/>
			{ branch && (
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Also the units outside the apparent root',
						'rooster-lms'
					) }
					checked={ all }
					onChange={ setAll }
				/>
			) }
			<IdListControl
				label={ label }
				help={ help }
				value={ value }
				onChange={ onChange }
				options={ known }
			/>
		</>
	);
}

/**
 * Courses or lessons (core posts of any language, searched as you type).
 *
 * @param {Object}   props
 * @param {string}   props.postType rooster_course | rooster_lesson.
 * @param {string}   props.label    Label.
 * @param {string}   [props.help]   Help.
 * @param {string}   props.value    CSV of post IDs.
 * @param {Function} props.onChange Receives the CSV.
 */
export function PostListControl( { postType, label, help, value, onChange } ) {
	const [ search, setSearch ] = useState( '' );
	const debounced = useDebounce( setSearch, 300 );
	const ids = parseIds( value );
	const key = ids.join( ',' );
	const { found, picked } = useSelect(
		( select ) => {
			const store = select( coreStore );
			const query = {
				per_page: 50,
				status: 'publish',
				search,
				_fields: 'id,title',
			};
			return {
				found:
					store.getEntityRecords( 'postType', postType, query ) || [],
				picked:
					ids.length > 0
						? store.getEntityRecords( 'postType', postType, {
								include: ids,
								per_page: ids.length,
								_fields: 'id,title',
						  } ) || []
						: [],
			};
		},
		// eslint-disable-next-line react-hooks/exhaustive-deps -- the key stands for the IDs.
		[ postType, search, key ]
	);
	const options = useMemo(
		() =>
			mergeOptions(
				[ ...found, ...picked ].map( ( post ) => ( {
					id: Number( post.id ),
					label:
						decodeEntities(
							( post.title && post.title.rendered ) || ''
						) || `#${ post.id }`,
				} ) )
			),
		[ found, picked ]
	);
	return (
		<IdListControl
			label={ label }
			help={ help }
			value={ value }
			onChange={ onChange }
			options={ options }
			onSearch={ debounced }
		/>
	);
}

/**
 * Categories of both taxonomies (core terms of any language, searched as you type).
 *
 * @param {Object}   props
 * @param {string}   props.label    Label.
 * @param {string}   [props.help]   Help.
 * @param {string}   props.value    CSV of term IDs.
 * @param {Function} props.onChange Receives the CSV.
 */
export function CategoryListControl( { label, help, value, onChange } ) {
	const [ search, setSearch ] = useState( '' );
	const debounced = useDebounce( setSearch, 300 );
	const ids = parseIds( value );
	const key = ids.join( ',' );
	const lists = useSelect(
		( select ) => {
			const store = select( coreStore );
			const out = [];
			[
				[ 'rooster_course_category', __( 'Courses', 'rooster-lms' ) ],
				[ 'rooster_lesson_category', __( 'Lessons', 'rooster-lms' ) ],
			].forEach( ( [ taxonomy, kind ] ) => {
				const found =
					store.getEntityRecords( 'taxonomy', taxonomy, {
						per_page: 50,
						search,
						hide_empty: false,
						_fields: 'id,name',
					} ) || [];
				const picked =
					ids.length > 0
						? store.getEntityRecords( 'taxonomy', taxonomy, {
								include: ids,
								per_page: ids.length,
								hide_empty: false,
								_fields: 'id,name',
						  } ) || []
						: [];
				[ ...found, ...picked ].forEach( ( term ) =>
					out.push( {
						id: Number( term.id ),
						label: `${ decodeEntities( term.name ) } (${ kind })`,
					} )
				);
			} );
			return out;
		},
		// eslint-disable-next-line react-hooks/exhaustive-deps -- the key stands for the IDs.
		[ search, key ]
	);
	const options = useMemo( () => mergeOptions( lists ), [ lists ] );
	return (
		<IdListControl
			label={ label }
			help={ help }
			value={ value }
			onChange={ onChange }
			options={ options }
			onSearch={ debounced }
		/>
	);
}
