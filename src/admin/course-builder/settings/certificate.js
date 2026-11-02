/**
 * Settings › Certificate (lazy chunk course-builder-settings-access; W2 cb2): the certificate learners get when they
 * complete the course (none, the built-in one or a course template, with links to the templates), the text about
 * it on the course page, and the grade scale of its results.
 */
import { __ } from '@wordpress/i18n';
import { SelectField } from '../../kit/select-field';
import { RichTextField } from '../../kit/rich-text';
import { Loaded, Part } from './parts';
import { coursePath, saveGroup, useSection, withRevs } from './store';

/**
 * The section.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api CourseBuilderApi.
 * @return {Element} Section.
 */
export default function Certificate( { api } ) {
	const state = useSection( api, 'certificate' );
	const onRevs = ( revs ) => state.patch( ( s ) => withRevs( s, revs ) );
	return (
		<Loaded state={ state }>
			{ ( c ) => (
				<>
					<SelectField
						label={ __( 'Certificate', 'rooster-lms' ) }
						name="certificate"
						lang={ api.lang }
						number
						options={ c.choices }
						value={ c.template }
						help={ __(
							'Learners get a certificate with a verification code when they complete the course.',
							'rooster-lms'
						) }
						onCommit={ ( v ) =>
							saveGroup( api, {
								label: __(
									'Change the certificate',
									'rooster-lms'
								),
								path: coursePath( api, '/builder/settings' ),
								data: { certificate_tpl_id: v },
								old: { certificate_tpl_id: c.template },
								group: 'certificate',
								revs: c.revs,
								set: ( x ) =>
									state.patch( ( s ) => ( {
										...s,
										template: x.certificate_tpl_id,
									} ) ),
								onRevs,
								reload: state.reload,
							} )
						}
					/>
					{ ( c.links.templates || c.links.new ) && (
						<p className="rl-cb-links">
							{ c.links.templates && (
								<a href={ c.links.templates }>
									{ __(
										'Edit the templates',
										'rooster-lms'
									) }
								</a>
							) }
							{ c.links.new && (
								<a href={ c.links.new }>
									{ __( 'New template', 'rooster-lms' ) }
								</a>
							) }
						</p>
					) }
					<RichTextField
						label={ __( 'About the certificate', 'rooster-lms' ) }
						name="certificate_info"
						lang={ api.lang }
						translatable
						minRows={ 3 }
						help={ __(
							'Optional: shown on the course page.',
							'rooster-lms'
						) }
						value={ c.info }
						onCommit={ ( v ) =>
							saveGroup( api, {
								label: __(
									'Change the certificate text',
									'rooster-lms'
								),
								path: coursePath( api, '/details' ),
								data: { texts: { certificate_info: v } },
								old: { texts: { certificate_info: c.info } },
								group: 'texts.certificate_info',
								revs: c.revs,
								coalesce: 'certificate_info',
								set: ( x ) =>
									state.patch( ( s ) => ( {
										...s,
										info: x.texts.certificate_info,
									} ) ),
								onRevs,
								reload: state.reload,
							} )
						}
					/>
					<Part title={ __( 'Grades', 'rooster-lms' ) } />
					<SelectField
						label={ __( 'Grade scale', 'rooster-lms' ) }
						name="grade_scale"
						lang={ api.lang }
						number
						empty={ __( 'The site default', 'rooster-lms' ) }
						options={ c.grade_scale.choices }
						value={ c.grade_scale.id || '' }
						help={ __(
							'Results show the grade of this scale beside the percentage.',
							'rooster-lms'
						) }
						onCommit={ ( v ) =>
							saveGroup( api, {
								label: __(
									'Change the grade scale',
									'rooster-lms'
								),
								method: 'PUT',
								path:
									'/rooster-lms/v1/courses/' +
									api.course.id +
									'/grade-scale',
								data: { grade_scale_id: v },
								old: { grade_scale_id: c.grade_scale.id },
								set: ( x ) =>
									state.patch( ( s ) => ( {
										...s,
										grade_scale: {
											...s.grade_scale,
											id: x.grade_scale_id,
										},
									} ) ),
								reload: state.reload,
							} )
						}
					/>
				</>
			) }
		</Loaded>
	);
}
