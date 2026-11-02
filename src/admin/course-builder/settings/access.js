/**
 * Settings › Access (lazy chunk course-builder-settings-access; W2 cb2): who sees the course and how learners get it,
 * when it counts as completed, how it is taught, coming soon (launch, what shows, countdown, the waitlist and its
 * counts, the message), the audiences it is addressed to, and the Q&A and reviews modes.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { NumberInput, ToggleField } from '../../kit/fields';
import { MultiSelectField, SelectField } from '../../kit/select-field';
import { DateTimeField } from '../../kit/datetime';
import { RichTextField } from '../../kit/rich-text';
import { Badge, Button, Notice } from '../../kit/ui';
import { Loaded, Part, optionsOf } from './parts';
import { coursePath, saveGroup, useSection, withRevs } from './store';

/**
 * Labels of the choices.
 *
 * @return {Object} Maps.
 */
export function accessLabels() {
	return {
		visibility: {
			public: __( 'Public: listed in the catalogue', 'rooster-lms' ),
			org_only: __(
				'Organisations only: listed for their members',
				'rooster-lms'
			),
			link_only: __( 'By link only: never listed', 'rooster-lms' ),
		},
		enrol: {
			granted: __(
				'Assigned: an administrator or organisation manager assigns it',
				'rooster-lms'
			),
			open: __( 'Open: learners enrol themselves', 'rooster-lms' ),
			approval: __( 'On approval', 'rooster-lms' ),
			purchase: __( 'Purchase: learners buy it', 'rooster-lms' ),
			external: __( 'Elsewhere: an external course', 'rooster-lms' ),
		},
		completion: {
			all_required: __( 'All required lessons completed', 'rooster-lms' ),
			percent: __(
				'A percentage of the required lessons completed',
				'rooster-lms'
			),
			final_quiz: __(
				'Final quiz passed: the last required quiz of the course',
				'rooster-lms'
			),
		},
		delivery: {
			self_paced: __( 'Self-paced', 'rooster-lms' ),
			online: __( 'Live online', 'rooster-lms' ),
			in_person: __( 'In person', 'rooster-lms' ),
			hybrid: __( 'Hybrid (in person and online)', 'rooster-lms' ),
		},
		qa: {
			1: __( 'Off', 'rooster-lms' ),
			2: __( 'Open: posts show at once', 'rooster-lms' ),
			3: __( "A learner's first post waits for approval", 'rooster-lms' ),
			4: __( 'Every post waits for approval', 'rooster-lms' ),
			5: __(
				'Instructor-led: the staff start the questions, learners reply',
				'rooster-lms'
			),
		},
		private: {
			1: __( 'Off', 'rooster-lms' ),
			2: __( 'On', 'rooster-lms' ),
		},
		reviews: {
			1: __( 'Off', 'rooster-lms' ),
			2: __( 'On', 'rooster-lms' ),
		},
	};
}

/**
 * The section.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api CourseBuilderApi.
 * @return {Element} Section.
 */
export default function Access( { api } ) {
	const state = useSection( api, 'access' );
	const labels = accessLabels();
	const zone = ( api.boot.time && api.boot.time.zone ) || 'UTC';
	const [ pendingAud, setPendingAud ] = useState( null );
	const [ audError, setAudError ] = useState( '' );
	const onRevs = ( revs ) => state.patch( ( s ) => withRevs( s, revs ) );
	const setting = ( key, group, value, old, label, set ) =>
		saveGroup( api, {
			label,
			path: coursePath( api, '/builder/settings' ),
			data: { [ key ]: value },
			old: { [ key ]: old },
			group,
			revs: state.data && state.data.revs,
			set: ( v ) => state.patch( ( s ) => set( s, v[ key ] ) ),
			onRevs,
			reload: state.reload,
		} );
	const detail = ( group, body, old, label, set, coalesce ) =>
		saveGroup( api, {
			label,
			path: coursePath( api, '/details' ),
			data: body,
			old,
			group,
			revs: state.data && state.data.revs,
			coalesce,
			set: ( v ) => state.patch( ( s ) => set( s, v ) ),
			onRevs,
			reload: state.reload,
		} );
	const saveAudiences = ( ids, confirm ) => {
		setAudError( '' );
		return api
			.rest( coursePath( api, '/audiences' ), {
				method: 'PUT',
				data: { audience_ids: ids, confirm: confirm || '' },
			} )
			.then( ( answer ) => {
				setPendingAud( null );
				state.patch( ( s ) => ( {
					...s,
					audiences: {
						...s.audiences,
						ids: ( answer && answer.audience_ids ) || ids,
					},
				} ) );
				api.say( __( 'Audiences saved.', 'rooster-lms' ) );
			} )
			.catch( ( e ) => {
				if ( e && e.data && e.data.confirm ) {
					setPendingAud( { ids, ...e.data } );
					return;
				}
				setAudError( ( e && e.message ) || '' );
				throw e;
			} );
	};
	return (
		<Loaded state={ state }>
			{ ( a ) => {
				const flags = a.coming_soon.flags || [];
				const on = flags.includes( 'on' );
				const flag = ( slug, value ) => {
					const next = value
						? [ ...flags.filter( ( f ) => f !== slug ), slug ]
						: flags.filter( ( f ) => f !== slug );
					return detail(
						'coming_soon',
						{ coming_soon: next },
						{ coming_soon: flags },
						__( 'Change coming soon', 'rooster-lms' ),
						( s, v ) => ( {
							...s,
							coming_soon: {
								...s.coming_soon,
								flags: v.coming_soon,
							},
						} )
					);
				};
				const enrolOptions = [ ...a.enrol_offered ];
				if ( ! enrolOptions.includes( a.enrol_policy ) ) {
					enrolOptions.push( a.enrol_policy );
				}
				const wait = a.waitlist || {};
				return (
					<>
						<SelectField
							label={ __( 'Who sees it', 'rooster-lms' ) }
							name="visibility"
							lang={ api.lang }
							options={ optionsOf( labels.visibility ) }
							value={ a.visibility }
							onCommit={ ( v ) =>
								setting(
									'visibility',
									'visibility',
									v,
									a.visibility,
									__(
										'Change who sees the course',
										'rooster-lms'
									),
									( s, x ) => ( { ...s, visibility: x } )
								)
							}
						/>
						<SelectField
							label={ __( 'How learners get it', 'rooster-lms' ) }
							name="enrol_policy"
							lang={ api.lang }
							options={ enrolOptions.map( ( v ) => ( {
								value: v,
								label: labels.enrol[ v ] || v,
							} ) ) }
							help={
								a.enrol_offered.includes( a.enrol_policy )
									? ''
									: __(
											"Set by the course's sale or its source; choose another way to change it.",
											'rooster-lms'
									  )
							}
							value={ a.enrol_policy }
							onCommit={ ( v ) =>
								setting(
									'enrol_policy',
									'enrol_policy',
									v,
									a.enrol_policy,
									__(
										'Change how learners get the course',
										'rooster-lms'
									),
									( s, x ) => ( { ...s, enrol_policy: x } )
								)
							}
						/>
						<SelectField
							label={ __( 'Completed when', 'rooster-lms' ) }
							name="completion"
							lang={ api.lang }
							options={ optionsOf( labels.completion ) }
							value={ a.completion.rule }
							onCommit={ ( v ) =>
								setting(
									'completion_rule',
									'completion',
									v,
									a.completion.rule,
									__(
										'Change when the course is completed',
										'rooster-lms'
									),
									( s, x ) => ( {
										...s,
										completion: {
											...s.completion,
											rule: x,
										},
									} )
								)
							}
						/>
						{ 'percent' === a.completion.rule && (
							<NumberInput
								label={ __( 'Percentage', 'rooster-lms' ) }
								name="completion_percent"
								lang={ api.lang }
								min={ 1 }
								max={ 100 }
								unit="%"
								value={ a.completion.percent }
								onCommit={ ( v ) =>
									setting(
										'completion_percent',
										'completion',
										v,
										a.completion.percent,
										__(
											'Change the completion percentage',
											'rooster-lms'
										),
										( s, x ) => ( {
											...s,
											completion: {
												...s.completion,
												percent: x,
											},
										} )
									)
								}
							/>
						) }
						<SelectField
							label={ __( 'How it is taught', 'rooster-lms' ) }
							name="delivery"
							lang={ api.lang }
							options={ optionsOf( labels.delivery ) }
							help={ __(
								'Live and in-person courses get their venue, places and sessions under Live.',
								'rooster-lms'
							) }
							value={ a.delivery }
							onCommit={ ( v ) =>
								setting(
									'delivery',
									'delivery',
									v,
									a.delivery,
									__(
										'Change how the course is taught',
										'rooster-lms'
									),
									( s, x ) => ( { ...s, delivery: x } )
								)
							}
						/>

						<Part
							title={ __( 'Coming soon', 'rooster-lms' ) }
							help={ __(
								'Show the course before it opens: learners see the launch date and can join the waitlist; nobody enrols until the launch.',
								'rooster-lms'
							) }
						/>
						<ToggleField
							label={ __( 'Coming soon', 'rooster-lms' ) }
							text={ __(
								'The course is announced but not open yet',
								'rooster-lms'
							) }
							name="coming_soon"
							lang={ api.lang }
							checked={ on }
							onCommit={ ( v ) => flag( 'on', v ) }
						/>
						{ on && (
							<>
								<DateTimeField
									label={ __( 'Launch', 'rooster-lms' ) }
									name="launch"
									lang={ api.lang }
									zone={ zone }
									value={ a.coming_soon.launch }
									help={ __(
										'It opens by itself at this moment. Empty: it stays coming soon until you switch it off.',
										'rooster-lms'
									) }
									onCommit={ ( v ) =>
										detail(
											'launch',
											{ launch: v || '' },
											{
												launch:
													a.coming_soon.launch || '',
											},
											__(
												'Change the launch date',
												'rooster-lms'
											),
											( s, x ) => ( {
												...s,
												coming_soon: {
													...s.coming_soon,
													launch: x.launch || null,
												},
											} )
										)
									}
								/>
								<ToggleField
									label={ __( 'Countdown', 'rooster-lms' ) }
									text={ __(
										'Show a countdown to the launch',
										'rooster-lms'
									) }
									name="countdown"
									lang={ api.lang }
									checked={ flags.includes( 'countdown' ) }
									onCommit={ ( v ) => flag( 'countdown', v ) }
								/>
								<ToggleField
									label={ __( 'Price', 'rooster-lms' ) }
									text={ __(
										'Show the price before the launch',
										'rooster-lms'
									) }
									name="show_price"
									lang={ api.lang }
									checked={ flags.includes( 'show_price' ) }
									onCommit={ ( v ) =>
										flag( 'show_price', v )
									}
								/>
								<ToggleField
									label={ __( 'Details', 'rooster-lms' ) }
									text={ __(
										'Show the curriculum and the texts before the launch',
										'rooster-lms'
									) }
									name="show_details"
									lang={ api.lang }
									checked={ flags.includes( 'show_details' ) }
									onCommit={ ( v ) =>
										flag( 'show_details', v )
									}
								/>
								<ToggleField
									label={ __( 'Waitlist', 'rooster-lms' ) }
									text={ __(
										'E-mail the waitlist when it opens',
										'rooster-lms'
									) }
									name="notify"
									lang={ api.lang }
									checked={ flags.includes( 'notify' ) }
									help={ sprintf(
										/* translators: 1: confirmed people, 2: unconfirmed people. */
										__(
											'On the waitlist: %1$s confirmed, %2$s waiting for their confirmation.',
											'rooster-lms'
										),
										(
											wait.confirmed || 0
										).toLocaleString(),
										( wait.pending || 0 ).toLocaleString()
									) }
									onCommit={ ( v ) => flag( 'notify', v ) }
								/>
								<ToggleField
									label={
										<>
											{ __( 'Pre-order', 'rooster-lms' ) }{ ' ' }
											{ ! a.preorder && (
												<Badge tone="primary">
													PRO
												</Badge>
											) }
										</>
									}
									text={ __(
										'Learners may buy it before the launch',
										'rooster-lms'
									) }
									name="pre_order"
									lang={ api.lang }
									readOnly={ ! a.preorder }
									checked={ flags.includes( 'pre_order' ) }
									onCommit={ ( v ) => flag( 'pre_order', v ) }
								/>
								<RichTextField
									label={ __( 'Message', 'rooster-lms' ) }
									name="coming_soon_message"
									lang={ api.lang }
									translatable
									minRows={ 3 }
									help={ __(
										'Shown on the course page until the launch.',
										'rooster-lms'
									) }
									value={ a.coming_soon.message || '' }
									onCommit={ ( v ) =>
										detail(
											'texts.coming_soon',
											{ texts: { coming_soon: v } },
											{
												texts: {
													coming_soon:
														a.coming_soon.message ||
														'',
												},
											},
											__(
												'Change the coming-soon message',
												'rooster-lms'
											),
											( s, x ) => ( {
												...s,
												coming_soon: {
													...s.coming_soon,
													message:
														x.texts.coming_soon,
												},
											} ),
											'coming_soon_message'
										)
									}
								/>
							</>
						) }

						<Part
							title={ __( 'Audiences', 'rooster-lms' ) }
							help={ __(
								'In every organisation whose catalogue holds this course, the learners with a job role of a chosen audience get it.',
								'rooster-lms'
							) }
						/>
						{ a.audiences.choices.length ? (
							<MultiSelectField
								label={ __( 'Addressed to', 'rooster-lms' ) }
								name="audiences"
								lang={ api.lang }
								number
								readOnly={ ! a.audiences.can }
								options={ a.audiences.choices.map( ( c ) => ( {
									value: c.value,
									label: c.archived
										? sprintf(
												/* translators: %s: audience name. */
												__(
													'%s (archived)',
													'rooster-lms'
												),
												c.label
										  )
										: c.label,
								} ) ) }
								value={
									pendingAud
										? pendingAud.ids
										: a.audiences.ids
								}
								onCommit={ ( ids ) => saveAudiences( ids, '' ) }
							/>
						) : (
							<p className="rl-cb-muted">
								{ __(
									'No audiences exist yet.',
									'rooster-lms'
								) }
							</p>
						) }
						{ pendingAud && (
							<Notice tone="warning">
								{ sprintf(
									/* translators: 1: course assignments removed, 2: learners. */
									_n(
										'This change removes %1$s course assignment and affects %2$s learners.',
										'This change removes %1$s course assignments and affects %2$s learners.',
										pendingAud.grants_removed || 0,
										'rooster-lms'
									),
									(
										pendingAud.grants_removed || 0
									).toLocaleString(),
									(
										pendingAud.learners || 0
									).toLocaleString()
								) }{ ' ' }
								<Button
									size="sm"
									variant="destructive"
									onClick={ () =>
										saveAudiences(
											pendingAud.ids,
											pendingAud.confirm
										).catch( () => {} )
									}
								>
									{ __(
										'Yes, save these audiences',
										'rooster-lms'
									) }
								</Button>{ ' ' }
								<Button
									size="sm"
									variant="ghost"
									onClick={ () => setPendingAud( null ) }
								>
									{ __( 'Cancel', 'rooster-lms' ) }
								</Button>
							</Notice>
						) }
						<Notice tone="destructive">{ audError }</Notice>

						<Part
							title={ __(
								'Questions and reviews',
								'rooster-lms'
							) }
						/>
						<SelectField
							label={ __(
								'Questions and answers',
								'rooster-lms'
							) }
							name="qa_mode"
							lang={ api.lang }
							number
							empty={ sprintf(
								/* translators: %s: the site's setting ("Open: posts show at once"). */
								__( 'Site default (%s)', 'rooster-lms' ),
								a.defaults.qa_enabled
									? labels.qa[ a.defaults.qa_mode ] || ''
									: labels.qa[ 1 ]
							) }
							options={ optionsOf( labels.qa ) }
							value={ a.qa_mode || '' }
							onCommit={ ( v ) =>
								setting(
									'qa_mode',
									'qa_mode',
									v,
									a.qa_mode,
									__( 'Change the Q&A mode', 'rooster-lms' ),
									( s, x ) => ( { ...s, qa_mode: x } )
								)
							}
						/>
						<SelectField
							label={ __( 'Private questions', 'rooster-lms' ) }
							name="qa_private"
							lang={ api.lang }
							number
							empty={ sprintf(
								/* translators: %s: On or Off. */
								__( 'Site default (%s)', 'rooster-lms' ),
								a.defaults.qa_private
									? labels.private[ 2 ]
									: labels.private[ 1 ]
							) }
							options={ optionsOf( labels.private ) }
							value={ a.qa_private || '' }
							help={ __(
								'On: a learner may tick "Only the course staff see this question"; only they and the staff read it and its replies.',
								'rooster-lms'
							) }
							onCommit={ ( v ) =>
								setting(
									'qa_private',
									'qa_private',
									v,
									a.qa_private,
									__(
										'Change the private questions',
										'rooster-lms'
									),
									( s, x ) => ( { ...s, qa_private: x } )
								)
							}
						/>
						<SelectField
							label={ __( 'Reviews', 'rooster-lms' ) }
							name="reviews_mode"
							lang={ api.lang }
							number
							empty={ sprintf(
								/* translators: %s: On or Off. */
								__( 'Site default (%s)', 'rooster-lms' ),
								a.defaults.reviews_enabled
									? labels.reviews[ 2 ]
									: labels.reviews[ 1 ]
							) }
							options={ optionsOf( labels.reviews ) }
							value={ a.reviews_mode || '' }
							onCommit={ ( v ) =>
								setting(
									'reviews_mode',
									'reviews_mode',
									v,
									a.reviews_mode,
									__(
										'Change the reviews mode',
										'rooster-lms'
									),
									( s, x ) => ( { ...s, reviews_mode: x } )
								)
							}
						/>
					</>
				);
			} }
		</Loaded>
	);
}
