/**
 * The portal editor's upload (W2 cb4): the block editor's `mediaUpload` setting on core's REST media route, without
 * the media-utils package (≈ 120 KB gzipped in WordPress 7.1). A blob preview first, then the attachment; the type
 * is checked against the blocks' allowed types and the site's allowed MIME types before anything is sent.
 */
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Whether a file's type is allowed (a block's allowedTypes: 'image', 'video', 'audio' or full MIME types).
 *
 * @param {File}          file         File.
 * @param {Array<string>} allowedTypes Block's allowed types (empty: all).
 * @param {Object}        [mimes]      Site's allowed MIME types (ext → mime).
 * @return {boolean} Allowed.
 */
export function allowedFile( file, allowedTypes, mimes ) {
	const type = String( ( file && file.type ) || '' );
	if ( mimes && 'object' === typeof mimes ) {
		const all = Object.values( mimes );
		if ( all.length && ! all.includes( type ) ) {
			return false;
		}
	}
	if ( ! allowedTypes || ! allowedTypes.length ) {
		return true;
	}
	return allowedTypes.some( ( t ) =>
		t.includes( '/' ) ? t === type : type.startsWith( t + '/' )
	);
}

/**
 * An attachment as the blocks expect it.
 *
 * @param {Object} a REST attachment.
 * @return {Object} Media.
 */
export function toMedia( a ) {
	return {
		...a,
		id: a.id,
		url: a.source_url,
		alt: a.alt_text || '',
		caption: ( a.caption && a.caption.raw ) || '',
		title: ( a.title && a.title.raw ) || '',
		mime: a.mime_type,
		type: a.media_type,
	};
}

/**
 * The `mediaUpload` setting.
 *
 * @param {Object}   settings Settings ({allowedMimeTypes, maxUploadFileSize}).
 * @param {Function} [fetch]  apiFetch.
 * @return {Function} mediaUpload( { filesList, onFileChange, onError, allowedTypes, additionalData } ).
 */
export function createMediaUpload( settings, fetch = apiFetch ) {
	return ( {
		filesList,
		onFileChange,
		onError = () => {},
		allowedTypes,
		additionalData = {},
	} ) => {
		const files = Array.from( filesList || [] );
		const out = files.map( ( f ) => ( {
			url:
				'undefined' !== typeof URL && URL.createObjectURL
					? URL.createObjectURL( f )
					: '',
		} ) );
		const max = Number( settings.maxUploadFileSize ) || 0;
		files.forEach( ( file, i ) => {
			if (
				! allowedFile( file, allowedTypes, settings.allowedMimeTypes )
			) {
				out[ i ] = null;
				onError( {
					code: 'MIME_TYPE_NOT_SUPPORTED',
					message: sprintf(
						/* translators: %s: file name. */
						__(
							'%s: this file type is not allowed here.',
							'rooster-lms'
						),
						file.name
					),
					file,
				} );
				return;
			}
			if ( max && file.size > max ) {
				out[ i ] = null;
				onError( {
					code: 'SIZE_ABOVE_LIMIT',
					message: sprintf(
						/* translators: %s: file name. */
						__( '%s: the file is too large.', 'rooster-lms' ),
						file.name
					),
					file,
				} );
				return;
			}
			const body = new window.FormData();
			body.append( 'file', file, file.name );
			Object.keys( additionalData ).forEach( ( k ) =>
				body.append( k, additionalData[ k ] )
			);
			fetch( { path: '/wp/v2/media', method: 'POST', body } ).then(
				( a ) => {
					out[ i ] = toMedia( a );
					onFileChange( out.filter( Boolean ) );
				},
				( e ) => {
					out[ i ] = null;
					onError( {
						code: 'GENERAL',
						message: ( e && e.message ) || file.name,
						file,
					} );
				}
			);
		} );
		onFileChange( out.filter( ( m ) => m && m.url ) );
	};
}
