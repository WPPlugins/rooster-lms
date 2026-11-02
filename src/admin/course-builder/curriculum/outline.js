/**
 * The curriculum outline (W2 cb1; COURSE-BUILDER-PLAN §5.1, §5.8; CB1-D01): sections and their lessons as a treegrid
 * in the CL-0 model — role treegrid, aria-level / setsize / posinset / expanded, one roving tab stop — with pointer
 * drag from the grips (items within and across sections, sections among sections) and the keyboard:
 *
 * ↑ ↓ Home End move the focus; → opens a section (or goes to its first lesson), ← closes it (or goes to the section);
 * Alt+↑ / Alt+↓ move the row (a lesson crosses into the next section at the edge); Enter opens the lesson (on a
 * section: rename); F2 renames a section; Delete removes the row (Undo); Space on a lesson toggles "Preview".
 *
 * The rows only report intentions (onMoveItem, onMoveSection, …); the tab saves them.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { formatDuration } from '../../kit/duration';
import { InlineEditor } from '../../kit/inline-editor';
import { Menu } from '../../kit/menu';
import { cx } from '../../kit/ui';
import { groups, stepTarget } from './model';
import { kitClass } from '../../kit/chrome-kit';

/**
 * The drop target for a pointer at y over the rows (their rectangles, in order, with the row facts).
 *
 * @param {number} y     Pointer Y.
 * @param {Array}  rows  [{top, height, kind: 'section'|'item'|'none', section: number|null, index: number}].
 * @param {string} kind  What is dragged: 'item' | 'section'.
 * @param {Object} state Curriculum state (for counts).
 * @return {Object|null} {section, index} for an item, {index} for a section; null outside.
 */
export function dropTarget( y, rows, kind, state ) {
	if ( ! rows.length ) {
		return null;
	}
	let row = rows[ rows.length - 1 ];
	for ( const r of rows ) {
		if ( y < r.top + r.height ) {
			row = r;
			break;
		}
	}
	const after = y > row.top + row.height / 2;
	if ( 'section' === kind ) {
		const sections = rows.filter( ( r ) => 'section' === r.kind );
		const at = sections.indexOf( row );
		if ( at < 0 ) {
			// Over a lesson: the section the lesson is in.
			const own = sections.findIndex(
				( r ) => r.section === row.section
			);
			return { index: Math.max( 0, own ) + ( after ? 1 : 0 ) };
		}
		return { index: at + ( after ? 1 : 0 ) };
	}
	if ( 'section' === row.kind || 'none' === row.kind ) {
		// Over a section's header: the top of that section (the bottom when the pointer is below its middle and it
		// is closed, i.e. the end of the section shown above).
		const count = state.items.filter(
			( i ) => ( i.section_id || null ) === row.section
		).length;
		return { section: row.section, index: after && row.closed ? count : 0 };
	}
	return { section: row.section, index: row.index + ( after ? 1 : 0 ) };
}

/**
 * A small icon per kind (decorative).
 *
 * @param {Object}  props         Props.
 * @param {string}  props.kind    Kind.
 * @param {boolean} [props.small] In a badge: the kit's badge icon size.
 * @return {Element} Icon.
 */
export function KindIcon( { kind, small = false } ) {
	const paths = {
		video: 'M4 5h9a1 1 0 0 1 1 1v8a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Zm11 4 3-2v6l-3-2Z',
		audio: 'M9 4v8.3A2.5 2.5 0 1 0 10.5 15V7h4V4Z',
		pdf: 'M5 2h7l4 4v12H5Zm7 0v4h4',
		stream: 'M10 8a2 2 0 1 1 0 4 2 2 0 0 1 0-4ZM5.5 5.5a6.4 6.4 0 0 0 0 9m9-9a6.4 6.4 0 0 1 0 9',
		live: 'M3 6h10v8H3Zm10 3 4-3v8l-4-3Z',
		quiz: 'M10 3a7 7 0 1 1 0 14 7 7 0 0 1 0-14Zm-2 5.5a2 2 0 1 1 2.6 1.9c-.4.2-.6.5-.6.9v.7m0 2.5v.1',
		assignment: 'M6 3h8v14H6Zm2 4h4m-4 3h4m-4 3h2',
		h5p: 'M3 3h6v6H3Zm8 0h6v6h-6ZM3 11h6v6H3Zm8 0h6v6h-6Z',
		scorm: 'M4 4h12v12H4Zm4 0v12m4-12v12',
		external: 'M11 3h6v6m0-6-8 8M8 5H4v11h11v-4',
	};
	return (
		<svg
			className={ cx(
				'rl-cb-kind__icon',
				small && 'rl-cb-kind__icon--sm'
			) }
			viewBox="0 0 20 20"
			aria-hidden="true"
			focusable="false"
		>
			<path
				d={
					paths[ kind ] ||
					'M5 3h10v14H5Zm2 4h6m-6 3h6m-6 3h4' /* text */
				}
			/>
		</svg>
	);
}

/**
 * The outline.
 *
 * @param {Object}   props                 Props.
 * @param {Object}   props.state           Curriculum state.
 * @param {Object}   props.kinds           kind → label.
 * @param {number}   props.selected        Unit shown in the pane (0 = none).
 * @param {boolean}  props.readOnly        Structure is read-only (another language).
 * @param {Function} props.onOpen          ( item ).
 * @param {Function} props.onMoveItem      ( itemId, section, index ).
 * @param {Function} props.onMoveSection   ( sectionId, index ).
 * @param {Function} props.onRenameSection ( section, title ).
 * @param {Function} props.onRemoveSection ( section ).
 * @param {Function} props.onRemoveItem    ( item ).
 * @param {Function} props.onFlag          ( item, patch ).
 * @param {Function} props.onAvailability  ( item ) open its availability editor.
 * @param {Function} props.onAdd           ( section|null ) open the type picker.
 * @param {Function} props.onSearch        ( section|null ) open Search materials.
 * @param {Function} props.availability    ( item ) → text.
 * @param {Function} props.say             ( message ) live region.
 * @param {Object}   [props.editing]       {section} being renamed (asked from outside: a new section).
 * @param {Function} [props.setEditing]    ( value ).
 * @param {Function} [props.menu]          ( {type: 'section', section} | {type: 'item', item} ) → the row's "⋯" menu
 *                                         items ({id, label, run, disabled?, children?}; owner 2026-10-20).
 * @return {Element} Outline.
 */
export function Outline( props ) {
	const {
		state,
		kinds,
		selected,
		readOnly,
		onOpen,
		onMoveItem,
		onMoveSection,
		onRenameSection,
		onRemoveSection,
		onRemoveItem,
		onFlag,
		onAvailability,
		onAdd,
		onSearch,
		availability,
		say,
		editing,
		setEditing,
		menu,
	} = props;
	const [ closed, setClosed ] = useState( {} );
	const [ opened, setOpened ] = useState( null ); // The open "⋯" menu: {key, items, position, label}.
	const [ active, setActive ] = useState( '' );
	const [ drag, setDrag ] = useState( null );
	const grid = useRef( null );
	const dragRef = useRef( null );

	const list = groups( state );
	const rows = [];
	list.forEach( ( g, gi ) => {
		const sid = g.section ? g.section.id : null;
		const key = g.section
			? 'section:' + ( g.section.id || g.section.key )
			: 'none';
		rows.push( {
			key,
			type: g.section ? 'section' : 'none',
			group: g,
			posinset: gi + 1,
		} );
		if ( ! closed[ key ] ) {
			g.items.forEach( ( item, i ) => {
				rows.push( {
					key: 'item:' + item.id,
					type: 'item',
					item,
					section: sid,
					index: i,
					setsize: g.items.length,
					posinset: i + 1,
				} );
			} );
		}
	} );
	const focusKey = rows.some( ( r ) => r.key === active )
		? active
		: ( rows[ 0 ] && rows[ 0 ].key ) || '';

	/**
	 * Opens a row's "⋯" menu under an element (its button, or the row from the keyboard).
	 *
	 * @param {Element} el    Anchor.
	 * @param {Object}  row   Row.
	 * @param {string}  label Accessible name.
	 */
	const openMenu = ( el, row, label ) => {
		if ( 'function' !== typeof menu || ! el ) {
			return;
		}
		const target =
			'item' === row.type
				? { type: 'item', item: row.item }
				: { type: 'section', section: row.group.section };
		const items = menu( target ) || [];
		if ( ! items.length ) {
			return;
		}
		const rect = el.getBoundingClientRect();
		setOpened( {
			key: row.key,
			items,
			label,
			position: { x: rect.right, y: rect.bottom, alignEnd: true },
		} );
	};
	const menuButton = ( row, name ) =>
		'function' === typeof menu ? (
			<button
				type="button"
				className="rl-cb-tree__tool rl-cb-tree__menu"
				tabIndex={ -1 }
				aria-haspopup="menu"
				aria-expanded={ !! opened && opened.key === row.key }
				aria-label={ sprintf(
					/* translators: %s: section or lesson title. */
					__( 'Actions for %s', 'rooster-lms' ),
					name
				) }
				onClick={ ( e ) =>
					openMenu(
						e.currentTarget,
						row,
						sprintf(
							/* translators: %s: section or lesson title. */
							__( 'Actions for %s', 'rooster-lms' ),
							name
						)
					)
				}
			>
				<span aria-hidden="true">⋯</span>
			</button>
		) : null;
	const menuKey = ( e, row, name ) => {
		if (
			e.target === e.currentTarget &&
			( 'ContextMenu' === e.key || ( 'F10' === e.key && e.shiftKey ) )
		) {
			e.preventDefault();
			openMenu(
				e.currentTarget,
				row,
				sprintf(
					/* translators: %s: section or lesson title. */
					__( 'Actions for %s', 'rooster-lms' ),
					name
				)
			);
			return true;
		}
		return false;
	};

	const focusRow = ( key ) => {
		setActive( key );
		window.requestAnimationFrame( () => {
			const el =
				grid.current &&
				grid.current.querySelector( '[data-row="' + key + '"]' );
			if ( el ) {
				el.focus();
			}
		} );
	};

	// A row moved by the keyboard keeps the focus.
	useEffect( () => {
		if ( active && grid.current ) {
			const el = grid.current.querySelector(
				'[data-row="' + active + '"]'
			);
			if (
				el &&
				grid.current.contains( el.ownerDocument.activeElement ) &&
				el.ownerDocument.activeElement !== el &&
				el.ownerDocument.activeElement.closest( '[data-row]' ) === null
			) {
				el.focus();
			}
		}
	} );

	const moveByKey = ( row, dir ) => {
		if ( readOnly ) {
			return;
		}
		if ( 'item' === row.type ) {
			const to = stepTarget( state, row.item.id, dir );
			if ( to ) {
				onMoveItem( row.item.id, to.section, to.index );
				say(
					sprintf(
						/* translators: 1: lesson title, 2: position, 3: section title. */
						__(
							'%1$s moved to position %2$d in %3$s.',
							'rooster-lms'
						),
						row.item.title,
						to.index + 1,
						sectionName( state, to.section )
					)
				);
			}
			return;
		}
		if ( 'section' === row.type && row.group.section.id ) {
			const at = state.sections.findIndex(
				( s ) => s.id === row.group.section.id
			);
			const to = at + dir;
			if ( to >= 0 && to < state.sections.length ) {
				onMoveSection( row.group.section.id, to );
				say(
					sprintf(
						/* translators: 1: section title, 2: position, 3: count. */
						__(
							'%1$s moved to position %2$d of %3$d.',
							'rooster-lms'
						),
						row.group.section.title,
						to + 1,
						state.sections.length
					)
				);
			}
		}
	};

	const onKeyDown = ( e, row, at ) => {
		if ( e.target !== e.currentTarget ) {
			return; // A control inside the row handles its own keys.
		}
		const key = row.key;
		if ( e.altKey && ( 'ArrowUp' === e.key || 'ArrowDown' === e.key ) ) {
			e.preventDefault();
			moveByKey( row, 'ArrowUp' === e.key ? -1 : 1 );
			setActive( key );
			return;
		}
		const go = ( i ) => {
			const r = rows[ Math.max( 0, Math.min( rows.length - 1, i ) ) ];
			if ( r ) {
				e.preventDefault();
				focusRow( r.key );
			}
		};
		switch ( e.key ) {
			case 'ArrowDown':
				return go( at + 1 );
			case 'ArrowUp':
				return go( at - 1 );
			case 'Home':
				return go( 0 );
			case 'End':
				return go( rows.length - 1 );
			case 'ArrowRight':
				if ( 'item' !== row.type ) {
					e.preventDefault();
					if ( closed[ key ] ) {
						setClosed( { ...closed, [ key ]: false } );
					} else {
						go( at + 1 );
					}
				}
				return;
			case 'ArrowLeft':
				e.preventDefault();
				if ( 'item' === row.type ) {
					const head = rows.findIndex(
						( r ) =>
							'item' !== r.type &&
							( r.group.section ? r.group.section.id : null ) ===
								row.section
					);
					go( head );
				} else {
					setClosed( { ...closed, [ key ]: true } );
				}
				return;
			case 'Enter':
				e.preventDefault();
				if ( 'item' === row.type ) {
					onOpen( row.item );
				} else if ( 'section' === row.type && ! readOnly ) {
					setEditing( { section: row.group.section } );
				}
				return;
			case 'F2':
				if ( 'section' === row.type ) {
					e.preventDefault();
					setEditing( { section: row.group.section } );
				}
				return;
			case 'Delete':
				if ( readOnly ) {
					return;
				}
				e.preventDefault();
				if ( 'item' === row.type ) {
					onRemoveItem( row.item );
					go( at - 1 );
				} else if ( 'section' === row.type ) {
					onRemoveSection( row.group.section );
					go( at - 1 );
				}
				return;
			case ' ':
				if ( 'item' === row.type && ! readOnly ) {
					e.preventDefault();
					onFlag( row.item, { preview: ! row.item.preview } );
				}
		}
	};

	// Pointer drag from a grip.
	const startDrag = ( e, row ) => {
		if ( readOnly || ( 'mouse' === e.pointerType && 0 !== e.button ) ) {
			return;
		}
		e.preventDefault();
		e.currentTarget.setPointerCapture( e.pointerId );
		const rects = Array.from(
			grid.current.querySelectorAll( '[data-row]' )
		).map( ( el ) => {
			const r = rows.find( ( x ) => x.key === el.dataset.row );
			const rect = el.getBoundingClientRect();
			return {
				top: rect.top,
				height: rect.height,
				kind: r ? r.type : 'item',
				section:
					r && 'item' === r.type
						? r.section
						: ( r && r.group.section && r.group.section.id ) ||
						  null,
				index: r && 'item' === r.type ? r.index : 0,
				closed: r ? !! closed[ r.key ] : false,
				key: r ? r.key : '',
			};
		} );
		dragRef.current = {
			row,
			rects,
			kind: 'item' === row.type ? 'item' : 'section',
			target: null,
		};
		setDrag( { key: row.key, over: '' } );
	};
	const moveDrag = ( e ) => {
		const d = dragRef.current;
		if ( ! d ) {
			return;
		}
		const target = dropTarget( e.clientY, d.rects, d.kind, state );
		d.target = target;
		let over = '';
		if ( target ) {
			over =
				'item' === d.kind
					? 's' + target.section + ':' + target.index
					: 'x:' + target.index;
		}
		setDrag( ( x ) => ( x ? { ...x, over } : x ) );
	};
	const endDrag = ( commit ) => {
		const d = dragRef.current;
		dragRef.current = null;
		setDrag( null );
		if ( ! d || ! commit || ! d.target ) {
			return;
		}
		if ( 'item' === d.kind ) {
			const item = d.row.item;
			let index = d.target.index;
			if (
				( item.section_id || null ) === d.target.section &&
				index > d.row.index
			) {
				index -= 1; // The list without the dragged row.
			}
			onMoveItem( item.id, d.target.section, index );
		} else if ( d.row.group.section.id ) {
			const from = state.sections.findIndex(
				( s ) => s.id === d.row.group.section.id
			);
			let index = d.target.index;
			if ( index > from ) {
				index -= 1;
			}
			onMoveSection( d.row.group.section.id, index );
		}
	};
	const grip = ( row, name ) =>
		readOnly ? null : (
			<button
				type="button"
				className="rl-cb-tree__grip"
				tabIndex={ -1 }
				aria-label={ sprintf(
					/* translators: %s: name. */
					__( 'Move %s (Alt+↑ / Alt+↓)', 'rooster-lms' ),
					name
				) }
				onPointerDown={ ( e ) => startDrag( e, row ) }
				onPointerMove={ moveDrag }
				onPointerUp={ () => endDrag( true ) }
				onPointerCancel={ () => endDrag( false ) }
			>
				<svg viewBox="0 0 20 20" aria-hidden="true" focusable="false">
					<path d="M7 4.5a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5Zm6 0a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5ZM7 8.75a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5Zm6 0a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5ZM7 13a1.25 1.25 0 1 1 0 2.5A1.25 1.25 0 0 1 7 13Zm6 0a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5Z" />
				</svg>
			</button>
		);

	return (
		<div
			className={ cx( 'rl-cb-tree', drag && 'is-dragging' ) }
			role="treegrid"
			aria-label={ __( 'Curriculum', 'rooster-lms' ) }
			aria-readonly={ readOnly || undefined }
			ref={ grid }
		>
			{ rows.map( ( row, at ) => {
				const tab = row.key === focusKey ? 0 : -1;
				const dropHere =
					drag &&
					drag.over &&
					( 'item' === row.type
						? drag.over === 's' + row.section + ':' + row.index
						: drag.over ===
						  'x:' +
								state.sections.findIndex(
									( s ) =>
										row.group.section &&
										s.id === row.group.section.id
								) );
				if ( 'item' !== row.type ) {
					const g = row.group;
					const s = g.section;
					const name = s
						? s.title
						: __( 'Without a section', 'rooster-lms' );
					const open = ! closed[ row.key ];
					const renaming = editing && s && editing.section === s;
					return (
						<div
							key={ row.key }
							data-row={ row.key }
							role="row"
							aria-level={ 1 }
							aria-setsize={ list.length }
							aria-posinset={ row.posinset }
							aria-expanded={ open }
							tabIndex={ tab }
							className={ cx(
								'rl-cb-tree__row',
								'rl-cb-tree__row--section',
								drag && drag.key === row.key && 'is-dragged',
								dropHere && 'is-drop'
							) }
							onFocus={ ( e ) =>
								e.target === e.currentTarget &&
								setActive( row.key )
							}
							onKeyDown={ ( e ) =>
								menuKey( e, row, name ) ||
								onKeyDown( e, row, at )
							}
						>
							<div role="gridcell" className="rl-cb-tree__cell">
								{ s && grip( row, name ) }
								<button
									type="button"
									className="rl-cb-tree__toggle"
									tabIndex={ -1 }
									aria-label={
										open
											? __( 'Close', 'rooster-lms' )
											: _x(
													'Open',
													'action',
													'rooster-lms'
											  )
									}
									onClick={ () =>
										setClosed( {
											...closed,
											[ row.key ]: open,
										} )
									}
								>
									<span aria-hidden="true">
										{ open ? '▾' : '▸' }
									</span>
								</button>
								{ renaming ? (
									<InlineEditor
										value={ s.title }
										label={ __(
											'Section title',
											'rooster-lms'
										) }
										onCommit={ ( title ) => {
											setEditing( null );
											if ( title !== s.title ) {
												onRenameSection( s, title );
											}
											focusRow( row.key );
										} }
										onCancel={ () => {
											setEditing( null );
											focusRow( row.key );
										} }
									/>
								) : (
									<span
										className="rl-cb-tree__title"
										onDoubleClick={ () =>
											s && setEditing( { section: s } )
										}
									>
										{ name }
									</span>
								) }
								<span className="rl-cb-tree__count">
									{ sprintf(
										/* translators: %d: lessons in the section. */
										_n(
											'%d lesson',
											'%d lessons',
											g.items.length,
											'rooster-lms'
										),
										g.items.length
									) }
								</span>
								<span className="rl-cb-tree__tools">
									{ ! readOnly && (
										<>
											<button
												type="button"
												className="rl-cb-tree__tool"
												tabIndex={ -1 }
												onClick={ () => onAdd( s ) }
											>
												{ __(
													'+ Lesson',
													'rooster-lms'
												) }
											</button>
											<button
												type="button"
												className="rl-cb-tree__tool"
												tabIndex={ -1 }
												onClick={ () => onSearch( s ) }
											>
												{ __(
													'Search materials',
													'rooster-lms'
												) }
											</button>
										</>
									) }
									{ s && (
										<button
											type="button"
											className="rl-cb-tree__tool"
											tabIndex={ -1 }
											onClick={ () =>
												setEditing( { section: s } )
											}
										>
											{ __( 'Rename', 'rooster-lms' ) }
										</button>
									) }
									{ s && ! readOnly && (
										<button
											type="button"
											className="rl-cb-tree__tool rl-cb-tree__tool--danger"
											tabIndex={ -1 }
											aria-label={ sprintf(
												/* translators: %s: section title. */
												__(
													'Delete the section %s (its lessons stay)',
													'rooster-lms'
												),
												name
											) }
											onClick={ () =>
												onRemoveSection( s )
											}
										>
											{ __( 'Delete', 'rooster-lms' ) }
										</button>
									) }
									{ menuButton( row, name ) }
								</span>
							</div>
						</div>
					);
				}
				const item = row.item;
				const when = availability( item );
				return (
					<div
						key={ row.key }
						data-row={ row.key }
						role="row"
						aria-level={ 2 }
						aria-setsize={ row.setsize }
						aria-posinset={ row.posinset }
						aria-selected={ item.unit_id === selected }
						tabIndex={ tab }
						className={ cx(
							'rl-cb-tree__row',
							'rl-cb-tree__row--item',
							item.unit_id === selected && 'is-selected',
							drag && drag.key === row.key && 'is-dragged',
							dropHere && 'is-drop'
						) }
						onFocus={ ( e ) =>
							e.target === e.currentTarget && setActive( row.key )
						}
						onKeyDown={ ( e ) =>
							menuKey( e, row, item.title ) ||
							onKeyDown( e, row, at )
						}
					>
						<div role="gridcell" className="rl-cb-tree__cell">
							{ grip( row, item.title ) }
							<span
								className={
									'rl-cb-kind rl-cb-kind--' + item.kind
								}
							>
								<KindIcon kind={ item.kind } />
								<span className="screen-reader-text">
									{ kinds[ item.kind ] || item.kind }
								</span>
							</span>
							<button
								type="button"
								className="rl-cb-tree__open"
								tabIndex={ -1 }
								onClick={ () => onOpen( item ) }
							>
								{ item.title }
							</button>
							{ item.duration_sec ? (
								<span className="rl-cb-tree__meta">
									{ formatDuration( item.duration_sec ) }
								</span>
							) : null }
							{ ! item.published && (
								<span
									className={ kitClass(
										'rooster-lms-badge rooster-lms-badge--warning rooster-lms-badge--sm'
									) }
								>
									{ __( 'Draft', 'rooster-lms' ) }
								</span>
							) }
							<span className="rl-cb-tree__flags">
								<button
									type="button"
									className={ cx(
										'rl-cb-flag',
										item.preview && 'is-on'
									) }
									tabIndex={ -1 }
									aria-pressed={ !! item.preview }
									disabled={ readOnly }
									title={ __(
										'Visitors may open it as a free preview (Space)',
										'rooster-lms'
									) }
									onClick={ () =>
										onFlag( item, {
											preview: ! item.preview,
										} )
									}
								>
									{ __( 'Preview', 'rooster-lms' ) }
								</button>
								<button
									type="button"
									className={ cx(
										'rl-cb-flag',
										! item.required && 'is-on'
									) }
									tabIndex={ -1 }
									aria-pressed={ ! item.required }
									disabled={ readOnly }
									title={ __(
										'Optional lessons do not count for completing the course',
										'rooster-lms'
									) }
									onClick={ () =>
										onFlag( item, {
											required: ! item.required,
										} )
									}
								>
									{ __( 'Optional', 'rooster-lms' ) }
								</button>
								<button
									type="button"
									className={ cx(
										'rl-cb-flag',
										when && 'is-on'
									) }
									tabIndex={ -1 }
									disabled={ readOnly }
									aria-label={
										when
											? sprintf(
													/* translators: %s: when it opens ("Day 3"). */
													__(
														'Opens: %s. Change',
														'rooster-lms'
													),
													when
											  )
											: __(
													'Set when it opens',
													'rooster-lms'
											  )
									}
									onClick={ () => onAvailability( item ) }
								>
									{ when ||
										__( 'Always open', 'rooster-lms' ) }
								</button>
								{ ! readOnly && (
									<button
										type="button"
										className="rl-cb-tree__tool rl-cb-tree__tool--danger"
										tabIndex={ -1 }
										aria-label={ sprintf(
											/* translators: %s: lesson title. */
											__(
												'Remove %s from the course',
												'rooster-lms'
											),
											item.title
										) }
										onClick={ () => onRemoveItem( item ) }
									>
										<span aria-hidden="true">×</span>
									</button>
								) }
								{ menuButton( row, item.title ) }
							</span>
						</div>
					</div>
				);
			} ) }
			{ opened && (
				<Menu
					items={ opened.items }
					position={ opened.position }
					label={ opened.label }
					onClose={ ( reason ) => {
						const key = opened.key;
						setOpened( null );
						if ( 'outside' !== reason ) {
							focusRow( key );
						}
					} }
				/>
			) }
		</div>
	);
}

/**
 * A section's name for announcements.
 *
 * @param {Object}      state   State.
 * @param {number|null} section Section.
 * @return {string} Name.
 */
function sectionName( state, section ) {
	const s = state.sections.find( ( x ) => x.id === section );
	return s ? s.title : __( 'Without a section', 'rooster-lms' );
}
