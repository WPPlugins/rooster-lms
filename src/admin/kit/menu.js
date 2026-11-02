/**
 * Kit (W2 cb0): the menu component, moved from src/admin/org-builder/menu.js (behaviour unchanged): ARIA menu pattern
 * (role menu / menuitem / menuitemcheckbox), submenus, roving focus, type-ahead, Escape gives the focus back, items
 * that may not run shown disabled with the reason, shortcut hints; a bottom sheet below 600 px. Items are
 * {id, label, run?( node, api ), children?, can?, shortcut?, checked?, section?} (org-builder contract.js MenuItem);
 * {loading: true} draws a spinner beside the label, {skeleton: '70%'} a placeholder row of that width (a menu that is
 * still fetching its items, owner 2026-10-22).
 */
import {
	createPortal,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { findByPrefix, typeAhead } from './keyboard';

/* -------------------------------------------------------------------------------------------------------------
 * The menu component.
 * ----------------------------------------------------------------------------------------------------------- */

/**
 * SB-FIX BR-5: where a menu list goes in the viewport — 8 px from every edge (its height includes its padding and
 * border: .rl-ob-menu is border-box), above the point when it does not fit below, and below 600 px of width a bottom
 * sheet (the top menu; full width, scrolling inside). With flipY (the opener's top edge; owner 2026-10-22) a menu
 * that does not fit below opens above its opener when it fits there, so it covers neither the opener nor what is
 * under it; else it takes the side with more room, as high as that side allows (it scrolls inside).
 *
 * @param {Object} position {x, y, alignEnd?, flipX?, flipY?} asked.
 * @param {Object} rect     The list's measured {width, height}.
 * @param {number} vw       Viewport width.
 * @param {number} vh       Viewport height.
 * @param {number} [level]  0 = the top menu.
 * @return {{x: number, y: number, sheet: boolean}} Place.
 */
export function placeMenu( position, rect, vw, vh, level = 0 ) {
	if ( ! level && vw < 600 ) {
		return { x: 0, y: 0, sheet: true };
	}
	const width = Math.min( rect.width, vw - 16 );
	const height = Math.min( rect.height, vh - 16 );
	let x = position.alignEnd ? position.x - width : position.x;
	let y = position.y;
	if ( x + width > vw - 8 ) {
		x =
			undefined !== position.flipX
				? position.flipX - width
				: vw - width - 8;
	}
	x = Math.max( 8, Math.min( x, vw - width - 8 ) );
	let maxHeight;
	if ( y + height > vh - 8 ) {
		if ( undefined !== position.flipY ) {
			const below = vh - 8 - position.y;
			const above = position.flipY - 8;
			if ( height <= above || above > below ) {
				maxHeight = Math.min( height, above );
				y = position.flipY - maxHeight;
			} else {
				maxHeight = below;
			}
		} else {
			y = vh - height - 8;
		}
	}
	y = Math.max( 8, y );
	return undefined === maxHeight
		? { x, y, sheet: false }
		: { x, y, sheet: false, maxHeight };
}

/**
 * One menu list (the top menu or a submenu).
 *
 * @param {Object}   props          Props.
 * @param {Array}    props.items    Cleaned items (contract menuItems()).
 * @param {Object}   props.position {x, y} in the viewport.
 * @param {string}   props.label    Accessible name.
 * @param {Function} props.onRun    ( item ) an enabled item without children.
 * @param {Function} props.onClose  ( all: boolean ) Escape / ← in a submenu (all=false), Tab / outside (all=true).
 * @param {boolean}  props.rtl      Right to left.
 * @param {number}   [props.level]  0 = top.
 * @param {string}   props.idPrefix ID prefix.
 * @return {Element} List.
 */
function MenuList( {
	items,
	position,
	label,
	onRun,
	onClose,
	rtl,
	level = 0,
	idPrefix,
} ) {
	const ref = useRef( null );
	const [ active, setActive ] = useState( 0 );
	const [ open, setOpen ] = useState( -1 );
	const [ place, setPlace ] = useState( position );
	const buffer = useRef( null );

	useLayoutEffect( () => {
		const el = ref.current;
		if ( ! el || 'function' !== typeof el.getBoundingClientRect ) {
			return;
		}
		// The natural height (owner 2026-10-22: the menu scrolled with room to spare): the content's full height and
		// the border, not the box as a height set earlier or a first layout left it.
		const rect = el.getBoundingClientRect();
		const natural = el.scrollHeight
			? el.scrollHeight + ( el.offsetHeight - el.clientHeight )
			: rect.height;
		const next = placeMenu(
			position,
			{ width: rect.width, height: Math.max( rect.height, natural ) },
			window.innerWidth || 1024,
			window.innerHeight || 768,
			level
		);
		if (
			next.x !== place.x ||
			next.y !== place.y ||
			next.sheet !== place.sheet ||
			next.maxHeight !== place.maxHeight
		) {
			setPlace( next );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- measured per position and per item count.
	}, [ position.x, position.y, items.length ] );

	useEffect( () => {
		const el = document.getElementById( idPrefix + '-' + active );
		if ( el && -1 === open ) {
			el.focus();
		}
	}, [ active, open, idPrefix ] );

	const openSub = ( index ) => {
		if (
			items[ index ] &&
			items[ index ].children &&
			! items[ index ].disabled
		) {
			setOpen( index );
		}
	};
	const activate = ( index ) => {
		const item = items[ index ];
		if ( ! item || item.disabled ) {
			return;
		}
		if ( item.children ) {
			openSub( index );
			return;
		}
		onRun( item );
	};
	const forward = rtl ? 'ArrowLeft' : 'ArrowRight';
	const backward = rtl ? 'ArrowRight' : 'ArrowLeft';

	const onKeyDown = ( event ) => {
		if ( event.target.closest( '[role="menu"]' ) !== ref.current ) {
			return; // A submenu's key.
		}
		const count = items.length;
		let handled = true;
		switch ( event.key ) {
			case 'ArrowDown':
				setActive( ( active + 1 ) % count );
				break;
			case 'ArrowUp':
				setActive( ( active + count - 1 ) % count );
				break;
			case 'Home':
				setActive( 0 );
				break;
			case 'End':
				setActive( count - 1 );
				break;
			case 'Enter':
			case ' ':
				activate( active );
				break;
			case 'Escape':
				onClose( false );
				break;
			case 'Tab':
				onClose( true );
				break;
			default:
				if ( event.key === forward ) {
					openSub( active );
				} else if ( event.key === backward && level > 0 ) {
					onClose( false );
				} else if (
					1 === event.key.length &&
					/\S/.test( event.key ) &&
					! event.ctrlKey &&
					! event.metaKey &&
					! event.altKey
				) {
					buffer.current = typeAhead(
						buffer.current,
						event.key,
						Date.now()
					);
					const found = findByPrefix(
						items.map( ( i ) => i.label ),
						active,
						buffer.current.text
					);
					if ( found >= 0 ) {
						setActive( found );
					}
				} else {
					handled = false;
				}
		}
		if ( handled ) {
			event.preventDefault();
			event.stopPropagation();
		}
	};

	let lastSection = null;
	return (
		<div
			ref={ ref }
			role="menu"
			aria-label={ label }
			className={
				'rl-ob-menu' +
				( level ? ' is-sub' : '' ) +
				( place.sheet ? ' is-sheet' : '' )
			}
			style={
				place.sheet
					? undefined
					: {
							left: place.x + 'px',
							top: place.y + 'px',
							maxHeight: place.maxHeight
								? place.maxHeight + 'px'
								: undefined,
					  }
			}
			onKeyDown={ onKeyDown }
			tabIndex={ -1 }
		>
			{ items.map( ( item, index ) => {
				const sep =
					null !== lastSection && item.section !== lastSection;
				lastSection = item.section;
				const id = idPrefix + '-' + index;
				const isCheck = undefined !== item.checked;
				const role = isCheck ? 'menuitemcheckbox' : 'menuitem';
				let checkedAttr;
				if ( isCheck ) {
					checkedAttr = item.checked ? 'true' : 'false';
				}
				let expandedAttr;
				if ( item.children ) {
					expandedAttr = open === index ? 'true' : 'false';
				}
				const describedBy =
					item.description && item.disabled ? id + '-why' : undefined;
				return [
					sep ? (
						<div
							key={ id + '-sep' }
							role="separator"
							className="rl-ob-menu__sep"
						/>
					) : null,
					<div key={ id } role="none" className="rl-ob-menu__slot">
						{ /* eslint-disable-next-line jsx-a11y/click-events-have-key-events -- keys: the menu's roving focus (onKeyDown on role=menu). */ }
						<div
							id={ id }
							role={ role }
							tabIndex={ index === active ? 0 : -1 }
							aria-disabled={ item.disabled ? 'true' : undefined }
							aria-checked={ checkedAttr }
							aria-haspopup={
								item.children || item.more ? 'menu' : undefined
							}
							aria-expanded={ expandedAttr }
							aria-describedby={ describedBy }
							aria-keyshortcuts={
								item.shortcut
									? item.shortcut
											.replace( /↑/, 'ArrowUp' )
											.replace( /↓/, 'ArrowDown' )
											.replace( /→/, 'ArrowRight' )
											.replace( /←/, 'ArrowLeft' )
									: undefined
							}
							className={
								'rl-ob-menu__item' +
								( item.disabled ? ' is-disabled' : '' ) +
								( item.loading ? ' is-loading' : '' ) +
								( item.skeleton ? ' is-skeleton' : '' ) +
								( item.section === 'danger'
									? ' is-danger'
									: '' ) +
								( item.more ? ' is-more' : '' ) +
								( index === active ? ' is-active' : '' )
							}
							onMouseEnter={ () => {
								setActive( index );
								if ( item.children ) {
									openSub( index );
								} else if ( open >= 0 ) {
									setOpen( -1 );
								}
							} }
							onClick={ ( e ) => {
								e.preventDefault();
								setActive( index );
								activate( index );
							} }
						>
							<span
								className="rl-ob-menu__check"
								aria-hidden="true"
							>
								{ isCheck && item.checked ? '✓' : '' }
								{ item.loading && (
									<span className="rl-ob-menu__spinner" />
								) }
							</span>
							<span className="rl-ob-menu__label">
								{ item.skeleton ? (
									<span
										className="rl-kit-skeleton__line"
										style={ { width: item.skeleton } }
									/>
								) : (
									item.label
								) }
								{ describedBy && (
									<span
										id={ describedBy }
										className="rl-ob-menu__why"
									>
										{ item.description }
									</span>
								) }
								{ item.note && (
									<span className="rl-ob-menu__why">
										{ item.note }
									</span>
								) }
							</span>
							{ item.shortcut && (
								<span
									className="rl-ob-menu__key"
									aria-hidden="true"
								>
									{ item.shortcut }
								</span>
							) }
							{ ( item.children || item.more ) && (
								<span
									className="rl-ob-menu__more"
									aria-hidden="true"
								>
									{ rtl ? '‹' : '›' }
								</span>
							) }
						</div>
						{ item.children && open === index && (
							<SubMenu
								parent={ id }
								item={ item }
								rtl={ rtl }
								level={ level + 1 }
								onRun={ onRun }
								onClose={ ( all ) => {
									setOpen( -1 );
									if ( all ) {
										onClose( true );
									} else {
										const el =
											document.getElementById( id );
										if ( el ) {
											el.focus();
										}
									}
								} }
							/>
						) }
					</div>,
				];
			} ) }
		</div>
	);
}

/**
 * A submenu, placed beside its item.
 *
 * @param {Object}   props         Props.
 * @param {string}   props.parent  The parent item's element ID.
 * @param {Object}   props.item    The parent item.
 * @param {boolean}  props.rtl     Right to left.
 * @param {number}   props.level   Depth.
 * @param {Function} props.onRun   ( item ).
 * @param {Function} props.onClose ( all ).
 * @return {Element} Submenu.
 */
function SubMenu( { parent, item, rtl, level, onRun, onClose } ) {
	const el = document.getElementById( parent );
	const rect =
		el && el.getBoundingClientRect
			? el.getBoundingClientRect()
			: { left: 0, right: 0, top: 0 };
	const position = rtl
		? { x: rect.left, y: rect.top - 4, alignEnd: true }
		: { x: rect.right, y: rect.top - 4, flipX: rect.left };
	return (
		<MenuList
			items={ item.children }
			position={ position }
			label={ item.label }
			onRun={ onRun }
			onClose={ onClose }
			rtl={ rtl }
			level={ level }
			idPrefix={ parent + '-sub' }
		/>
	);
}

/**
 * The menu (in a portal on the body, so wp-admin and theme stacking never clips it). Closes on Escape (focus back to
 * the opener), Tab, a click outside, a scroll of the page, or after an item ran.
 *
 * @param {Object}   props          Props.
 * @param {Array}    props.items    Cleaned items.
 * @param {Object}   props.position {x, y}.
 * @param {string}   props.label    Accessible name ("Actions for Kitchen").
 * @param {Function} props.onClose  ( reason: 'escape'|'tab'|'outside'|'run' ).
 * @param {boolean}  [props.rtl]    Right to left.
 * @param {Object}   [props.node]   The node (passed to each item's run( node, api )).
 * @param {Object}   [props.api]    The BuilderApi (idem).
 * @return {Element|null} Menu.
 */
export function Menu( {
	items,
	position,
	label,
	onClose,
	rtl = false,
	node = null,
	api = null,
} ) {
	const box = useRef( null );
	const closer = useRef( onClose );
	closer.current = onClose;
	useEffect( () => {
		const outside = ( event ) => {
			if ( box.current && ! box.current.contains( event.target ) ) {
				closer.current( 'outside' );
			}
		};
		const resize = () => closer.current( 'outside' );
		document.addEventListener( 'pointerdown', outside, true );
		window.addEventListener( 'resize', resize );
		return () => {
			document.removeEventListener( 'pointerdown', outside, true );
			window.removeEventListener( 'resize', resize );
		};
	}, [] );
	if ( ! items.length ) {
		return null;
	}
	const content = (
		<div
			ref={ box }
			className="rl-ob-menu-layer"
			dir={ rtl ? 'rtl' : undefined }
		>
			<MenuList
				items={ items }
				position={ position }
				label={ label }
				rtl={ rtl }
				idPrefix={
					'rl-ob-menu-' +
					Math.round( position.x ) +
					'-' +
					Math.round( position.y )
				}
				onRun={ ( item ) => {
					closer.current( 'run' );
					item.run( node, api );
				} }
				onClose={ ( all ) => closer.current( all ? 'tab' : 'escape' ) }
			/>
		</div>
	);
	return document.body ? createPortal( content, document.body ) : content;
}
