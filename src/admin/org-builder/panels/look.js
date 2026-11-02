/**
 * SB-P: the Look tab (SB-D11 "Look" = the UI template; §3) — the organisation's look (org.look) or a unit's own look
 * (unit.look with the old key as `expect`; '' = inherit), shown as cards with their swatches. The inherited choice
 * says where it comes from ("Inherited from Hotel Athens: Rooster One Dark"). Organisation managers change looks
 * (SB-Q7); everyone else reads.
 */
import { useId, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import { Notice, Section, Swatches, cx } from './ui';
import {
	applyStep,
	errorText,
	inheritedLook,
	lookByKey,
	lookLabel,
	modelOf,
	nameOf,
	patchOrg,
	patchUnit,
	rootOf,
	siteLook,
	unitById,
	useApi,
} from './common';
import { byName } from '../collate';

/**
 * The sentence of an inherited look.
 *
 * @param {Object}        model  Model.
 * @param {number|string} unitId Unit (0 / the root: the organisation).
 * @return {string} Sentence.
 */
export function inheritLabel( model, unitId ) {
	const from = inheritedLook( model, unitId );
	if ( 'unit' === from.from ) {
		return sprintf(
			/* translators: 1: a unit's name; 2: the name of a look. */
			__( 'Inherited from %1$s: %2$s', 'rooster-lms' ),
			nameOf( model, from.unit ),
			lookLabel( model, from.key )
		);
	}
	if ( 'org' === from.from ) {
		return sprintf(
			/* translators: %s: the name of a look. */
			__( 'Inherited from the organisation: %s', 'rooster-lms' ),
			lookLabel( model, from.key )
		);
	}
	return sprintf(
		/* translators: %s: the name of a look. */
		__( 'Inherited from the site: %s', 'rooster-lms' ),
		lookLabel( model, siteLook( model ) )
	);
}

/**
 * The tab.
 *
 * @param {Object} props      PanelProps.
 * @param {Object} props.node Node.
 * @return {Element} Tab.
 */
export default function LookPanel( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const { node } = props;
	const name = useId();
	const [ error, setError ] = useState( '' );
	const isOrg = node && 'org' === node.kind;
	const unit = isOrg
		? rootOf( model )
		: ( node && unitById( model, node.id ) ) || ( node && node.data );
	const org = model.org || {};
	const template = 'template' === model.mode;
	const editable =
		( template || !! ( org.can && org.can.look ) ) &&
		! ( unit && unit.context ) &&
		! ( unit && 2 === Number( unit.state ) );
	const current = isOrg
		? org.ui_template || ''
		: ( unit && unit.ui_template ) || '';
	// SB-FX: the looks alphabetical in the viewer's language ("Inherit" stays first).
	const looks = byName( model.looks || [], ( l ) => l.label, model );

	const choose = ( key ) => {
		if ( key === current || ! editable ) {
			return;
		}
		setError( '' );
		const label = lookByKey( model, key ) ? lookLabel( model, key ) : '';
		const step = isOrg
			? {
					label: template
						? __(
								"Change the template's default look",
								'rooster-lms'
						  )
						: __( "Change the organisation's look", 'rooster-lms' ),
					ops: [ { op: 'org.look', ui_template: key } ],
					optimistic: patchOrg( { ui_template: key } ),
			  }
			: {
					label: sprintf(
						/* translators: %s: a unit's name. */
						__( 'Change the look of %s', 'rooster-lms' ),
						nameOf( model, unit )
					),
					ops: [
						{
							op: 'unit.look',
							id: unit.id,
							ui_template: key,
							expect: { ui_template: current },
						},
					],
					optimistic: patchUnit( unit.id, { ui_template: key } ),
			  };
		step.announce = key
			? sprintf(
					/* translators: %s: the name of a look. */
					__( 'Look set to %s', 'rooster-lms' ),
					label
			  )
			: __( 'Look inherited again', 'rooster-lms' );
		applyStep( api, step ).catch( ( e ) => setError( errorText( e ) ) );
	};

	let inherit = inheritLabel( model, unit && unit.id );
	if ( isOrg ) {
		inherit = template
			? __( "The site's look", 'rooster-lms' )
			: inheritLabel( model, 0 );
	}
	let title = _x( 'Look', 'UI template', 'rooster-lms' );
	if ( isOrg ) {
		title = template
			? __( 'Default look of the template', 'rooster-lms' )
			: __( 'Look of the organisation', 'rooster-lms' );
	}
	const options = [
		{
			key: '',
			label: isOrg
				? __( "Use the site's look", 'rooster-lms' )
				: __( 'Use inherited', 'rooster-lms' ),
			description: inherit,
			swatches: (
				lookByKey(
					model,
					inheritedLook( model, isOrg ? 0 : unit && unit.id ).key ||
						siteLook( model )
				) || {}
			).swatches,
		},
		...looks,
	];

	return (
		<div className="rl-obp-panel rl-obp-panel--look">
			<Section
				title={ title }
				help={
					isOrg
						? __(
								'What its people see on the portal. Units inherit it unless they choose their own.',
								'rooster-lms'
						  )
						: __(
								'What the people of this unit and the units below it see on the portal.',
								'rooster-lms'
						  )
				}
			>
				{ ! editable && (
					<Notice tone="info">
						{ ( unit && unit.context ) ||
						( unit && 2 === Number( unit.state ) )
							? __(
									"This unit's look can't be changed here.",
									'rooster-lms'
							  )
							: __(
									"Only the organisation's managers can change looks.",
									'rooster-lms'
							  ) }
					</Notice>
				) }
				<div
					className="rl-obp-looks"
					role="radiogroup"
					aria-label={ _x( 'Look', 'UI template', 'rooster-lms' ) }
				>
					{ options.map( ( look ) => {
						const checked = look.key === current;
						const id = name + '-' + ( look.key || 'inherit' );
						return (
							<label
								key={ look.key || 'inherit' }
								htmlFor={ id }
								className={ cx(
									'rl-obp-look',
									checked && 'is-checked',
									! editable && 'is-readonly'
								) }
							>
								<input
									id={ id }
									type="radio"
									name={ name }
									className="rl-obp-look__input"
									value={ look.key }
									checked={ checked }
									disabled={ ! editable }
									onChange={ () => choose( look.key ) }
								/>
								<Swatches colors={ look.swatches } />
								<span className="rl-obp-look__text">
									<span className="rl-obp-look__label">
										{ look.label }
									</span>
									{ look.description && (
										<span className="rl-obp-look__desc">
											{ look.description }
										</span>
									) }
								</span>
							</label>
						);
					} ) }
				</div>
				<Notice tone="destructive">{ error }</Notice>
			</Section>
		</div>
	);
}
