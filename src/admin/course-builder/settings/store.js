/**
 * W2 cb2: the Settings sections' data and writes (COURSE-BUILDER-PLAN §5.3, §5.4).
 *
 * - useSection( api, key ): a section's own read (R293 GET courses/{id}/builder/settings/{key}), loaded once per
 *   course and language and kept while the builder is open — and across openings (PERF-FINDINGS item 2, owner
 *   2026-10-19: "update it only when the user creates content in another language and/or switches languages"):
 *   every answer is also written to sessionStorage under the course, the language and the section, the next
 *   opening paints from that copy at once, and a copy is refreshed only by this page's own writes (saveGroup(),
 *   patch()), by a reload (Take theirs) or, as a safety net against another editor, by a background re-read when it
 *   is older than STALE_MS. Another language is another key: switching languages shows that language's copy when
 *   there is one and reads it once when there is none. prefetchSections() fills the sections not yet cached, one
 *   at a time, after the first section of a course has painted, so the other tabs open without a wait.
 * - saveGroup( api, write ): one field group's write through the builder's queue (instant save + Undo), with the
 *   group's `rev` (CB-D03: a stale write answers 409 and the shell offers Keep mine / Take theirs). W2 review C-9: the
 *   write's body and its Undo's carry the newest rev of the group this page knows when they are sent (bindRev(): the
 *   rev tracker of the curriculum, CB1-D02), so a write queued behind another of the same group is checked against
 *   the rev that write produced, and a 409 of the first stops the second too (it was sent without a rev before). The
 *   answer's `revs` replace the group's rev; "Take theirs" reloads the section.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { restPath } from '../contract';
import {
	bindRev,
	holdGroup,
	noteRead,
	pendingOf,
	resetRevs,
	seenRevs,
} from '../group-revs';

export { bindRev, holdGroup, noteRead, seenRevs };

/** Section data by course, language and section (kept while the builder is open). */
const cache = new Map();

/** The sessionStorage prefix of the persistent copies (bump the version when a section's shape changes). */
const STORE_PREFIX = 'rl-cb:1:';

/** A persistent copy older than this is re-read in the background when shown (another editor may have saved). */
export const STALE_MS = 10 * 60 * 1000;

/** The free sections with a read of their own (the ones useSection() serves); add-ons prefetch theirs themselves. */
export const PREFETCH_SECTIONS = Object.freeze( [
	'main',
	'access',
	'prerequisites',
	'certificate',
	'page',
	'staff',
	'links',
	'live',
	'exams',
	'connections',
] );

/** The courses (course:lang) whose sections were prefetched in this page. */
const prefetched = new Set();

/**
 * The browser's session storage, or null (private mode, quota, tests without a window).
 *
 * @return {Storage|null} Storage.
 */
function storage() {
	try {
		return 'undefined' !== typeof window && window.sessionStorage
			? window.sessionStorage
			: null;
	} catch ( e ) {
		return null;
	}
}

/**
 * The persistent copy of a section, or null.
 *
 * @param {string} key Cache key.
 * @return {{data: Object, at: number}|null} Copy.
 */
function stored( key ) {
	const s = storage();
	if ( ! s ) {
		return null;
	}
	try {
		const raw = s.getItem( STORE_PREFIX + key );
		const copy = raw ? JSON.parse( raw ) : null;
		return copy && copy.data && 'number' === typeof copy.at ? copy : null;
	} catch ( e ) {
		return null;
	}
}

/**
 * Keeps a section's data in the page cache and in the persistent copy.
 *
 * @param {string} key  Cache key.
 * @param {Object} data Data.
 */
export function remember( key, data ) {
	cache.set( key, data );
	const s = storage();
	if ( ! s ) {
		return;
	}
	try {
		s.setItem(
			STORE_PREFIX + key,
			JSON.stringify( { at: Date.now(), data } )
		);
	} catch ( e ) {
		// Quota or a blocked storage: the page cache is enough.
	}
}

/**
 * Whether a section is known (page cache or persistent copy).
 *
 * @param {Object} api     CourseBuilderApi.
 * @param {string} section Section.
 * @return {boolean} Known.
 */
export function hasSection( api, section ) {
	const key = sectionKey( api, section );
	return cache.has( key ) || null !== stored( key );
}

/**
 * Reads the sections of a course and language that are not cached yet, one after the other, so every tab opens
 * without a wait after the first one painted. Runs once per course and language in a page; a failed read is left
 * to the tab's own loader.
 *
 * @param {Object}   api  CourseBuilderApi.
 * @param {string[]} keys Section keys (PREFETCH_SECTIONS by default).
 * @return {Promise<number>} The number of sections read.
 */
export function prefetchSections( api, keys = PREFETCH_SECTIONS ) {
	const mark =
		api.course.id + ':' + ( ( api.lang && api.lang.current ) || '' );
	if ( prefetched.has( mark ) ) {
		return Promise.resolve( 0 );
	}
	prefetched.add( mark );
	const missing = keys.filter( ( k ) => ! hasSection( api, k ) );
	let read = 0;
	return missing
		.reduce(
			( chain, section ) =>
				chain.then( () =>
					api
						.rest(
							coursePath( api, '/builder/settings/' + section )
						)
						.then( ( data ) => {
							remember( sectionKey( api, section ), data );
							noteRead( api, data && data.revs );
							read++;
						} )
						.catch( () => null )
				),
			Promise.resolve()
		)
		.then( () => read );
}

/**
 * The cache key of a section.
 *
 * @param {Object} api     CourseBuilderApi.
 * @param {string} section Section.
 * @return {string} Key.
 */
export function sectionKey( api, section ) {
	return (
		api.course.id +
		':' +
		( ( api.lang && api.lang.current ) || '' ) +
		':' +
		section
	);
}

/**
 * The REST path of a course route of the builder.
 *
 * @param {Object} api  CourseBuilderApi.
 * @param {string} rest Path after /courses/{id}.
 * @return {string} Path.
 */
export function coursePath( api, rest ) {
	return '/rooster-lms/v1/courses/' + api.course.id + rest;
}

/**
 * A section's data.
 *
 * @param {Object} api     CourseBuilderApi.
 * @param {string} section Section key.
 * @return {{data: Object|null, error: string, reload: Function, patch: Function, set: Function}} State.
 */
export function useSection( api, section ) {
	const key = sectionKey( api, section );
	const [ state, setState ] = useState( () => {
		let data = cache.get( key ) || null;
		if ( ! data ) {
			// The persistent copy paints at once; stale() below decides whether it is re-read in the background.
			const copy = stored( key );
			if ( copy ) {
				data = copy.data;
				cache.set( key, data );
				noteRead( api, data && data.revs );
			}
		}
		return { data, error: '' };
	} );
	const alive = useRef( true );
	useEffect( () => () => ( alive.current = false ), [] );
	const reload = useCallback(
		() =>
			api.rest( coursePath( api, '/builder/settings/' + section ) ).then(
				( data ) => {
					remember( key, data );
					noteRead( api, data && data.revs );
					if ( alive.current ) {
						setState( { data, error: '' } );
					}
					return data;
				},
				( e ) => {
					if ( alive.current ) {
						setState( ( s ) => ( {
							...s,
							error:
								( e && e.message ) ||
								__(
									'The site did not answer. Check your connection.',
									'rooster-lms'
								),
						} ) );
					}
				}
			),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- one loader per key.
		[ key ]
	);
	useEffect( () => {
		if ( ! cache.has( key ) ) {
			reload();
			return;
		}
		// A persistent copy older than STALE_MS: shown already, re-read in the background (another editor may have
		// saved meanwhile; this page's own saves refresh the copy as they go).
		const copy = stored( key );
		if ( copy && Date.now() - copy.at > STALE_MS ) {
			reload();
		}
	}, [ key, reload ] );
	const patch = useCallback(
		( fn ) =>
			setState( ( s ) => {
				const data = fn( s.data || {} );
				remember( key, data );
				return { ...s, data };
			} ),
		[ key ]
	);
	return { ...state, reload, patch };
}

/**
 * Forgets the cached sections (tests, a language change keeps them by key).
 */
export function forgetSections() {
	cache.clear();
	prefetched.clear();
	resetRevs();
	const s = storage();
	if ( ! s ) {
		return;
	}
	try {
		for ( let i = s.length - 1; i >= 0; i-- ) {
			const k = s.key( i );
			if ( k && 0 === k.indexOf( STORE_PREFIX ) ) {
				s.removeItem( k );
			}
		}
	} catch ( e ) {
		// Nothing to forget.
	}
}

/**
 * Merges new revs into a data object.
 *
 * @param {Object} data Data.
 * @param {Object} revs Revs.
 * @return {Object} Data.
 */
export function withRevs( data, revs ) {
	return revs ? { ...data, revs: { ...( data.revs || {} ), ...revs } } : data;
}

/**
 * The data's rev of a group, or '' while another write of the group is on its way (writes bind their bodies with
 * bindRev() instead, which then follows that write's answer).
 *
 * @param {Object} revs  Revs.
 * @param {string} group Group.
 * @return {string} Rev.
 */
export function revFor( revs, group ) {
	if ( ! group || pendingOf( group ) > 0 ) {
		return '';
	}
	return ( revs && revs[ group ] ) || '';
}

/**
 * Saves one field group.
 *
 * @param {Object}   api          CourseBuilderApi.
 * @param {Object}   w            Write.
 * @param {string}   w.label      Step name (Undo names it).
 * @param {string}   w.path       REST path (without lang).
 * @param {string}   [w.method]   Method (PATCH).
 * @param {Object}   w.data       Body.
 * @param {Object}   [w.old]      Body that puts the old value back (absent: no Undo).
 * @param {string}   [w.group]    Field group (its rev is sent).
 * @param {Object}   [w.revs]     Current revs.
 * @param {Function} w.set        ( body ) puts a body's values into the local state.
 * @param {Function} [w.onRevs]   ( revs ) after an answer.
 * @param {Function} [w.onAnswer] ( answer ) after the write answered.
 * @param {Function} [w.reload]   After "Take theirs".
 * @param {string}   [w.coalesce] Coalesce key (typing).
 * @param {boolean}  [w.toast]    A destructive step: an Undo toast.
 * @param {string}   [w.tab]      Tab whose data the write changes (settings).
 * @return {Promise} The answer (null after "Take theirs").
 */
export function saveGroup( api, w ) {
	const method = w.method || 'PATCH';
	const path = restPath( w.path, api.lang );
	const body = bindRev( api, w.group, w.revs, w.data );
	const done = holdGroup( w.group );
	w.set( w.data );
	return api
		.save( {
			label: w.label,
			method,
			path,
			data: body,
			tab: w.tab || 'settings',
			toast: !! w.toast,
			coalesce: w.coalesce,
			undo: w.old
				? { method, path, data: bindRev( api, w.group, null, w.old ) }
				: undefined,
			revert: w.old
				? ( answer ) => {
						w.set( w.old );
						if ( answer && answer.revs ) {
							seenRevs( api, answer.revs );
							if ( w.onRevs ) {
								w.onRevs( answer.revs );
							}
						}
				  }
				: undefined,
			apply: ( answer ) => {
				if ( answer && answer.revs ) {
					seenRevs( api, answer.revs );
					if ( w.onRevs ) {
						w.onRevs( answer.revs );
					}
				}
				if ( w.onAnswer ) {
					w.onAnswer( answer );
				}
			},
		} )
		.then(
			( answer ) => {
				done();
				if ( null === answer && w.reload ) {
					w.reload();
				}
				return answer;
			},
			( e ) => {
				done();
				if ( undefined !== w.old ) {
					w.set( w.old );
				}
				throw e;
			}
		);
}

/**
 * The language state of the builder: whether another language than the default is shown.
 *
 * @param {Object} api CourseBuilderApi.
 * @return {boolean} Translating.
 */
export function translating( api ) {
	return (
		!! api.lang &&
		!! api.lang.current &&
		api.lang.current !== api.lang.default
	);
}
