/**
 * SB-P: the Details tab of a unit (organisation mode) or a section (template mode) — name, address, type, ID, path,
 * the names in other languages (§2.1, §2.5). A rename is one step (unit.rename with the old name and address as
 * `expect`, SB-D07), sent on Enter or blur, never per keystroke; a type change is unit.type.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { AddonBadges, Badge, Field, Notice, Section, TextField } from './ui';
import { Icon } from './icons';
import {
	ancestorsOf,
	applyStep,
	childTypes,
	errorText,
	isTypeMode,
	kindOf,
	levelAt,
	modelOf,
	nameOf,
	num,
	patchUnit,
	rootOf,
	sameId,
	ruleOf,
	unitById,
	useApi,
} from './common';
import { byName } from '../collate';
import { kitClass } from '../../kit/chrome-kit';

/**
 * A language's name in the page's language ("el" → "Ελληνικά").
 *
 * @param {string} code Code.
 * @return {string} Name.
 */
export function languageName( code ) {
	try {
		const names = new Intl.DisplayNames(
			[
				( document.documentElement && document.documentElement.lang ) ||
					'en',
			],
			{ type: 'language' }
		);
		return names.of( code ) || code;
	} catch ( e ) {
		return code;
	}
}

/**
 * The path of a unit: the organisation, its ancestors and itself.
 *
 * @param {Object} props       Props.
 * @param {Object} props.model Model.
 * @param {Object} props.unit  Unit.
 * @return {Element} Path.
 */
export function UnitPath( { model, unit } ) {
	const root = rootOf( model );
	// The top row once (SB-FIX UX-3: it may be the unit itself, or an ancestor, under an apparent root).
	const chain = [
		...( root ? [ root ] : [] ),
		...ancestorsOf( model, unit.id ),
		unit,
	].filter(
		( u, i, all ) => all.findIndex( ( x ) => sameId( x.id, u.id ) ) === i
	);
	return (
		<nav
			className="rl-obp-path"
			aria-label={ __( 'Place in the structure', 'rooster-lms' ) }
		>
			<ol>
				{ chain.map( ( u, i ) => (
					<li
						key={ u.id }
						aria-current={
							i === chain.length - 1 ? 'location' : undefined
						}
					>
						{ nameOf( model, u ) ||
							__( '(no name)', 'rooster-lms' ) }
					</li>
				) ) }
			</ol>
		</nav>
	);
}

/**
 * The tab.
 *
 * @param {Object} props      PanelProps.
 * @param {Object} props.node Node.
 * @return {Element} Tab.
 */
export default function DetailsPanel( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const { node } = props;
	const unit =
		( node && unitById( model, node.id ) ) || ( node && node.data );
	const [ typeError, setTypeError ] = useState( '' );
	if ( ! unit ) {
		return null;
	}
	// SB-FIX UX-4: in template mode every node is a template's section (no address, ID or people).
	const section =
		( node && 'section' === node.kind ) || 'template' === model.mode;
	const canUnit = unit.can || {};
	const archived = 2 === Number( unit.state );
	const rule = ruleOf( model, unit );
	const parent = unitById( model, unit.parent_id );
	const name = nameOf( model, unit );

	const rename = ( field, value ) =>
		applyStep( api, {
			label: sprintf(
				/* translators: %s: a unit's name. */
				__( 'Rename %s', 'rooster-lms' ),
				name
			),
			coalesce: 'rename:' + unit.id,
			ops: [
				{
					op: 'unit.rename',
					id: unit.id,
					[ field ]: value,
					expect: { name: unit.name, address: unit.address || '' },
				},
			],
			optimistic: patchUnit( unit.id, { [ field ]: value } ),
			announce:
				'name' === field
					? sprintf(
							/* translators: 1: the old name of a unit; 2: its new name. */
							__( '%1$s renamed to %2$s', 'rooster-lms' ),
							name,
							value
					  )
					: sprintf(
							/* translators: %s: a unit's name. */
							__( 'Address of %s saved', 'rooster-lms' ),
							name
					  ),
		} ).catch( ( e ) => {
			throw new Error( errorText( e ) );
		} );

	const setType = ( typeId ) => {
		setTypeError( '' );
		applyStep( api, {
			label: sprintf(
				/* translators: %s: a unit's name. */
				__( 'Change the type of %s', 'rooster-lms' ),
				name
			),
			ops: [
				{
					op: 'unit.type',
					id: unit.id,
					type_id: Number( typeId ),
					expect: { type_id: Number( unit.type_id ) || 0 },
				},
			],
			optimistic: patchUnit( unit.id, { type_id: Number( typeId ) } ),
		} ).catch( ( e ) => setTypeError( errorText( e ) ) );
	};

	const options = isTypeMode( model ) ? childTypes( model, parent ) : [];
	const typeEditable =
		isTypeMode( model ) && ( section || canUnit.type ) && ! archived;
	const translations =
		unit.names && 'object' === typeof unit.names
			? Object.keys( unit.names ).filter( ( k ) => unit.names[ k ] )
			: [];

	return (
		<div className="rl-obp-panel rl-obp-panel--details">
			{ unit.context && (
				<Notice tone="info">
					{ __(
						'Shown for its place in the structure only: you manage the units below it.',
						'rooster-lms'
					) }
				</Notice>
			) }
			<div className="rl-obp-panel__lead">
				<span className="rl-obp-panel__icon">
					<Icon
						slug={ ( rule && rule.data && rule.data.icon ) || '' }
						size={ 22 }
					/>
				</span>
				<div>
					<p className="rl-obp-panel__kind">
						{ kindOf( model, unit ) }
						{ archived && (
							<Badge tone="warning">
								{ __( 'Archived', 'rooster-lms' ) }
							</Badge>
						) }
					</p>
					<UnitPath model={ model } unit={ unit } />
				</div>
			</div>
			<TextField
				label={ __( 'Name', 'rooster-lms' ) }
				value={ unit.name }
				required
				disabled={ archived || ( ! section && ! canUnit.rename ) }
				onCommit={ ( v ) => rename( 'name', v ) }
			/>
			{ ! section && (
				<TextField
					label={ __( 'Address', 'rooster-lms' ) }
					value={ unit.address || '' }
					disabled={ archived || ! canUnit.rename }
					onCommit={ ( v ) => rename( 'address', v ) }
				/>
			) }
			{ isTypeMode( model ) ? (
				<Field
					label={ __( 'Type', 'rooster-lms' ) }
					error={ typeError }
					help={
						typeEditable && options.length < 2
							? __(
									"Only one kind of unit may sit here. Allow more in the parent's rules.",
									'rooster-lms'
							  )
							: ''
					}
				>
					{ ( { id, describedBy, invalid } ) => (
						<select
							id={ id }
							className={ kitClass( 'rooster-lms-select' ) }
							value={ String( unit.type_id || '' ) }
							disabled={ ! typeEditable || options.length < 2 }
							aria-describedby={ describedBy }
							aria-invalid={ invalid || undefined }
							onChange={ ( e ) => setType( e.target.value ) }
						>
							{ ! unit.type_id && (
								<option value="">
									{ __( 'No type', 'rooster-lms' ) }
								</option>
							) }
							{ byName(
								options.some(
									( t ) =>
										String( t.id ) ===
										String( unit.type_id )
								)
									? options
									: [
											...options,
											...( model.types || [] ).filter(
												( t ) =>
													String( t.id ) ===
													String( unit.type_id )
											),
									  ],
								( t ) => t.singular,
								model
							).map( ( t ) => (
								<option key={ t.id } value={ String( t.id ) }>
									{ t.singular }
								</option>
							) ) }
						</select>
					) }
				</Field>
			) : (
				<p className="rl-obp-meta">
					<span className="rl-obp-meta__label">
						{ __( 'Level', 'rooster-lms' ) }
					</span>{ ' ' }
					{ sprintf(
						/* translators: 1: a depth number; 2: the level's name. */
						__( '%1$d: %2$s', 'rooster-lms' ),
						Number( unit.depth ),
						( levelAt( model, unit.depth ) || {} ).singular ||
							__( 'Unit', 'rooster-lms' )
					) }
				</p>
			) }
			{ ! section && (
				<dl className="rl-obp-facts">
					<div>
						<dt>{ __( 'ID', 'rooster-lms' ) }</dt>
						<dd>{ '#' + unit.id }</dd>
					</div>
					{ ! unit.context && (
						<div>
							<dt>{ __( 'People', 'rooster-lms' ) }</dt>
							<dd>
								{ sprintf(
									/* translators: 1: people placed at the unit; 2: people of the unit and the units below it. */
									__(
										'%1$s here, %2$s with the units below',
										'rooster-lms'
									),
									num( unit.members ),
									num( unit.members_subtree )
								) }
							</dd>
						</div>
					) }
				</dl>
			) }
			{ translations.length > 0 && (
				<Section
					title={ __( 'Names in other languages', 'rooster-lms' ) }
				>
					<dl className="rl-obp-facts">
						{ translations.map( ( code ) => (
							<div key={ code }>
								<dt lang={ code }>{ languageName( code ) }</dt>
								<dd lang={ code }>{ unit.names[ code ] }</dd>
							</div>
						) ) }
					</dl>
				</Section>
			) }
			<AddonBadges addons={ unit.addons } />
		</div>
	);
}
