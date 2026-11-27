/**
 * One row of the treegrid (SB-T; STRUCTURE-BUILDER-PLAN §2.1, §2.5, §7): name (grip, toggle, type chip, name, address),
 * Type, People, Managers, Seat pool, Look, add-on badges, "⋯". Below 1024 px the columns fold into the name cell
 * (CSS). The inline editor (rename, address, a new row) lives here too: Enter or blur saves, Escape cancels, an empty
 * name is refused in place, no save per keystroke.
 */
import { memo } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatCount } from '../category-tree/tree-ops';
import { kindOf } from './model';
import { highlight } from './search';
import { COLUMNS } from './columns';
import { InlineEditor } from '../kit/inline-editor';

// W2 cb0: the inline text field lives in the shared kit (src/admin/kit/inline-editor.js), unchanged.
export { InlineEditor };

/** Every column (the default of a row without `cols`). */
const ALL_COLUMNS = COLUMNS.map( ( [ key ] ) => key );

// A seat pool's tone as the vocabulary of states says it (rule 3: places); any other tone has seats available.
const POOL_STATUS = { warn: 'few', full: 'full' };

/**
 * Initials of a display name ("Maria P." → "MP").
 *
 * @param {string} display Name.
 * @return {string} Initials.
 */
export function initials( display ) {
	const parts = String( display || '' )
		.replace( /[^\p{L}\p{N}\s]/gu, ' ' )
		.trim()
		.split( /\s+/ )
		.filter( Boolean );
	if ( ! parts.length ) {
		return '?';
	}
	const first = Array.from( parts[ 0 ] )[ 0 ];
	const last =
		parts.length > 1 ? Array.from( parts[ parts.length - 1 ] )[ 0 ] : '';
	return ( first + last ).toUpperCase();
}

/**
 * A stable hue for a type (its chip colour).
 *
 * @param {*} id Type ID.
 * @return {number} 0–359.
 */
export function hueOf( id ) {
	const s = String( id );
	let h = 0;
	for ( let i = 0; i < s.length; i++ ) {
		h = ( h * 31 + s.charCodeAt( i ) ) % 360;
	}
	return ( h * 47 ) % 360;
}

/**
 * The tone of a pool's use: '' · 'warn' (≥ 90 %) · 'full'.
 *
 * @param {number|null} used  Seats used.
 * @param {number|null} limit Seats.
 * @return {string} Tone.
 */
export function poolTone( used, limit ) {
	if ( null === limit || undefined === limit || limit <= 0 ) {
		return '';
	}
	const u = Number( used ) || 0;
	if ( u >= limit ) {
		return 'full';
	}
	return u / limit >= 0.9 ? 'warn' : '';
}

/**
 * The grip (drag handle) icon.
 *
 * @return {Element} SVG.
 */
const Grip = () => (
	<svg viewBox="0 0 20 20" aria-hidden="true" focusable="false">
		<path d="M7 4.5a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5Zm6 0a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5ZM7 8.75a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5Zm6 0a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5ZM7 13a1.25 1.25 0 1 1 0 2.5A1.25 1.25 0 0 1 7 13Zm6 0a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5Z" />
	</svg>
);

/**
 * The expand / collapse chevron (rotated by CSS; mirrored in RTL).
 *
 * @return {Element} SVG.
 */
const Chevron = () => (
	<svg viewBox="0 0 20 20" aria-hidden="true" focusable="false">
		<path d="M7.5 4.5 13 10l-5.5 5.5-1.06-1.06L10.88 10 6.44 5.56z" />
	</svg>
);

/**
 * The "⋯" icon.
 *
 * @return {Element} SVG.
 */
const Dots = () => (
	<svg viewBox="0 0 20 20" aria-hidden="true" focusable="false">
		<path d="M4.5 8.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Zm5.5 0a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Zm5.5 0a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Z" />
	</svg>
);

/**
 * The organisation icon for the root row.
 *
 * @return {Element} SVG.
 */
const Building = () => (
	<svg viewBox="0 0 20 20" aria-hidden="true" focusable="false">
		<path d="M4 2.5h8v4h4v11H4zm1.5 1.5v12H8v-2.5h2V16h4.5V8H12v8h-1.5V4zm1.5 1.5h1.5V7H7zm3 0h1.5V7H10zM7 8.5h1.5V10H7zm3 0h1.5V10H10zm-3 3h1.5V13H7zm3 0h1.5V13H10z" />
	</svg>
);

/**
 * A row.
 *
 * @param {Object} props Props (see tree.js).
 * @return {Element} Row.
 */
function Row( props ) {
	const {
		row,
		model,
		focused,
		cell,
		selected,
		editing,
		drop,
		dragged,
		cut,
		query,
		collapsed,
		error,
		pending,
		h,
	} = props;
	// SB-FIX UX-4: the columns shown (columns.js), each cell's index among them.
	const cols = props.cols || ALL_COLUMNS;
	const shows = ( key ) => cols.includes( key );
	const at = ( key ) => cols.indexOf( key );
	const unit = row.unit;
	const isRoot = 0 === unit.depth;
	const org = model.org || {};
	const kind = isRoot ? null : kindOf( model, unit );
	const name = isRoot
		? org.name || __( 'Organisation', 'rooster-lms' )
		: unit.name;
	const context = !! unit.context;
	const canDrag =
		! isRoot &&
		! context &&
		!! unit.can.move_out &&
		'archived' !== model.view;
	const type =
		'types' === model.structure
			? model.types.find( ( t ) => t.id === unit.type_id )
			: null;
	const members = isRoot ? unit.members_subtree : unit.members;
	const limit = isRoot ? org.seat_limit ?? null : unit.seat_limit;
	const used = isRoot ? org.seats_used : unit.seats_used;
	const managers = isRoot ? org.managers || [] : unit.managers || [];
	const look = isRoot ? org.ui_template || '' : unit.ui_template || '';
	const lookRow = look
		? ( model.looks || [] ).find( ( l ) => l.key === look )
		: null;
	const tone = poolTone( used, limit );
	const errorId = error ? 'rl-ob-err-' + unit.id : undefined;
	let expanded;
	if ( row.hasChildren ) {
		expanded = collapsed ? 'false' : 'true';
	}
	const untranslated =
		! isRoot &&
		!! model.editingLang &&
		!! model.defaultLang &&
		model.editingLang !== model.defaultLang &&
		! ( unit.names && unit.names[ model.editingLang ] );

	const classes = [ 'rl-ob-row' ];
	if ( isRoot ) {
		classes.push( 'is-root' );
	}
	if ( context ) {
		classes.push( 'is-context' );
	}
	if ( selected ) {
		classes.push( 'is-selected' );
	}
	// What the row's script did (the vocabulary of states, rule 2): dragged, or its save failed.
	let rowState;
	if ( dragged ) {
		classes.push( 'is-dragged' );
		rowState = 'dragging';
	}
	if ( cut ) {
		classes.push( 'is-cut' );
	}
	if ( pending ) {
		classes.push( 'is-pending' );
	}
	if ( drop ) {
		classes.push( drop.ok ? 'is-drop-' + drop.zone : 'is-drop-refused' );
	}
	if ( error ) {
		classes.push( 'has-error' );
		rowState = rowState || 'failed';
	}

	const cellProps = ( index, extra = {} ) => ( {
		role: 'gridcell',
		tabIndex: focused && cell === index ? 0 : -1,
		...extra,
	} );

	const nameParts = highlight( name, query );
	const peopleTitle = isRoot
		? sprintf(
				/* translators: %s: number of people. */
				_n(
					'%s person in the organisation',
					'%s people in the organisation',
					unit.members_subtree,
					'rooster-lms'
				),
				formatCount( unit.members_subtree )
		  )
		: sprintf(
				/* translators: 1: members of the unit, 2: members with the units below. */
				__( '%1$s here, %2$s with the units below', 'rooster-lms' ),
				formatCount( unit.members ),
				formatCount( unit.members_subtree )
		  );

	return (
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events -- keys: the treegrid's onKeyDown (tree.js).
		<div
			role="row"
			className={ classes.join( ' ' ) }
			data-state={ rowState }
			aria-busy={ pending ? 'true' : undefined }
			data-node={ String( unit.id ) }
			aria-level={ row.level }
			aria-setsize={ row.setSize }
			aria-posinset={ row.posInSet }
			aria-expanded={ expanded }
			aria-selected={ selected ? 'true' : 'false' }
			aria-describedby={ errorId }
			aria-disabled={ context ? 'true' : undefined }
			tabIndex={ focused && -1 === cell ? 0 : -1 }
			style={ { '--rl-ob-level': row.level - 1 } }
			title={
				drop && ! drop.ok && drop.message ? drop.message : undefined
			}
			onFocus={ ( e ) => h.onFocus( unit.id, e ) }
			onClick={ ( e ) => h.onClick( unit.id, e ) }
			onDoubleClick={ ( e ) => h.onDoubleClick( unit.id, e ) }
			onContextMenu={ ( e ) => h.onContextMenu( unit.id, e ) }
			onPointerDown={ ( e ) => h.onPointerDown( unit.id, e ) }
			onPointerMove={ h.onPointerMove }
			onPointerUp={ h.onPointerUp }
			onPointerCancel={ h.onPointerUp }
		>
			<div
				{ ...cellProps( 0, {
					className: 'rl-ob-cell rl-ob-cell--name',
				} ) }
			>
				<span className="rl-ob-indent" aria-hidden="true" />
				{ canDrag ? (
					<span
						className="rl-ob-grip"
						data-grip=""
						aria-hidden="true"
						title={ __( 'Drag to move', 'rooster-lms' ) }
						onPointerDown={ ( e ) => {
							e.stopPropagation();
							h.onGripDown( unit.id, e );
						} }
					>
						<Grip />
					</span>
				) : (
					<span className="rl-ob-grip is-empty" aria-hidden="true" />
				) }
				{ row.hasChildren ? (
					// eslint-disable-next-line jsx-a11y/click-events-have-key-events -- a pointer shortcut; keys: → / ← on the row (aria-expanded).
					<span
						className={
							'rl-ob-toggle' +
							( collapsed ? ' is-collapsed' : '' )
						}
						aria-hidden="true"
						onClick={ ( e ) => {
							e.stopPropagation();
							h.onToggle( unit.id );
						} }
					>
						<Chevron />
					</span>
				) : (
					<span
						className="rl-ob-toggle is-empty"
						aria-hidden="true"
					/>
				) }
				{ isRoot ? (
					<span className="rl-ob-chip is-org" aria-hidden="true">
						<Building />
					</span>
				) : (
					<span
						className="rl-ob-chip"
						aria-hidden="true"
						style={
							type
								? { '--rl-ob-hue': hueOf( type.id ) }
								: undefined
						}
						title={ kind ? kind.singular : undefined }
					>
						{ kind && kind.singular
							? Array.from( kind.singular )[ 0 ].toUpperCase()
							: '•' }
					</span>
				) }
				<span className="rl-ob-name">
					{ editing && 'name' === editing.field ? (
						<InlineEditor
							value={ editing.value }
							label={ __( 'Name', 'rooster-lms' ) }
							onCommit={ ( v, how ) =>
								h.onEditCommit( unit.id, 'name', v, how )
							}
							onCancel={ () => h.onEditCancel( unit.id ) }
							error={ editing.error }
						/>
					) : (
						<span
							className={
								'rl-ob-name__text' +
								( untranslated ? ' is-untranslated' : '' )
							}
						>
							{ nameParts.map( ( p, i ) =>
								p.match ? (
									<mark key={ i }>{ p.text }</mark>
								) : (
									<span key={ i }>{ p.text }</span>
								)
							) }
						</span>
					) }
					{ editing && 'address' === editing.field ? (
						<InlineEditor
							value={ editing.value }
							label={ __( 'Address', 'rooster-lms' ) }
							required={ false }
							onCommit={ ( v, how ) =>
								h.onEditCommit( unit.id, 'address', v, how )
							}
							onCancel={ () => h.onEditCancel( unit.id ) }
						/>
					) : (
						! isRoot &&
						unit.address && (
							<span className="rl-ob-address">
								{ unit.address }
							</span>
						)
					) }
					{ context && (
						<span className="rl-ob-context-note">
							{ __( '(path only)', 'rooster-lms' ) }
						</span>
					) }
					<span className="rl-ob-fold" aria-hidden="true">
						{ kind && kind.singular ? (
							<span>{ kind.singular }</span>
						) : null }
						{ ! context && shows( 'people' ) && (
							<span>
								{ sprintf(
									/* translators: %s: number of people. */
									_n(
										'%s person',
										'%s people',
										members,
										'rooster-lms'
									),
									formatCount( members )
								) }
							</span>
						) }
						{ null !== limit && undefined !== limit && (
							<span
								className={
									'rl-ob-pool is-' + ( tone || 'ok' )
								}
								data-status={
									POOL_STATUS[ tone ] || 'available'
								}
							>
								{ formatCount( used || 0 ) +
									' / ' +
									formatCount( limit ) }
							</span>
						) }
					</span>
				</span>
				{ error && (
					<span
						id={ errorId }
						className="rl-ob-row-error"
						role="note"
					>
						{ error }
					</span>
				) }
			</div>
			{ shows( 'type' ) && (
				<div
					{ ...cellProps( at( 'type' ), {
						className: 'rl-ob-cell rl-ob-cell--type',
					} ) }
				>
					{ isRoot ? (
						<span className="rl-ob-badge is-org">
							{ __( 'Organisation', 'rooster-lms' ) }
						</span>
					) : (
						kind &&
						kind.singular && (
							<span className="rl-ob-badge">
								{ kind.singular }
							</span>
						)
					) }
				</div>
			) }
			{ shows( 'people' ) && (
				<div
					{ ...cellProps( at( 'people' ), {
						className: 'rl-ob-cell rl-ob-cell--people',
						title: context ? undefined : peopleTitle,
					} ) }
				>
					{ context ? '' : formatCount( members ) }
					{ ! context &&
						! isRoot &&
						unit.members_subtree > unit.members && (
							<span className="rl-ob-sub">
								{ '/ ' + formatCount( unit.members_subtree ) }
							</span>
						) }
				</div>
			) }
			{ shows( 'managers' ) && (
				<div
					{ ...cellProps( at( 'managers' ), {
						className: 'rl-ob-cell rl-ob-cell--managers',
						title:
							managers.map( ( m ) => m.display ).join( ', ' ) ||
							undefined,
					} ) }
				>
					{ managers.slice( 0, 3 ).map( ( m ) => (
						<span
							key={ m.assignment_id || m.user_id }
							className="rl-ob-avatar"
							style={ { '--rl-ob-hue': hueOf( m.user_id ) } }
						>
							<span aria-hidden="true">
								{ initials( m.display ) }
							</span>
							<span className="screen-reader-text">
								{ m.display }
							</span>
						</span>
					) ) }
					{ managers.length > 3 && (
						<span className="rl-ob-avatar is-more">
							{ '+' + ( managers.length - 3 ) }
						</span>
					) }
				</div>
			) }
			{ shows( 'pool' ) && (
				<div
					{ ...cellProps( at( 'pool' ), {
						className: 'rl-ob-cell rl-ob-cell--pool',
					} ) }
				>
					{ null !== limit && undefined !== limit ? (
						<span
							className={ 'rl-ob-pool is-' + ( tone || 'ok' ) }
							data-status={ POOL_STATUS[ tone ] || 'available' }
							title={ sprintf(
								/* translators: 1: seats used, 2: seats in the pool. */
								__( '%1$s of %2$s seats used', 'rooster-lms' ),
								formatCount( used || 0 ),
								formatCount( limit )
							) }
						>
							<span
								className="rl-ob-pool__bar"
								aria-hidden="true"
							>
								<span
									style={ {
										width:
											Math.min(
												100,
												Math.round(
													( 100 * ( used || 0 ) ) /
														Math.max( 1, limit )
												)
											) + '%',
									} }
								/>
							</span>
							{ formatCount( used || 0 ) +
								' / ' +
								formatCount( limit ) }
						</span>
					) : null }
				</div>
			) }
			{ shows( 'look' ) && (
				<div
					{ ...cellProps( at( 'look' ), {
						className: 'rl-ob-cell rl-ob-cell--look',
					} ) }
				>
					{ lookRow && (
						<span className="rl-ob-swatch" title={ lookRow.label }>
							{ ( lookRow.swatches || [] )
								.slice( 0, 3 )
								.map( ( c, i ) => (
									<span
										key={ i }
										style={ { background: c } }
										aria-hidden="true"
									/>
								) ) }
							<span className="screen-reader-text">
								{ lookRow.label }
							</span>
						</span>
					) }
				</div>
			) }
			{ shows( 'addons' ) && (
				<div
					{ ...cellProps( at( 'addons' ), {
						className: 'rl-ob-cell rl-ob-cell--addons',
					} ) }
				>
					{ ( ( isRoot ? org.addons : unit.addons ) || [] )
						.slice( 0, 3 )
						.map( ( b ) => (
							<span
								key={ b.key }
								className="rl-ob-badge is-addon"
								title={ b.label }
							>
								{ b.label }
							</span>
						) ) }
				</div>
			) }
			<div
				{ ...cellProps( at( 'actions' ), {
					className: 'rl-ob-cell rl-ob-cell--actions',
				} ) }
			>
				{ ! context && (
					<button
						type="button"
						className="rl-ob-more"
						tabIndex={ -1 }
						aria-haspopup="menu"
						aria-label={ sprintf(
							/* translators: %s: unit name. */
							__( 'Actions for %s', 'rooster-lms' ),
							name
						) }
						onClick={ ( e ) => {
							e.stopPropagation();
							h.onMenuButton( unit.id, e );
						} }
						onPointerDown={ ( e ) => e.stopPropagation() }
					>
						<Dots />
					</button>
				) }
			</div>
		</div>
	);
}

export default memo( Row );

/**
 * A new row being named (Add / Enter for the next sibling): saved as a create when the name is confirmed; Escape (or
 * leaving it untouched) removes it without any request.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.draft    {parent, type_id, value, level}.
 * @param {Object}   props.model    Model.
 * @param {Function} props.onCommit ( value, how ).
 * @param {Function} props.onCancel ().
 * @return {Element} Row.
 */
export function DraftRow( { draft, model, onCommit, onCancel } ) {
	const type =
		'types' === model.structure
			? model.types.find( ( t ) => t.id === draft.type_id )
			: null;
	const word = type ? type.singular : '';
	return (
		<div
			role="row"
			className="rl-ob-row is-draft"
			aria-level={ draft.level }
			aria-selected="false"
			style={ { '--rl-ob-level': draft.level - 1 } }
			data-draft=""
		>
			<div role="gridcell" className="rl-ob-cell rl-ob-cell--name">
				<span className="rl-ob-indent" aria-hidden="true" />
				<span className="rl-ob-grip is-empty" aria-hidden="true" />
				<span className="rl-ob-toggle is-empty" aria-hidden="true" />
				<span
					className="rl-ob-chip"
					aria-hidden="true"
					style={
						type ? { '--rl-ob-hue': hueOf( type.id ) } : undefined
					}
				>
					{ word ? Array.from( word )[ 0 ].toUpperCase() : '+' }
				</span>
				<span className="rl-ob-name">
					<InlineEditor
						value={ draft.value }
						label={ __( 'Name of the new unit', 'rooster-lms' ) }
						onCommit={ onCommit }
						onCancel={ onCancel }
					/>
					<span className="rl-ob-hint">
						{ __(
							'Enter: save and add another · Esc: cancel',
							'rooster-lms'
						) }
					</span>
				</span>
			</div>
		</div>
	);
}
