/**
 * The heights users give the text boxes (owner 2026-10-19: "the user ought to resize it to their liking and this
 * choice to be stored to follow him/her in all subsequent edits"): a box keeps the height its user dragged it to,
 * by field name, in every course and lesson. The heights come with the page (window.roosterLmsFieldSizes, from the
 * per-user preferences row `field_sizes`, CourseBuilder\Script::boot()) and are saved through
 * POST /rooster-lms/v1/admin/ui-prefs when a drag of the box's resize corner ends (best effort; typing that grows a
 * box is not a choice and is never saved).
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect } from '@wordpress/element';

const KEY = /^[a-z0-9_.-]{1,40}$/;
const MIN = 60;
const MAX = 2000;
let timer = null;

function store() {
	const root = typeof window === 'undefined' ? {} : window;
	if (
		! root.roosterLmsFieldSizes ||
		'object' !== typeof root.roosterLmsFieldSizes
	) {
		root.roosterLmsFieldSizes = {};
	}
	return root.roosterLmsFieldSizes;
}

/**
 * The height a user chose for a field (0 = none).
 *
 * @param {string} key Field key (its name).
 * @return {number} Pixels.
 */
export function savedHeight( key ) {
	const h = Number( store()[ key ] );
	return KEY.test( key || '' ) && h >= MIN && h <= MAX ? h : 0;
}

/**
 * Remembers a height (saved after a short pause, all heights at once).
 *
 * @param {string} key Field key.
 * @param {number} px  Height.
 */
export function rememberHeight( key, px ) {
	const h = Math.round( px );
	if ( ! KEY.test( key || '' ) || h < MIN || h > MAX ) {
		return;
	}
	const all = store();
	if ( Math.abs( ( Number( all[ key ] ) || 0 ) - h ) < 4 ) {
		return;
	}
	all[ key ] = h;
	if ( timer ) {
		clearTimeout( timer );
	}
	timer = setTimeout( () => {
		timer = null;
		apiFetch( {
			path: '/rooster-lms/v1/admin/ui-prefs',
			method: 'POST',
			data: { key: 'field_sizes', value: all },
		} ).catch( () => {} );
	}, 700 );
}

/**
 * Applies the saved height of a box and saves the height its user drags it to.
 *
 * @param {string} key Field key ('' = not remembered).
 * @param {Object} ref The box's ref.
 */
export function useRememberedHeight( key, ref ) {
	useEffect( () => {
		const el = ref.current;
		if ( ! el || ! KEY.test( key || '' ) ) {
			return undefined;
		}
		const saved = savedHeight( key );
		if ( saved ) {
			el.style.height = saved + 'px';
		}
		let start = 0;
		const down = () => {
			start = el.offsetHeight;
		};
		const up = () => {
			if ( start && Math.abs( el.offsetHeight - start ) >= 4 ) {
				rememberHeight( key, el.offsetHeight );
			}
			start = 0;
		};
		el.addEventListener( 'mousedown', down );
		el.ownerDocument.addEventListener( 'mouseup', up );
		return () => {
			el.removeEventListener( 'mousedown', down );
			el.ownerDocument.removeEventListener( 'mouseup', up );
		};
	}, [ key, ref ] );
}
