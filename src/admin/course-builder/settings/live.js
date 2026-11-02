/**
 * Settings › Live (lazy chunk course-builder-settings-live; W2 cb2): where and for how many (venue, places and how
 * many are left), whether attending completes a live lesson, the rule of the meeting links typed into the course's
 * text (Live\MeetingLinks), and the course's live sessions — each opening its session editor — with "Add live
 * session" (a lesson of its own) and "Add live activity" (shown on a lesson).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { NumberInput, ToggleField } from '../../kit/fields';
import { SelectField } from '../../kit/select-field';
import { Badge, Notice } from '../../kit/ui';
import { Table } from '../../kit/table';
import MaterialQr from '../material-qr';
import { Loaded, Part } from './parts';
import {
	coursePath,
	saveGroup,
	translating,
	useSection,
	withRevs,
} from './store';
import { kitClass } from '../../kit/chrome-kit';

/**
 * Whether the meeting links in the course's text are hidden now (Live\MeetingLinks::hides()): rule 3, or rule 2 (or
 * the site's default, when it hides) once the course's live sessions have ended.
 *
 * @param {Object} l The section's data.
 * @return {boolean} Hidden.
 */
function linksHidden( l ) {
	const rule = l.meeting_links || 0;
	if ( 3 === rule ) {
		return true;
	}
	return (
		!! l.links_ended &&
		( 2 === rule || ( 0 === rule && !! l.links_default ) )
	);
}

/**
 * The section.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api CourseBuilderApi.
 * @return {Element} Section.
 */
export default function Live( { api } ) {
	const state = useSection( api, 'live' );
	const readOnly = translating( api );
	const linkRules = {
		1: __( 'Show them', 'rooster-lms' ),
		2: __( 'Hide them once the live sessions have ended', 'rooster-lms' ),
		3: __( 'Hide them: the course has ended', 'rooster-lms' ),
	};
	const setting = ( key, group, value, old, label ) =>
		saveGroup( api, {
			label,
			path: coursePath( api, '/builder/settings' ),
			data: { [ key ]: value },
			old: { [ key ]: old },
			group,
			revs: state.data && state.data.revs,
			set: ( v ) =>
				state.patch( ( s ) => ( {
					...s,
					[ 'attendance_required' === key ? 'attendance' : key ]:
						v[ key ],
				} ) ),
			onRevs: ( revs ) => state.patch( ( s ) => withRevs( s, revs ) ),
			reload: state.reload,
		} );
	return (
		<Loaded state={ state }>
			{ ( l ) => (
				<>
					{ 'self_paced' === l.delivery && (
						<Notice tone="info">
							{ __(
								'The course is self-paced: change "How it is taught" under Access for a live or in-person course. Live sessions still work in any course.',
								'rooster-lms'
							) }
						</Notice>
					) }
					<SelectField
						label={ __( 'Venue', 'rooster-lms' ) }
						name="venue"
						lang={ api.lang }
						number
						readOnly={ readOnly }
						empty={ __( 'None', 'rooster-lms' ) }
						options={ l.venues }
						value={ l.venue_id || '' }
						onCommit={ ( v ) =>
							setting(
								'venue_id',
								'venue',
								v,
								l.venue_id,
								__( 'Change the venue', 'rooster-lms' )
							)
						}
					/>
					{ l.venues_url && (
						<p className="rl-cb-links">
							<a href={ l.venues_url }>
								{ __( 'Add a venue', 'rooster-lms' ) }
							</a>
						</p>
					) }
					<NumberInput
						label={ __( 'Places', 'rooster-lms' ) }
						name="capacity"
						lang={ api.lang }
						readOnly={ readOnly }
						min={ 0 }
						max={ 1000000 }
						value={ l.capacity }
						help={
							null !== l.places_left &&
							undefined !== l.places_left
								? sprintf(
										/* translators: %s: number of places left. */
										_n(
											'0 = no limit. %s place left.',
											'0 = no limit. %s places left.',
											l.places_left,
											'rooster-lms'
										),
										l.places_left.toLocaleString()
								  )
								: __( '0 = no limit.', 'rooster-lms' )
						}
						onCommit={ ( v ) =>
							setting(
								'capacity',
								'capacity',
								v,
								l.capacity,
								__( 'Change the places', 'rooster-lms' )
							)
						}
					/>
					<ToggleField
						label={ __( 'Attendance', 'rooster-lms' ) }
						text={ __(
							'Attending completes a live lesson',
							'rooster-lms'
						) }
						name="attendance"
						lang={ api.lang }
						readOnly={ readOnly }
						checked={ !! l.attendance }
						help={ __(
							"Off: live lessons are optional for completion. On: a learner completes a live lesson by attending it (check-in or the trainer's marks).",
							'rooster-lms'
						) }
						onCommit={ ( v ) =>
							setting(
								'attendance_required',
								'attendance',
								v,
								!! l.attendance,
								__(
									'Change the attendance rule',
									'rooster-lms'
								)
							)
						}
					/>
					<SelectField
						label={ __( 'Meeting links', 'rooster-lms' ) }
						name="meeting_links"
						lang={ api.lang }
						number
						readOnly={ readOnly }
						empty={ sprintf(
							/* translators: %s: the site's setting ("Hide them once the live sessions have ended"). */
							__( 'Site default (%s)', 'rooster-lms' ),
							linkRules[ l.links_default ? 2 : 1 ]
						) }
						options={ [ 1, 2, 3 ].map( ( v ) => ( {
							value: v,
							label: linkRules[ v ],
						} ) ) }
						value={ l.meeting_links || '' }
						help={
							( linksHidden( l )
								? __( 'Hidden now.', 'rooster-lms' )
								: __( 'Shown now.', 'rooster-lms' ) ) +
							' ' +
							__(
								'Zoom, Google Meet, Microsoft Teams, Webex and Jitsi links and eRoom meetings typed into the text of the course and its lessons. Recordings stay. Live sessions hide their own links once they end, whatever this says.',
								'rooster-lms'
							)
						}
						onCommit={ ( v ) =>
							setting(
								'meeting_links',
								'meeting_links',
								v,
								l.meeting_links || 0,
								__(
									'Change the meeting links rule',
									'rooster-lms'
								)
							)
						}
					/>
					<MaterialQr
						api={ api }
						kind="course"
						id={ api.course && api.course.id }
						readOnly={ readOnly }
					/>
					<Part
						title={ __( 'Live sessions', 'rooster-lms' ) }
						help={ __(
							'A live session can be a lesson of its own (optional: it does not count towards completion) or an activity shown on one of the lessons.',
							'rooster-lms'
						) }
					/>
					{ l.out_of_sync > 0 && (
						<Notice tone="warning">
							{ sprintf(
								/* translators: %s: number of sessions. */
								_n(
									'%s session is out of sync with its meeting provider: open it and choose Resync.',
									'%s sessions are out of sync with their meeting provider: open them and choose Resync.',
									l.out_of_sync,
									'rooster-lms'
								),
								l.out_of_sync.toLocaleString()
							) }
						</Notice>
					) }
					{ l.sessions.length ? (
						<Table
							className="rl-cb-table"
							caption={ __(
								'Live sessions of this course',
								'rooster-lms'
							) }
							cards
							columns={ [
								{
									key: 'session',
									label: __( 'Session', 'rooster-lms' ),
									type: 'html',
								},
								{
									key: 'placement',
									label: __( 'Placement', 'rooster-lms' ),
								},
								{
									key: 'provider',
									label: __( 'Provider', 'rooster-lms' ),
								},
								{
									key: 'when',
									label: __( 'When', 'rooster-lms' ),
								},
							] }
							rows={ l.sessions.map( ( s ) => ( {
								key: s.id,
								cells: {
									session: (
										<>
											{ s.edit_url ? (
												<a href={ s.edit_url }>
													{ s.title || '#' + s.id }
												</a>
											) : (
												s.title
											) }{ ' ' }
											{ s.cancelled && (
												<Badge tone="destructive">
													{ __(
														'Cancelled',
														'rooster-lms'
													) }
												</Badge>
											) }
										</>
									),
									placement:
										'lesson' === s.placement
											? __(
													'A lesson of its own',
													'rooster-lms'
											  )
											: __(
													'Activity of a lesson',
													'rooster-lms'
											  ),
									provider: s.provider,
									when: s.when,
								},
							} ) ) }
						/>
					) : (
						<p className="rl-cb-muted">
							{ __(
								'No live sessions in this course yet.',
								'rooster-lms'
							) }
						</p>
					) }
					{ l.add && ! readOnly && (
						<p className="rl-cb-links">
							<a
								className={ kitClass(
									'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
								) }
								href={ l.add.lesson }
							>
								{ __( 'Add live session', 'rooster-lms' ) }
							</a>
							<a
								className={ kitClass(
									'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
								) }
								href={ l.add.activity }
							>
								{ __( 'Add live activity', 'rooster-lms' ) }
							</a>
						</p>
					) }
					{ l.providers.length > 0 && (
						<p className="rl-cb-muted">
							{ sprintf(
								/* translators: %s: list of ways to join ("Meeting link, Zoom"). */
								__( 'How people join: %s.', 'rooster-lms' ),
								l.providers.join( ', ' )
							) }
						</p>
					) }
				</>
			) }
		</Loaded>
	);
}
