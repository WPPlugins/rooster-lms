/**
 * AP-3: the organisation switcher beyond its list. wp-admin lists a site administrator's first organisations in the
 * top bar's switcher (OrgTabs::BUILDER_ORGS); when the site has more (boot.orgsMore), a search box beside it asks the
 * organisations route (R-orgs `?search=`, LIMIT at a time) and the switcher shows what it found, the organisation on
 * screen kept first. Choosing one opens its Structure tab (boot.orgsUrl, "%d" = the organisation's ID). F4 (AP fix
 * round): while the page's lists start at the apparent root (boot.arBranch), the search asks for that branch too
 * (rl_ar=branch), so it finds what the switcher lists.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { kitClass } from '../kit/chrome-kit';

/**
 * Characters typed before the search runs.
 */
export const MIN_CHARS = 2;

/**
 * Organisations one search shows.
 */
export const LIMIT = 20;

/**
 * Milliseconds the search waits after the last key.
 */
export const DELAY = 250;

/**
 * apiFetch, loaded when a search first runs (the top bar renders without it; the bundle has it already).
 *
 * @param {Object} args apiFetch's arguments.
 * @return {Promise<*>} The answer.
 */
function lazyFetch( args ) {
	return import( '@wordpress/api-fetch' ).then( ( m ) =>
		( m.default || m )( args )
	);
}

/**
 * The organisations route's search path.
 *
 * @param {string}  term   What to search.
 * @param {boolean} branch Whether the page's lists start at the apparent root (boot.arBranch).
 * @return {string} Path.
 */
export function searchPath( term, branch = false ) {
	return (
		'/rooster-lms/v1/orgs?search=' +
		encodeURIComponent( term ) +
		'&per_page=' +
		LIMIT +
		( branch ? '&rl_ar=branch' : '' )
	);
}

/**
 * The address of an organisation's Structure tab from the boot's template.
 *
 * @param {string} template boot.orgsUrl ("%d" = the ID).
 * @param {number} id       Organisation.
 * @return {string} Address ('' without a template).
 */
export function orgUrl( template, id ) {
	return template
		? String( template ).replace( '%d', String( Number( id ) || 0 ) )
		: '';
}

/**
 * Searches the organisations (the organisations route, LIMIT of them): [{id, name, url}], or null when no search
 * applies (no more organisations than the list, or fewer than MIN_CHARS characters). A failed request finds none.
 *
 * @param {Object}   boot    The builder's boot (orgsMore, orgsUrl).
 * @param {string}   text    What was typed.
 * @param {Function} fetcher apiFetch (tests; else loaded on first use).
 * @return {Promise<Array|null>} The organisations found.
 */
export function searchOrgs( boot, text, fetcher = lazyFetch ) {
	const term = String( text || '' ).trim();
	if ( ! boot || ! boot.orgsMore || term.length < MIN_CHARS ) {
		return Promise.resolve( null );
	}
	return Promise.resolve(
		fetcher( { path: searchPath( term, !! boot.arBranch ) } )
	)
		.then( ( body ) =>
			( ( body && body.items ) || [] ).map( ( o ) => ( {
				id: Number( o.id ),
				name: String( o.label || o.name || '' ),
				url: orgUrl( boot.orgsUrl, o.id ),
			} ) )
		)
		.catch( () => [] );
}

/**
 * The switcher's options: the organisations found (when a search ran), the one on screen first when they lack it;
 * else the boot's list.
 *
 * @param {Array}      orgs  The boot's list.
 * @param {Array|null} found What the search found (null = no search).
 * @param {Object}     org   The organisation on screen ({id, name}).
 * @return {Array} Options.
 */
export function withCurrent( orgs, found, org ) {
	if ( ! Array.isArray( found ) ) {
		return orgs;
	}
	const id = Number( org && org.id );
	if ( ! id || found.some( ( o ) => Number( o.id ) === id ) ) {
		return found;
	}
	const mine = orgs.find( ( o ) => Number( o.id ) === id ) || {
		id,
		name: String( ( org && org.name ) || '' ),
		url: '',
	};
	return [ mine, ...found ];
}

/**
 * The search's state for the top bar: [text, setText, found].
 *
 * @param {Object} boot The builder's boot.
 * @return {Array} [ text, setText, found (Array|null) ].
 */
export function useOrgSearch( boot ) {
	const [ text, setText ] = useState( '' );
	const [ found, setFound ] = useState( null );
	const more = !! ( boot && boot.orgsMore );
	useEffect( () => {
		if ( ! more ) {
			return undefined;
		}
		let live = true;
		const timer = setTimeout( () => {
			searchOrgs( boot, text ).then( ( list ) => {
				if ( live ) {
					setFound( list );
				}
			} );
		}, DELAY );
		return () => {
			live = false;
			clearTimeout( timer );
		};
	}, [ boot, more, text ] );
	return [ text, setText, found ];
}

/**
 * The search box beside the switcher, with a polite status of what it found.
 *
 * @param {Object}     props          Props.
 * @param {string}     props.text     What was typed.
 * @param {Function}   props.onChange ( text ).
 * @param {Array|null} props.found    What the search found (null = no search).
 * @return {Element} Search box.
 */
export function OrgFinder( { text, onChange, found } ) {
	let status = '';
	if ( Array.isArray( found ) ) {
		status = found.length
			? sprintf(
					/* translators: %d: number of organisations a search found. */
					_n(
						'%d organisation found',
						'%d organisations found',
						found.length,
						'rooster-lms'
					),
					found.length
			  )
			: __( 'No organisation found', 'rooster-lms' );
	}
	return (
		<span className="rl-obp-topbar__orgfind">
			<input
				type="search"
				className={ kitClass(
					'rooster-lms-input rl-obp-topbar__search'
				) }
				aria-label={ __( 'Find an organisation', 'rooster-lms' ) }
				placeholder={ __( 'Find an organisation…', 'rooster-lms' ) }
				value={ text }
				onChange={ ( e ) => onChange( e.target.value ) }
			/>
			<span
				className="screen-reader-text"
				role="status"
				aria-live="polite"
			>
				{ status }
			</span>
		</span>
	);
}
