/**
 * The treegrid (SB-T; STRUCTURE-BUILDER-PLAN §2.1, §2.3, §2.4, §7): role="treegrid" with column headers, one tab stop
 * (roving tabindex on the rows; cells in "cell mode"), every key of §7 (keyboard.js), pointer drag and drop (drag.js),
 * the menu by right-click, the Menu key, Shift+F10, a long press or "⋯" (menu.js), multi-select (Ctrl/Cmd-click,
 * Shift-click, Space, Shift+↑/↓), inline rename and new rows (row.js). The app (app.js) owns the state; the tree
 * reports what the user did through its callbacks.
 */
import { COLUMNS, columnsTemplate } from './columns';
import { useEffect, useMemo, useRef } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import {
	isTextField,
	keyAction,
	keyMenuPoint,
	typeAhead,
	findByPrefix,
} from './keyboard';
import { createLongPress } from './long-press';
import { useDrag } from './drag';
import Row, { DraftRow } from './row';

/** Rows a PageUp / PageDown jumps. */
export const PAGE = 10;

/**
 * Pure navigation over the visible rows: where the focus goes (and what opens or closes) for a navigation action.
 *
 * @param {Array}  rows      visibleRows().
 * @param {*}      focusId   Focused unit.
 * @param {string} action    keyAction() action.
 * @param {Set<*>} collapsed Collapsed IDs.
 * @return {{focus?: *, expand?: Array<*>, collapse?: *}|null} Result (null: nothing to do).
 */
export function navigate( rows, focusId, action, collapsed ) {
	if ( ! rows.length ) {
		return null;
	}
	const index = rows.findIndex( ( r ) => r.unit.id === focusId );
	if ( index < 0 ) {
		return { focus: rows[ 0 ].unit.id };
	}
	const at = ( i ) =>
		rows[ Math.max( 0, Math.min( rows.length - 1, i ) ) ].unit.id;
	const row = rows[ index ];
	switch ( action ) {
		case 'next':
		case 'extend-next':
			return index < rows.length - 1 ? { focus: at( index + 1 ) } : null;
		case 'prev':
		case 'extend-prev':
			return index > 0 ? { focus: at( index - 1 ) } : null;
		case 'first':
			return { focus: at( 0 ) };
		case 'last':
			return { focus: at( rows.length - 1 ) };
		case 'page-down':
			return { focus: at( index + PAGE ) };
		case 'page-up':
			return { focus: at( index - PAGE ) };
		case 'expand-or-child':
			if ( row.hasChildren && collapsed.has( row.unit.id ) ) {
				return { expand: [ row.unit.id ] };
			}
			if ( row.hasChildren && rows[ index + 1 ] ) {
				return { focus: rows[ index + 1 ].unit.id };
			}
			return null;
		case 'collapse-or-parent':
			if ( row.hasChildren && ! collapsed.has( row.unit.id ) ) {
				return { collapse: row.unit.id };
			}
			for ( let i = index - 1; i >= 0; i-- ) {
				if ( rows[ i ].level < row.level ) {
					return { focus: rows[ i ].unit.id };
				}
			}
			return null;
		case 'expand-siblings': {
			const ids = rows
				.filter(
					( r ) =>
						r.level === row.level &&
						r.unit.parent_id === row.unit.parent_id &&
						r.hasChildren
				)
				.map( ( r ) => r.unit.id );
			return ids.length ? { expand: ids } : null;
		}
		default:
			return null;
	}
}

/**
 * The IDs between two rows (Shift-click / Shift+arrows), in row order.
 *
 * @param {Array} rows Rows.
 * @param {*}     from Anchor.
 * @param {*}     to   Target.
 * @return {Array<*>} IDs.
 */
export function rangeOf( rows, from, to ) {
	const a = rows.findIndex( ( r ) => r.unit.id === from );
	const b = rows.findIndex( ( r ) => r.unit.id === to );
	if ( a < 0 || b < 0 ) {
		return b >= 0 ? [ to ] : [];
	}
	const [ lo, hi ] = a < b ? [ a, b ] : [ b, a ];
	return rows
		.slice( lo, hi + 1 )
		.filter( ( r ) => r.unit.depth > 0 && ! r.unit.context )
		.map( ( r ) => r.unit.id );
}

/**
 * The tree.
 *
 * @param {Object} props Props.
 * @return {Element} Tree.
 */
export default function Tree( props ) {
	const {
		model,
		rows,
		focusId,
		cell,
		selection,
		editing,
		draft,
		errors,
		cutIds,
		query,
		collapsed,
		rtl,
		coarse,
		treeRef,
		cb,
	} = props;
	// SB-FIX UX-4: the columns shown (columns.js; every column by default).
	const columns = props.columns || COLUMNS.map( ( [ key ] ) => key );
	const typeBuffer = useRef( null );
	const ownRef = useRef( null );
	const ref = treeRef || ownRef;
	const selected = useMemo( () => new Set( selection ), [ selection ] );

	const longPressId = useRef( null );
	const longPress = useRef( null );
	if ( ! longPress.current ) {
		longPress.current = createLongPress( {
			onLongPress: ( event, at ) => {
				if ( null !== longPressId.current ) {
					cb.current.openMenu( longPressId.current, at );
				}
			},
		} );
	}

	const idOf = ( raw ) => {
		const row = rows.find( ( r ) => String( r.unit.id ) === raw );
		return row ? row.unit.id : raw;
	};

	const dragApi = useDrag( {
		rootRef: ref,
		idOf,
		check: ( payload, target, zone ) =>
			cb.current.check( payload, target, zone ),
		onDrop: ( payload, target, zone, verdict ) =>
			cb.current.drop( payload, target, zone, verdict ),
		onExpand: ( id ) => cb.current.expand( [ id ] ),
		isCollapsed: ( id ) => collapsed.has( id ),
		isRoot: ( id ) => {
			const row = rows.find( ( r ) => r.unit.id === id );
			return !! row && 0 === row.unit.depth;
		},
		onRefuse: ( message ) => cb.current.refuse( message ),
		// SB-FX: a type dropped on a type of the Levels pane (a child type, or the types' order).
		typeIdOf: ( raw ) => {
			const type = model.types.find( ( t ) => String( t.id ) === raw );
			return type ? type.id : raw;
		},
		checkType: ( payload, typeId, zone ) =>
			cb.current.checkType( payload, typeId, zone ),
		onTypeDrop: ( payload, typeId, zone, verdict ) =>
			cb.current.typeDrop( payload, typeId, zone, verdict ),
	} );
	const drag = dragApi.drag;
	const dragRef = useRef( dragApi );
	dragRef.current = dragApi;

	useEffect( () => {
		cb.current.registerTypeDrag( dragApi.startTypeDrag );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- registered once.
	}, [] );

	const dragged = useMemo(
		() =>
			drag && 'units' === drag.payload.kind
				? new Set( drag.payload.ids )
				: new Set(),
		[ drag ]
	);

	const h = useMemo(
		() => ( {
			onFocus: ( id, e ) => {
				if (
					e.target === e.currentTarget ||
					e.target.getAttribute( 'role' ) === 'gridcell'
				) {
					cb.current.focus( id );
				}
			},
			onClick: ( id, e ) => {
				if ( e.target.closest && e.target.closest( '.rl-ob-edit' ) ) {
					return;
				}
				if ( e.ctrlKey || e.metaKey ) {
					cb.current.select( id, 'toggle' );
				} else if ( e.shiftKey ) {
					cb.current.select( id, 'range' );
				} else {
					cb.current.select( id, 'one' );
				}
			},
			onDoubleClick: ( id, e ) => {
				if (
					! e.target.closest ||
					! e.target.closest(
						'.rl-ob-toggle, .rl-ob-grip, .rl-ob-more'
					)
				) {
					cb.current.action( 'rename', id );
				}
			},
			onContextMenu: ( id, e ) => {
				e.preventDefault();
				if ( longPress.current.swallowContextMenu() ) {
					return;
				}
				cb.current.openMenu( id, { x: e.clientX, y: e.clientY } );
			},
			onPointerDown: ( id, e ) => {
				longPressId.current = id;
				longPress.current.down( e );
			},
			onPointerMove: ( e ) => longPress.current.move( e ),
			onPointerUp: ( e ) => longPress.current.up( e ),
			onGripDown: ( id, e ) => {
				cb.current.focus( id );
				dragRef.current.gripDown( e, cb.current.dragIds( id ) );
			},
			onToggle: ( id ) => cb.current.toggle( id ),
			onMenuButton: ( id, e ) => {
				const rect = e.currentTarget.getBoundingClientRect();
				cb.current.openMenu( id, {
					x: rect.right,
					y: rect.bottom + 4,
					alignEnd: true,
				} );
			},
			onEditCommit: ( id, field, value, how ) =>
				cb.current.editCommit( id, field, value, how ),
			onEditCancel: ( id ) => cb.current.editCancel( id ),
		} ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- every handler reads cb.current.
		[]
	);

	const onKeyDown = ( event ) => {
		if ( isTextField( event.target ) ) {
			return;
		}
		const found = keyAction( event, { rtl, cellMode: cell >= 0 } );
		if ( ! found ) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();
		const action = found.action;
		const nav = navigate( rows, focusId, action, collapsed );
		switch ( action ) {
			case 'next':
			case 'prev':
			case 'first':
			case 'last':
			case 'page-up':
			case 'page-down':
				if ( nav && undefined !== nav.focus ) {
					cb.current.focus( nav.focus, { keyboard: true } );
				}
				return;
			case 'extend-next':
			case 'extend-prev':
				if ( nav && undefined !== nav.focus ) {
					cb.current.focus( nav.focus, { keyboard: true } );
					cb.current.select( nav.focus, 'range' );
				}
				return;
			case 'expand-or-child':
			case 'collapse-or-parent':
			case 'expand-siblings':
				if ( nav && nav.expand ) {
					cb.current.expand( nav.expand );
				} else if ( nav && undefined !== nav.collapse ) {
					cb.current.toggle( nav.collapse );
				} else if ( nav && undefined !== nav.focus ) {
					cb.current.focus( nav.focus, { keyboard: true } );
				}
				return;
			case 'cell-next':
			case 'cell-prev':
			case 'cell-first':
			case 'cell-last':
			case 'cell-exit':
				cb.current.cell( action );
				return;
			case 'typeahead': {
				typeBuffer.current = typeAhead(
					typeBuffer.current,
					found.char,
					Date.now()
				);
				const labels = rows.map( ( r ) =>
					0 === r.unit.depth ? model.org.name : r.unit.name
				);
				const index = findByPrefix(
					labels,
					rows.findIndex( ( r ) => r.unit.id === focusId ),
					typeBuffer.current.text
				);
				if ( index >= 0 ) {
					cb.current.focus( rows[ index ].unit.id, {
						keyboard: true,
					} );
				}
				return;
			}
			case 'menu': {
				const el =
					ref.current &&
					ref.current.querySelector(
						`[data-node="${ String( focusId ) }"]`
					);
				const rect = el
					? el.getBoundingClientRect()
					: { left: 0, right: 0, bottom: 0 };
				cb.current.openMenu( focusId, keyMenuPoint( rect, rtl ) );
				return;
			}
			default:
				cb.current.action( action, focusId );
		}
	};

	const draftAfter = draft ? lastVisibleIn( rows, draft.parent ) : null;
	const ghost = drag ? ghostText( model, drag ) : null;

	return (
		<div
			className={
				'rl-ob-grid' +
				( coarse ? ' is-coarse' : '' ) +
				( drag ? ' is-dragging' : '' ) +
				( 'template' === model.mode ? ' is-template' : '' )
			}
			data-state={ drag ? 'dragging' : undefined }
			style={ { '--rl-ob-cols': columnsTemplate( columns ) } }
		>
			<div
				ref={ ref }
				role="treegrid"
				tabIndex={ -1 }
				aria-label={ props.label }
				aria-multiselectable="true"
				aria-colcount={ columns.length }
				aria-rowcount={ -1 }
				className="rl-ob-tree"
				onKeyDown={ onKeyDown }
			>
				<div role="row" className="rl-ob-row is-head">
					<span
						role="columnheader"
						className="rl-ob-cell rl-ob-cell--name"
					>
						{ __( 'Name', 'rooster-lms' ) }
					</span>
					{ columns.includes( 'type' ) && (
						<span
							role="columnheader"
							className="rl-ob-cell rl-ob-cell--type"
						>
							{ __( 'Type', 'rooster-lms' ) }
						</span>
					) }
					{ columns.includes( 'people' ) && (
						<span
							role="columnheader"
							className="rl-ob-cell rl-ob-cell--people"
						>
							{ __( 'People', 'rooster-lms' ) }
						</span>
					) }
					{ columns.includes( 'managers' ) && (
						<span
							role="columnheader"
							className="rl-ob-cell rl-ob-cell--managers"
						>
							{ __( 'Managers', 'rooster-lms' ) }
						</span>
					) }
					{ columns.includes( 'pool' ) && (
						<span
							role="columnheader"
							className="rl-ob-cell rl-ob-cell--pool"
						>
							{ __( 'Seat pool', 'rooster-lms' ) }
						</span>
					) }
					{ columns.includes( 'look' ) && (
						<span
							role="columnheader"
							className="rl-ob-cell rl-ob-cell--look"
						>
							{ _x( 'Look', 'UI template', 'rooster-lms' ) }
						</span>
					) }
					{ columns.includes( 'addons' ) && (
						<span
							role="columnheader"
							className="rl-ob-cell rl-ob-cell--addons"
						>
							{ __( 'Add-ons', 'rooster-lms' ) }
						</span>
					) }
					<span
						role="columnheader"
						className="rl-ob-cell rl-ob-cell--actions"
					>
						<span className="screen-reader-text">
							{ __( 'Actions', 'rooster-lms' ) }
						</span>
					</span>
				</div>
				{ rows.map( ( row ) => {
					const id = row.unit.id;
					const zone =
						drag && drag.target === id && drag.verdict
							? drag.verdict
							: null;
					const out = [
						<Row
							key={ String( id ) }
							row={ row }
							model={ model }
							focused={ id === focusId }
							cell={ id === focusId ? cell : -1 }
							selected={ selected.has( id ) }
							editing={
								editing && editing.id === id ? editing : null
							}
							drop={
								zone
									? {
											ok: !! zone.ok,
											zone: drag.zone,
											message: zone.message,
									  }
									: null
							}
							dragged={ dragged.has( id ) }
							cut={ cutIds.has( id ) }
							query={ query }
							collapsed={ collapsed.has( id ) }
							error={ errors.get( id ) || '' }
							pending={ 'string' === typeof id }
							cols={ columns }
							h={ h }
						/>,
					];
					if ( draft && draftAfter === id ) {
						out.push(
							<DraftRow
								key={ 'draft-' + draft.key }
								draft={ draft }
								model={ model }
								onCommit={ ( value, how ) =>
									cb.current.draftCommit( value, how )
								}
								onCancel={ () => cb.current.draftCancel() }
							/>
						);
					}
					return out;
				} ) }
			</div>
			{ ghost && (
				<div
					className={
						'rl-ob-ghost' +
						( drag.verdict && ! drag.verdict.ok
							? ' is-refused'
							: '' )
					}
					style={ {
						left: drag.x + 14 + 'px',
						top: drag.y + 14 + 'px',
					} }
					aria-hidden="true"
				>
					<span className="rl-ob-ghost__what">{ ghost.what }</span>
					{ ghost.hint && (
						<span className="rl-ob-ghost__hint">
							{ ghost.hint }
						</span>
					) }
				</div>
			) }
		</div>
	);
}

/**
 * The last visible row inside a parent's subtree (where a new child row appears), the parent itself without children.
 *
 * @param {Array} rows     Rows.
 * @param {*}     parentId Parent.
 * @return {*} Row ID.
 */
export function lastVisibleIn( rows, parentId ) {
	const index = rows.findIndex( ( r ) => r.unit.id === parentId );
	if ( index < 0 ) {
		return null;
	}
	const level = rows[ index ].level;
	let last = index;
	for ( let i = index + 1; i < rows.length && rows[ i ].level > level; i++ ) {
		last = i;
	}
	return rows[ last ].unit.id;
}

/**
 * The floating label while dragging: what moves, and the drop's verdict.
 *
 * @param {import('./contract').Model} model Model.
 * @param {Object}                     drag  Drag state.
 * @return {{what: string, hint: string}} Text.
 */
function ghostText( model, drag ) {
	let what;
	if ( 'type' === drag.payload.kind && undefined !== drag.targetType ) {
		// SB-FX: over the Levels pane, the type itself moves.
		const type = model.types.find( ( t ) => t.id === drag.payload.typeId );
		what = type ? type.singular : '';
	} else if ( 'type' === drag.payload.kind ) {
		const type = model.types.find( ( t ) => t.id === drag.payload.typeId );
		what = type
			? sprintf(
					/* translators: %s: unit type ("Department"). */
					__( 'New %s', 'rooster-lms' ),
					type.singular
			  )
			: __( 'New unit', 'rooster-lms' );
	} else if ( drag.payload.ids.length > 1 ) {
		what = sprintf(
			/* translators: %d: number of units. */
			__( '%d units', 'rooster-lms' ),
			drag.payload.ids.length
		);
	} else {
		const unit = model.units.find(
			( u ) => u.id === drag.payload.ids[ 0 ]
		);
		what = unit ? unit.name : '';
	}
	let hint = '';
	if ( drag.verdict && ! drag.verdict.ok && drag.verdict.message ) {
		hint = drag.verdict.message;
	} else if ( drag.verdict && drag.verdict.ok && drag.verdict.hint ) {
		hint = drag.verdict.hint;
	} else if ( drag.verdict && drag.verdict.ok && drag.verdict.retypeLabel ) {
		hint = sprintf(
			/* translators: %s: unit type ("Bar"). */
			__( 'Move and make it a %s', 'rooster-lms' ),
			drag.verdict.retypeLabel
		);
	}
	return { what, hint };
}
