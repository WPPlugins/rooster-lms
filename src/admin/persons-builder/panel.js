/**
 * PE-B: the "Committees and profiles" tab («Επιτροπές και προφίλ») of an organisation or unit node in the structure
 * builder (PERSONS-PLAN §3.4, PE-D02 display only; design/PERSONS-CONTRACT.md §9). Two sections:
 *
 * - Committees («Επιτροπές») the node owns (R140): add (name + committee type, R140 POST), rename and order (R141
 *   PATCH), and open one to edit its members in their order with roles (R141 GET, R142 PUT);
 * - Persons linked here: the persons allocated directly to the organisation or unit, with roles and order (R143 GET /
 *   PUT), e.g. the teachers of Year 2 (owner, 2026-10-17).
 *
 * Every change of a list is ONE replace of that list with the hash read (`expect`): a 409 rooster_lms_conflict
 * answers the fresh set, which the panel shows with a notice (nothing is overwritten silently). Order is edited with
 * Move up / Move down buttons and announced (wp.a11y through BuilderApi.announce). Nothing here grants access: the
 * help line says so. Rooster One classes only (rooster-lms-button, -badge, -input, -select, -notice) plus our own
 * rl-pb-* layout (panel.scss); on a chrome screen (UI-PLAN Phase 4's tail) the admin chrome kit's own markup instead
 * (kit/chrome-kit.js: its buttons, badges, inputs, selects, notices and field rows).
 */
import {
	useEffect,
	useMemo,
	useRef,
	useState,
	useId,
} from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { createClient, isSetConflict } from './rest';
import {
	addPerson,
	currentRoles,
	groupLinks,
	hasCurrent,
	initials,
	isCurrent,
	moveItem,
	removeItem,
	setRole,
	toId,
	toRows,
} from './links';
import { targetOf } from './register';
import { chromeUi, kitClass } from '../kit/chrome-kit';
import { FieldBox, FieldGroup, Notice as KitNotice } from '../kit/ui';

/**
 * Joins class names.
 *
 * @param {...*} names Names.
 * @return {string} Classes.
 */
function cx( ...names ) {
	return names.filter( Boolean ).join( ' ' );
}

/**
 * A Rooster One button.
 *
 * @param {Object} props           Props.
 * @param {string} [props.variant] outline | ghost | primary | destructive.
 * @param {*}      props.children  Content.
 * @return {Element} Button.
 */
function Button( { variant = 'outline', children, ...rest } ) {
	return (
		<button
			type="button"
			className={ kitClass(
				cx(
					'rooster-lms-button',
					'rooster-lms-button--sm',
					'rooster-lms-button--' + variant,
					'rl-pb-btn'
				)
			) }
			{ ...rest }
		>
			{ children }
		</button>
	);
}

/**
 * A notice (an error is an alert, the rest a status).
 *
 * @param {Object} props          Props.
 * @param {string} props.tone     info | warning | destructive.
 * @param {*}      props.children Content.
 * @return {Element|null} Notice.
 */
function Notice( { tone, children } ) {
	if ( ! children ) {
		return null;
	}
	if ( chromeUi() ) {
		return <KitNotice tone={ tone }>{ children }</KitNotice>;
	}
	return (
		<p
			className={ cx(
				'rooster-lms-notice',
				'rooster-lms-notice--' + tone,
				'rl-pb-notice'
			) }
			role={ 'destructive' === tone ? 'alert' : 'status' }
		>
			{ children }
		</p>
	);
}

/**
 * The translated text of a REST error.
 *
 * @param {*} error apiFetch's rejection.
 * @return {string} Text.
 */
export function errorText( error ) {
	if ( error && 'string' === typeof error.message && '' !== error.message ) {
		return error.message;
	}
	return __( 'The change could not be saved. Try again.', 'rooster-lms' );
}

/**
 * An address of the admin screens with one argument set (the committee or the person to open); '' without a base.
 *
 * @param {string} base  Base URL ('' = none).
 * @param {string} key   Argument.
 * @param {number} value ID.
 * @return {string} URL.
 */
export function adminLink( base, key, value ) {
	if ( ! base || ! value ) {
		return '';
	}
	try {
		const url = new URL( base, window.location.href );
		url.searchParams.set( key, String( value ) );
		return url.toString();
	} catch ( e ) {
		return '';
	}
}

/**
 * The photo or the initials circle of a person.
 *
 * @param {Object} props        Props.
 * @param {Object} props.person {display_name, photo_url}.
 * @return {Element} Avatar.
 */
function Avatar( { person } ) {
	const url = person && person.photo_url;
	if ( url ) {
		return (
			<img
				className="rl-pb-avatar"
				src={ url }
				alt=""
				width="32"
				height="32"
				loading="lazy"
			/>
		);
	}
	return (
		<span
			className="rl-pb-avatar rl-pb-avatar--initials"
			aria-hidden="true"
		>
			{ initials( person && person.display_name ) }
		</span>
	);
}

/**
 * The name of a row's role: its label, else the role's name (vocabulary, else the answer's role_name); '' for none.
 *
 * @param {Object}              row   Row.
 * @param {Map<number, string>} names Role names by ID.
 * @return {string} Name.
 */
export function roleText( row, names ) {
	if ( row.label ) {
		return row.label;
	}
	const id = toId( row.role_id );
	if ( ! id ) {
		return '';
	}
	return names.get( id ) || row.role_name || '';
}

/**
 * The persons of one target (a node or a committee) with roles and order: the list, the search, the quick create.
 *
 * @param {Object}   props           Props.
 * @param {string}   props.title     Section heading.
 * @param {string}   [props.help]    Help line.
 * @param {Function} props.load      () → Promise<{hash, links|members}>.
 * @param {Function} props.save      ( rows, expect ) → Promise<set>.
 * @param {Function} [props.onSaved] ( items ) after a save (counts).
 * @param {Array}    props.roles     Roles [{id, name}].
 * @param {Object}   props.client    REST client.
 * @param {Object}   props.boot      Boot.
 * @param {Object}   props.links     Admin bases {person, committee}.
 * @param {Function} props.announce  ( message ).
 * @param {string}   props.emptyText Empty list text.
 * @param {number}   [props.level]   Heading level (3).
 * @return {Element} Editor.
 */
export function LinkEditor( {
	title,
	help,
	load,
	save,
	onSaved,
	roles,
	client,
	boot,
	links,
	announce,
	emptyText,
	level = 3,
} ) {
	const id = useId();
	const [ state, setState ] = useState( {
		status: 'loading',
		items: [],
		hash: '',
	} );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );
	const [ focus, setFocus ] = useState( null );
	const [ query, setQuery ] = useState( '' );
	const [ results, setResults ] = useState( null );
	const [ newRole, setNewRole ] = useState( 0 );
	const [ given, setGiven ] = useState( '' );
	const [ family, setFamily ] = useState( '' );
	const listRef = useRef( null );
	const names = useMemo(
		() =>
			new Map(
				( roles || [] ).map( ( r ) => [ toId( r.id ), r.name || '' ] )
			),
		[ roles ]
	);
	const Heading = 'h' + Math.min( 6, Math.max( 2, level ) );

	useEffect( () => {
		let live = true;
		load()
			.then( ( set ) => {
				if ( live ) {
					setState( {
						status: 'ready',
						items: groupLinks(
							( set && ( set.links || set.members ) ) || []
						),
						hash: ( set && set.hash ) || '',
					} );
				}
			} )
			.catch( ( e ) => {
				if ( live ) {
					setState( { status: 'error', items: [], hash: '' } );
					setError( errorText( e ) );
				}
			} );
		return () => {
			live = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once: the editor is keyed by its target.
	}, [] );

	useEffect( () => {
		// After the save: the buttons are disabled while it runs (a disabled button loses the focus).
		if ( ! focus || busy || ! listRef.current ) {
			return;
		}
		const row = listRef.current.querySelector(
			'[data-person="' + focus.personId + '"]'
		);
		const buttons = row
			? Array.from(
					row.querySelectorAll( '[data-act="' + focus.act + '"]' )
			  ).concat( Array.from( row.querySelectorAll( '[data-act]' ) ) )
			: [];
		const target = buttons.find( ( b ) => ! b.disabled );
		if ( target ) {
			target.focus();
		}
		setFocus( null );
	}, [ focus, state.items, busy ] );

	const nameOf = ( item ) =>
		( item.person && item.person.display_name ) ||
		sprintf(
			/* translators: %d: a person's ID. */
			__( 'Person %d', 'rooster-lms' ),
			item.personId
		);

	const commit = ( next, message ) => {
		const before = state;
		setState( { ...state, items: next } );
		setBusy( true );
		setError( '' );
		setNotice( '' );
		return save( toRows( next ), before.hash )
			.then( ( set ) => {
				const items = groupLinks(
					( set && ( set.links || set.members ) ) || []
				);
				setState( {
					status: 'ready',
					items,
					hash: ( set && set.hash ) || '',
				} );
				if ( onSaved ) {
					onSaved( items );
				}
				if ( message ) {
					announce( message );
				}
				return true;
			} )
			.catch( ( e ) => {
				if ( isSetConflict( e ) ) {
					const items = groupLinks( e.data.links );
					setState( {
						status: 'ready',
						items,
						hash: e.data.hash || '',
					} );
					const text = __(
						'Someone else changed this list since you opened it. It now shows their changes: make your change again.',
						'rooster-lms'
					);
					setNotice( text );
					announce( text );
				} else {
					setState( before );
					setError( errorText( e ) );
				}
				return false;
			} )
			.finally( () => setBusy( false ) );
	};

	const move = ( index, delta ) => {
		const item = state.items[ index ];
		const next = moveItem( state.items, index, delta );
		if ( next === state.items ) {
			return;
		}
		setFocus( {
			personId: item.personId,
			act: delta < 0 ? 'up' : 'down',
		} );
		commit(
			next,
			sprintf(
				/* translators: 1: a person's name, 2: the new position, 3: how many persons. */
				__( '%1$s moved to position %2$d of %3$d.', 'rooster-lms' ),
				nameOf( item ),
				index + delta + 1,
				next.length
			)
		);
	};

	const remove = ( index ) => {
		const item = state.items[ index ];
		const neighbour =
			state.items[ index + 1 ] || state.items[ index - 1 ] || null;
		if ( neighbour ) {
			setFocus( { personId: neighbour.personId, act: 'remove' } );
		}
		commit(
			removeItem( state.items, index ),
			sprintf(
				/* translators: %s: a person's name. */
				__( '%s removed from this list.', 'rooster-lms' ),
				nameOf( item )
			)
		);
	};

	const role = ( index, roleId, on ) => {
		const item = state.items[ index ];
		const next = setRole( state.items, index, roleId, on );
		if ( next === state.items ) {
			return;
		}
		setFocus( { personId: item.personId, act: 'role' } );
		const roleName = names.get( toId( roleId ) ) || '';
		commit(
			next,
			on
				? sprintf(
						/* translators: 1: a role (Chair…), 2: a person's name. */
						__( '%1$s added to %2$s.', 'rooster-lms' ),
						roleName,
						nameOf( item )
				  )
				: sprintf(
						/* translators: 1: a role (Chair…), 2: a person's name. */
						__( '%1$s removed from %2$s.', 'rooster-lms' ),
						roleName,
						nameOf( item )
				  )
		);
	};

	const add = ( person ) => {
		const next = addPerson( state.items, person, newRole );
		if ( next === state.items ) {
			return Promise.resolve( false );
		}
		return commit(
			next,
			sprintf(
				/* translators: %s: a person's name. */
				__( '%s added to this list.', 'rooster-lms' ),
				person.display_name || ''
			)
		);
	};

	const search = ( event ) => {
		event.preventDefault();
		const text = query.trim();
		if ( '' === text ) {
			setResults( null );
			return;
		}
		setError( '' );
		client
			.searchPersons( text )
			.then( ( answer ) => {
				const list = ( answer && answer.persons ) || [];
				setResults( list );
				announce(
					sprintf(
						/* translators: %d: how many persons were found. */
						_n(
							'%d person found.',
							'%d persons found.',
							list.length,
							'rooster-lms'
						),
						list.length
					)
				);
			} )
			.catch( ( e ) => setError( errorText( e ) ) );
	};

	const create = ( event ) => {
		event.preventDefault();
		if ( '' === family.trim() ) {
			setError( __( 'Enter at least the family name.', 'rooster-lms' ) );
			return;
		}
		setBusy( true );
		setError( '' );
		client
			.createPerson( {
				given_name: given.trim(),
				family_name: family.trim(),
				org_id: boot.orgId,
			} )
			.then( ( person ) => {
				setGiven( '' );
				setFamily( '' );
				setBusy( false );
				return add( person );
			} )
			.catch( ( e ) => {
				setBusy( false );
				setError( errorText( e ) );
			} );
	};

	const here = new Set( state.items.map( ( item ) => item.personId ) );

	return (
		<section className="rl-pb-sec" aria-labelledby={ id + '-h' }>
			<Heading className="rl-pb-sec__title" id={ id + '-h' }>
				{ title }
			</Heading>
			{ help && <p className="rl-pb-help">{ help }</p> }
			<Notice tone="destructive">{ error }</Notice>
			<Notice tone="warning">{ notice }</Notice>
			{ 'loading' === state.status && (
				<p className="rl-pb-muted">
					{ __( 'Loading…', 'rooster-lms' ) }
				</p>
			) }
			{ 'ready' === state.status && 0 === state.items.length && (
				<p className="rl-pb-muted">{ emptyText }</p>
			) }
			{ state.items.length > 0 && (
				<ol className="rl-pb-list" ref={ listRef } aria-busy={ busy }>
					{ state.items.map( ( item, index ) => {
						const name = nameOf( item );
						const current = hasCurrent( item );
						const used = currentRoles( item );
						const shown = item.rows.filter(
							( row ) =>
								isCurrent( row ) && roleText( row, names )
						);
						const draft =
							item.person &&
							item.person.state &&
							'published' !== item.person.state;
						const edit = adminLink(
							links.person,
							'person',
							item.personId
						);
						return (
							<li
								key={ item.personId }
								className="rl-pb-item"
								data-person={ item.personId }
							>
								<Avatar person={ item.person } />
								<div className="rl-pb-item__body">
									<p className="rl-pb-item__name">
										{ edit ? (
											<a href={ edit }>{ name }</a>
										) : (
											name
										) }
										{ draft && (
											<span
												className={ kitClass(
													'rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--warning'
												) }
											>
												{ __( 'Draft', 'rooster-lms' ) }
											</span>
										) }
									</p>
									<p className="rl-pb-item__roles">
										{ shown.map( ( row ) => (
											<span
												key={
													'r' +
													toId( row.role_id ) +
													row.label
												}
												className={ kitClass(
													'rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--secondary rl-pb-role'
												) }
											>
												{ roleText( row, names ) }
												{ toId( row.role_id ) > 0 && (
													<button
														type="button"
														className="rl-pb-role__remove"
														data-act="role"
														disabled={ busy }
														aria-label={ sprintf(
															/* translators: 1: a role (Chair…), 2: a person's name. */
															__(
																'Remove the role %1$s of %2$s',
																'rooster-lms'
															),
															roleText(
																row,
																names
															),
															name
														) }
														onClick={ () =>
															role(
																index,
																row.role_id,
																false
															)
														}
													>
														<span aria-hidden="true">
															×
														</span>
													</button>
												) }
											</span>
										) ) }
										{ ! current && (
											<span className="rl-pb-muted">
												{ __(
													'Former member',
													'rooster-lms'
												) }
											</span>
										) }
									</p>
									<div className="rl-pb-item__actions">
										{ current && roles.length > 0 && (
											<select
												className={ kitClass(
													'rooster-lms-select rl-pb-select'
												) }
												data-act="role"
												value=""
												disabled={ busy }
												aria-label={ sprintf(
													/* translators: %s: a person's name. */
													__(
														'Add a role for %s',
														'rooster-lms'
													),
													name
												) }
												onChange={ ( e ) =>
													role(
														index,
														Number(
															e.target.value
														),
														true
													)
												}
											>
												<option value="">
													{ __(
														'Add a role…',
														'rooster-lms'
													) }
												</option>
												{ roles
													.filter(
														( r ) =>
															! used.includes(
																toId( r.id )
															)
													)
													.map( ( r ) => (
														<option
															key={ r.id }
															value={ r.id }
														>
															{ r.name }
														</option>
													) ) }
											</select>
										) }
										<Button
											variant="ghost"
											data-act="up"
											disabled={ busy || 0 === index }
											aria-label={ sprintf(
												/* translators: %s: a person's name. */
												__(
													'Move %s up',
													'rooster-lms'
												),
												name
											) }
											onClick={ () => move( index, -1 ) }
										>
											{ __( 'Move up', 'rooster-lms' ) }
										</Button>
										<Button
											variant="ghost"
											data-act="down"
											disabled={
												busy ||
												index === state.items.length - 1
											}
											aria-label={ sprintf(
												/* translators: %s: a person's name. */
												__(
													'Move %s down',
													'rooster-lms'
												),
												name
											) }
											onClick={ () => move( index, 1 ) }
										>
											{ __( 'Move down', 'rooster-lms' ) }
										</Button>
										<Button
											variant="ghost"
											data-act="remove"
											disabled={ busy }
											aria-label={ sprintf(
												/* translators: %s: a person's name. */
												__(
													'Remove %s from this list',
													'rooster-lms'
												),
												name
											) }
											onClick={ () => remove( index ) }
										>
											{ __( 'Remove', 'rooster-lms' ) }
										</Button>
									</div>
								</div>
							</li>
						);
					} ) }
				</ol>
			) }
			{ 'error' !== state.status && (
				<div className="rl-pb-add">
					<form
						className="rl-pb-form"
						onSubmit={ search }
						role="search"
					>
						<FieldBox
							bare
							label={ __(
								'Find a person to add',
								'rooster-lms'
							) }
							htmlFor={ id + '-q' }
						>
							<div className="rl-pb-form__row">
								<input
									id={ id + '-q' }
									type="search"
									className={ kitClass(
										'rooster-lms-input'
									) }
									value={ query }
									placeholder={ __(
										'Search by name',
										'rooster-lms'
									) }
									onChange={ ( e ) =>
										setQuery( e.target.value )
									}
								/>
								{ roles.length > 0 && (
									<select
										className={ kitClass(
											'rooster-lms-select rl-pb-select'
										) }
										value={ newRole }
										aria-label={ __(
											'Role of the person you add (optional)',
											'rooster-lms'
										) }
										onChange={ ( e ) =>
											setNewRole( toId( e.target.value ) )
										}
									>
										<option value={ 0 }>
											{ __( 'No role', 'rooster-lms' ) }
										</option>
										{ roles.map( ( r ) => (
											<option key={ r.id } value={ r.id }>
												{ r.name }
											</option>
										) ) }
									</select>
								) }
								<button
									type="submit"
									className={ kitClass(
										'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline rl-pb-btn'
									) }
								>
									{ __( 'Search', 'rooster-lms' ) }
								</button>
							</div>
						</FieldBox>
					</form>
					{ null !== results && 0 === results.length && (
						<p className="rl-pb-muted">
							{ __( 'No person matches.', 'rooster-lms' ) }
						</p>
					) }
					{ null !== results && results.length > 0 && (
						<ul
							className="rl-pb-results"
							aria-label={ __( 'Search results', 'rooster-lms' ) }
						>
							{ results.map( ( person ) => {
								const pid = toId( person.id );
								const inList = here.has( pid );
								return (
									<li key={ pid } className="rl-pb-result">
										<Avatar person={ person } />
										<span className="rl-pb-result__who">
											<span className="rl-pb-item__name">
												{ person.display_name }
											</span>
											{ person.headline && (
												<span className="rl-pb-muted">
													{ person.headline }
												</span>
											) }
										</span>
										<Button
											disabled={
												busy || ( inList && ! newRole )
											}
											aria-label={ sprintf(
												/* translators: %s: a person's name. */
												__( 'Add %s', 'rooster-lms' ),
												person.display_name || ''
											) }
											onClick={ () => add( person ) }
										>
											{ inList && ! newRole
												? __(
														'Already here',
														'rooster-lms'
												  )
												: __( 'Add', 'rooster-lms' ) }
										</Button>
									</li>
								);
							} ) }
						</ul>
					) }
					{ boot.org && (
						<details className="rl-pb-create">
							<summary>
								{ __(
									'Not listed? Create a person',
									'rooster-lms'
								) }
							</summary>
							<form className="rl-pb-form" onSubmit={ create }>
								<p className="rl-pb-help">
									{ __(
										'The new profile is a draft with a name only: complete and publish it in Persons.',
										'rooster-lms'
									) }
								</p>
								<div className="rl-pb-form__row">
									{ chromeUi() ? (
										<FieldBox
											label={ __(
												'Given name',
												'rooster-lms'
											) }
											htmlFor={ id + '-given' }
										>
											<input
												id={ id + '-given' }
												type="text"
												className={ kitClass(
													'rooster-lms-input'
												) }
												maxLength={ 190 }
												value={ given }
												onChange={ ( e ) =>
													setGiven( e.target.value )
												}
											/>
										</FieldBox>
									) : (
										<label
											className="rl-pb-form__field"
											htmlFor={ id + '-given' }
										>
											<span className="rooster-lms-field__label">
												{ __(
													'Given name',
													'rooster-lms'
												) }
											</span>
											<input
												id={ id + '-given' }
												type="text"
												className={ kitClass(
													'rooster-lms-input'
												) }
												maxLength={ 190 }
												value={ given }
												onChange={ ( e ) =>
													setGiven( e.target.value )
												}
											/>
										</label>
									) }
									{ chromeUi() ? (
										<FieldBox
											label={ __(
												'Family name',
												'rooster-lms'
											) }
											htmlFor={ id + '-family' }
										>
											<input
												id={ id + '-family' }
												type="text"
												className={ kitClass(
													'rooster-lms-input'
												) }
												maxLength={ 190 }
												required
												value={ family }
												onChange={ ( e ) =>
													setFamily( e.target.value )
												}
											/>
										</FieldBox>
									) : (
										<label
											className="rl-pb-form__field"
											htmlFor={ id + '-family' }
										>
											<span className="rooster-lms-field__label">
												{ __(
													'Family name',
													'rooster-lms'
												) }
											</span>
											<input
												id={ id + '-family' }
												type="text"
												className={ kitClass(
													'rooster-lms-input'
												) }
												maxLength={ 190 }
												required
												value={ family }
												onChange={ ( e ) =>
													setFamily( e.target.value )
												}
											/>
										</label>
									) }
									<button
										type="submit"
										disabled={ busy }
										className={ kitClass(
											'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline rl-pb-btn'
										) }
									>
										{ __(
											'Create and add',
											'rooster-lms'
										) }
									</button>
								</div>
							</form>
						</details>
					) }
				</div>
			) }
		</section>
	);
}

/**
 * The committees the node owns: list, order, rename, members, add.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.target   {type, id}.
 * @param {Object}   props.client   REST client.
 * @param {Array}    props.roles    Roles.
 * @param {Array}    props.types    Committee types.
 * @param {Object}   props.boot     Boot.
 * @param {Object}   props.links    Admin bases.
 * @param {Function} props.announce ( message ).
 * @return {Element} Section.
 */
export function Committees( {
	target,
	client,
	roles,
	types,
	boot,
	links,
	announce,
} ) {
	const id = useId();
	const [ status, setStatus ] = useState( 'loading' );
	const [ groups, setGroups ] = useState( [] );
	const [ open, setOpen ] = useState( 0 );
	const [ renaming, setRenaming ] = useState( 0 );
	const [ draftName, setDraftName ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const [ typeId, setTypeId ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const typeNames = useMemo(
		() =>
			new Map( ( types || [] ).map( ( t ) => [ toId( t.id ), t.name ] ) ),
		[ types ]
	);

	useEffect( () => {
		let live = true;
		client
			.groups( target.type, target.id )
			.then( ( answer ) => {
				if ( live ) {
					setGroups( ( answer && answer.groups ) || [] );
					setStatus( 'ready' );
				}
			} )
			.catch( ( e ) => {
				if ( live ) {
					setStatus( 'error' );
					setError( errorText( e ) );
				}
			} );
		return () => {
			live = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once: keyed by the target.
	}, [] );

	const replace = ( group ) =>
		setGroups( ( list ) =>
			list.map( ( g ) => ( g.id === group.id ? { ...g, ...group } : g ) )
		);

	const run = ( promise, done ) => {
		setBusy( true );
		setError( '' );
		return promise
			.then( done )
			.catch( ( e ) => setError( errorText( e ) ) )
			.finally( () => setBusy( false ) );
	};

	const add = ( event ) => {
		event.preventDefault();
		const text = name.trim();
		if ( '' === text ) {
			setError( __( 'Enter the committee’s name.', 'rooster-lms' ) );
			return;
		}
		run(
			client.createGroup( {
				name: text,
				type_id: typeId,
				owner_type: target.type,
				owner_id: target.id,
			} ),
			( group ) => {
				setGroups( ( list ) => list.concat( [ group ] ) );
				setName( '' );
				announce(
					sprintf(
						/* translators: %s: a committee's name. */
						__( 'Committee %s added.', 'rooster-lms' ),
						group.name || text
					)
				);
			}
		);
	};

	const rename = ( group ) => {
		const text = draftName.trim();
		if ( '' === text || text === group.name ) {
			setRenaming( 0 );
			return;
		}
		run( client.updateGroup( group.id, { name: text } ), ( answer ) => {
			replace( { ...answer, id: group.id } );
			setRenaming( 0 );
			announce(
				sprintf(
					/* translators: %s: a committee's new name. */
					__( 'Committee renamed to %s.', 'rooster-lms' ),
					( answer && answer.name ) || text
				)
			);
		} );
	};

	const move = ( index, delta ) => {
		const to = index + delta;
		if ( to < 0 || to >= groups.length ) {
			return;
		}
		const before = groups;
		const next = groups.slice();
		const [ group ] = next.splice( index, 1 );
		next.splice( to, 0, group );
		setGroups( next );
		setBusy( true );
		setError( '' );
		// R141 PATCH position = the 1-based place among the owner's committees (GroupService::reorder semantics).
		client
			.updateGroup( group.id, { position: to + 1 } )
			.then( () =>
				announce(
					sprintf(
						/* translators: 1: a committee's name, 2: its new position, 3: how many committees. */
						__(
							'%1$s moved to position %2$d of %3$d.',
							'rooster-lms'
						),
						group.name,
						to + 1,
						next.length
					)
				)
			)
			.catch( ( e ) => {
				// A refused move puts the old order back.
				setGroups( before );
				setError( errorText( e ) );
			} )
			.finally( () => setBusy( false ) );
	};

	return (
		<section className="rl-pb-sec" aria-labelledby={ id + '-h' }>
			<h3 className="rl-pb-sec__title" id={ id + '-h' }>
				{ __( 'Committees', 'rooster-lms' ) }
			</h3>
			<Notice tone="destructive">{ error }</Notice>
			{ 'loading' === status && (
				<p className="rl-pb-muted">
					{ __( 'Loading…', 'rooster-lms' ) }
				</p>
			) }
			{ 'ready' === status && 0 === groups.length && (
				<p className="rl-pb-muted">
					{ __( 'No committees here yet.', 'rooster-lms' ) }
				</p>
			) }
			{ groups.length > 0 && (
				<ol className="rl-pb-list rl-pb-groups">
					{ groups.map( ( group, index ) => {
						const gid = toId( group.id );
						const typeName =
							group.type_name ||
							typeNames.get( toId( group.type_id ) ) ||
							'';
						const count = Number( group.members_current ) || 0;
						const isOpen = open === gid;
						const panelId = id + '-g' + gid;
						const edit = adminLink( links.committee, 'group', gid );
						return (
							<li
								key={ gid }
								className="rl-pb-group"
								data-group={ gid }
							>
								<div className="rl-pb-group__head">
									{ renaming === gid ? (
										<form
											className="rl-pb-form__row"
											onSubmit={ ( e ) => {
												e.preventDefault();
												rename( group );
											} }
										>
											<input
												type="text"
												className={ kitClass(
													'rooster-lms-input'
												) }
												maxLength={ 190 }
												value={ draftName }
												aria-label={ __(
													'Committee name',
													'rooster-lms'
												) }
												onChange={ ( e ) =>
													setDraftName(
														e.target.value
													)
												}
											/>
											<button
												type="submit"
												disabled={ busy }
												className={ kitClass(
													'rooster-lms-button rooster-lms-button--sm rooster-lms-button--primary rl-pb-btn'
												) }
											>
												{ __( 'Save', 'rooster-lms' ) }
											</button>
											<Button
												variant="ghost"
												onClick={ () =>
													setRenaming( 0 )
												}
											>
												{ __(
													'Cancel',
													'rooster-lms'
												) }
											</Button>
										</form>
									) : (
										<p className="rl-pb-group__name">
											<span className="rl-pb-item__name">
												{ group.name }
											</span>
											{ typeName && (
												<span
													className={ kitClass(
														'rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--info'
													) }
												>
													{ typeName }
												</span>
											) }
											{ 'hidden' === group.state && (
												<span
													className={ kitClass(
														'rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--warning'
													) }
												>
													{ _x(
														'Hidden',
														'committee state',
														'rooster-lms'
													) }
												</span>
											) }
											<span className="rl-pb-muted">
												{ sprintf(
													/* translators: %d: how many current members. */
													_n(
														'%d member',
														'%d members',
														count,
														'rooster-lms'
													),
													count
												) }
											</span>
										</p>
									) }
									<div className="rl-pb-item__actions">
										<Button
											aria-expanded={
												isOpen ? 'true' : 'false'
											}
											aria-controls={ panelId }
											onClick={ () =>
												setOpen( isOpen ? 0 : gid )
											}
										>
											{ isOpen
												? __(
														'Close members',
														'rooster-lms'
												  )
												: __(
														'Members',
														'rooster-lms'
												  ) }
										</Button>
										<Button
											variant="ghost"
											disabled={ busy }
											aria-label={ sprintf(
												/* translators: %s: a committee's name. */
												__(
													'Rename %s',
													'rooster-lms'
												),
												group.name
											) }
											onClick={ () => {
												setDraftName(
													group.name || ''
												);
												setRenaming( gid );
											} }
										>
											{ __( 'Rename', 'rooster-lms' ) }
										</Button>
										<Button
											variant="ghost"
											disabled={ busy || 0 === index }
											aria-label={ sprintf(
												/* translators: %s: a committee's name. */
												__(
													'Move %s up',
													'rooster-lms'
												),
												group.name
											) }
											onClick={ () => move( index, -1 ) }
										>
											{ __( 'Move up', 'rooster-lms' ) }
										</Button>
										<Button
											variant="ghost"
											disabled={
												busy ||
												index === groups.length - 1
											}
											aria-label={ sprintf(
												/* translators: %s: a committee's name. */
												__(
													'Move %s down',
													'rooster-lms'
												),
												group.name
											) }
											onClick={ () => move( index, 1 ) }
										>
											{ __( 'Move down', 'rooster-lms' ) }
										</Button>
										{ edit && (
											<a
												className="rl-pb-link"
												href={ edit }
											>
												{ __(
													'Open in Persons',
													'rooster-lms'
												) }
											</a>
										) }
									</div>
								</div>
								{ isOpen && (
									<div
										id={ panelId }
										className="rl-pb-group__members"
									>
										<LinkEditor
											title={ sprintf(
												/* translators: %s: a committee's name. */
												__(
													'Members of %s',
													'rooster-lms'
												),
												group.name
											) }
											level={ 4 }
											load={ () =>
												client
													.group( gid )
													.then( ( g ) => ( {
														hash: g.hash,
														links: g.members || [],
													} ) )
											}
											save={ ( rows, expect ) =>
												client.saveMembers(
													gid,
													rows,
													expect
												)
											}
											onSaved={ ( items ) =>
												replace( {
													id: group.id,
													members_current:
														items.filter(
															hasCurrent
														).length,
												} )
											}
											roles={ roles }
											client={ client }
											boot={ boot }
											links={ links }
											announce={ announce }
											emptyText={ __(
												'No members yet.',
												'rooster-lms'
											) }
										/>
									</div>
								) }
							</li>
						);
					} ) }
				</ol>
			) }
			{ 'error' !== status && (
				<form className="rl-pb-form rl-pb-add" onSubmit={ add }>
					<FieldGroup
						bare
						label={ __( 'Add a committee', 'rooster-lms' ) }
					>
						<div className="rl-pb-form__row">
							<input
								type="text"
								className={ kitClass( 'rooster-lms-input' ) }
								maxLength={ 190 }
								value={ name }
								aria-label={ __(
									'Committee name',
									'rooster-lms'
								) }
								placeholder={ __(
									'Committee name',
									'rooster-lms'
								) }
								onChange={ ( e ) => setName( e.target.value ) }
							/>
							{ types.length > 0 && (
								<select
									className={ kitClass(
										'rooster-lms-select rl-pb-select'
									) }
									value={ typeId }
									aria-label={ __(
										'Committee type',
										'rooster-lms'
									) }
									onChange={ ( e ) =>
										setTypeId( toId( e.target.value ) )
									}
								>
									<option value={ 0 }>
										{ __( 'No type', 'rooster-lms' ) }
									</option>
									{ types.map( ( t ) => (
										<option key={ t.id } value={ t.id }>
											{ t.name }
										</option>
									) ) }
								</select>
							) }
							<button
								type="submit"
								disabled={ busy }
								className={ kitClass(
									'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline rl-pb-btn'
								) }
							>
								{ __( 'Add committee', 'rooster-lms' ) }
							</button>
						</div>
					</FieldGroup>
				</form>
			) }
		</section>
	);
}

/**
 * The vocabularies the panel needs (roles, committee types), read once per client.
 *
 * @param {Object} client REST client.
 * @return {{roles: Array, types: Array}} Vocabularies.
 */
function useVocabularies( client ) {
	const [ vocab, setVocab ] = useState( { roles: [], types: [] } );
	useEffect( () => {
		let live = true;
		const items = ( answer ) =>
			( ( answer && answer.items ) || [] ).filter(
				( item ) => item && 'archived' !== item.state
			);
		Promise.all( [
			client.vocabulary( 'person-roles' ).catch( () => null ),
			client.vocabulary( 'person-group-types' ).catch( () => null ),
		] ).then( ( [ roles, types ] ) => {
			if ( live ) {
				setVocab( { roles: items( roles ), types: items( types ) } );
			}
		} );
		return () => {
			live = false;
		};
	}, [ client ] );
	return vocab;
}

/**
 * The tab's body for one target (keyed by it, so a node switch starts afresh).
 *
 * @param {Object} props        Props.
 * @param {Object} props.target Target.
 * @param {Object} props.client Client.
 * @param {Object} props.boot   Boot.
 * @param {Object} props.links  Admin bases.
 * @param {Object} props.api    BuilderApi.
 * @return {Element} Body.
 */
function TargetBody( { target, client, boot, links, api } ) {
	const { roles, types } = useVocabularies( client );
	const announce = ( message ) => {
		if ( api && 'function' === typeof api.announce ) {
			api.announce( message );
		}
	};
	const isOrg = 'org' === target.type;
	return (
		<div className="rl-pb">
			<p className="rl-pb-help">
				{ __(
					'Committees and persons shown on the site for this part of the organisation, with their roles and order. Showing a person here gives no access to anything.',
					'rooster-lms'
				) }
			</p>
			<Committees
				target={ target }
				client={ client }
				roles={ roles }
				types={ types }
				boot={ boot }
				links={ links }
				announce={ announce }
			/>
			<LinkEditor
				title={
					isOrg
						? __( 'Persons of the organisation', 'rooster-lms' )
						: __( 'Persons allocated here', 'rooster-lms' )
				}
				help={
					isOrg
						? __(
								'Persons linked to the whole organisation, outside any committee.',
								'rooster-lms'
						  )
						: __(
								'For example the teachers of this level: their order here is the order on the site.',
								'rooster-lms'
						  )
				}
				load={ () => client.targetSet( target.type, target.id ) }
				save={ ( rows, expect ) =>
					client.saveTargetSet( target.type, target.id, rows, expect )
				}
				roles={ roles }
				client={ client }
				boot={ boot }
				links={ links }
				announce={ announce }
				emptyText={ __( 'No persons linked here yet.', 'rooster-lms' ) }
			/>
		</div>
	);
}

/**
 * The tab component for a boot (registerPanel() passes it to SB's panels filter).
 *
 * @param {Object}   boot            Cleaned boot.
 * @param {Object}   [links]         Admin bases {person, committee} (site staff only; '' or absent = no link).
 * @param {Function} [clientFactory] ( lang ) → client (tests pass theirs).
 * @return {Function} Component ( PanelProps ).
 */
export function makePanel( boot, links = {}, clientFactory = createClient ) {
	const bases = {
		person: ( links && links.person ) || '',
		committee: ( links && links.committee ) || '',
	};
	return function PersonsPanel( { node, api } ) {
		const target = targetOf( boot, node, api );
		const lang = ( api && api.model && api.model.editingLang ) || '';
		const client = useMemo( () => clientFactory( lang ), [ lang ] );
		if ( ! target ) {
			return null;
		}
		return (
			<TargetBody
				key={ target.type + ':' + target.id + ':' + lang }
				target={ target }
				client={ client }
				boot={ boot }
				links={ bases }
				api={ api }
			/>
		);
	};
}
