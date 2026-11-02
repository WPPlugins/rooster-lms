/**
 * SB-AR (STRUCTURE-BUILDER-PLAN §3a): the apparent root in the builder.
 *
 * - ApparentRootPath: when the tree opens at an apparent root unit (payload `apparent_root`), site administrators see
 *   the levels above it as a greyed, collapsed path (the organisation › the units above), with "Organisation
 *   settings". Everyone else gets nothing: the server sends the path to site administrators only.
 * - useApparentRootHeader(): the portal's apparent root (data-rl-ar on the portal) travels with the builder's REST
 *   calls in the header X-Rooster-Apparent-Root (an apiFetch middleware, registered once).
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { modelOf, useApi } from './panels/common';

let registered = false;

/**
 * Registers the apiFetch middleware once: requests to rooster-lms/v1 carry the portal's apparent root token.
 *
 * @param {Document} [doc] Document.
 * @return {boolean} Whether a token was found (and the middleware registered).
 */
export function registerApparentRootHeader( doc = document ) {
	const host =
		doc && doc.querySelector ? doc.querySelector( '[data-rl-ar]' ) : null;
	const token = host ? host.getAttribute( 'data-rl-ar' ) || '' : '';
	if ( registered || ! token ) {
		return false;
	}
	registered = true;
	apiFetch.use( ( options, next ) => {
		const target = String( options.path || options.url || '' );
		if ( ! target.includes( 'rooster-lms/v1' ) ) {
			return next( options );
		}
		return next( {
			...options,
			headers: {
				...( options.headers || {} ),
				'X-Rooster-Apparent-Root': token,
			},
		} );
	} );
	return true;
}

/**
 * The greyed path above the apparent root (site administrators only).
 *
 * @param {Object} props     Props.
 * @param {Object} props.api BuilderApi.
 * @return {?Element} Element.
 */
export default function ApparentRootPath( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const [ open, setOpen ] = useState( false );
	const ar = model && model.apparentRoot;
	const path = ar && Array.isArray( ar.path ) ? ar.path : [];
	if ( ! path.length ) {
		return null;
	}
	const names = path.map( ( step ) => String( step.name || '' ) );
	return (
		<div className="rl-ob-ar" data-rl-ar-path="1">
			<button
				type="button"
				className="rl-ob-ar__toggle"
				aria-expanded={ open ? 'true' : 'false' }
				onClick={ () => setOpen( ! open ) }
			>
				{ open
					? __( 'Levels above the apparent root', 'rooster-lms' )
					: sprintf(
							/* translators: %d: number of levels. */
							_n(
								'%d level above the apparent root (only administrators see it)',
								'%d levels above the apparent root (only administrators see them)',
								path.length,
								'rooster-lms'
							),
							path.length
					  ) }
			</button>
			{ open && (
				<ol
					className="rl-ob-ar__path"
					aria-label={ __(
						'Above the apparent root',
						'rooster-lms'
					) }
				>
					{ names.map( ( name, i ) => (
						<li key={ i } className="rl-ob-ar__step">
							{ name }
						</li>
					) ) }
				</ol>
			) }
			{ open && api && 'function' === typeof api.openPanel && (
				<button
					type="button"
					className="rl-ob-btn rl-ob-btn--sm rl-ob-btn--ghost rl-ob-ar__org"
					onClick={ () => api.openPanel( 'org' ) }
				>
					{ __( 'Organisation settings', 'rooster-lms' ) }
				</button>
			) }
		</div>
	);
}
