/**
 * The thumbnails of answer images (owner 2026-10-20: image answers, as MasterStudy's): the questions carry only the
 * attachment IDs, so the URLs come from WordPress's own media route — one request for the IDs not seen yet
 * (GET /wp/v2/media?include=…), only when image answers are shown — and from the media frame for a file just chosen.
 * Kept for the page's life.
 */
import { useEffect, useReducer } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

const urls = new Map();
const asked = new Set();
const listeners = new Set();

/**
 * Remembers a file's URL (a file just chosen in the media frame).
 *
 * @param {number} id  Attachment ID.
 * @param {string} url URL.
 */
export function rememberThumb( id, url ) {
	if ( id > 0 && url ) {
		urls.set( Number( id ), String( url ) );
		listeners.forEach( ( fn ) => fn() );
	}
}

/**
 * The best small URL of a media item (the thumbnail size, else the file).
 *
 * @param {Object} item A /wp/v2/media item.
 * @return {string} URL.
 */
export function thumbOf( item ) {
	const sizes =
		( item && item.media_details && item.media_details.sizes ) || {};
	const small = sizes.thumbnail || sizes.medium || null;
	return String(
		( small && small.source_url ) || ( item && item.source_url ) || ''
	);
}

/**
 * The URLs of attachment IDs (an ID without one yet is fetched once).
 *
 * @param {Array<number>} ids     IDs (0 = none).
 * @param {Function}      [fetch] apiFetch (tests).
 * @return {Object<number, string>} id → URL ('' while unknown).
 */
export function useThumbs( ids, fetch = apiFetch ) {
	const [ , bump ] = useReducer( ( x ) => x + 1, 0 );
	const wanted = ids.filter( ( id ) => id > 0 );
	const missing = wanted.filter(
		( id ) => ! urls.has( id ) && ! asked.has( id )
	);
	const key = missing.join( ',' );
	useEffect( () => {
		listeners.add( bump );
		return () => listeners.delete( bump );
	}, [] );
	useEffect( () => {
		if ( ! key ) {
			return;
		}
		const list = key.split( ',' ).map( Number );
		list.forEach( ( id ) => asked.add( id ) );
		Promise.resolve(
			fetch( {
				path:
					'/wp/v2/media?include=' +
					list.join( ',' ) +
					'&per_page=' +
					Math.min( 100, list.length ) +
					'&_fields=id,source_url,media_details',
			} )
		)
			.then( ( items ) => {
				( Array.isArray( items ) ? items : [] ).forEach( ( item ) =>
					rememberThumb( Number( item.id ), thumbOf( item ) )
				);
			} )
			.catch( () => {} );
	}, [ key, fetch ] );
	const out = {};
	wanted.forEach( ( id ) => {
		out[ id ] = urls.get( id ) || '';
	} );
	return out;
}
