/**
 * W2 gaps 2: the Media Library in the portal editor — our own small `editor.MediaUpload` on the page's wp.media (the
 * media modal opens over the page), instead of the media-utils package (≈ 390 KB minified in WordPress 7.1, CB4-D04).
 * Registered only for users who may upload (R291's can_upload) on a page that has wp.media.
 */
import { __ } from '@wordpress/i18n';

/**
 * The ids a block's value names (an ID, a list of IDs, or nothing).
 *
 * @param {*} value Value.
 * @return {Array<number>} IDs.
 */
export function valueIds( value ) {
	return ( Array.isArray( value ) ? value : [ value ] )
		.map( ( v ) => parseInt( v && 'object' === typeof v ? v.id : v, 10 ) )
		.filter( ( id ) => id > 0 );
}

/**
 * Opens the media modal.
 *
 * @param {Object}        media                wp.media.
 * @param {Object}        props                MediaUpload's props.
 * @param {Array<string>} [props.allowedTypes] 'image', 'video', … or MIME types.
 * @param {boolean}       [props.multiple]     Several.
 * @param {*}             [props.value]        Current ID(s).
 * @param {string}        [props.title]        Title.
 * @param {Function}      props.onSelect       ( media | media[] ).
 * @param {Function}      [props.onClose]      Closed.
 * @return {Object} The modal (wp.media frame).
 */
export function openLibrary(
	media,
	{ allowedTypes, multiple, value, title, onSelect, onClose }
) {
	const types = ( allowedTypes || [] ).filter( ( t ) => t && '*' !== t );
	const frame = media( {
		title: title || __( 'Select or upload media', 'rooster-lms' ),
		multiple: !! multiple,
		library: types.length ? { type: types } : {},
		button: { text: __( 'Select', 'rooster-lms' ) },
	} );
	frame.on( 'open', () => {
		const selection = frame.state().get( 'selection' );
		valueIds( value ).forEach( ( id ) => {
			const attachment = media.attachment( id );
			attachment.fetch();
			selection.add( attachment );
		} );
	} );
	frame.on( 'select', () => {
		const picked = frame.state().get( 'selection' ).toJSON();
		if ( picked.length ) {
			onSelect( multiple ? picked : picked[ 0 ] );
		}
	} );
	frame.on( 'close', () => onClose && onClose() );
	frame.open();
	return frame;
}

/**
 * `editor.MediaUpload`: render( { open } ).
 *
 * @param {Object}   props        MediaUpload's props.
 * @param {Function} props.render ( { open } ).
 * @return {Element} What render() answers.
 */
export function PortalMediaUpload( props ) {
	return props.render( {
		open: () =>
			window.wp && window.wp.media
				? openLibrary( window.wp.media, props )
				: null,
	} );
}
