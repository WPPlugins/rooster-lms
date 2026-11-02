/**
 * The course's prerequisites (lazy chunk course-builder-settings-access; W2 cb2): the courses a learner finishes first,
 * each counted as done when completed or when its progress reaches a minimum; a course that would close a circle is
 * refused with the reason, and a circle that exists already (old data) is named. W2 DSQ: shown as the Sequencing
 * tab's "Before this course" (tabs/sequencing.js; Settings › Prerequisites links there), with a clear empty state
 * ("No course is required first", then "Add a required course").
 */
import { __, sprintf } from '@wordpress/i18n';
import { Select } from '../../kit/select-field';
import { Empty } from '../../kit/frame';
import { Button, Notice } from '../../kit/ui';
import { Table } from '../../kit/table';
import { Loaded } from './parts';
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
 * @param {Object} props       Props.
 * @param {Object} props.api   CourseBuilderApi.
 * @param {string} [props.tab] The tab it is shown in (its writes name it: "Take theirs" reloads it); W2 DSQ.
 * @return {Element} Section.
 */
export default function Prerequisites( { api, tab = 'settings' } ) {
	const state = useSection( api, 'prerequisites' );
	const readOnly = translating( api );
	const save = ( items, old, label ) =>
		saveGroup( api, {
			label,
			method: 'PUT',
			path: coursePath( api, '/builder/prerequisites' ),
			data: { items },
			old: { items: old },
			group: 'prerequisites',
			tab,
			revs: state.data && state.data.revs,
			set: ( v ) => state.patch( ( s ) => ( { ...s, items: v.items } ) ),
			onRevs: ( revs ) => state.patch( ( s ) => withRevs( s, revs ) ),
			onAnswer: ( answer ) => {
				if ( answer && answer.items ) {
					state.patch( ( s ) => ( {
						...s,
						cycle: answer.cycle || [],
						choices: answer.choices || s.choices,
					} ) );
				}
			},
			reload: state.reload,
		} );
	return (
		<Loaded state={ state }>
			{ ( read ) => {
				// W2 DSQ: a read without lists (an older answer) is an empty list, never a broken tab.
				const p = {
					...read,
					items: Array.isArray( read.items ) ? read.items : [],
					choices: Array.isArray( read.choices ) ? read.choices : [],
				};
				const titleOf = ( id ) =>
					( p.choices.find( ( c ) => c.value === id ) || {} ).label ||
					'#' + id;
				const free = p.choices.filter(
					( c ) => ! p.items.some( ( i ) => i.course_id === c.value )
				);
				const change = ( index, values, label ) => {
					const next = p.items.map( ( i, n ) =>
						n === index ? { ...i, ...values } : i
					);
					return save( next, p.items, label ).catch( () => {} );
				};
				return (
					<div data-field="prerequisites">
						<p className="rl-cb-section__desc">
							{ __(
								'Learners open this course only after finishing every course listed here. Learners who completed this course stay unlocked.',
								'rooster-lms'
							) }
						</p>
						{ p.cycle && p.cycle.length > 0 && (
							<Notice tone="warning">
								{ sprintf(
									/* translators: %s: the courses of the circle, "A → B → A". */
									__(
										'This course is part of a prerequisite circle: %s. Learners cannot unlock it: remove one of these prerequisites.',
										'rooster-lms'
									),
									p.cycle.join( ' → ' )
								) }
							</Notice>
						) }
						{ p.items.length ? (
							<Table
								className="rl-cb-table"
								caption={ __( 'Prerequisites', 'rooster-lms' ) }
								cards
								columns={ [
									{
										key: 'course',
										label: __(
											'Required course',
											'rooster-lms'
										),
									},
									{
										key: 'rule',
										label: __(
											'Counts as done when',
											'rooster-lms'
										),
										type: 'html',
									},
									{
										key: 'min',
										label: __(
											'Minimum progress',
											'rooster-lms'
										),
										type: 'html',
									},
									{
										key: 'actions',
										label: __( 'Actions', 'rooster-lms' ),
										srOnly: true,
										type: 'html',
									},
								] }
								rows={ p.items.map( ( item, index ) => ( {
									key: item.course_id,
									cells: {
										course: titleOf( item.course_id ),
										rule: (
											<Select
												id={
													'rl-cb-prereq-rule-' +
													item.course_id
												}
												readOnly={ readOnly }
												options={ [
													{
														value: 'completed',
														label: __(
															'Completed',
															'rooster-lms'
														),
													},
													{
														value: 'percent',
														label: __(
															'Progress reaches the minimum',
															'rooster-lms'
														),
													},
												] }
												value={ item.rule }
												onChange={ ( v ) =>
													change(
														index,
														{
															rule: v,
															min:
																'percent' === v
																	? item.min ||
																	  80
																	: 100,
														},
														__(
															'Change a prerequisite',
															'rooster-lms'
														)
													)
												}
											/>
										),
										min:
											'percent' === item.rule ? (
												<input
													type="number"
													className={ kitClass(
														'rooster-lms-input rl-cb-num',
														{ short: true }
													) }
													min={ 1 }
													max={ 100 }
													defaultValue={ item.min }
													readOnly={ readOnly }
													aria-label={ __(
														'Minimum progress in percent',
														'rooster-lms'
													) }
													onBlur={ ( e ) => {
														const v = Math.max(
															1,
															Math.min(
																100,
																parseInt(
																	e.target
																		.value,
																	10
																) || 100
															)
														);
														if ( v !== item.min ) {
															change(
																index,
																{ min: v },
																__(
																	'Change a prerequisite',
																	'rooster-lms'
																)
															);
														}
													} }
												/>
											) : (
												<span aria-hidden="true">
													—
												</span>
											),
										actions: ! readOnly && (
											<Button
												size="sm"
												variant="ghost"
												onClick={ () =>
													save(
														p.items.filter(
															( i ) =>
																i.course_id !==
																item.course_id
														),
														p.items,
														__(
															'Remove a prerequisite',
															'rooster-lms'
														)
													).catch( () => {} )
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
							<Empty
								title={ __(
									'No course is required first',
									'rooster-lms'
								) }
								text={ __(
									'Learners can open this course at once.',
									'rooster-lms'
								) }
							/>
						) }
						{ ! readOnly && ! free.length && ! p.items.length && (
							<p className="rl-cb-muted">
								{ __(
									'There is no other course to require yet.',
									'rooster-lms'
								) }
							</p>
						) }
						{ ! readOnly && free.length > 0 && (
							<div className="rl-cb-add">
								<label htmlFor="rl-cb-prereq-add">
									{ __(
										'Add a required course',
										'rooster-lms'
									) }
								</label>
								<Select
									id="rl-cb-prereq-add"
									empty={ __(
										'— Choose a course —',
										'rooster-lms'
									) }
									options={ free }
									value=""
									onChange={ ( v ) => {
										const id = Number( v );
										if ( id > 0 ) {
											save(
												[
													...p.items,
													{
														course_id: id,
														rule: 'completed',
														min: 100,
													},
												],
												p.items,
												__(
													'Add a required course',
													'rooster-lms'
												)
											).catch( () => {} );
										}
									} }
								/>
							</div>
						) }
					</div>
				);
			} }
		</Loaded>
	);
}
