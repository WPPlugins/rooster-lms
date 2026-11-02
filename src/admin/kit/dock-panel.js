/**
 * Kit (owner 2026-10-23: "follow our usual sidepanel pattern so that it can be left/right and undocked"): a panel of
 * an admin app that the user docks on the left or the right of the screen, or floats over the page (dragged by its
 * head or with the grip's arrow keys, resized from its corner, folded to its head). The choice, a floating panel's
 * place and size and its fold are the user's (a ui_prefs key, saved half a second after the last change). The head
 * reuses the site's dock look (assets/ui/dock.css: .rooster-lms-dock__head and its buttons). Used by the Designer's
 * outline (course-builder/outline-dock.js) and the Structure Builder's details pane.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { cx } from './ui';

/** A floating panel's default size and the margin it keeps from the window's edges. */
export const DEFAULT_SIZE = { w: 360, h: 560 };
const MARGIN = 8;
const STEP = 16;

/**
 * The highest a floating panel's head may go: under WordPress's admin bar (fixed over everything), with a margin.
 *
 * @param {Document} doc Document.
 * @return {number} Pixels from the window's top.
 */
export function topFloor(
	doc = 'undefined' !== typeof document ? document : null
) {
	const bar = doc && doc.getElementById( 'wpadminbar' );
	return (
		MARGIN + ( bar ? Math.max( 0, bar.getBoundingClientRect().bottom ) : 0 )
	);
}

/**
 * Where a new floating panel opens: under the admin chrome's sticky bars as they stand (the menu bar), so it covers
 * none of their tools; 120px down where there are none.
 *
 * @param {Document} doc Document.
 * @return {number} Pixels from the window's top.
 */
export function openingTop(
	doc = 'undefined' !== typeof document ? document : null
) {
	const sticky = doc && doc.querySelector( '.rooster-admin-stickytop' );
	return Math.max(
		120,
		sticky
			? Math.round( sticky.getBoundingClientRect().bottom ) + MARGIN
			: 0
	);
}

/**
 * A floating panel's place kept inside the window (its head always reachable).
 *
 * @param {Object} at  {x, y, w, h}.
 * @param {number} vw  Window width.
 * @param {number} vh  Window height.
 * @param {number} top The highest its head may go (topFloor(): under the admin bar).
 * @return {Object} {x, y, w, h}.
 */
export function clampPlace( at, vw, vh, top = MARGIN ) {
	const w = Math.max(
		240,
		Math.min( Number( at.w ) || DEFAULT_SIZE.w, vw - 2 * MARGIN )
	);
	const h = Math.max(
		120,
		Math.min( Number( at.h ) || DEFAULT_SIZE.h, vh - 2 * MARGIN )
	);
	const x = Math.max(
		MARGIN,
		Math.min( Number( at.x ) || 0, vw - w - MARGIN )
	);
	const y = Math.max(
		top,
		Math.min( Number( at.y ) || 0, vh - 40 - MARGIN )
	);
	return {
		x: Math.round( x ),
		y: Math.round( y ),
		w: Math.round( w ),
		h: Math.round( h ),
	};
}

/**
 * The stored form of the state (the server's clean_dock() keys).
 *
 * @param {Object}   s        {mode, x, y, w, h, folded}.
 * @param {string[]} modes    The panel's modes.
 * @param {string}   fallback The mode stored when s.mode is not one of them.
 * @return {Object} Value.
 */
export function prefValue( s, modes, fallback ) {
	const out = { mode: modes.includes( s.mode ) ? s.mode : fallback };
	[ 'x', 'y', 'w', 'h' ].forEach( ( k ) => {
		if ( Number.isFinite( s[ k ] ) ) {
			out[ k ] = Math.round( s[ k ] );
		}
	} );
	if ( 'boolean' === typeof s.folded ) {
		out.folded = s.folded;
	}
	return out;
}

/**
 * A panel's place for this user, saved as it changes.
 *
 * @param {Object}   options          Options.
 * @param {Object}   options.saved    The saved preference, or null.
 * @param {string}   options.prefKey  The ui_prefs key.
 * @param {string[]} options.modes    The modes, the first the fallback.
 * @param {Function} options.start    ( saved, windowWidth ) => the mode to start with.
 * @param {Function} options.fetch    apiFetch.
 * @param {boolean}  options.disabled Nothing saved (and the start mode kept).
 * @return {Object} {mode, place: {x, y, w, h}, folded, modes, setMode, setPlace, setFolded}.
 */
export function useDockPanel( {
	saved = null,
	prefKey,
	modes,
	start,
	fetch,
	disabled = false,
} ) {
	const width = 'undefined' !== typeof window ? window.innerWidth : 1280;
	const height = 'undefined' !== typeof window ? window.innerHeight : 800;
	const [ state, setState ] = useState( () => ( {
		mode: start( saved, width ),
		...clampPlace(
			{
				x:
					saved && Number.isFinite( saved.x )
						? saved.x
						: width - DEFAULT_SIZE.w - 24,
				y: saved && Number.isFinite( saved.y ) ? saved.y : openingTop(),
				w: saved && saved.w,
				h: saved && saved.h,
			},
			width,
			height,
			topFloor()
		),
		folded: !! ( saved && saved.folded ),
	} ) );
	const timer = useRef( null );
	const save = useCallback(
		( next ) => {
			if ( disabled ) {
				return;
			}
			clearTimeout( timer.current );
			timer.current = setTimeout( () => {
				Promise.resolve(
					fetch( {
						path: '/rooster-lms/v1/admin/ui-prefs',
						method: 'POST',
						data: {
							key: prefKey,
							value: prefValue( next, modes, modes[ 0 ] ),
						},
					} )
				).catch( () => {} );
			}, 500 );
		},
		[ disabled, fetch, prefKey, modes ]
	);
	useEffect( () => () => clearTimeout( timer.current ), [] );
	const update = useCallback(
		( patch ) =>
			setState( ( prev ) => {
				const next = { ...prev, ...patch };
				save( next );
				return next;
			} ),
		[ save ]
	);
	// Stable setters (an app's api memo may depend on setMode).
	const setMode = useCallback(
		( mode ) => {
			if ( modes.includes( mode ) ) {
				update( { mode } );
			}
		},
		[ update, modes ]
	);
	const setPlace = useCallback(
		( at ) =>
			setState( ( prev ) => {
				const next = {
					...prev,
					...clampPlace(
						{ x: prev.x, y: prev.y, w: prev.w, h: prev.h, ...at },
						window.innerWidth,
						window.innerHeight,
						topFloor()
					),
				};
				save( next );
				return next;
			} ),
		[ save ]
	);
	const setFolded = useCallback(
		( folded ) => update( { folded: !! folded } ),
		[ update ]
	);
	return {
		mode: state.mode,
		place: { x: state.x, y: state.y, w: state.w, h: state.h },
		folded: state.folded,
		modes,
		setMode,
		setPlace,
		setFolded,
	};
}

/**
 * A small line icon.
 *
 * @param {Object} props      Props.
 * @param {string} props.path SVG path.
 * @return {Element} Icon.
 */
function Icon( { path } ) {
	return (
		<svg
			viewBox="0 0 24 24"
			width="16"
			height="16"
			aria-hidden="true"
			focusable="false"
		>
			<path
				d={ path }
				fill="none"
				stroke="currentColor"
				strokeWidth="2"
				strokeLinecap="round"
				strokeLinejoin="round"
			/>
		</svg>
	);
}

/** The mode buttons: label and icon (the dock's icons; an app adds its own modes through `labels`). */
const BUTTONS = {
	left: [
		() => __( 'Dock on the left', 'rooster-lms' ),
		'M3 4h18v16H3zM9 4v16',
	],
	right: [
		() => __( 'Dock on the right', 'rooster-lms' ),
		'M3 4h18v16H3zM15 4v16',
	],
	floating: [
		() => __( 'Float over the page', 'rooster-lms' ),
		'M3 4h18v16H3zM13 7h5v6h-5',
	],
};

/**
 * The mode buttons.
 *
 * @param {Object}   props           Props.
 * @param {string}   props.mode      Current mode.
 * @param {Function} props.setMode   ( mode ).
 * @param {string[]} props.modes     The modes shown.
 * @param {string}   props.label     The group's name.
 * @param {Object}   props.labels    Extra modes: mode => [ () => label, icon path ].
 * @param {string}   props.className The group's own class.
 * @return {Element} Group.
 */
export function DockModes( {
	mode,
	setMode,
	modes,
	label,
	labels = {},
	className,
} ) {
	const buttons = { ...BUTTONS, ...labels };
	return (
		<span
			className={ cx( 'rooster-lms-dock__layouts', className ) }
			role="group"
			aria-label={ label }
		>
			{ modes.map( ( m ) => (
				<button
					key={ m }
					type="button"
					className="rooster-lms-dock__btn"
					aria-pressed={ m === mode }
					title={ buttons[ m ][ 0 ]() }
					aria-label={ buttons[ m ][ 0 ]() }
					onClick={ () => setMode( m ) }
				>
					<Icon path={ buttons[ m ][ 1 ] } />
				</button>
			) ) }
		</span>
	);
}

/**
 * The panel: docked (a column) or floating (fixed over the page, dragged by its head, resized from its corner,
 * folded to its head).
 *
 * @param {Object} props            Props.
 * @param {Object} props.dock       useDockPanel().
 * @param {string} props.prefix     The app's class prefix: <prefix>-dock, -dock__panel, -dock__head, -dock__body.
 * @param {string} props.title      The head's title.
 * @param {string} props.label      The panel's name.
 * @param {string} props.foldLabel  The fold button's name.
 * @param {string} props.moveLabel  The grip's screen-reader text.
 * @param {string} props.modesLabel The mode buttons' group name.
 * @param {Object} props.labels     Extra modes for DockModes.
 * @param {*}      props.children   The panel's content.
 * @return {Element} Panel.
 */
export function DockPanel( {
	dock,
	prefix,
	title,
	label,
	foldLabel,
	moveLabel,
	modesLabel,
	labels,
	children,
} ) {
	const panel = useRef( null );
	const drag = useRef( null );
	const floating = 'floating' === dock.mode;
	const folded = floating && dock.folded;

	// The size the user drags the corner to (floating only), saved once the drag ends.
	useEffect( () => {
		const el = panel.current;
		if (
			! floating ||
			! el ||
			'undefined' === typeof window.ResizeObserver
		) {
			return undefined;
		}
		let last = null;
		const watch = new window.ResizeObserver( () => {
			last = { w: el.offsetWidth, h: el.offsetHeight };
		} );
		watch.observe( el );
		const done = () => {
			if (
				last &&
				! folded &&
				( Math.abs( last.w - dock.place.w ) > 4 ||
					Math.abs( last.h - dock.place.h ) > 4 )
			) {
				dock.setPlace( last );
			}
		};
		el.addEventListener( 'pointerup', done );
		return () => {
			watch.disconnect();
			el.removeEventListener( 'pointerup', done );
		};
	} );

	const onPointerDown = ( e ) => {
		if (
			! floating ||
			( 'mouse' === e.pointerType && 0 !== e.button ) ||
			e.target.closest( 'button:not(.rooster-lms-dock__grip)' )
		) {
			return;
		}
		e.preventDefault();
		drag.current = {
			dx: e.clientX - dock.place.x,
			dy: e.clientY - dock.place.y,
		};
		e.currentTarget.setPointerCapture( e.pointerId );
	};
	const onPointerMove = ( e ) => {
		if ( drag.current && panel.current ) {
			panel.current.style.left =
				Math.round( e.clientX - drag.current.dx ) + 'px';
			panel.current.style.top =
				Math.round( e.clientY - drag.current.dy ) + 'px';
		}
	};
	const onPointerUp = ( e ) => {
		if ( drag.current ) {
			const at = {
				x: e.clientX - drag.current.dx,
				y: e.clientY - drag.current.dy,
			};
			drag.current = null;
			dock.setPlace( at );
		}
	};
	const onGripKey = ( e ) => {
		const moves = {
			ArrowLeft: [ -1, 0 ],
			ArrowRight: [ 1, 0 ],
			ArrowUp: [ 0, -1 ],
			ArrowDown: [ 0, 1 ],
		};
		if ( floating && moves[ e.key ] ) {
			e.preventDefault();
			dock.setPlace( {
				x: dock.place.x + moves[ e.key ][ 0 ] * STEP,
				y: dock.place.y + moves[ e.key ][ 1 ] * STEP,
			} );
		}
	};
	const style = floating
		? {
				left: dock.place.x + 'px',
				top: dock.place.y + 'px',
				width: dock.place.w + 'px',
				height: folded ? 'auto' : dock.place.h + 'px',
		  }
		: undefined;
	return (
		<aside
			className={ cx(
				'rooster-lms-dock',
				prefix + '-dock',
				'is-' + dock.mode
			) }
			aria-label={ label }
		>
			<div
				ref={ panel }
				className={ cx(
					'rooster-lms-dock__panel',
					prefix + '-dock__panel',
					folded && 'is-folded'
				) }
				style={ style }
			>
				{ /* eslint-disable-next-line jsx-a11y/no-static-element-interactions -- the head drags the panel; the grip is the keyboard path. */ }
				<div
					className={ cx(
						'rooster-lms-dock__head',
						prefix + '-dock__head'
					) }
					onPointerDown={ onPointerDown }
					onPointerMove={ onPointerMove }
					onPointerUp={ onPointerUp }
				>
					{ floating && (
						<button
							type="button"
							className="rooster-lms-dock__grip"
							title={ __(
								'Drag to move, or use the arrow keys',
								'rooster-lms'
							) }
							onKeyDown={ onGripKey }
						>
							<span className="screen-reader-text">
								{ moveLabel }
							</span>
						</button>
					) }
					<span className="rooster-lms-dock__title">{ title }</span>
					{ floating && (
						<button
							type="button"
							className="rooster-lms-dock__btn"
							aria-expanded={ ! folded }
							title={ foldLabel }
							aria-label={ foldLabel }
							data-rl-dock-fold
							onClick={ () => dock.setFolded( ! dock.folded ) }
						>
							<Icon path="M6 15l6-6 6 6" />
						</button>
					) }
					<DockModes
						mode={ dock.mode }
						setMode={ dock.setMode }
						modes={ dock.modes }
						label={ modesLabel }
						labels={ labels }
						className={ prefix + '-dockmodes' }
					/>
				</div>
				<div className={ prefix + '-dock__body' } hidden={ folded }>
					{ children }
				</div>
			</div>
		</aside>
	);
}
