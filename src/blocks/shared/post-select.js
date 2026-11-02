/**
 * Editor control: pick a course or lesson post (any language); 0 = from the page's context.
 */
import { __ } from '@wordpress/i18n';
import { SelectControl } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';

/**
 * @param {Object}   props
 * @param {string}   props.postType   Post type (rooster_course or rooster_lesson).
 * @param {string}   props.label      Control label.
 * @param {string}   props.emptyLabel Label of the "from context" choice.
 * @param {number}   props.value      Selected post ID.
 * @param {Function} props.onChange   Receives the new post ID.
 */
export default function PostSelect( {
	postType,
	label,
	emptyLabel,
	value,
	onChange,
} ) {
	const posts = useSelect(
		( select ) =>
			select( coreStore ).getEntityRecords( 'postType', postType, {
				per_page: 100,
				status: 'publish',
				orderby: 'title',
				order: 'asc',
				_fields: 'id,title',
			} ),
		[ postType ]
	);
	const options = [ { value: '0', label: emptyLabel } ];
	( posts || [] ).forEach( ( post ) => {
		options.push( {
			value: String( post.id ),
			label:
				( post.title && post.title.rendered ) ||
				__( '(no title)', 'rooster-lms' ),
		} );
	} );
	return (
		<SelectControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			value={ String( value || 0 ) }
			options={ options }
			onChange={ ( next ) => onChange( parseInt( next, 10 ) || 0 ) }
		/>
	);
}
