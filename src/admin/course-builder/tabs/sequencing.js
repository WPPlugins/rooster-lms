/**
 * The Sequencing tab (lazy chunk course-builder-sequencing; W2 cb0 read-only, W2 cb2 editable, W2 DSQ renamed from
 * "Drip", MasterStudy's word, with `drip` kept as an alias of its URL key; COURSE-BUILDER-PLAN §5.1). Two parts, in
 * this order (W2 DSQ, owner 2026-10-18: "we need the UI for setting up that this course requires first another one"):
 *
 * - **Before this course** (`section=before`): the courses a learner finishes first — Settings › Prerequisites' own
 *   component (settings/prerequisites.js, lazy in its chunk course-builder-settings-access: one implementation; the
 *   Settings menu keeps a link here), R293 read and R288 write.
 * - **Inside this course** (`section=inside`): when each item of the curriculum opens — at once, after the previous
 *   item, a number of days after enrolment, or at a date (site time) — whether it is required for completion and open
 *   as a free preview, what completes a quiz, and the course's sequential switch on top. One table, grouped by section;
 *   every change saves at once (R285) with Undo and a `rev` per item. W2 review C-2: a change sends only the fields it
 *   changes (and its Undo only their old values), so "Keep mine" after a 409 never carries the item's other fields.
 *
 * A deep link's part (?section=before|inside, or setTab( 'sequencing', {section} )) is scrolled to and focused.
 */
import {
	Fragment,
	lazy,
	Suspense,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { utcToLocal, localToUtc } from '../../kit/datetime';
import { ToggleField } from '../../kit/fields';
import { Empty, Skeleton } from '../../kit/frame';
import { Badge, Button, Switch } from '../../kit/ui';
import { saveGroup } from '../settings/store';
import { checkImpact, ImpactDialog } from '../curriculum/impact';
import { kitClass } from '../../kit/chrome-kit';

/** "Before this course": Settings › Prerequisites' component, in its own chunk (one implementation). */
const Prerequisites = lazy( () =>
	import(
		/* webpackChunkName: "course-builder-settings-access" */ '../settings/prerequisites'
	)
);

/** The parts of the tab, in order (their `section` keys in the URL). */
export const SEQUENCING_PARTS = Object.freeze( [ 'before', 'inside' ] );

/**
 * The words of an item's rule.
 *
 * @param {Object} item Item {unlock, days, at}.
 * @param {string} zone Site zone.
 * @return {string} Rule.
 */
export function ruleText( item, zone ) {
	switch ( item.unlock ) {
		case 'after_previous':
			return __( 'After the previous item', 'rooster-lms' );
		case 'days_after_enrolment':
			return sprintf(
				/* translators: %d: days. */
				_n(
					'%d day after enrolment',
					'%d days after enrolment',
					item.days || 0,
					'rooster-lms'
				),
				item.days || 0
			);
		case 'on_date':
			return sprintf(
				/* translators: %s: date and time. */
				__( 'On %s', 'rooster-lms' ),
				utcToLocal( item.at, zone ).replace( 'T', ' ' )
			);
		default:
			return __( 'At once', 'rooster-lms' );
	}
}

/**
 * W2 DSQ: the one line under the Sequencing tab's title (also the documentation's description of the tab).
 *
 * @return {string} Line.
 */
export function sequencingIntro() {
	return __(
		'Lessons open in order: a learner finishes the previous one to open the next — or on a date, or some days after enrolling.',
		'rooster-lms'
	);
}

/**
 * The labels of the tab's parts.
 *
 * @return {Object<string, string>} Part key → label.
 */
export function partLabels() {
	return {
		before: __( 'Before this course', 'rooster-lms' ),
		inside: __( 'Inside this course', 'rooster-lms' ),
	};
}

/**
 * Scrolls a part into view and gives it the focus (keyboard and screen reader users land on its region).
 *
 * @param {HTMLElement|null} el Part.
 */
export function showPart( el ) {
	if ( ! el ) {
		return;
	}
	if ( 'function' === typeof el.scrollIntoView ) {
		el.scrollIntoView( { block: 'start' } );
		// UI wave 2: the Designer's top bar is sticky; the part starts below it, not under it.
		const bar = el.ownerDocument.querySelector( '.rl-kit-topbar' );
		const under = bar
			? bar.getBoundingClientRect().bottom -
			  el.getBoundingClientRect().top
			: 0;
		if ( under > 0 ) {
			window.scrollBy( 0, -( under + 8 ) );
		}
	}
	if ( 'function' === typeof el.focus ) {
		el.focus( { preventScroll: true } );
	}
}

/**
 * The rule options.
 *
 * @return {Array} [{value, label}].
 */
export function ruleOptions() {
	return [
		{ value: 'none', label: __( 'At once', 'rooster-lms' ) },
		{
			value: 'after_previous',
			label: __( 'After the previous item', 'rooster-lms' ),
		},
		{
			value: 'days_after_enrolment',
			label: __( 'Days after enrolment', 'rooster-lms' ),
		},
		{ value: 'on_date', label: __( 'On a date', 'rooster-lms' ) },
	];
}

/**
 * The values of an item the sequencing write (R285) sends back for its Undo.
 *
 * @param {Object} item Item row.
 * @return {Object} Body.
 */
export function itemBody( item ) {
	return {
		item: item.id,
		unlock: item.unlock,
		days: 'days_after_enrolment' === item.unlock ? item.days || 1 : null,
		at: 'on_date' === item.unlock ? item.at || '' : null,
		quiz_completion: item.quiz_completion || 'pass',
		required: !! item.required,
		preview: !! item.preview,
	};
}

/**
 * The old values of the fields a sequencing change sends (its Undo): the field itself, and with the rule its value (days,
 * the date) as it was (W2 review C-2).
 *
 * @param {Object} item   Item row.
 * @param {Object} values The change.
 * @return {Object} Old values.
 */
export function oldValues( item, values ) {
	const old = {};
	Object.keys( values ).forEach( ( k ) => {
		old[ k ] = item[ k ];
	} );
	if ( 'unlock' in values ) {
		const was = itemBody( item );
		old.unlock = was.unlock || 'none';
		delete old.days;
		delete old.at;
		if ( null !== was.days ) {
			old.days = was.days;
		}
		if ( null !== was.at ) {
			old.at = was.at;
		}
	}
	Object.keys( old ).forEach( ( k ) => {
		if ( undefined === old[ k ] || null === old[ k ] ) {
			delete old[ k ];
		}
	} );
	return old;
}

/**
 * The tab.
 *
 * @param {Object} props        Props.
 * @param {Object} props.api    CourseBuilderApi.
 * @param {Object} props.answer TabAnswer ({data: {sequential, sections, items, revs}}).
 * @return {Element} Tab.
 */
export default function SequencingTab( { api, answer } ) {
	const data = answer.data || {};
	const items = data.items || [];
	const zone = ( api.boot.time && api.boot.time.zone ) || 'UTC';
	const readOnly = !! api.lang && api.lang.current !== api.lang.default;
	const [ errors, setErrors ] = useState( {} );
	const [ asking, setAsking ] = useState( null );
	const beforeRef = useRef( null );
	const insideRef = useRef( null );
	// A deep link's part (?section=, or setTab( 'sequencing', {section} )): scrolled to and focused once shown.
	const asked =
		api.focus && 'sequencing' === api.focus.tab ? api.focus.section : '';
	useEffect( () => {
		if ( 'before' === asked || 'inside' === asked ) {
			showPart(
				'before' === asked ? beforeRef.current : insideRef.current
			);
		}
	}, [ asked, api.focus ] );
	// R285 keeps its path (W2 DSQ renamed the tab, not the route).
	const path = '/rooster-lms/v1/courses/' + api.course.id + '/builder/drip';
	const revs = data.revs || {};
	const mergeRevs = ( next ) =>
		next &&
		api.patchData( 'sequencing', ( d ) => ( {
			...d,
			revs: { ...( d.revs || {} ), ...next },
		} ) );
	const setItem = ( id, values ) =>
		api.patchData( 'sequencing', ( d ) => ( {
			...d,
			items: d.items.map( ( i ) =>
				i.id === id ? { ...i, ...values } : i
			),
		} ) );
	const change = ( item, values, label ) => {
		setErrors( ( e ) => ( { ...e, [ item.id ]: '' } ) );
		const pick = ( v ) => {
			const out = { ...v };
			delete out.item;
			return out;
		};
		return saveGroup( api, {
			label,
			path,
			data: { item: item.id, ...values },
			old: { item: item.id, ...oldValues( item, values ) },
			group: 'item.' + item.id,
			revs,
			tab: 'sequencing',
			// One field (or the rule with its value) per key: partial bodies never merge into one another.
			coalesce:
				'sequencing-' +
				item.id +
				'-' +
				Object.keys( values ).sort().join( '-' ),
			set: ( v ) => setItem( item.id, pick( v ) ),
			onRevs: mergeRevs,
			onAnswer: ( a ) => a && a.item && setItem( item.id, a.item ),
			reload: () => api.load( 'sequencing', true ),
		} ).catch( ( e ) =>
			setErrors( ( x ) => ( {
				...x,
				[ item.id ]: ( e && e.message ) || '',
			} ) )
		);
	};
	const sections = [ { id: null, title: '' }, ...( data.sections || [] ) ];
	const parts = { before: beforeRef, inside: insideRef };
	const labels = partLabels();
	const inside = (
		<>
			<ToggleField
				label={ __( 'Sequential', 'rooster-lms' ) }
				text={ __(
					'Each lesson or quiz opens only when the previous required one is completed',
					'rooster-lms'
				) }
				name="sequential"
				lang={ api.lang }
				checked={ !! data.sequential }
				onCommit={ ( v ) =>
					saveGroup( api, {
						label: v
							? __( 'Make the course sequential', 'rooster-lms' )
							: __(
									'Stop making the course sequential',
									'rooster-lms'
							  ),
						path,
						data: { sequential: v },
						old: { sequential: ! v },
						group: 'sequential',
						revs,
						tab: 'sequencing',
						set: ( b ) =>
							api.patchData( 'sequencing', ( d ) => ( {
								...d,
								sequential: !! b.sequential,
							} ) ),
						onRevs: mergeRevs,
						reload: () => api.load( 'sequencing', true ),
					} ).catch( () => {} )
				}
			/>
			<p className="rl-cb-section__desc">
				{ data.sequential
					? __(
							'Sequential: an item opens when the one before it is completed and its own rule below allows it.',
							'rooster-lms'
					  )
					: __(
							'Items open by their own rules below.',
							'rooster-lms'
					  ) }
			</p>
			<div className="rl-cb-table-wrap">
				<table
					className="rooster-lms-table rl-cb-seq-table"
					// UI wave 2 (the admin library's T1): its tables are printed by PHP; this grid is the Designer's own.
					data-ra-legacy-table="the Designer's sequencing grid: rows of controls a React app draws and saves one by one"
				>
					<thead>
						<tr>
							<th scope="col">{ __( 'Item', 'rooster-lms' ) }</th>
							<th scope="col">
								{ __( 'Opens', 'rooster-lms' ) }
							</th>
							<th scope="col">
								{ __( 'Required', 'rooster-lms' ) }
							</th>
							<th scope="col">
								{ __( 'Free preview', 'rooster-lms' ) }
							</th>
							<th scope="col">
								{ __( 'A quiz is done when', 'rooster-lms' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ sections.map( ( section ) => {
							const rows = items.filter(
								( i ) =>
									( i.section_id || null ) ===
									( section.id || null )
							);
							if ( ! rows.length ) {
								return null;
							}
							return (
								<Fragment key={ 's' + ( section.id || 0 ) }>
									{ section.id && (
										<tr className="rl-cb-seq-table__section">
											<th scope="rowgroup" colSpan={ 5 }>
												{ section.title }
											</th>
										</tr>
									) }
									{ rows.map( ( item ) => {
										const base = 'rl-cb-seq-' + item.id;
										const quiz = 'quiz' === item.type;
										return (
											<tr
												key={ item.id }
												data-field={ 'item-' + item.id }
											>
												<th scope="row" id={ base }>
													{ item.title }{ ' ' }
													{ quiz && (
														<Badge tone="info">
															{ __(
																'Quiz',
																'rooster-lms'
															) }
														</Badge>
													) }
													{ errors[ item.id ] && (
														<span
															className="rl-cb-error"
															role="alert"
														>
															{
																errors[
																	item.id
																]
															}
														</span>
													) }
												</th>
												<td>
													<span className="rl-cb-seq-table__rule">
														<select
															className={ kitClass(
																'rooster-lms-select'
															) }
															aria-labelledby={
																base
															}
															aria-label={ __(
																'When it opens',
																'rooster-lms'
															) }
															value={
																item.unlock ||
																'none'
															}
															disabled={
																readOnly
															}
															onChange={ (
																e
															) => {
																const unlock =
																	e.target
																		.value;
																const values = {
																	unlock,
																};
																if (
																	'days_after_enrolment' ===
																	unlock
																) {
																	values.days =
																		item.days ||
																		1;
																}
																if (
																	'on_date' ===
																		unlock &&
																	! item.at
																) {
																	return setItem(
																		item.id,
																		{
																			unlock,
																		}
																	);
																}
																return change(
																	item,
																	values,
																	__(
																		'Change when an item opens',
																		'rooster-lms'
																	)
																);
															} }
														>
															{ ruleOptions().map(
																( o ) => (
																	<option
																		key={
																			o.value
																		}
																		value={
																			o.value
																		}
																	>
																		{
																			o.label
																		}
																	</option>
																)
															) }
														</select>
														{ 'days_after_enrolment' ===
															item.unlock && (
															<input
																type="number"
																className={ kitClass(
																	'rooster-lms-input rl-cb-num',
																	{
																		short: true,
																	}
																) }
																min={ 0 }
																max={ 3650 }
																defaultValue={
																	item.days ||
																	1
																}
																disabled={
																	readOnly
																}
																aria-label={ __(
																	'Days after enrolment',
																	'rooster-lms'
																) }
																onBlur={ (
																	e
																) => {
																	const days =
																		Math.max(
																			0,
																			Math.min(
																				3650,
																				parseInt(
																					e
																						.target
																						.value,
																					10
																				) ||
																					0
																			)
																		);
																	if (
																		days !==
																		item.days
																	) {
																		change(
																			item,
																			{
																				days,
																			},
																			__(
																				'Change when an item opens',
																				'rooster-lms'
																			)
																		);
																	}
																} }
															/>
														) }
														{ 'on_date' ===
															item.unlock && (
															<input
																type="datetime-local"
																className={ kitClass(
																	'rooster-lms-input'
																) }
																defaultValue={ utcToLocal(
																	item.at,
																	zone
																) }
																disabled={
																	readOnly
																}
																aria-label={ sprintf(
																	/* translators: %s: time zone. */
																	__(
																		'Opening date (site time, %s)',
																		'rooster-lms'
																	),
																	zone
																) }
																onBlur={ (
																	e
																) => {
																	const at = e
																		.target
																		.value
																		? localToUtc(
																				e
																					.target
																					.value,
																				zone
																		  )
																		: '';
																	if (
																		at &&
																		at !==
																			item.at
																	) {
																		change(
																			item,
																			{
																				unlock: 'on_date',
																				at,
																			},
																			__(
																				'Change when an item opens',
																				'rooster-lms'
																			)
																		);
																	}
																} }
															/>
														) }
													</span>
												</td>
												<td>
													<Switch
														bare
														checked={
															!! item.required
														}
														disabled={ readOnly }
														aria-label={ __(
															'Required for completion',
															'rooster-lms'
														) }
														onChange={ ( e ) => {
															const required =
																e.target
																	.checked;
															const go = () =>
																change(
																	item,
																	{
																		required,
																	},
																	__(
																		'Change whether an item is required',
																		'rooster-lms'
																	)
																);
															// W2 review C-7: making it optional asks first when it touches learners.
															if (
																required ||
																! item.required
															) {
																return go();
															}
															return checkImpact(
																api,
																item,
																'optional',
																( impact ) =>
																	new Promise(
																		(
																			resolve
																		) =>
																			setAsking(
																				{
																					item,
																					impact,
																					resolve,
																				}
																			)
																	)
															).then(
																( yes ) =>
																	yes && go()
															);
														} }
													/>
												</td>
												<td>
													<Switch
														bare
														checked={
															!! item.preview
														}
														disabled={ readOnly }
														aria-label={ __(
															'Open as a free preview',
															'rooster-lms'
														) }
														onChange={ ( e ) =>
															change(
																item,
																{
																	preview:
																		e.target
																			.checked,
																},
																__(
																	'Change the free preview',
																	'rooster-lms'
																)
															)
														}
													/>
												</td>
												<td>
													{ quiz ? (
														<select
															className={ kitClass(
																'rooster-lms-select'
															) }
															aria-label={ __(
																'What completes the quiz',
																'rooster-lms'
															) }
															value={
																item.quiz_completion ||
																'pass'
															}
															disabled={
																readOnly
															}
															onChange={ ( e ) =>
																change(
																	item,
																	{
																		quiz_completion:
																			e
																				.target
																				.value,
																	},
																	__(
																		'Change what completes a quiz',
																		'rooster-lms'
																	)
																)
															}
														>
															<option value="pass">
																{ __(
																	'Passed',
																	'rooster-lms'
																) }
															</option>
															<option value="attempt">
																{ __(
																	'Submitted',
																	'rooster-lms'
																) }
															</option>
														</select>
													) : (
														<span aria-hidden="true">
															—
														</span>
													) }
												</td>
											</tr>
										);
									} ) }
								</Fragment>
							);
						} ) }
					</tbody>
				</table>
			</div>
			{ asking && (
				<ImpactDialog
					item={ asking.item }
					change="optional"
					impact={ asking.impact }
					onAnswer={ ( yes ) => {
						setAsking( null );
						asking.resolve( yes );
					} }
				/>
			) }
			{ readOnly && (
				<p className="rl-cb-muted">
					{ __(
						'When lessons open is the same in every language: change it in the default language.',
						'rooster-lms'
					) }
				</p>
			) }
		</>
	);
	return (
		<div className="rl-cb-seq-tab">
			<section
				className="rl-cb-section rl-cb-section--wide rl-cb-seq__head"
				aria-labelledby="rl-cb-seq-title"
			>
				<h2 className="rl-cb-section__title" id="rl-cb-seq-title">
					{ __( 'Sequencing', 'rooster-lms' ) }
				</h2>
				<p className="rl-cb-section__desc rl-cb-seq__intro">
					{ sequencingIntro() }
				</p>
				<nav
					className="rl-cb-seq__jump"
					aria-label={ __( 'Parts of Sequencing', 'rooster-lms' ) }
				>
					{ SEQUENCING_PARTS.map( ( key ) => (
						<a
							key={ key }
							href={ '#rl-cb-seq-' + key }
							className="rl-ob-link"
							onClick={ ( e ) => {
								e.preventDefault();
								showPart( parts[ key ].current );
							} }
						>
							{ labels[ key ] }
						</a>
					) ) }
				</nav>
			</section>
			<section
				className="rl-cb-section rl-cb-section--wide rl-cb-seq__part"
				id="rl-cb-seq-before"
				aria-labelledby="rl-cb-seq-before-title"
				data-part="before"
				ref={ beforeRef }
				tabIndex={ -1 }
			>
				<h3 className="rl-cb-part__title" id="rl-cb-seq-before-title">
					{ labels.before }
				</h3>
				<p className="rl-cb-part__help">
					{ __(
						'The courses a learner must finish before this course opens.',
						'rooster-lms'
					) }
				</p>
				<Suspense fallback={ <Skeleton lines={ 3 } /> }>
					<Prerequisites api={ api } tab="sequencing" />
				</Suspense>
			</section>
			<section
				className="rl-cb-section rl-cb-section--wide rl-cb-seq__part"
				id="rl-cb-seq-inside"
				aria-labelledby="rl-cb-seq-inside-title"
				data-part="inside"
				ref={ insideRef }
				tabIndex={ -1 }
			>
				<h3 className="rl-cb-part__title" id="rl-cb-seq-inside-title">
					{ labels.inside }
				</h3>
				<p className="rl-cb-part__help">
					{ __(
						'The order its lessons and quizzes open in, and when each one opens.',
						'rooster-lms'
					) }
				</p>
				{ items.length ? (
					inside
				) : (
					<Empty
						title={ __( 'No lessons yet', 'rooster-lms' ) }
						text={ __(
							'Add lessons and quizzes in the Curriculum tab; then choose here when each one opens.',
							'rooster-lms'
						) }
						action={
							<Button
								size="sm"
								variant="outline"
								onClick={ () => api.setTab( 'curriculum' ) }
							>
								{ __(
									'Open the Curriculum tab',
									'rooster-lms'
								) }
							</Button>
						}
					/>
				) }
			</section>
		</div>
	);
}
