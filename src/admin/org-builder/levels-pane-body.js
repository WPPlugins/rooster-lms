/**
 * SB-P: the Levels pane (§2.1 left pane; a tab beside Structure on tablets, SB-T's layout) — the unit types (type
 * mode) or the levels (levels mode) as a small list: icon, names, what each allows, what it may contain. Click (or
 * Enter) opens the node's tab; Alt+↑ / Alt+↓ or a drag reorder the types (type.order); "Add type" (type.add: one step)
 * and, in levels mode, "Add level" / remove the deepest empty level (levels.set). A type row is also draggable onto a
 * unit of the tree (dataTransfer `application/x-rooster-lms-type` = its ID: SB-T's drop adds a child of that type,
 * §2.3). Rendered through slots.js SLOTS.LevelsPane with {api}. SB-FX: this body loads with the lazy
 * `org-builder-ui` chunk (levels-pane.js is the slot; plan §6 budget).
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { FLAGS, menuItems } from './contract';
import { freeMenu } from './menu';
import {
	Badge,
	Button,
	Empty,
	FieldBox,
	Notice,
	Toggle,
	cx,
} from './panels/ui';
import { Icon } from './panels/icons';
import { canEditRules, orderStep } from './panels/rules';
import {
	applyStep,
	errorText,
	hasFlag,
	isTypeMode,
	limitOf,
	modelOf,
	openMenuFor,
	openUnitTab,
	rootOf,
	runShortcut,
	sameId,
	selectNode,
	typeById,
	uid,
	unitsOf,
	useApi,
} from './panels/common';
import { kitClass } from '../kit/chrome-kit';

/**
 * The drag data type of a unit type (for SB-T's tree drop).
 */
export const TYPE_MIME = 'application/x-rooster-lms-type';

/**
 * The short words of the flags a rule allows ("Members · Managers").
 *
 * @param {number} flags FLAGS bits.
 * @return {string} Words.
 */
export function flagSummary( flags ) {
	return [
		[ FLAGS.MEMBERS, __( 'Members', 'rooster-lms' ) ],
		[ FLAGS.MANAGERS, __( 'Managers', 'rooster-lms' ) ],
		[ FLAGS.WALLET, __( 'Seat pool', 'rooster-lms' ) ],
		[ FLAGS.CATALOGUE, __( 'Courses', 'rooster-lms' ) ],
	]
		.filter( ( [ bit ] ) => hasFlag( flags, bit ) )
		.map( ( [ , word ] ) => word )
		.join( ' · ' );
}

/**
 * The type.order step that puts `id` where `target` is.
 *
 * @param {Object}        model  Model.
 * @param {number|string} id     Dragged type.
 * @param {number|string} target Type it was dropped on.
 * @return {Object|null} Step.
 */
export function dropOrderStep( model, id, target ) {
	const ids = ( model.types || [] ).map( ( t ) => t.id );
	const from = ids.findIndex( ( x ) => sameId( x, id ) );
	const to = ids.findIndex( ( x ) => sameId( x, target ) );
	if ( from < 0 || to < 0 || from === to ) {
		return null;
	}
	let step = null;
	const by = to - from;
	// The same step as moving it by `by` places.
	step = orderStep( model, id, by );
	return step;
}

/**
 * The form adding a type (type mode).
 *
 * @param {Object}   props        Props.
 * @param {Object}   props.api    BuilderApi.
 * @param {Object}   props.inside The selected type (the new one becomes one of its children) or null.
 * @param {Function} props.onDone Close.
 * @return {Element} Form.
 */
function AddType( { api, inside, onDone } ) {
	const [ singular, setSingular ] = useState( '' );
	const [ plural, setPlural ] = useState( '' );
	const [ top, setTop ] = useState( ! inside );
	const [ error, setError ] = useState( '' );
	const submit = ( event ) => {
		event.preventDefault();
		if ( ! singular.trim() || ! plural.trim() ) {
			setError( __( 'Enter both names.', 'rooster-lms' ) );
			return;
		}
		const tmp = uid( 't' );
		const op = {
			op: 'type.add',
			tmp,
			singular: singular.trim(),
			plural: plural.trim(),
			icon: 'category',
			flags: FLAGS.ALL,
			top,
			children: [],
		};
		if ( inside ) {
			op.parents = [ inside.id ];
		}
		applyStep( api, {
			label: sprintf(
				/* translators: %s: a unit type's name. */
				__( 'Add the type %s', 'rooster-lms' ),
				op.singular
			),
			ops: [ op ],
			announce: sprintf(
				/* translators: %s: a unit type's name. */
				__( 'Type %s added', 'rooster-lms' ),
				op.singular
			),
		} )
			.then( onDone )
			.catch( ( e ) => setError( errorText( e ) ) );
	};
	return (
		<form className="rl-obp-form rl-obp-levels__add" onSubmit={ submit }>
			<FieldBox
				bare
				label={ __( 'Singular', 'rooster-lms' ) }
				htmlFor="rl-obp-type-singular"
			>
				<input
					id="rl-obp-type-singular"
					className={ kitClass( 'rooster-lms-input' ) }
					maxLength={ 60 }
					value={ singular }
					placeholder={ __( 'e.g. Department', 'rooster-lms' ) }
					onChange={ ( e ) => setSingular( e.target.value ) }
				/>
			</FieldBox>
			<FieldBox
				bare
				label={ __( 'Plural', 'rooster-lms' ) }
				htmlFor="rl-obp-type-plural"
			>
				<input
					id="rl-obp-type-plural"
					className={ kitClass( 'rooster-lms-input' ) }
					maxLength={ 60 }
					value={ plural }
					placeholder={ __( 'e.g. Departments', 'rooster-lms' ) }
					onChange={ ( e ) => setPlural( e.target.value ) }
				/>
			</FieldBox>
			<Toggle
				check
				label={ __( 'May sit at the top', 'rooster-lms' ) }
				checked={ top }
				onChange={ setTop }
			/>
			{ inside && (
				<p className="rl-obp-help">
					{ sprintf(
						/* translators: %s: a unit type's name. */
						__( 'A %s may contain it.', 'rooster-lms' ),
						inside.singular
					) }
				</p>
			) }
			<Notice tone="destructive">{ error }</Notice>
			<p className="rl-obp-actions">
				<Button type="submit" variant="primary" size="sm">
					{ __( 'Add type', 'rooster-lms' ) }
				</Button>
				<Button variant="ghost" size="sm" onClick={ onDone }>
					{ __( 'Cancel', 'rooster-lms' ) }
				</Button>
			</p>
		</form>
	);
}

/**
 * The slot.
 *
 * @param {Object} props     Props.
 * @param {Object} props.api BuilderApi.
 * @return {Element} Pane.
 */
export default function LevelsPane( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const [ adding, setAdding ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ dragging, setDragging ] = useState( null );
	const typed = isTypeMode( model );
	// SB-T's pointer drag (api.startTypeDrag): a type dropped on a unit adds a child of that type (§2.3); without it
	// the rows use native drag and drop (reorder here; TYPE_MIME for a tree that accepts it).
	const pointerDrag = !! api && 'function' === typeof api.startTypeDrag;
	const editable = canEditRules( model );
	const current = api && api.current;
	const selectedType =
		current && 'type' === current.kind
			? typeById( model, current.id )
			: null;

	const run = ( step ) => {
		if ( ! step ) {
			return;
		}
		setError( '' );
		applyStep( api, step ).catch( ( e ) => setError( errorText( e ) ) );
	};
	const words = ( model.org && model.org.words ) || {};

	const typeRow = ( type, index ) => {
		const selected =
			current && 'type' === current.kind && sameId( current.id, type.id );
		const kids = ( type.children || [] )
			.map( ( id ) => typeById( model, id ) )
			.filter( Boolean )
			.map( ( t ) => t.plural || t.singular );
		const typeNode = { kind: 'type', id: type.id, data: type };
		const open = () => selectNode( api, typeNode );
		return (
			<li
				key={ type.id }
				data-rl-type={ String( type.id ) }
				className={ cx(
					'rl-obp-levels__row',
					selected && 'is-selected',
					dragging && sameId( dragging, type.id ) && 'is-dragging'
				) }
				onDragOver={ ( e ) => {
					if ( dragging && editable ) {
						e.preventDefault();
					}
				} }
				onDrop={ ( e ) => {
					if ( dragging && editable ) {
						e.preventDefault();
						run( dropOrderStep( model, dragging, type.id ) );
						setDragging( null );
					}
				} }
			>
				{ pointerDrag && (
					<span
						className="rl-obp-levels__grip"
						aria-hidden="true"
						title={ __(
							'Drag onto a unit to add one of this type, or onto another type to let that type hold it',
							'rooster-lms'
						) }
						onPointerDown={ ( e ) => {
							if ( 0 === e.button ) {
								api.startTypeDrag( e, type.id );
							}
						} }
					>
						<svg
							viewBox="0 0 8 14"
							width="8"
							height="14"
							focusable="false"
						>
							<circle cx="2" cy="2" r="1.2" />
							<circle cx="6" cy="2" r="1.2" />
							<circle cx="2" cy="7" r="1.2" />
							<circle cx="6" cy="7" r="1.2" />
							<circle cx="2" cy="12" r="1.2" />
							<circle cx="6" cy="12" r="1.2" />
						</svg>
					</span>
				) }
				<button
					type="button"
					className="rl-obp-levels__item"
					aria-current={ selected ? 'true' : undefined }
					draggable={ ! pointerDrag }
					onContextMenu={ ( e ) => openMenuFor( api, typeNode, e ) }
					onDragStart={ ( e ) => {
						setDragging( type.id );
						if ( e.dataTransfer ) {
							e.dataTransfer.effectAllowed = 'copyMove';
							e.dataTransfer.setData(
								TYPE_MIME,
								String( type.id )
							);
							e.dataTransfer.setData(
								'text/plain',
								type.singular
							);
						}
					} }
					onDragEnd={ () => setDragging( null ) }
					onClick={ open }
					onKeyDown={ ( e ) => {
						if ( openMenuFor( api, typeNode, e ) ) {
							return;
						}
						if (
							'Delete' === e.key &&
							! e.altKey &&
							! e.ctrlKey &&
							! e.metaKey
						) {
							// SB-FIX BR-7: Delete is the menu's "Remove type…" (asks first), or says why not.
							e.preventDefault();
							runShortcut(
								api,
								menuItems(
									freeMenu( typeNode, api ),
									typeNode,
									api
								),
								'Delete'
							);
							return;
						}
						if (
							e.altKey &&
							( 'ArrowUp' === e.key || 'ArrowDown' === e.key ) &&
							editable
						) {
							e.preventDefault();
							run(
								orderStep(
									model,
									type.id,
									'ArrowUp' === e.key ? -1 : 1
								)
							);
						}
					} }
					aria-describedby={ 'rl-obp-type-d' + type.id }
				>
					<span className="rl-obp-levels__icon">
						<Icon slug={ type.icon } />
					</span>
					<span className="rl-obp-levels__names">
						<span className="rl-obp-levels__name">
							{ type.singular }
						</span>
						<span className="rl-obp-muted">{ type.plural }</span>
					</span>
					{ type.top && (
						<Badge tone="secondary">
							{ __( 'Top', 'rooster-lms' ) }
						</Badge>
					) }
				</button>
				<span
					className="rl-obp-levels__desc"
					id={ 'rl-obp-type-d' + type.id }
				>
					<span>
						{ flagSummary( type.flags ) ||
							__( 'Allows nothing', 'rooster-lms' ) }
					</span>
					{ kids.length > 0 && (
						<span>
							{ sprintf(
								/* translators: %s: kinds of unit, comma separated. */
								__( 'Holds: %s', 'rooster-lms' ),
								kids.join( ', ' )
							) }
						</span>
					) }
					<span className="screen-reader-text">
						{ sprintf(
							/* translators: 1: position; 2: how many. */
							__(
								'%1$d of %2$d. Alt+Up and Alt+Down move it.',
								'rooster-lms'
							),
							index + 1,
							( model.types || [] ).length
						) }
					</span>
				</span>
			</li>
		);
	};

	const levels = ( model.levels || [] ).filter(
		( l ) => Number( l.depth ) > 0
	);
	const levelRow = ( level ) => {
		const selected =
			current &&
			'level' === current.kind &&
			sameId( current.id, level.depth );
		return (
			<li
				key={ level.depth }
				className={ cx(
					'rl-obp-levels__row',
					selected && 'is-selected'
				) }
			>
				<button
					type="button"
					className="rl-obp-levels__item"
					aria-current={ selected ? 'true' : undefined }
					onContextMenu={ ( e ) =>
						openMenuFor(
							api,
							{
								kind: 'level',
								id: Number( level.depth ),
								data: level,
							},
							e
						)
					}
					onKeyDown={ ( e ) =>
						openMenuFor(
							api,
							{
								kind: 'level',
								id: Number( level.depth ),
								data: level,
							},
							e
						)
					}
					onClick={ () =>
						selectNode( api, {
							kind: 'level',
							id: Number( level.depth ),
							data: level,
						} )
					}
				>
					<span className="rl-obp-levels__depth" aria-hidden="true">
						{ level.depth }
					</span>
					<span className="rl-obp-levels__names">
						<span className="rl-obp-levels__name">
							{ level.singular }
						</span>
						<span className="rl-obp-muted">{ level.plural }</span>
					</span>
				</button>
				<span className="rl-obp-levels__desc">
					{ flagSummary( level.flags ) ||
						__( 'Allows nothing', 'rooster-lms' ) }
				</span>
			</li>
		);
	};

	const old = ( model.levels || [] ).map( ( l ) => ( {
		depth: Number( l.depth ),
		singular: l.singular,
		plural: l.plural,
		flags: Number( l.flags ) || 0,
	} ) );
	const deepest = levels.length
		? Math.max( ...levels.map( ( l ) => Number( l.depth ) ) )
		: 0;
	const deepestUsed = unitsOf( model ).some(
		( u ) => Number( u.depth ) === deepest && 2 !== Number( u.state )
	);
	const addLevel = () => {
		const depth = deepest + 1;
		run( {
			label: __( 'Add a level', 'rooster-lms' ),
			ops: [
				{
					op: 'levels.set',
					levels: [
						...old,
						{
							depth,
							singular: sprintf(
								/* translators: %d: a level number. */
								__( 'Level %d', 'rooster-lms' ),
								depth
							),
							plural: sprintf(
								/* translators: %d: a level number. */
								__( 'Level %d units', 'rooster-lms' ),
								depth
							),
							flags: FLAGS.ALL,
						},
					],
					expect: { levels: old },
				},
			],
		} );
	};
	const removeLevel = () =>
		run( {
			label: __( 'Remove the deepest level', 'rooster-lms' ),
			ops: [
				{
					op: 'levels.set',
					levels: old.filter( ( l ) => l.depth !== deepest ),
					expect: { levels: old },
				},
			],
		} );

	const count = typed ? ( model.types || [] ).length : levels.length;
	return (
		<section
			className="rl-obp-levels"
			aria-labelledby="rl-obp-levels-title"
			tabIndex={ -1 }
		>
			<div className="rl-obp-levels__head">
				<h2 className="rl-obp-levels__title" id="rl-obp-levels-title">
					{ typed
						? __( 'Unit types', 'rooster-lms' )
						: __( 'Levels', 'rooster-lms' ) }
					<span className="rl-obp-levels__count">{ count }</span>
				</h2>
				{ editable &&
					typed &&
					! adding &&
					count < limitOf( model, 'max_types' ) && (
						<Button
							variant="outline"
							size="sm"
							onClick={ () => setAdding( true ) }
						>
							{ __( 'Add type', 'rooster-lms' ) }
						</Button>
					) }
			</div>
			{ adding && (
				<AddType
					api={ api }
					inside={ selectedType }
					onDone={ () => setAdding( false ) }
				/>
			) }
			{ typed && ! count && ! adding && (
				<Empty
					title={ __( 'No unit types yet', 'rooster-lms' ) }
					text={ __(
						'Add the first unit type, or choose a template.',
						'rooster-lms'
					) }
				/>
			) }
			<ul className="rl-obp-levels__list">
				{ typed
					? ( model.types || [] ).map( typeRow )
					: levels.map( levelRow ) }
			</ul>
			{ editable && ! typed && (
				<p className="rl-obp-actions">
					{ deepest < ( Number( model.maxDepth ) || 6 ) && (
						<Button
							variant="outline"
							size="sm"
							onClick={ addLevel }
						>
							{ __( 'Add level', 'rooster-lms' ) }
						</Button>
					) }
					{ deepest > 1 && (
						<Button
							variant="ghost"
							size="sm"
							aria-disabled={ deepestUsed || undefined }
							title={
								deepestUsed
									? __(
											'Units sit at the deepest level: move or archive them first.',
											'rooster-lms'
									  )
									: undefined
							}
							onClick={ () => ! deepestUsed && removeLevel() }
						>
							{ __( 'Remove the deepest level', 'rooster-lms' ) }
						</Button>
					) }
				</p>
			) }
			{ 'template' !== model.mode && (
				<div className="rl-obp-levels__words">
					<p className="rl-obp-muted">
						{ sprintf(
							/* translators: 1: the organisation's word for a unit; 2: its word for a cohort. */
							__(
								'Words: a unit is “%1$s”, a cohort is “%2$s”.',
								'rooster-lms'
							),
							( words.unit && words.unit.singular ) ||
								__( 'unit', 'rooster-lms' ),
							( words.cohort && words.cohort.singular ) ||
								__( 'cohort', 'rooster-lms' )
						) }
					</p>
					<Button
						variant="ghost"
						size="sm"
						onClick={ () => {
							const root = rootOf( model );
							if ( root ) {
								openUnitTab( api, root.id, 'org' );
							}
						} }
					>
						{ __( 'Change the words', 'rooster-lms' ) }
					</Button>
				</div>
			) }
			<Notice tone="destructive">{ error }</Notice>
		</section>
	);
}
