/**
 * Editor control: pick any public post (a course, lesson, quiz, post, product, page…) or term by searching as you type,
 * through core's search endpoint (every public post type and taxonomy); empty = from the page's context. Each choice
 * names its type, so two items with one title tell apart.
 */
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { ComboboxControl } from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { addQueryArgs } from '@wordpress/url';

const FIELDS = 'id,title,type,subtype';

/**
 * Core's search endpoint, [] on failure. Each result says what it is: `kind` (post or term) and `subtype` (the post
 * type or the taxonomy; core's term results carry the taxonomy in `type` and no subtype).
 *
 * @param {Object} params Query arguments (type: post or term).
 * @return {Promise<Array>} Results.
 */
function search( params ) {
	return apiFetch( {
		path: addQueryArgs( '/wp/v2/search', {
			per_page: 10,
			_fields: FIELDS,
			...params,
		} ),
	} )
		.then( ( found ) =>
			( Array.isArray( found ) ? found : [] ).map( ( item ) => ( {
				...item,
				kind: params.type,
				subtype:
					'term' === params.type
						? item.subtype || item.type
						: item.subtype,
			} ) )
		)
		.catch( () => [] );
}

/**
 * The value of a result: post:ID or term:ID:taxonomy.
 *
 * @param {Object} item A search result.
 * @return {string} Value.
 */
function key( item ) {
	return 'term' === item.kind
		? `term:${ item.id }:${ item.subtype }`
		: `post:${ item.id }`;
}

/**
 * @param {Object}   props
 * @param {string}   props.label    Control label.
 * @param {string}   [props.help]   Help text.
 * @param {number}   props.postId   Selected post (0 = none).
 * @param {string}   props.taxonomy Taxonomy of the selected term.
 * @param {number}   props.termId   Selected term (0 = none).
 * @param {Function} props.onChange Receives { postId, taxonomy, termId }.
 */
export default function ItemSelect( {
	label,
	help,
	postId,
	taxonomy,
	termId,
	onChange,
} ) {
	const [ term, setTerm ] = useState( '' );
	const debounced = useDebounce( setTerm, 300 );
	const [ results, setResults ] = useState( [] );
	const [ chosen, setChosen ] = useState( null );
	let value = '';
	if ( postId > 0 ) {
		value = `post:${ postId }`;
	} else if ( termId > 0 ) {
		value = `term:${ termId }:${ taxonomy || '' }`;
	}

	const names = useSelect( ( select ) => {
		const store = select( coreStore );
		const out = {};
		( store.getPostTypes( { per_page: -1 } ) || [] ).forEach( ( type ) => {
			out[ type.slug ] =
				( type.labels && type.labels.singular_name ) || type.name;
		} );
		( store.getTaxonomies( { per_page: -1 } ) || [] ).forEach( ( tax ) => {
			out[ tax.slug ] =
				( tax.labels && tax.labels.singular_name ) || tax.name;
		} );
		return out;
	}, [] );

	useEffect( () => {
		let live = true;
		Promise.all( [
			search( { search: term, type: 'post' } ),
			search( { search: term, type: 'term' } ),
		] ).then( ( [ posts, terms ] ) => {
			if ( live ) {
				setResults( [ ...posts, ...terms ] );
			}
		} );
		return () => {
			live = false;
		};
	}, [ term ] );

	// The chosen item's own record, so its name shows when no search lists it.
	useEffect( () => {
		let live = true;
		if ( ! value ) {
			setChosen( null );
			return undefined;
		}
		const params =
			postId > 0
				? { type: 'post', include: postId }
				: { type: 'term', include: termId };
		search( params ).then( ( found ) => {
			if ( live ) {
				setChosen(
					found.find( ( item ) => key( item ) === value ) ||
						found[ 0 ] ||
						null
				);
			}
		} );
		return () => {
			live = false;
		};
	}, [ value, postId, termId ] );

	const options = useMemo( () => {
		const seen = new Set();
		const out = [];
		[ ...( chosen ? [ chosen ] : [] ), ...results ].forEach( ( item ) => {
			const v = key( item );
			if ( seen.has( v ) ) {
				return;
			}
			seen.add( v );
			out.push( {
				value: v,
				label: sprintf(
					/* translators: 1: a post's or term's title, 2: its type (Page, Product, Course category…). */
					__( '%1$s (%2$s)', 'rooster-lms' ),
					decodeEntities( item.title || '' ) ||
						__( '(no title)', 'rooster-lms' ),
					names[ item.subtype ] || item.subtype
				),
			} );
		} );
		return out;
	}, [ chosen, results, names ] );

	return (
		<ComboboxControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			help={ help }
			value={
				( chosen &&
					chosen.id === ( postId || termId ) &&
					key( chosen ) ) ||
				value ||
				null
			}
			options={ options }
			onFilterValueChange={ debounced }
			onChange={ ( next ) => {
				const parts = String( next || '' ).split( ':' );
				if ( 'post' === parts[ 0 ] ) {
					onChange( {
						postId: parseInt( parts[ 1 ], 10 ) || 0,
						taxonomy: '',
						termId: 0,
					} );
				} else if ( 'term' === parts[ 0 ] ) {
					onChange( {
						postId: 0,
						taxonomy: parts[ 2 ] || '',
						termId: parseInt( parts[ 1 ], 10 ) || 0,
					} );
				} else {
					onChange( { postId: 0, taxonomy: '', termId: 0 } );
				}
			} }
		/>
	);
}
