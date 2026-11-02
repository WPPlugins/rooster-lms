/**
 * W2 cb2: the persons shown with a course or a lesson (committee members, lecturers, guests …; R143
 * person-links/{target}/{id}): in order, each with a role and an optional label; added by searching the persons,
 * moved up and down, removed. Every change saves the whole set at once with the hash it was based on (another current
 * set answers 409 with the fresh set, shown at once). Showing a person gives them no rights. Used by Settings › Staff
 * and by the lesson editor's "Course builder" panel, so it takes a plain fetch ( {path, method, data} ) → Promise.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { kitClass } from '../../kit/chrome-kit';
import { Gap } from '../../kit/ui';

/**
 * A link row as the PUT takes it.
 *
 * @param {Object} l Link (R143 shape).
 * @return {Object} Row.
 */
export function rowOf( l ) {
	return {
		person_id: l.person_id,
		role_id: l.role_id || 0,
		label: l.label || '',
		starts_on: l.starts_on || null,
		ends_on: l.ends_on || null,
		state: l.state || 'active',
	};
}

/**
 * The editor.
 *
 * @param {Object}   props         Props.
 * @param {Function} props.fetch   ( {path, method?, data?} ) → Promise (apiFetch).
 * @param {string}   props.path    R143 path of the target.
 * @param {Object}   props.initial {links, hash} or null (then read).
 * @param {Array}    props.roles   [{value, label}].
 * @param {Function} [props.say]   ( message ) for screen readers.
 * @return {Element} Editor.
 */
export function PersonsLinks( {
	fetch,
	path,
	initial,
	roles,
	say = () => {},
} ) {
	const [ set, setSet ] = useState( initial );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ query, setQuery ] = useState( '' );
	const [ found, setFound ] = useState( [] );
	const timer = useRef( null );
	useEffect( () => {
		if ( ! set ) {
			fetch( { path } ).then( setSet, ( e ) =>
				setError( ( e && e.message ) || '' )
			);
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- read once.
	}, [ path ] );
	useEffect( () => () => clearTimeout( timer.current ), [] );
	const links = ( set && set.links ) || [];
	const put = ( rows, message ) => {
		setBusy( true );
		setError( '' );
		return fetch( {
			path,
			method: 'PUT',
			data: { persons: rows, expect: ( set && set.hash ) || '' },
		} )
			.then( ( answer ) => {
				setSet( answer );
				say( message );
			} )
			.catch( ( e ) => {
				if ( e && e.data && Array.isArray( e.data.links ) ) {
					setSet( { links: e.data.links, hash: e.data.hash } );
					setError(
						__(
							'Someone else changed this list meanwhile: you now see theirs.',
							'rooster-lms'
						)
					);
					return;
				}
				setError(
					( e && e.message ) ||
						__(
							'That did not save. Please try again.',
							'rooster-lms'
						)
				);
			} )
			.finally( () => setBusy( false ) );
	};
	const rows = () => links.map( rowOf );
	const search = ( q ) => {
		setQuery( q );
		clearTimeout( timer.current );
		if ( q.trim().length < 2 ) {
			setFound( [] );
			return;
		}
		timer.current = setTimeout( () => {
			fetch( {
				path:
					'/rooster-lms/v1/persons?per_page=10&search=' +
					encodeURIComponent( q.trim() ),
			} ).then(
				( answer ) =>
					setFound(
						( ( answer && answer.persons ) || [] ).filter(
							( p ) =>
								! links.some( ( l ) => l.person_id === p.id )
						)
					),
				() => setFound( [] )
			);
		}, 300 );
	};
	const nameOf = ( l ) =>
		( l.person && l.person.display_name ) || '#' + l.person_id;
	if ( ! set ) {
		return error ? (
			<p className="rl-cb-error" role="alert">
				{ error }
			</p>
		) : (
			<p className="rl-cb-muted">{ __( 'Loading…', 'rooster-lms' ) }</p>
		);
	}
	return (
		<div className="rl-persons-links" aria-busy={ busy || undefined }>
			{ links.length ? (
				<ol className="rl-persons-links__list">
					{ links.map( ( l, i ) => (
						<li
							key={ l.id || l.person_id }
							className="rl-persons-links__row"
						>
							<span className="rl-persons-links__name">
								{ nameOf( l ) }
							</span>
							<select
								className={ kitClass( 'rooster-lms-select' ) }
								value={ String( l.role_id || 0 ) }
								disabled={ busy }
								aria-label={ sprintf(
									/* translators: %s: person's name. */
									__( 'Role of %s', 'rooster-lms' ),
									nameOf( l )
								) }
								onChange={ ( e ) => {
									const next = rows();
									next[ i ] = {
										...next[ i ],
										role_id: Number( e.target.value ),
									};
									put(
										next,
										__( 'Role changed.', 'rooster-lms' )
									);
								} }
							>
								<option value="0">
									{ __( 'No role', 'rooster-lms' ) }
								</option>
								{ ( roles || [] ).map( ( r ) => (
									<option
										key={ r.value }
										value={ String( r.value ) }
									>
										{ r.label }
									</option>
								) ) }
							</select>
							<input
								className={ kitClass( 'rooster-lms-input' ) }
								defaultValue={ l.label || '' }
								maxLength={ 190 }
								disabled={ busy }
								placeholder={ __(
									'Label (optional)',
									'rooster-lms'
								) }
								aria-label={ sprintf(
									/* translators: %s: person's name. */
									__( 'Label of %s', 'rooster-lms' ),
									nameOf( l )
								) }
								onBlur={ ( e ) => {
									if (
										e.target.value.trim() !==
										( l.label || '' )
									) {
										const next = rows();
										next[ i ] = {
											...next[ i ],
											label: e.target.value.trim(),
										};
										put(
											next,
											__(
												'Label changed.',
												'rooster-lms'
											)
										);
									}
								} }
							/>
							{ 0 < i ? (
								<button
									type="button"
									className={ kitClass(
										'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost'
									) }
									disabled={ busy }
									aria-label={ __(
										'Move up',
										'rooster-lms'
									) }
									onClick={ () => {
										const next = rows();
										next.splice(
											i - 1,
											0,
											next.splice( i, 1 )[ 0 ]
										);
										put(
											next,
											__( 'Moved up.', 'rooster-lms' )
										);
									} }
								>
									↑
								</button>
							) : (
								<Gap size="sm" variant="ghost">
									↑
								</Gap>
							) }
							{ i < links.length - 1 ? (
								<button
									type="button"
									className={ kitClass(
										'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost'
									) }
									disabled={ busy }
									aria-label={ __(
										'Move down',
										'rooster-lms'
									) }
									onClick={ () => {
										const next = rows();
										next.splice(
											i + 1,
											0,
											next.splice( i, 1 )[ 0 ]
										);
										put(
											next,
											__( 'Moved down.', 'rooster-lms' )
										);
									} }
								>
									↓
								</button>
							) : (
								<Gap size="sm" variant="ghost">
									↓
								</Gap>
							) }
							<button
								type="button"
								className={ kitClass(
									'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost'
								) }
								disabled={ busy }
								onClick={ () =>
									put(
										rows().filter( ( r, n ) => n !== i ),
										__( 'Removed.', 'rooster-lms' )
									)
								}
							>
								{ __( 'Remove', 'rooster-lms' ) }
							</button>
						</li>
					) ) }
				</ol>
			) : (
				<p className="rl-cb-muted">
					{ __( 'Nobody is shown yet.', 'rooster-lms' ) }
				</p>
			) }
			<div className="rl-persons-links__add">
				<input
					type="search"
					className={ kitClass( 'rooster-lms-input' ) }
					value={ query }
					disabled={ busy }
					placeholder={ __(
						'Add a person: type a name…',
						'rooster-lms'
					) }
					aria-label={ __( 'Add a person', 'rooster-lms' ) }
					onChange={ ( e ) => search( e.target.value ) }
				/>
				{ found.length > 0 && (
					<ul className="rl-persons-links__found">
						{ found.map( ( p ) => (
							<li key={ p.id }>
								<button
									type="button"
									className={ kitClass(
										'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
									) }
									onClick={ () => {
										setFound( [] );
										setQuery( '' );
										put(
											[
												...rows(),
												{
													person_id: p.id,
													role_id: 0,
													label: '',
													starts_on: null,
													ends_on: null,
													state: 'active',
												},
											],
											sprintf(
												/* translators: %s: person's name. */
												__(
													'%s added.',
													'rooster-lms'
												),
												p.display_name
											)
										);
									} }
								>
									{ p.display_name }
								</button>
							</li>
						) ) }
					</ul>
				) }
			</div>
			{ error && (
				<p className="rl-cb-error" role="alert">
					{ error }
				</p>
			) }
		</div>
	);
}
