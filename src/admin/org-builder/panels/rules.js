/**
 * SB-P: the rules of a unit type or a level — what it allows (FLAGS), the types it may contain, whether it may sit at
 * the top — shared by the Allows tab (a unit's rules, §2.1) and the type / level node's tab. Every change is one step
 * (type.update with `expect`, or levels.set with the old list; SB-D07). Removing a flag first asks R136 what it would
 * do: units of that type that use it make the server refuse, so the ask-first dialog says which (SB-D09).
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Notice, Section, Toggle } from './ui';
import {
	applyStep,
	errorText,
	flagRows,
	hasFlag,
	isTypeMode,
	modelOf,
	say,
	sameId,
	typeById,
	unitsOfType,
	withFlag,
} from './common';
import { byName } from '../collate';

/**
 * Whether the viewer may edit the structure's rules (manage_org: org.can.types; template mode: always).
 *
 * @param {Object} model Model.
 * @return {boolean} Whether.
 */
export function canEditRules( model ) {
	if ( model && 'template' === model.mode ) {
		return true;
	}
	return !! ( model && model.org && model.org.can && model.org.can.types );
}

/**
 * The step that sets one field of a type (type.update with the old value as `expect`).
 *
 * @param {Object} type  Type.
 * @param {string} field Field.
 * @param {*}      value New value.
 * @param {string} label Undo label.
 * @return {Object} Step.
 */
export function typeStep( type, field, value, label ) {
	return {
		label,
		ops: [
			{
				op: 'type.update',
				id: type.id,
				[ field ]: value,
				expect: { [ field ]: type[ field ] },
			},
		],
		optimistic: ( model ) => ( {
			...model,
			types: ( model.types || [] ).map( ( t ) =>
				sameId( t.id, type.id ) ? { ...t, [ field ]: value } : t
			),
		} ),
	};
}

/**
 * The step that changes one level (levels.set with the whole old list as `expect`).
 *
 * @param {Object} model Model.
 * @param {number} depth Depth.
 * @param {Object} patch Fields.
 * @param {string} label Undo label.
 * @return {Object} Step.
 */
export function levelStep( model, depth, patch, label ) {
	const old = ( model.levels || [] ).map( ( l ) => ( {
		depth: Number( l.depth ),
		singular: l.singular,
		plural: l.plural,
		flags: Number( l.flags ) || 0,
	} ) );
	const next = old.map( ( l ) =>
		l.depth === Number( depth ) ? { ...l, ...patch } : l
	);
	return {
		label,
		ops: [ { op: 'levels.set', levels: next, expect: { levels: old } } ],
		optimistic: ( m ) => ( { ...m, levels: next } ),
	};
}

/**
 * The rules editor.
 *
 * @param {Object}  props        Props.
 * @param {Object}  props.api    BuilderApi.
 * @param {Object}  props.rule   ruleOf() of the unit, or a type / level node as a rule.
 * @param {boolean} [props.full] Also the top switch and the child types (the type's own tab).
 * @return {Element} Editor.
 */
export default function RulesEditor( { api, rule, full } ) {
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	if ( ! rule ) {
		return null;
	}
	const model = modelOf( api );
	const editable = canEditRules( model );
	const types = isTypeMode( model ) && 'type' === rule.kind;
	const type = types ? rule.data : null;

	const run = ( step ) => {
		setError( '' );
		setBusy( true );
		return applyStep( api, step )
			.catch( ( e ) => setError( errorText( e ) ) )
			.finally( () => setBusy( false ) );
	};

	const setFlag = async ( bit, on ) => {
		const flags = withFlag( rule.flags, bit, on );
		const label = sprintf(
			/* translators: %s: a unit type's or level's name, e.g. "Department". */
			__( 'Change what %s allows', 'rooster-lms' ),
			rule.singular
		);
		if ( types ) {
			if ( ! on && api && 'function' === typeof api.impact ) {
				const op = { op: 'type.update', id: type.id, flags };
				let impact = null;
				try {
					impact = await api.impact( op );
				} catch ( e ) {
					impact = null;
				}
				if ( impact && impact.refused ) {
					if ( 'function' === typeof api.openDialog ) {
						await api.openDialog( 'confirmImpact', {
							op,
							impact,
							title: label,
						} );
					}
					return;
				}
			}
			await run( typeStep( type, 'flags', flags, label ) );
		} else {
			await run( levelStep( model, rule.id, { flags }, label ) );
		}
		const what = ( flagRows().find( ( f ) => f.bit === bit ) || {} ).label;
		say(
			api,
			on
				? sprintf(
						/* translators: 1: what is allowed, e.g. "Seat pool"; 2: a unit type's name. */
						__( '%1$s allowed for every %2$s', 'rooster-lms' ),
						what,
						rule.singular
				  )
				: sprintf(
						/* translators: 1: what is allowed, e.g. "Seat pool"; 2: a unit type's name. */
						__( '%1$s no longer allowed for %2$s', 'rooster-lms' ),
						what,
						rule.singular
				  )
		);
	};

	const setChild = ( id, on ) => {
		const old = ( type.children || [] ).map( String );
		const next = on
			? [ ...( type.children || [] ), id ]
			: ( type.children || [] ).filter( ( c ) => ! sameId( c, id ) );
		if ( on && old.includes( String( id ) ) ) {
			return;
		}
		run(
			typeStep(
				type,
				'children',
				next,
				sprintf(
					/* translators: %s: a unit type's name. */
					__( 'Change what %s may contain', 'rooster-lms' ),
					rule.singular
				)
			)
		);
	};

	const count = types
		? unitsOfType( model, type.id )
		: ( model.units || [] ).filter(
				( u ) =>
					Number( u.depth ) === Number( rule.id ) &&
					2 !== Number( u.state ) &&
					! u.context
		  ).length;

	return (
		<div className="rl-obp-rules">
			<p className="rl-obp-help">
				{ types
					? sprintf(
							/* translators: 1: a unit type's name; 2: how many units have it. */
							_n(
								'These are the rules of every %1$s (%2$d unit).',
								'These are the rules of every %1$s (%2$d units).',
								count,
								'rooster-lms'
							),
							rule.singular,
							count
					  )
					: sprintf(
							/* translators: 1: a level's name; 2: how many units are at that level. */
							_n(
								'These are the rules of every unit at this level: %1$s (%2$d unit).',
								'These are the rules of every unit at this level: %1$s (%2$d units).',
								count,
								'rooster-lms'
							),
							rule.singular,
							count
					  ) }
			</p>
			{ ! editable && (
				<Notice tone="info">
					{ __(
						"Only the organisation's managers can change these rules.",
						'rooster-lms'
					) }
				</Notice>
			) }
			<Section title={ __( 'What it allows', 'rooster-lms' ) }>
				<div className="rl-obp-checks">
					{ flagRows().map( ( f ) => (
						<Toggle
							key={ f.bit }
							check
							label={ f.label }
							help={ f.help }
							checked={ hasFlag( rule.flags, f.bit ) }
							disabled={ ! editable || busy }
							onChange={ ( on ) => setFlag( f.bit, on ) }
						/>
					) ) }
				</div>
			</Section>
			{ types && (
				<Section
					title={ __( 'May contain', 'rooster-lms' ) }
					help={
						full
							? ''
							: __(
									'The kinds of unit that can be added inside it.',
									'rooster-lms'
							  )
					}
				>
					{ ( model.types || [] ).length ? (
						<div className="rl-obp-checks rl-obp-checks--cols">
							{ byName(
								model.types || [],
								( t ) => t.plural || t.singular,
								model
							).map( ( t ) => (
								<Toggle
									key={ t.id }
									check
									label={ t.plural || t.singular }
									checked={ ( type.children || [] ).some(
										( c ) => sameId( c, t.id )
									) }
									disabled={ ! editable || busy }
									onChange={ ( on ) => setChild( t.id, on ) }
								/>
							) ) }
						</div>
					) : null }
				</Section>
			) }
			{ types && full && (
				<Toggle
					label={ __(
						'May sit at the top (directly under the organisation)',
						'rooster-lms'
					) }
					checked={ !! type.top }
					disabled={ ! editable || busy }
					onChange={ ( on ) =>
						run(
							typeStep(
								type,
								'top',
								on,
								sprintf(
									/* translators: %s: a unit type's name. */
									__(
										'Change where %s may sit',
										'rooster-lms'
									),
									rule.singular
								)
							)
						)
					}
				/>
			) }
			{ ! types && ! full && (
				<p className="rl-obp-help">
					{ __(
						'With levels, every unit holds the units of the next level. Switch to unit types (organisation details) to let one kind of unit hold different kinds.',
						'rooster-lms'
					) }
				</p>
			) }
			<Notice tone="destructive">{ error }</Notice>
		</div>
	);
}

/**
 * The type.order step that moves one type by `by` places.
 *
 * @param {Object}        model Model.
 * @param {number|string} id    Type ID.
 * @param {number}        by    -1 up, +1 down.
 * @return {Object|null} Step, null at an end.
 */
export function orderStep( model, id, by ) {
	const ids = ( model.types || [] ).map( ( t ) => t.id );
	const i = ids.findIndex( ( x ) => sameId( x, id ) );
	const j = i + by;
	if ( i < 0 || j < 0 || j >= ids.length ) {
		return null;
	}
	const next = ids.slice();
	next.splice( i, 1 );
	next.splice( j, 0, ids[ i ] );
	const type = typeById( model, id );
	return {
		label: sprintf(
			/* translators: %s: a unit type's name. */
			__( 'Move %s', 'rooster-lms' ),
			( type && type.singular ) || ''
		),
		coalesce: 'type.order',
		ops: [ { op: 'type.order', ids: next } ],
		optimistic: ( m ) => ( {
			...m,
			types: next
				.map( ( x ) =>
					( m.types || [] ).find( ( t ) => sameId( t.id, x ) )
				)
				.filter( Boolean ),
		} ),
		announce: sprintf(
			/* translators: 1: a unit type's name; 2: its new position; 3: how many types. */
			__( '%1$s moved to position %2$d of %3$d', 'rooster-lms' ),
			( type && type.singular ) || '',
			j + 1,
			ids.length
		),
	};
}
