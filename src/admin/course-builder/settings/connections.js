/**
 * Settings › Connections (lazy chunk course-builder-settings-people; W2 cb2): what the course is connected to, as
 * the old Connections box showed it — counts with a way to the place that sets each one (a builder tab or section,
 * or the screen that owns it) — the feedback forms with their links, and the individual plans that hold the course
 * (plan managers leave and join them here).
 */
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { Badge, Button } from '../../kit/ui';
import { Table } from '../../kit/table';
import { Select } from '../../kit/select-field';
import { Loaded, Part } from './parts';
import {
	coursePath,
	saveGroup,
	translating,
	useSection,
	withRevs,
} from './store';

/**
 * The section.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api CourseBuilderApi.
 * @return {Element} Section.
 */
export default function Connections( { api } ) {
	const state = useSection( api, 'connections' );
	const readOnly = translating( api );
	return (
		<Loaded state={ state }>
			{ ( c ) => {
				const n = c.counts;
				const tiles = [
					[
						__( 'Lessons and activities', 'rooster-lms' ),
						n.lessons,
						() => api.setTab( 'curriculum' ),
					],
					[
						__( 'Quizzes', 'rooster-lms' ),
						n.quizzes,
						() => api.setTab( 'settings', { section: 'exams' } ),
					],
					[ __( 'Feedback forms', 'rooster-lms' ), n.feedback, null ],
					[
						__( 'Live sessions', 'rooster-lms' ),
						n.live,
						() => api.setTab( 'settings', { section: 'live' } ),
					],
					[
						__( 'Prerequisites', 'rooster-lms' ),
						n.prerequisites,
						() =>
							api.setTab( 'sequencing', {
								section: 'before',
							} ),
					],
					[ __( 'Required by', 'rooster-lms' ), n.required_by, null ],
					[
						__( 'Audiences', 'rooster-lms' ),
						n.audiences,
						() =>
							api.setTab( 'settings', {
								section: 'access',
								field: 'audiences',
							} ),
					],
					[
						__( 'Instructors', 'rooster-lms' ),
						n.instructors,
						() => api.setTab( 'settings', { section: 'staff' } ),
					],
					[
						__( 'Categories', 'rooster-lms' ),
						n.categories,
						() =>
							api.setTab( 'settings', {
								section: 'main',
								field: 'categories',
							} ),
					],
					[ __( 'Plans', 'rooster-lms' ), n.plans, null ],
					[
						__( 'Organisations offering it', 'rooster-lms' ),
						n.organisations,
						null,
					],
					[ __( 'Course runs', 'rooster-lms' ), n.runs, null ],
					[
						__( 'Related and next', 'rooster-lms' ),
						n.related,
						() => api.setTab( 'settings', { section: 'links' } ),
					],
				];
				const plans = c.plans;
				const direct = plans.rows
					.filter( ( r ) => r.direct )
					.map( ( r ) => r.id );
				const savePlans = ( remove, add, label ) =>
					saveGroup( api, {
						label,
						method: 'PUT',
						path: coursePath( api, '/builder/plans' ),
						data: { remove, add },
						old: {
							remove: add ? [ add ] : [],
							add: remove[ 0 ] || 0,
						},
						group: 'plans',
						revs: c.revs,
						set: () => {},
						onRevs: ( revs ) =>
							state.patch( ( s ) => withRevs( s, revs ) ),
						onAnswer: ( answer ) => {
							if ( answer && answer.plans ) {
								state.patch( () => answer );
							}
						},
						reload: state.reload,
					} ).catch( () => {} );
				return (
					<>
						<ul className="rl-cb-tiles">
							{ tiles.map( ( [ label, count, open ] ) => (
								<li className="rl-cb-tile" key={ label }>
									<span className="rl-cb-tile__count">
										{ ( count || 0 ).toLocaleString() }
									</span>
									<span className="rl-cb-tile__label">
										{ label }
									</span>
									{ open && (
										<button
											type="button"
											className="rl-ob-link"
											onClick={ open }
										>
											{ _x(
												'Open',
												'action',
												'rooster-lms'
											) }
										</button>
									) }
								</li>
							) ) }
						</ul>
						{ c.categories.length > 0 && (
							<p className="rl-cb-muted">
								{ __( 'Categories:', 'rooster-lms' ) }{ ' ' }
								{ c.categories.join( ', ' ) }
							</p>
						) }
						{ ! c.see_orgs && n.organisations > 0 && (
							<p className="rl-cb-muted">
								{ __(
									'Only those who manage organisations see which ones.',
									'rooster-lms'
								) }
							</p>
						) }

						<Part title={ __( 'Feedback forms', 'rooster-lms' ) } />
						{ c.feedback.forms.length ? (
							<ul className="rl-cb-list">
								{ c.feedback.forms.map( ( f ) => (
									<li key={ f.id }>
										{ f.edit ? (
											<a href={ f.edit }>
												{ f.title || '#' + f.id }
											</a>
										) : (
											f.title || '#' + f.id
										) }
									</li>
								) ) }
							</ul>
						) : (
							<p className="rl-cb-muted">
								{ __(
									'No feedback forms yet.',
									'rooster-lms'
								) }
							</p>
						) }
						{ ! readOnly && (
							<p className="rl-cb-links">
								<a href={ c.feedback.attach }>
									{ __( 'Attach a form…', 'rooster-lms' ) }
								</a>
								<a href={ c.feedback.new }>
									{ __( 'New questionnaire', 'rooster-lms' ) }
								</a>
							</p>
						) }

						<Part
							title={ __( 'Plans', 'rooster-lms' ) }
							help={ __(
								'Individual plans give this course to the people who hold them, directly or through one of its categories.',
								'rooster-lms'
							) }
						/>
						{ plans.rows.length ? (
							<Table
								className="rl-cb-table"
								caption={ __(
									'Plans that hold this course',
									'rooster-lms'
								) }
								cards
								columns={ [
									{
										key: 'plan',
										label: __( 'Plan', 'rooster-lms' ),
										type: 'html',
									},
									{
										key: 'how',
										label: __( 'How', 'rooster-lms' ),
									},
									{
										key: 'actions',
										label: __( 'Actions', 'rooster-lms' ),
										srOnly: true,
										type: 'html',
									},
								] }
								rows={ plans.rows.map( ( r ) => ( {
									key: r.id,
									cells: {
										plan: (
											<>
												{ r.url ? (
													<a href={ r.url }>
														{ r.title }
													</a>
												) : (
													r.title
												) }{ ' ' }
												{ ! r.active && (
													<Badge tone="secondary">
														{ __(
															'Not active',
															'rooster-lms'
														) }
													</Badge>
												) }
											</>
										),
										how: [
											r.direct
												? __(
														'Directly',
														'rooster-lms'
												  )
												: '',
											...r.via.map( ( name ) =>
												sprintf(
													/* translators: %s: category name. */
													__(
														'Through “%s”',
														'rooster-lms'
													),
													name
												)
											),
										]
											.filter( Boolean )
											.join( '; ' ),
										actions: plans.can &&
											r.direct &&
											! readOnly && (
												<Button
													size="sm"
													variant="ghost"
													onClick={ () =>
														savePlans(
															[ r.id ],
															0,
															__(
																'Remove the course from a plan',
																'rooster-lms'
															)
														)
													}
												>
													{ __(
														'Remove',
														'rooster-lms'
													) }
												</Button>
											),
									},
								} ) ) }
							/>
						) : (
							<p className="rl-cb-muted">
								{ __(
									'In no individual plan.',
									'rooster-lms'
								) }
							</p>
						) }
						{ plans.can &&
							! readOnly &&
							plans.choices.length > 0 && (
								<div className="rl-cb-add">
									<label htmlFor="rl-cb-plan-add">
										{ __( 'Add to plan', 'rooster-lms' ) }
									</label>
									<Select
										id="rl-cb-plan-add"
										empty={ __(
											'— Choose a plan —',
											'rooster-lms'
										) }
										options={ plans.choices.filter(
											( p ) =>
												! direct.includes( p.value )
										) }
										value=""
										onChange={ ( v ) => {
											if ( Number( v ) > 0 ) {
												savePlans(
													[],
													Number( v ),
													__(
														'Add the course to a plan',
														'rooster-lms'
													)
												);
											}
										} }
									/>
								</div>
							) }
						{ n.required_by > 0 && (
							<p className="rl-cb-muted">
								{ sprintf(
									/* translators: %s: number of courses. */
									_n(
										'%s course requires this one first.',
										'%s courses require this one first.',
										n.required_by,
										'rooster-lms'
									),
									n.required_by.toLocaleString()
								) }
							</p>
						) }
					</>
				);
			} }
		</Loaded>
	);
}
