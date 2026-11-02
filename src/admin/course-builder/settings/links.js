/**
 * Settings › Links and editions (lazy chunk course-builder-settings-people; W2 cb2): the earlier run of this course
 * ("new edition of"), its later editions, "Create the next edition" (a draft copy opened in the builder), the next
 * course and the related courses.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { MultiSelectField, SelectField } from '../../kit/select-field';
import { Button, Notice } from '../../kit/ui';
import { Loaded, Part } from './parts';
import {
	coursePath,
	saveGroup,
	translating,
	useSection,
	withRevs,
} from './store';
import { builderUrl } from '../portal'; // W2 cb5: the portal's URLs too.

/**
 * The section.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api CourseBuilderApi.
 * @return {Element} Section.
 */
export default function Links( { api } ) {
	const state = useSection( api, 'links' );
	const [ copying, setCopying ] = useState( false );
	const [ error, setError ] = useState( '' );
	const readOnly = translating( api );
	return (
		<Loaded state={ state }>
			{ ( l ) => {
				const value = {
					edition_of: l.edition_of,
					continues: l.continues,
					related: l.related,
				};
				const save = ( values, label ) =>
					saveGroup( api, {
						label,
						method: 'PUT',
						path: coursePath( api, '/builder/links' ),
						data: { ...value, ...values },
						old: value,
						group: 'links',
						revs: l.revs,
						set: ( v ) =>
							state.patch( ( s ) => ( { ...s, ...v } ) ),
						onRevs: ( revs ) =>
							state.patch( ( s ) => withRevs( s, revs ) ),
						onAnswer: ( answer ) => {
							if (
								answer &&
								answer.refused &&
								answer.refused.length
							) {
								setError(
									__(
										'Some of these courses are not yours to link: they were left out.',
										'rooster-lms'
									)
								);
								state.reload();
							}
						},
						reload: state.reload,
					} );
				return (
					<>
						<SelectField
							label={ __( 'New edition of', 'rooster-lms' ) }
							name="edition_of"
							lang={ api.lang }
							number
							readOnly={ readOnly }
							empty={ __( 'None', 'rooster-lms' ) }
							options={ l.choices }
							value={ l.edition_of || '' }
							help={ __(
								'The earlier run of this course: its learners hear about this one, and the course page lists the earlier editions.',
								'rooster-lms'
							) }
							onCommit={ ( v ) =>
								save(
									{ edition_of: v },
									__(
										'Change the earlier edition',
										'rooster-lms'
									)
								)
							}
						/>
						{ l.later.length > 0 && (
							<p className="rl-cb-muted">
								{ __( 'Later editions:', 'rooster-lms' ) }{ ' ' }
								{ l.later.map( ( c ) => c.title ).join( ', ' ) }
							</p>
						) }
						{ l.can_copy && ! readOnly && (
							<p>
								<Button
									size="sm"
									variant="outline"
									disabled={ copying }
									onClick={ () => {
										setCopying( true );
										setError( '' );
										api.rest(
											coursePath( api, '/editions' ),
											{ method: 'POST', data: {} }
										)
											.then( ( answer ) => {
												if (
													answer &&
													answer.course_id
												) {
													window.location.assign(
														builderUrl(
															api.boot,
															answer.course_id
														)
													);
												}
											} )
											.catch( ( e ) =>
												setError(
													( e && e.message ) || ''
												)
											)
											.finally( () =>
												setCopying( false )
											);
									} }
								>
									{ __(
										'Create the next edition',
										'rooster-lms'
									) }
								</Button>{ ' ' }
								<span className="rl-cb-muted">
									{ __(
										'A draft copy with the same settings, lessons and staff; its live lessons are copied without dates. It opens here.',
										'rooster-lms'
									) }
								</span>
							</p>
						) }
						<Part
							title={ __( 'Next and related', 'rooster-lms' ) }
						/>
						<SelectField
							label={ __( 'Next course', 'rooster-lms' ) }
							name="continues"
							lang={ api.lang }
							number
							readOnly={ readOnly }
							empty={ __( 'None', 'rooster-lms' ) }
							options={ l.choices }
							value={ l.continues || '' }
							help={ __(
								'Shown on the course page as "Next: …".',
								'rooster-lms'
							) }
							onCommit={ ( v ) =>
								save(
									{ continues: v },
									__(
										'Change the next course',
										'rooster-lms'
									)
								)
							}
						/>
						<MultiSelectField
							label={ __( 'Related courses', 'rooster-lms' ) }
							name="related"
							lang={ api.lang }
							number
							readOnly={ readOnly }
							options={ l.choices }
							value={ l.related }
							onCommit={ ( v ) =>
								save(
									{ related: v },
									__(
										'Change the related courses',
										'rooster-lms'
									)
								)
							}
						/>
						<Notice tone="warning">{ error }</Notice>
					</>
				);
			} }
		</Loaded>
	);
}
