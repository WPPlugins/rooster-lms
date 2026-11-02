/**
 * Settings › Staff (lazy chunk course-builder-settings-people; W2 cb2): the course's instructors, assistants and
 * graders in order (the first instructor is the principal: shown first on the course and allowed to manage this
 * list), added by searching the site's accounts, and the persons shown with the course (no rights: committee
 * members, lecturers, advisors).
 */
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Badge, Button, Gap, Notice } from '../../kit/ui';
import { Select } from '../../kit/select-field';
import { Loaded, Part } from './parts';
import { PersonsLinks } from './persons-links';
import {
	coursePath,
	saveGroup,
	translating,
	useSection,
	withRevs,
} from './store';
import { kitClass } from '../../kit/chrome-kit';

/**
 * The section.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api CourseBuilderApi.
 * @return {Element} Section.
 */
export default function Staff( { api } ) {
	const state = useSection( api, 'staff' );
	const [ query, setQuery ] = useState( '' );
	const [ found, setFound ] = useState( [] );
	const timer = useRef( null );
	const readOnly = translating( api );
	const save = ( list, old, label, toast ) =>
		saveGroup( api, {
			label,
			method: 'PUT',
			path: coursePath( api, '/builder/staff' ),
			data: {
				staff: list.map( ( r ) => ( {
					user_id: r.user_id,
					role: r.role,
				} ) ),
			},
			old: {
				staff: old.map( ( r ) => ( {
					user_id: r.user_id,
					role: r.role,
				} ) ),
			},
			group: 'staff',
			revs: state.data && state.data.revs,
			toast,
			set: ( v ) =>
				state.patch( ( s ) => ( {
					...s,
					staff: v.staff.map( ( r, i ) => ( {
						...( s.staff.find( ( x ) => x.user_id === r.user_id ) ||
							found.find( ( x ) => x.user_id === r.user_id ) || {
								name: '#' + r.user_id,
							} ),
						user_id: r.user_id,
						role: r.role,
						principal: false,
						key: i,
					} ) ),
				} ) ),
			onRevs: ( revs ) => state.patch( ( s ) => withRevs( s, revs ) ),
			onAnswer: ( answer ) => {
				if ( answer && answer.staff ) {
					state.patch( ( s ) => ( { ...s, staff: answer.staff } ) );
				}
			},
			reload: state.reload,
		} ).catch( () => {} );
	const search = ( q ) => {
		setQuery( q );
		clearTimeout( timer.current );
		if ( q.trim().length < 2 ) {
			setFound( [] );
			return;
		}
		timer.current = setTimeout( () => {
			api.rest(
				coursePath(
					api,
					'/staff-candidates?search=' + encodeURIComponent( q.trim() )
				)
			).then(
				( answer ) =>
					setFound(
						( ( answer && answer.items ) || [] ).map( ( u ) => ( {
							user_id: u.user_id,
							name: u.display_name,
							avatar: u.avatar,
							meta: u.email,
						} ) )
					),
				() => setFound( [] )
			);
		}, 300 );
	};
	return (
		<Loaded state={ state }>
			{ ( s ) => {
				const list = s.staff || [];
				const editable = s.can && ! readOnly;
				const move = ( i, d ) => {
					const next = list.slice();
					next.splice( i + d, 0, next.splice( i, 1 )[ 0 ] );
					save(
						next,
						list,
						__( 'Reorder the staff', 'rooster-lms' )
					);
				};
				return (
					<>
						<p className="rl-cb-section__desc">
							{ __(
								'The first instructor is the principal: shown first on the course and allowed to manage this list. Instructors may edit the course and its lessons; assistants and graders grade.',
								'rooster-lms'
							) }
						</p>
						{ list.length ? (
							<ol className="rl-cb-staff">
								{ list.map( ( r, i ) => (
									<li
										className="rl-cb-staff__row"
										key={ r.user_id }
									>
										{ r.avatar && (
											<img
												className="rl-cb-staff__avatar"
												src={ r.avatar }
												alt=""
												width="32"
												height="32"
											/>
										) }
										<span className="rl-cb-staff__name">
											{ r.name }{ ' ' }
											{ r.principal && (
												<Badge tone="primary">
													{ __(
														'Principal',
														'rooster-lms'
													) }
												</Badge>
											) }
										</span>
										<Select
											id={
												'rl-cb-staff-role-' + r.user_id
											}
											readOnly={ ! editable }
											options={ s.roles }
											value={ r.role }
											describedBy={ undefined }
											onChange={ ( v ) =>
												save(
													list.map( ( x ) =>
														x.user_id === r.user_id
															? { ...x, role: v }
															: x
													),
													list,
													__(
														'Change a role',
														'rooster-lms'
													)
												)
											}
										/>
										{ editable && (
											<span className="rl-cb-staff__tools">
												{ 0 < i ? (
													<Button
														size="sm"
														variant="ghost"
														aria-label={ sprintf(
															/* translators: %s: name. */ __(
																'Move %s up',
																'rooster-lms'
															),
															r.name
														) }
														onClick={ () =>
															move( i, -1 )
														}
													>
														↑
													</Button>
												) : (
													<Gap
														size="sm"
														variant="ghost"
													>
														↑
													</Gap>
												) }
												{ i < list.length - 1 ? (
													<Button
														size="sm"
														variant="ghost"
														aria-label={ sprintf(
															/* translators: %s: name. */ __(
																'Move %s down',
																'rooster-lms'
															),
															r.name
														) }
														onClick={ () =>
															move( i, 1 )
														}
													>
														↓
													</Button>
												) : (
													<Gap
														size="sm"
														variant="ghost"
													>
														↓
													</Gap>
												) }
												<Button
													size="sm"
													variant="ghost"
													onClick={ () =>
														save(
															list.filter(
																( x ) =>
																	x.user_id !==
																	r.user_id
															),
															list,
															__(
																'Remove from the staff',
																'rooster-lms'
															),
															true
														)
													}
												>
													{ __(
														'Remove',
														'rooster-lms'
													) }
												</Button>
											</span>
										) }
									</li>
								) ) }
							</ol>
						) : (
							<p className="rl-cb-muted">
								{ __( 'No instructors yet.', 'rooster-lms' ) }
							</p>
						) }
						{ editable && (
							<div className="rl-cb-add">
								<input
									type="search"
									className={ kitClass(
										'rooster-lms-input'
									) }
									value={ query }
									placeholder={ __(
										'Add a person: type a name or e-mail…',
										'rooster-lms'
									) }
									aria-label={ __(
										'Add an instructor',
										'rooster-lms'
									) }
									onChange={ ( e ) =>
										search( e.target.value )
									}
								/>
								{ found.length > 0 && (
									<ul className="rl-cb-found">
										{ found
											.filter(
												( u ) =>
													! list.some(
														( x ) =>
															x.user_id ===
															u.user_id
													)
											)
											.map( ( u ) => (
												<li key={ u.user_id }>
													<Button
														size="sm"
														variant="outline"
														onClick={ () => {
															setQuery( '' );
															setFound( [] );
															save(
																[
																	...list,
																	{
																		...u,
																		role: 'instructor',
																		principal: false,
																	},
																],
																list,
																__(
																	'Add to the staff',
																	'rooster-lms'
																)
															);
														} }
													>
														{ u.name }
														{ u.meta
															? ' · ' + u.meta
															: '' }
													</Button>
												</li>
											) ) }
									</ul>
								) }
							</div>
						) }
						{ ! s.can && (
							<Notice tone="info">
								{ __(
									'Only the principal instructor and editors may change the staff.',
									'rooster-lms'
								) }
							</Notice>
						) }
						{ s.persons && (
							<>
								<Part
									title={ __(
										'Persons shown with the course',
										'rooster-lms'
									) }
									help={ __(
										'Committee members, lecturers, advisors and staff shown on the course page, in this order. Showing a person gives them no rights.',
										'rooster-lms'
									) }
								/>
								<PersonsLinks
									fetch={ ( o ) => api.rest( o.path, o ) }
									path={
										'/rooster-lms/v1/person-links/course/' +
										api.course.id
									}
									initial={ {
										links: s.persons.links,
										hash: s.persons.hash,
									} }
									roles={ s.persons.roles }
									say={ api.say }
								/>
							</>
						) }
					</>
				);
			} }
		</Loaded>
	);
}
