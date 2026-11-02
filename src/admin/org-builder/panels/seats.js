/**
 * SB-P: the Seats tab — a unit's seat pool (unit.pool with the old limit as `expect`; null clears it) and its use,
 * the pool above it that its learners count toward, and the add-ons' credit badges with their link (LTI credit
 * account and cap, SB-Q11: a badge and a link in phase 1). On the organisation node: the organisation's seats, read
 * only (site staff set them elsewhere).
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { FLAGS } from '../contract';
import { AddonBadges, Button, Field, Meter, Notice, Section } from './ui';
import {
	allows,
	ancestorsOf,
	applyStep,
	errorText,
	kindOf,
	modelOf,
	nameOf,
	num,
	patchUnit,
	unitById,
	useApi,
} from './common';
import { kitClass } from '../../kit/chrome-kit';

/**
 * The add-on lines that are about seats or credits (LTI's credit account and cap, SB-Q11).
 *
 * @param {Array<Object>} addons Badges.
 * @return {Array<Object>} Badges.
 */
export function creditAddons( addons ) {
	return ( Array.isArray( addons ) ? addons : [] ).filter( ( a ) =>
		/^lti|credit|seat|cap/i.test( String( a && a.key ) )
	);
}

/**
 * "38 of 40 seats used".
 *
 * @param {number} used  Used.
 * @param {number} limit Limit.
 * @return {string} Text.
 */
export function usageText( used, limit ) {
	return sprintf(
		/* translators: 1: seats in use; 2: the seat limit. */
		__( '%1$s of %2$s seats used', 'rooster-lms' ),
		num( used ),
		num( limit )
	);
}

/**
 * The tab.
 *
 * @param {Object} props      PanelProps.
 * @param {Object} props.node Node.
 * @return {Element} Tab.
 */
export default function SeatsPanel( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const { node } = props;
	const isOrg = node && 'org' === node.kind;
	const unit = isOrg
		? null
		: ( node && unitById( model, node.id ) ) || ( node && node.data );
	const has =
		unit && null !== unit.seat_limit && undefined !== unit.seat_limit;
	const [ draft, setDraft ] = useState(
		has ? String( unit.seat_limit ) : ''
	);
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		setDraft( has ? String( unit.seat_limit ) : '' );
		setError( '' );
	}, [ has, unit && unit.id, unit && unit.seat_limit ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const org = model.org || {};
	if ( isOrg ) {
		const limited = null !== org.seat_limit && undefined !== org.seat_limit;
		return (
			<div className="rl-obp-panel rl-obp-panel--seats">
				<Section
					title={ __( 'Organisation seats', 'rooster-lms' ) }
					help={ __(
						"The most learners the whole organisation may have at once. Site staff change it in the organisation's settings.",
						'rooster-lms'
					) }
				>
					{ limited ? (
						<>
							<Meter
								used={ org.seats_used }
								limit={ org.seat_limit }
								label={ usageText(
									org.seats_used,
									org.seat_limit
								) }
							/>
							<p className="rl-obp-meta">
								{ usageText( org.seats_used, org.seat_limit ) }
							</p>
						</>
					) : (
						<p className="rl-obp-meta">
							{ sprintf(
								/* translators: %s: seats in use. */
								__(
									'No limit; %s seats in use.',
									'rooster-lms'
								),
								num( org.seats_used )
							) }
						</p>
					) }
				</Section>
				{ creditAddons( org.addons ).length > 0 && (
					<Section title={ __( 'Credits', 'rooster-lms' ) }>
						<AddonBadges addons={ creditAddons( org.addons ) } />
					</Section>
				) }
			</div>
		);
	}
	if ( ! unit ) {
		return null;
	}
	const name = nameOf( model, unit );
	const editable =
		!! ( unit.can && unit.can.pool ) && 2 !== Number( unit.state );
	const above = ancestorsOf( model, unit.id )
		.reverse()
		.find( ( u ) => null !== u.seat_limit && undefined !== u.seat_limit );

	const save = ( value ) => {
		setError( '' );
		setBusy( true );
		return applyStep( api, {
			label: sprintf(
				/* translators: %s: a unit's name. */
				__( 'Change the seat pool of %s', 'rooster-lms' ),
				name
			),
			ops: [
				{
					op: 'unit.pool',
					id: unit.id,
					seat_limit: value,
					expect: {
						seat_limit: has ? Number( unit.seat_limit ) : null,
					},
				},
			],
			optimistic: patchUnit( unit.id, { seat_limit: value } ),
			announce:
				null === value
					? sprintf(
							/* translators: %s: a unit's name. */
							__( 'Seat pool of %s removed', 'rooster-lms' ),
							name
					  )
					: sprintf(
							/* translators: 1: a unit's name; 2: a number of seats. */
							__(
								'Seat pool of %1$s set to %2$s',
								'rooster-lms'
							),
							name,
							num( value )
					  ),
		} )
			.catch( ( e ) => setError( errorText( e ) ) )
			.finally( () => setBusy( false ) );
	};

	const submit = ( event ) => {
		event.preventDefault();
		const value = parseInt( draft, 10 );
		if ( ! ( value >= 0 ) || String( value ) !== String( draft ).trim() ) {
			setError(
				__(
					'Enter a whole number of seats (0 or more).',
					'rooster-lms'
				)
			);
			return;
		}
		if ( has && value === Number( unit.seat_limit ) ) {
			return;
		}
		save( value );
	};

	return (
		<div className="rl-obp-panel rl-obp-panel--seats">
			{ ! allows( model, unit, FLAGS.WALLET ) ? (
				<Notice tone="info">
					{ sprintf(
						/* translators: %s: a unit type's or level's name. */
						__(
							"A unit of this kind (%s) can't hold a seat pool. Allow it in its rules first.",
							'rooster-lms'
						),
						kindOf( model, unit )
					) }
				</Notice>
			) : (
				<Section
					title={ __( 'Seat pool', 'rooster-lms' ) }
					help={ __(
						'The most learners this unit and the units below it may have at once.',
						'rooster-lms'
					) }
				>
					{ has && (
						<>
							<Meter
								used={ unit.seats_used }
								limit={ unit.seat_limit }
								label={ usageText(
									unit.seats_used,
									unit.seat_limit
								) }
							/>
							<p className="rl-obp-meta">
								{ usageText(
									unit.seats_used,
									unit.seat_limit
								) }
							</p>
						</>
					) }
					{ editable ? (
						<form
							className="rl-obp-form rl-obp-form--inline"
							onSubmit={ submit }
						>
							<Field
								label={ __( 'Seats', 'rooster-lms' ) }
								error={ error }
							>
								{ ( { id, describedBy, invalid } ) => (
									<input
										id={ id }
										className={ kitClass(
											'rooster-lms-input rl-obp-input--num',
											{ short: true }
										) }
										type="number"
										min="0"
										step="1"
										inputMode="numeric"
										value={ draft }
										aria-describedby={ describedBy }
										aria-invalid={ invalid || undefined }
										onChange={ ( e ) =>
											setDraft( e.target.value )
										}
									/>
								) }
							</Field>
							<Button
								type="submit"
								variant="primary"
								size="sm"
								disabled={ busy }
							>
								{ has
									? __( 'Save', 'rooster-lms' )
									: __( 'Set a pool', 'rooster-lms' ) }
							</Button>
							{ has && (
								<Button
									variant="ghost"
									size="sm"
									disabled={ busy }
									onClick={ () => save( null ) }
								>
									{ __( 'Remove the pool', 'rooster-lms' ) }
								</Button>
							) }
						</form>
					) : (
						! has && (
							<p className="rl-obp-meta">
								{ __(
									'No seat pool of its own.',
									'rooster-lms'
								) }
							</p>
						)
					) }
					{ ! editable && (
						<Notice tone="destructive">{ error }</Notice>
					) }
				</Section>
			) }
			<p className="rl-obp-help">
				{ above
					? sprintf(
							/* translators: 1: a unit's name; 2: seats in use; 3: the seat limit. */
							__(
								'Its learners also count toward the pool of %1$s: %2$s of %3$s.',
								'rooster-lms'
							),
							nameOf( model, above ),
							num( above.seats_used ),
							num( above.seat_limit )
					  )
					: __(
							"Its learners count toward the organisation's seats.",
							'rooster-lms'
					  ) }
			</p>
			{ creditAddons( unit.addons ).length > 0 && (
				<Section title={ __( 'Credits', 'rooster-lms' ) }>
					<AddonBadges addons={ creditAddons( unit.addons ) } />
				</Section>
			) }
		</div>
	);
}
