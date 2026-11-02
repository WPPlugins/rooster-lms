/**
 * SB-P: the Courses tab — the open offerings (R124 GET ?unit_id=) and the course intakes (R77 GET ?unit_id=&kind=
 * course_intake) at a unit and below it, loaded when the tab opens; "New course intake" (R77 POST kind course_intake
 * with the unit: organisation managers and, SB-Q5, the unit's own managers for their subtree) and "New offering"
 * (R124 POST: organisation managers). These are not structure steps: they are not on the Undo stack.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { FLAGS } from '../contract';
import { Badge, Button, Empty, Field, Notice, Section } from './ui';
import {
	allows,
	errorText,
	kindOf,
	linkOf,
	modelOf,
	nameOf,
	num,
	orgIdOf,
	rest,
	say,
	unitById,
	useApi,
	withQuery,
} from './common';
import { byName } from '../collate';
import { kitClass } from '../../kit/chrome-kit';

/**
 * "2026-10-17T09:30" (datetime-local) → "2026-10-17 09:30" (the routes' local format).
 *
 * @param {string} value Input value.
 * @return {string} Y-m-d H:i or ''.
 */
export function toLocal( value ) {
	const m = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/.exec(
		String( value || '' )
	);
	return m ? m[ 1 ] + ' ' + m[ 2 ] : '';
}

/**
 * A period for people ("2026-10-17 09:30 – 2026-12-20 17:00").
 *
 * @param {Object} row A cohort or offering ({starts_local, ends_local}).
 * @return {string} Text.
 */
function period( row ) {
	return [ row.starts_local, row.ends_local ].filter( Boolean ).join( ' – ' );
}

/**
 * The form of a new course intake or offering.
 *
 * @param {Object}        props          Props.
 * @param {string}        props.kind     intake | offering.
 * @param {Array<Object>} props.courses  The catalogue's courses.
 * @param {Array<Object>} props.intakes  The unit's intakes (an offering may name one of its course).
 * @param {Function}      props.onSubmit ( body ) → Promise.
 * @param {Function}      props.onCancel Cancel.
 * @return {Element} Form.
 */
function NewForm( { kind, courses, intakes, onSubmit, onCancel } ) {
	const [ course, setCourse ] = useState( '' );
	const [ intake, setIntake ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const [ starts, setStarts ] = useState( '' );
	const [ ends, setEnds ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const submit = ( event ) => {
		event.preventDefault();
		if (
			! course ||
			! starts ||
			! ends ||
			( 'intake' === kind && ! name.trim() )
		) {
			setError(
				__(
					'Fill in the course, the name and both dates.',
					'rooster-lms'
				)
			);
			return;
		}
		if ( toLocal( ends ) <= toLocal( starts ) ) {
			setError(
				__( 'The end must come after the start.', 'rooster-lms' )
			);
			return;
		}
		setError( '' );
		setBusy( true );
		const body = {
			course_id: Number( course ),
			name: name.trim(),
			starts_at: toLocal( starts ),
			ends_at: toLocal( ends ),
		};
		if ( 'offering' === kind && intake ) {
			body.cohort_id = Number( intake );
		}
		onSubmit( body )
			.catch( ( e ) => setError( errorText( e ) ) )
			.finally( () => setBusy( false ) );
	};
	const ofCourse = intakes.filter(
		( c ) => String( c.course_id ) === String( course )
	);
	return (
		<form className="rl-obp-form rl-obp-card" onSubmit={ submit }>
			<Field label={ __( 'Course', 'rooster-lms' ) }>
				{ ( { id } ) => (
					<select
						id={ id }
						className={ kitClass( 'rooster-lms-select' ) }
						value={ course }
						required
						onChange={ ( e ) => setCourse( e.target.value ) }
					>
						<option value="">
							{ __( 'Choose a course', 'rooster-lms' ) }
						</option>
						{ byName( courses, ( c ) => c.title ).map( ( c ) => (
							<option
								key={ c.course_id }
								value={ String( c.course_id ) }
							>
								{ c.title }
							</option>
						) ) }
					</select>
				) }
			</Field>
			{ 'offering' === kind && ofCourse.length > 0 && (
				<Field
					label={ __( 'Course intake (optional)', 'rooster-lms' ) }
				>
					{ ( { id } ) => (
						<select
							id={ id }
							className={ kitClass( 'rooster-lms-select' ) }
							value={ intake }
							onChange={ ( e ) => setIntake( e.target.value ) }
						>
							<option value="">
								{ __( 'None', 'rooster-lms' ) }
							</option>
							{ byName( ofCourse, ( c ) => c.name ).map(
								( c ) => (
									<option
										key={ c.id }
										value={ String( c.id ) }
									>
										{ c.name }
									</option>
								)
							) }
						</select>
					) }
				</Field>
			) }
			<Field
				label={
					'intake' === kind
						? __( 'Name', 'rooster-lms' )
						: __( 'Name (optional)', 'rooster-lms' )
				}
				help={
					'offering' === kind
						? __(
								"Empty: the course's title is shown.",
								'rooster-lms'
						  )
						: ''
				}
			>
				{ ( { id, describedBy } ) => (
					<input
						id={ id }
						className={ kitClass( 'rooster-lms-input' ) }
						type="text"
						maxLength={ 190 }
						value={ name }
						aria-describedby={ describedBy }
						onChange={ ( e ) => setName( e.target.value ) }
					/>
				) }
			</Field>
			<div className="rl-obp-form__row">
				<Field label={ __( 'Starts', 'rooster-lms' ) }>
					{ ( { id } ) => (
						<input
							id={ id }
							className={ kitClass( 'rooster-lms-input' ) }
							type="datetime-local"
							value={ starts }
							required
							onChange={ ( e ) => setStarts( e.target.value ) }
						/>
					) }
				</Field>
				<Field label={ __( 'Ends', 'rooster-lms' ) }>
					{ ( { id } ) => (
						<input
							id={ id }
							className={ kitClass( 'rooster-lms-input' ) }
							type="datetime-local"
							value={ ends }
							required
							onChange={ ( e ) => setEnds( e.target.value ) }
						/>
					) }
				</Field>
			</div>
			<Notice tone="destructive">{ error }</Notice>
			<p className="rl-obp-actions">
				<Button
					type="submit"
					variant="primary"
					size="sm"
					disabled={ busy }
				>
					{ 'intake' === kind
						? __( 'Create course intake', 'rooster-lms' )
						: __( 'Create offering', 'rooster-lms' ) }
				</Button>
				<Button variant="ghost" size="sm" onClick={ onCancel }>
					{ __( 'Cancel', 'rooster-lms' ) }
				</Button>
			</p>
		</form>
	);
}

/**
 * The tab.
 *
 * @param {Object} props      PanelProps.
 * @param {Object} props.node Node.
 * @return {Element} Tab.
 */
export default function CoursesPanel( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const { node } = props;
	const unit =
		( node && unitById( model, node.id ) ) || ( node && node.data );
	const orgId = orgIdOf( api );
	const unitId = unit ? unit.id : 0;
	const [ data, setData ] = useState( {
		loading: true,
		offerings: [],
		intakes: [],
		error: '',
	} );
	const [ courses, setCourses ] = useState( null );
	const [ form, setForm ] = useState( '' );

	const load = useCallback( () => {
		if ( ! orgId || ! unitId || 'number' !== typeof unitId ) {
			setData( {
				loading: false,
				offerings: [],
				intakes: [],
				error: '',
			} );
			return;
		}
		setData( ( d ) => ( { ...d, loading: true, error: '' } ) );
		Promise.all( [
			rest(
				withQuery( `orgs/${ orgId }/offerings`, {
					unit_id: unitId,
					state: 'open',
					per_page: 20,
					counts: 1,
				} )
			),
			rest(
				withQuery( `orgs/${ orgId }/cohorts`, {
					unit_id: unitId,
					kind: 'course_intake',
				} )
			),
		] )
			.then( ( [ offerings, intakes ] ) =>
				setData( {
					loading: false,
					offerings: ( offerings && offerings.items ) || [],
					intakes:
						( intakes && intakes.items ) ||
						( Array.isArray( intakes ) ? intakes : [] ),
					error: '',
				} )
			)
			.catch( ( e ) =>
				setData( {
					loading: false,
					offerings: [],
					intakes: [],
					error: errorText( e ),
				} )
			);
	}, [ orgId, unitId ] );

	useEffect( () => {
		load();
		setForm( '' );
	}, [ load ] );

	const open = ( kind ) => {
		setForm( kind );
		if ( null === courses ) {
			rest( `orgs/${ orgId }/catalogue` )
				.then( ( answer ) =>
					setCourses( ( answer && answer.items ) || [] )
				)
				.catch( () => setCourses( [] ) );
		}
	};

	if ( ! unit ) {
		return null;
	}
	const name = nameOf( model, unit );
	const org = model.org || {};
	const orgManager = !! ( org.can && org.can.types );
	const mayIntake =
		( orgManager || !! ( unit.can && unit.can.roles ) ) &&
		! unit.context &&
		2 !== Number( unit.state );
	const mayOffer = orgManager && ! unit.context && 2 !== Number( unit.state );

	const create = ( kind ) => ( body ) =>
		rest(
			'intake' === kind
				? `orgs/${ orgId }/cohorts`
				: `orgs/${ orgId }/offerings`,
			{
				method: 'POST',
				data:
					'intake' === kind
						? { ...body, kind: 'course_intake', unit_id: unit.id }
						: { ...body, unit_id: unit.id },
			}
		).then( () => {
			setForm( '' );
			// SB-FIX UX-14: the checklist's Courses step is done at once (R134 counts them; no extra statement here).
			if ( api && 'function' === typeof api.patchModel ) {
				api.patchModel( ( m ) => ( {
					...m,
					org: {
						...( m.org || {} ),
						courses: ( Number( m.org && m.org.courses ) || 0 ) + 1,
					},
				} ) );
			}
			say(
				api,
				'intake' === kind
					? sprintf(
							/* translators: %s: a unit's name. */
							__( 'Course intake created at %s', 'rooster-lms' ),
							name
					  )
					: sprintf(
							/* translators: %s: a unit's name. */
							__( 'Offering created at %s', 'rooster-lms' ),
							name
					  )
			);
			load();
		} );

	const offeringsLink = linkOf( api, 'offerings', { rl_unit: unit.id } );
	const intakesLink = linkOf( api, 'cohorts', { rl_unit: unit.id } );

	return (
		<div className="rl-obp-panel rl-obp-panel--courses">
			{ ! allows( model, unit, FLAGS.CATALOGUE ) && (
				<Notice tone="info">
					{ sprintf(
						/* translators: %s: a unit type's or level's name. */
						__(
							'Courses are not offered at this kind of unit (%s) itself; its rules can allow it.',
							'rooster-lms'
						),
						kindOf( model, unit )
					) }
				</Notice>
			) }
			<Notice tone="destructive">{ data.error }</Notice>
			<Section
				title={ __( 'Course intakes', 'rooster-lms' ) }
				help={ __(
					'Groups of learners taking a course together, here and below.',
					'rooster-lms'
				) }
				aside={
					mayIntake && 'intake' !== form ? (
						<Button
							size="sm"
							variant="outline"
							onClick={ () => open( 'intake' ) }
						>
							{ __( 'New course intake', 'rooster-lms' ) }
						</Button>
					) : null
				}
			>
				{ 'intake' === form && (
					<NewForm
						kind="intake"
						courses={ courses || [] }
						intakes={ data.intakes }
						onSubmit={ create( 'intake' ) }
						onCancel={ () => setForm( '' ) }
					/>
				) }
				{ data.loading && (
					<p className="rl-obp-meta" role="status">
						{ __( 'Loading…', 'rooster-lms' ) }
					</p>
				) }
				{ ! data.loading &&
					! data.intakes.length &&
					'intake' !== form && (
						<Empty
							title={ __(
								'No course intakes here yet',
								'rooster-lms'
							) }
						/>
					) }
				{ data.intakes.length > 0 && (
					<ul className="rl-obp-list">
						{ data.intakes.map( ( c ) => (
							<li key={ c.id } className="rl-obp-list__row">
								<span className="rl-obp-list__main">
									<span className="rl-obp-list__title">
										{ c.name }
									</span>
									<span className="rl-obp-muted">
										{ [ c.unit_label, period( c ) ]
											.filter( Boolean )
											.join( ' · ' ) }
									</span>
								</span>
								<Badge tone="secondary">
									{ sprintf(
										/* translators: %s: number of learners. */
										__( '%s learners', 'rooster-lms' ),
										num( c.members )
									) }
								</Badge>
							</li>
						) ) }
					</ul>
				) }
				{ intakesLink && (
					<p className="rl-obp-actions">
						<a href={ intakesLink }>
							{ __( 'All course intakes', 'rooster-lms' ) }
						</a>
					</p>
				) }
			</Section>
			<Section
				title={ __( 'Open offerings', 'rooster-lms' ) }
				aside={
					mayOffer && 'offering' !== form ? (
						<Button
							size="sm"
							variant="outline"
							onClick={ () => open( 'offering' ) }
						>
							{ __( 'New offering', 'rooster-lms' ) }
						</Button>
					) : null
				}
			>
				{ 'offering' === form && (
					<NewForm
						kind="offering"
						courses={ courses || [] }
						intakes={ data.intakes }
						onSubmit={ create( 'offering' ) }
						onCancel={ () => setForm( '' ) }
					/>
				) }
				{ ! data.loading &&
					! data.offerings.length &&
					'offering' !== form && (
						<Empty
							title={ __(
								'No open offerings here',
								'rooster-lms'
							) }
						/>
					) }
				{ data.offerings.length > 0 && (
					<ul className="rl-obp-list">
						{ data.offerings.map( ( o ) => (
							<li key={ o.id } className="rl-obp-list__row">
								<span className="rl-obp-list__main">
									<span className="rl-obp-list__title">
										{ o.display_name }
									</span>
									<span className="rl-obp-muted">
										{ [
											o.cohort_name,
											o.unit_label,
											period( o ),
										]
											.filter( Boolean )
											.join( ' · ' ) }
									</span>
								</span>
								{ o.learners && (
									<Badge tone="secondary">
										{ sprintf(
											/* translators: %s: number of learners. */
											__( '%s learners', 'rooster-lms' ),
											num( o.learners.active )
										) }
									</Badge>
								) }
							</li>
						) ) }
					</ul>
				) }
				{ offeringsLink && (
					<p className="rl-obp-actions">
						<a href={ offeringsLink }>
							{ __( 'All offerings', 'rooster-lms' ) }
						</a>
					</p>
				) }
			</Section>
		</div>
	);
}
