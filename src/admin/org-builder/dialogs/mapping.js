/**
 * SB-P: the mapping step of applying a template to an organisation that has units (HC-1.1 §5.3, R131) — each level or
 * type the units use becomes one of the template's types, and each unit that does not fit as proposed gets its own
 * choice; R131 (POST /orgs/{org}/structure/preview, lock-free, writes nothing) proposes and checks again after every
 * change. Apply is possible once nothing is left that does not fit. Props {template}; resolves {map} or null.
 * Lazy chunk org-builder-mapping.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Dialog, Notice } from '../panels/ui';
import {
	errorText,
	isTypeMode,
	levelAt,
	modelOf,
	nameOf,
	num,
	orgIdOf,
	realUnits,
	rest,
	textOf,
	typeById,
	unitById,
} from '../panels/common';
import { byName } from '../collate';
import { kitClass } from '../../kit/chrome-kit';
import { Table } from '../../kit/table';

/**
 * Why a unit does not fit (Templates' violations), for people.
 *
 * @param {string} reason Reason.
 * @return {string} Words.
 */
export function violationText( reason ) {
	return (
		{
			unmapped: __( 'No type chosen for it', 'rooster-lms' ),
			unknown_type: __(
				"The type chosen is not one of the template's",
				'rooster-lms'
			),
			type_rule: __(
				"Its new type may not sit under its parent's",
				'rooster-lms'
			),
			type_flags: __(
				'Its new type would not allow what it holds (members, a seat pool or managers)',
				'rooster-lms'
			),
		}[ reason ] || __( 'It does not fit', 'rooster-lms' )
	);
}

/**
 * The rows of the "Now → Becomes" table: one per level or type the organisation's units use.
 *
 * @param {Object} model Model.
 * @return {Array<{key: string, label: string}>} Rows.
 */
export function mappingRows( model ) {
	const seen = new Map();
	realUnits( model ).forEach( ( u ) => {
		if ( isTypeMode( model ) ) {
			const type = typeById( model, u.type_id );
			if ( type && ! seen.has( type.key ) ) {
				seen.set( type.key, type.singular );
			}
		} else {
			const key = 'level_' + Number( u.depth );
			if ( ! seen.has( key ) ) {
				seen.set(
					key,
					( levelAt( model, u.depth ) || {} ).singular || key
				);
			}
		}
	} );
	return Array.from( seen, ( [ key, label ] ) => ( { key, label } ) );
}

/**
 * The template's types to choose from: key → label (its `types`, else the values R131 proposed).
 *
 * @param {Object} template Template (gallery).
 * @param {Object} proposal R131's proposal.
 * @param {string} lang     Language.
 * @return {Array<{key: string, label: string}>} Choices.
 */
export function mappingChoices( template, proposal, lang ) {
	if (
		template &&
		Array.isArray( template.types ) &&
		template.types.length
	) {
		return template.types.map( ( t ) => ( {
			key: t.key,
			label: textOf( t.singular, lang ) || t.key,
		} ) );
	}
	const keys = new Set();
	[ 'types', 'levels', 'units' ].forEach( ( part ) =>
		Object.values( ( proposal && proposal[ part ] ) || {} ).forEach(
			( v ) => v && keys.add( v )
		)
	);
	return Array.from( keys, ( key ) => ( { key, label: key } ) );
}

/**
 * The dialog.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.api     BuilderApi.
 * @param {Object}   props.props   {template}.
 * @param {Function} props.onClose ( {map} | null ).
 * @return {Element} Dialog.
 */
export default function MappingDialog( { api, props, onClose } ) {
	const model = modelOf( api );
	const template = ( props && props.template ) || {};
	const side = isTypeMode( model ) ? 'types' : 'levels';
	const lang = model.editingLang || 'en';
	const rows = mappingRows( model );
	const [ map, setMap ] = useState( { [ side ]: {}, units: {} } );
	const [ preview, setPreview ] = useState( null );
	const [ listed, setListed ] = useState( [] );
	const [ error, setError ] = useState( '' );
	const [ checking, setChecking ] = useState( true );
	const seq = useRef( 0 );
	const first = useRef( true );

	useEffect( () => {
		const mine = ++seq.current;
		setChecking( true );
		const timer = setTimeout(
			() =>
				rest( `orgs/${ orgIdOf( api ) }/structure/preview`, {
					method: 'POST',
					data: first.current
						? { template: template.key }
						: { template: template.key, map },
				} )
					.then( ( answer ) => {
						if ( mine !== seq.current ) {
							return;
						}
						setPreview( answer );
						setError( '' );
						if ( first.current ) {
							first.current = false;
							const proposal =
								( answer && answer.proposal ) || {};
							setMap( {
								[ side ]: { ...( proposal[ side ] || {} ) },
								units: { ...( proposal.units || {} ) },
							} );
						}
						const ids = ( ( answer && answer.violations ) || [] )
							.map( ( v ) => Number( v.unit_id ) )
							.filter( ( id ) => id > 0 );
						setListed( ( old ) =>
							Array.from( new Set( [ ...old, ...ids ] ) )
						);
					} )
					.catch(
						( e ) =>
							mine === seq.current && setError( errorText( e ) )
					)
					.finally(
						() => mine === seq.current && setChecking( false )
					),
			first.current ? 0 : 300
		);
		return () => clearTimeout( timer );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- re-check whenever the choices change.
	}, [ map ] );

	const proposal = ( preview && preview.proposal ) || {};
	// SB-FX: the types to pick from, alphabetical in the editing language.
	const choices = byName(
		mappingChoices( template, proposal, lang ),
		( c ) => c.label,
		lang
	);
	const violations = ( preview && preview.violations ) || [];
	const why = {};
	violations.forEach( ( v ) => {
		if ( v.unit_id && ! why[ v.unit_id ] ) {
			why[ v.unit_id ] = v.reason;
		}
	} );
	const counts = ( preview && preview.counts ) || {};
	const left = Number( counts.violations ) || violations.length;

	const select = ( value, onChange, label ) => (
		<select
			className={ kitClass( 'rooster-lms-select' ) }
			value={ value || '' }
			aria-label={ label }
			onChange={ ( e ) => onChange( e.target.value ) }
		>
			<option value="">{ __( 'Choose a type', 'rooster-lms' ) }</option>
			{ choices.map( ( c ) => (
				<option key={ c.key } value={ c.key }>
					{ c.label }
				</option>
			) ) }
		</select>
	);

	return (
		<Dialog
			title={ sprintf(
				/* translators: %s: a structure template's name, already in quotes. */
				__( 'Apply %s: choose the new types', 'rooster-lms' ),
				'“' + ( template.label || template.key ) + '”'
			) }
			onClose={ onClose }
			size="wide"
			footer={
				<>
					<Button variant="outline" onClick={ () => onClose( null ) }>
						{ __( 'Cancel', 'rooster-lms' ) }
					</Button>
					<Button
						variant="primary"
						disabled={ checking || left > 0 || ! preview }
						onClick={ () => onClose( { map } ) }
					>
						{ __( 'Apply template', 'rooster-lms' ) }
					</Button>
				</>
			}
		>
			<p className="rl-obp-help">
				{ __(
					"Each level or type of this organisation becomes one of the template's types. The units that do not fit as proposed are listed below with a choice of their own. Nothing changes until you apply.",
					'rooster-lms'
				) }
			</p>
			{ rows.length > 0 && (
				<Table
					className="rooster-lms-table--compact rl-obp-map"
					caption={ __(
						'New type of each level or type',
						'rooster-lms'
					) }
					cards
					columns={ [
						{
							key: 'now',
							label: __( 'Now', 'rooster-lms' ),
							rowHead: true,
						},
						{
							key: 'becomes',
							label: __( 'Becomes', 'rooster-lms' ),
							type: 'html',
						},
					] }
					rows={ rows.map( ( row ) => ( {
						key: row.key,
						cells: {
							now: row.label,
							becomes: select(
								map[ side ][ row.key ],
								( v ) =>
									setMap( {
										...map,
										[ side ]: {
											...map[ side ],
											[ row.key ]: v,
										},
									} ),
								row.label
							),
						},
					} ) ) }
				/>
			) }
			{ listed.length > 0 && (
				<>
					<h3 className="rl-obp-sec__title">
						{ __( 'Units that do not fit', 'rooster-lms' ) }
					</h3>
					<Table
						className="rooster-lms-table--compact rl-obp-map"
						caption={ __( 'Units that do not fit', 'rooster-lms' ) }
						cards
						columns={ [
							{
								key: 'unit',
								label: __( 'Unit', 'rooster-lms' ),
								rowHead: true,
							},
							{ key: 'why', label: __( 'Why', 'rooster-lms' ) },
							{
								key: 'becomes',
								label: __( 'Becomes', 'rooster-lms' ),
								type: 'html',
							},
						] }
						rows={ listed.map( ( id ) => {
							const unit = unitById( model, id );
							const name = sprintf(
								/* translators: 1: a unit's name; 2: its ID. */
								__( '%1$s (#%2$s)', 'rooster-lms' ),
								nameOf( model, unit ),
								num( id )
							);
							// A unit that still does not fit is in the destructive tone, one that fits now in the
							// success tone (the library's row tones; the LMS's is-invalid and is-fixed off the chrome).
							return {
								key: id,
								tone: why[ id ] ? 'destructive' : 'success',
								className: why[ id ]
									? 'is-invalid'
									: 'is-fixed',
								cells: {
									unit: name,
									why: why[ id ]
										? violationText( why[ id ] )
										: __( 'Fits now', 'rooster-lms' ),
									becomes: select(
										map.units[ id ],
										( v ) =>
											setMap( {
												...map,
												units: {
													...map.units,
													[ id ]: v,
												},
											} ),
										name
									),
								},
							};
						} ) }
					/>
				</>
			) }
			{ preview && (
				<p className="rl-obp-help" role="status">
					{ sprintf(
						/* translators: 1: number of units; 2: number of units with a type chosen; 3: number of units that do not fit; 4: number of units the template creates. */
						__(
							'Units: %1$s. With a type: %2$s. Not fitting: %3$s. To be created: %4$s.',
							'rooster-lms'
						),
						num( counts.units ),
						num( counts.mapped ),
						num( left ),
						num( counts.sections )
					) }
				</p>
			) }
			{ left > 0 && preview && (
				<Notice tone="warning">
					{ __(
						'Choose a type for every unit that does not fit.',
						'rooster-lms'
					) }
				</Notice>
			) }
			{ checking && (
				<p className="rl-obp-meta" role="status">
					{ __( 'Checking…', 'rooster-lms' ) }
				</p>
			) }
			<Notice tone="destructive">{ error }</Notice>
		</Dialog>
	);
}
