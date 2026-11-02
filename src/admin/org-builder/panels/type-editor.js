/**
 * SB-P: the tab of a type node or a level node (the Levels pane's nodes; §2.1) — singular and plural, the icon (our
 * own SVGs of the 22 Dashicons slugs), what it allows, what it may contain, whether it may sit at the top, the units
 * of this type, Move up / down (type.order) and Remove type… (asks first; refused while units use it; not undoable,
 * the ID is never reused). SB-SL (STRUCTURE-BUILDER-PLAN §1c): the slug under the name (made from the singular in the
 * site's default language, following it until edited by hand; the server answers the new one) and the manager title
 * (what the manager of a unit of this type is called). REGF: the read-only chip "Asked at registration" (asked-chip.js).
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, FieldGroup, Notice, Section, TextField, cx } from './ui';
import { ICONS, Icon } from './icons';
import AskedChip from './asked-chip';
import { neutralTitle } from '../titles';
import RulesEditor, {
	canEditRules,
	levelStep,
	orderStep,
	typeStep,
} from './rules';
import {
	applyStep,
	errorText,
	isTypeMode,
	levelAt,
	modelOf,
	sameId,
	typeById,
	unitsOfType,
	useApi,
} from './common';

/**
 * The accessible names of the icons.
 *
 * @return {Object<string, string>} Slug → name.
 */
export function iconNames() {
	return {
		'admin-multisite': __( 'Several sites', 'rooster-lms' ),
		building: __( 'Building', 'rooster-lms' ),
		bank: __( 'Bank', 'rooster-lms' ),
		location: __( 'Location', 'rooster-lms' ),
		'admin-home': __( 'Home', 'rooster-lms' ),
		store: __( 'Shop', 'rooster-lms' ),
		palmtree: __( 'Palm tree', 'rooster-lms' ),
		networking: __( 'Network', 'rooster-lms' ),
		category: __( 'Folder', 'rooster-lms' ),
		groups: __( 'Group', 'rooster-lms' ),
		'admin-users': __( 'People', 'rooster-lms' ),
		businessperson: __( 'Business person', 'rooster-lms' ),
		'welcome-learn-more': __( 'Graduation cap', 'rooster-lms' ),
		book: __( 'Book', 'rooster-lms' ),
		portfolio: __( 'Briefcase', 'rooster-lms' ),
		clipboard: __( 'Clipboard', 'rooster-lms' ),
		awards: __( 'Award', 'rooster-lms' ),
		flag: __( 'Flag', 'rooster-lms' ),
		shield: __( 'Shield', 'rooster-lms' ),
		'star-filled': __( 'Star', 'rooster-lms' ),
		'admin-site': __( 'Globe', 'rooster-lms' ),
		'universal-access': __( 'Accessibility', 'rooster-lms' ),
	};
}

/**
 * The icon picker (a radio group of 22 icons).
 *
 * @param {Object}   props          Props.
 * @param {string}   props.value    Slug.
 * @param {Function} props.onChange ( slug ).
 * @param {boolean}  props.disabled Read only.
 * @return {Element} Picker.
 */
function IconPicker( { value, onChange, disabled } ) {
	const names = iconNames();
	return (
		<FieldGroup label={ __( 'Icon', 'rooster-lms' ) }>
			<div className="rl-obp-icons">
				{ ICONS.map( ( slug ) => (
					<span
						key={ slug }
						className={ cx(
							'rl-obp-icons__item',
							value === slug && 'is-checked'
						) }
						title={ names[ slug ] }
					>
						<input
							type="radio"
							name="rl-obp-icon"
							className="rl-obp-icons__input"
							value={ slug }
							checked={ value === slug }
							disabled={ disabled }
							aria-label={ names[ slug ] }
							onChange={ () => onChange( slug ) }
						/>
						<Icon slug={ slug } />
					</span>
				) ) }
			</div>
		</FieldGroup>
	);
}

/**
 * The tab.
 *
 * @param {Object} props      PanelProps.
 * @param {Object} props.node Node ({kind: 'type'|'level', id, data}).
 * @return {Element} Tab.
 */
export default function TypePanel( props ) {
	const api = useApi( props );
	const { node } = props;
	const [ error, setError ] = useState( '' );
	if ( ! node ) {
		return null;
	}
	const model = modelOf( api );
	const isLevel = 'level' === node.kind || ! isTypeMode( model );
	const data = isLevel
		? levelAt( model, node.data ? node.data.depth : node.id ) || node.data
		: typeById( model, node.id ) || node.data;
	if ( ! data ) {
		return null;
	}
	const editable = canEditRules( model );
	const run = ( step ) => {
		setError( '' );
		return applyStep( api, step ).catch( ( e ) => {
			setError( errorText( e ) );
			throw new Error( errorText( e ) );
		} );
	};
	const label = sprintf(
		/* translators: %s: a unit type's or level's name. */
		__( 'Rename %s', 'rooster-lms' ),
		data.singular
	);
	const setText = ( field, value, undoLabel = label ) =>
		isLevel
			? run(
					levelStep(
						model,
						data.depth,
						{ [ field ]: value },
						undoLabel
					)
			  )
			: run( typeStep( data, field, value, undoLabel ) );
	const titleLabel = sprintf(
		/* translators: %s: a unit type's name. */
		__( 'Change the manager title of %s', 'rooster-lms' ),
		data.singular
	);

	const rule = isLevel
		? {
				kind: 'level',
				id: Number( data.depth ),
				singular: data.singular,
				plural: data.plural,
				flags: Number( data.flags ) || 0,
				children: [],
				data,
		  }
		: {
				kind: 'type',
				id: data.id,
				singular: data.singular,
				plural: data.plural,
				flags: Number( data.flags ) || 0,
				children: data.children || [],
				data,
		  };
	const count = isLevel ? 0 : unitsOfType( model, data.id );

	const remove = async () => {
		if ( ! api || 'function' !== typeof api.openDialog ) {
			return;
		}
		const op = { op: 'type.remove', id: data.id };
		const ok = await api.openDialog( 'confirmImpact', {
			op,
			title: sprintf(
				/* translators: %s: a unit type's name. */
				__( 'Remove the type %s?', 'rooster-lms' ),
				data.singular
			),
		} );
		if ( ok ) {
			run( {
				label: sprintf(
					/* translators: %s: a unit type's name. */
					__( 'Remove the type %s', 'rooster-lms' ),
					data.singular
				),
				ops: [ op ],
				announce: sprintf(
					/* translators: %s: a unit type's name. */
					__( 'Type %s removed', 'rooster-lms' ),
					data.singular
				),
			} ).catch( () => null );
		}
	};
	const move = ( by ) => {
		const step = orderStep( model, data.id, by );
		if ( step ) {
			run( step ).catch( () => null );
		}
	};
	const position = isLevel
		? -1
		: ( model.types || [] ).findIndex( ( t ) => sameId( t.id, data.id ) );

	return (
		<div className="rl-obp-panel rl-obp-panel--type">
			<div className="rl-obp-panel__lead">
				<span className="rl-obp-panel__icon">
					<Icon slug={ data.icon || '' } size={ 22 } />
				</span>
				<div>
					<p className="rl-obp-panel__kind">
						{ isLevel
							? sprintf(
									/* translators: %d: a depth number. */
									__( 'Level %d', 'rooster-lms' ),
									Number( data.depth )
							  )
							: __( 'Unit type', 'rooster-lms' ) }
					</p>
					<p className="rl-obp-panel__name">{ data.singular }</p>
					{ ! isLevel && data.key && (
						<p className="rl-obp-panel__slug" dir="ltr">
							<span className="screen-reader-text">
								{ __( 'Slug', 'rooster-lms' ) }
							</span>
							<code>{ data.key }</code>
						</p>
					) }
				</div>
			</div>
			<AskedChip model={ model } data={ data } isLevel={ isLevel } />
			<div className="rl-obp-form__row">
				<TextField
					label={ __( 'Singular', 'rooster-lms' ) }
					value={ data.singular }
					required
					maxLength={ 60 }
					disabled={ ! editable }
					onCommit={ ( v ) => setText( 'singular', v ) }
				/>
				<TextField
					label={ __( 'Plural', 'rooster-lms' ) }
					value={ data.plural }
					required
					maxLength={ 60 }
					disabled={ ! editable }
					onCommit={ ( v ) => setText( 'plural', v ) }
				/>
			</div>
			{ ! isLevel && (
				<TextField
					label={ __( 'Slug', 'rooster-lms' ) }
					value={ data.key || '' }
					maxLength={ 32 }
					disabled={ ! editable }
					className="rl-obp-field--slug"
					help={ __(
						'Made from the singular name; it follows the name until you change it. Empty: made from the name again.',
						'rooster-lms'
					) }
					onCommit={ ( v ) =>
						run(
							typeStep(
								data,
								'key',
								v,
								sprintf(
									/* translators: %s: a unit type's name. */
									__(
										'Change the slug of %s',
										'rooster-lms'
									),
									data.singular
								)
							)
						)
					}
				/>
			) }
			{ ! isLevel && (
				<FieldGroup
					className="rl-obp-manager-title"
					label={ __( 'Manager title', 'rooster-lms' ) }
					help={ __(
						'What the manager of a unit of this type is called, e.g. Head teacher or Department head. Empty: “Manager”.',
						'rooster-lms'
					) }
				>
					<div className="rl-obp-form__row">
						<TextField
							label={ __( 'Singular', 'rooster-lms' ) }
							value={ data.manager_singular || '' }
							maxLength={ 60 }
							disabled={ ! editable }
							// SB-FIX I18N-8: the neutral title itself (the help line's word).
							placeholder={ neutralTitle( model ).singular }
							onCommit={ ( v ) =>
								setText( 'manager_singular', v, titleLabel )
							}
						/>
						<TextField
							label={ __( 'Plural', 'rooster-lms' ) }
							value={ data.manager_plural || '' }
							maxLength={ 60 }
							disabled={ ! editable }
							placeholder={ neutralTitle( model ).plural }
							onCommit={ ( v ) =>
								setText( 'manager_plural', v, titleLabel )
							}
						/>
					</div>
				</FieldGroup>
			) }
			{ ! isLevel && (
				<IconPicker
					value={ data.icon }
					disabled={ ! editable }
					onChange={ ( slug ) =>
						run(
							typeStep(
								data,
								'icon',
								slug,
								sprintf(
									/* translators: %s: a unit type's name. */
									__(
										'Change the icon of %s',
										'rooster-lms'
									),
									data.singular
								)
							)
						).catch( () => null )
					}
				/>
			) }
			{ ! ( isLevel && 0 === Number( data.depth ) ) && (
				<RulesEditor api={ api } rule={ rule } full />
			) }
			{ ! isLevel && (
				<Section title={ __( 'Units of this type', 'rooster-lms' ) }>
					<p className="rl-obp-meta">
						{ sprintf(
							/* translators: %d: number of units. */
							_n( '%d unit', '%d units', count, 'rooster-lms' ),
							count
						) }
					</p>
					<p className="rl-obp-actions">
						{ count > 0 &&
							api &&
							'function' === typeof api.filterType && (
								<Button
									variant="outline"
									size="sm"
									onClick={ () => api.filterType( data.id ) }
								>
									{ __(
										'Show them in the tree',
										'rooster-lms'
									) }
								</Button>
							) }
						{ editable && (
							<>
								<Button
									variant="ghost"
									size="sm"
									disabled={ position <= 0 }
									onClick={ () => move( -1 ) }
								>
									{ __( 'Move up', 'rooster-lms' ) }
								</Button>
								<Button
									variant="ghost"
									size="sm"
									disabled={
										position < 0 ||
										position >=
											( model.types || [] ).length - 1
									}
									onClick={ () => move( 1 ) }
								>
									{ __( 'Move down', 'rooster-lms' ) }
								</Button>
							</>
						) }
					</p>
					{ editable && (
						<div className="rl-obp-danger">
							<Button
								variant="destructive"
								size="sm"
								aria-disabled={ count > 0 || undefined }
								aria-describedby={
									count > 0
										? 'rl-obp-type-remove-why'
										: undefined
								}
								onClick={ () => count <= 0 && remove() }
							>
								{ __( 'Remove type…', 'rooster-lms' ) }
							</Button>
							{ count > 0 && (
								<p
									className="rl-obp-help"
									id="rl-obp-type-remove-why"
								>
									{ sprintf(
										/* translators: 1: number of units; 2: a unit type's plural name. */
										_n(
											'%1$d unit uses it (%2$s): change its type first.',
											'%1$d units use it (%2$s): change their type first.',
											count,
											'rooster-lms'
										),
										count,
										data.plural
									) }
								</p>
							) }
						</div>
					) }
				</Section>
			) }
			<Notice tone="destructive">{ error }</Notice>
		</div>
	);
}
