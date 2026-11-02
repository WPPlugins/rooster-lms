/**
 * Drag and drop with Pointer Events (SB-T; STRUCTURE-BUILDER-PLAN §2.3, SB-D14: no library). A drag starts from the
 * grip handle (`touch-action: none`, at once on touch; after 4 px with a mouse); the row under the pointer gives the
 * zone (top 25 % before, middle 50 % inside, bottom 25 % after); every target is pre-checked (ops.js checkDrop());
 * a refused target shows the "no entry" cursor and the reason (tooltip + live region); a collapsed row opens after
 * 700 ms of hovering; the page scrolls near the edges; Escape cancels. A unit type dragged from the Levels pane
 * (api.startTypeDrag) drops "inside" a unit = add a child of that type; SB-FX (§2.3 "Levels pane"): onto another
 * type's row of the Levels pane (`[data-rl-type]`), its middle = make it that type's child type, its top / bottom
 * quarter = put it before / after that type (the row carries `data-rl-drop` while targeted).
 */
import { useEffect, useRef, useState } from '@wordpress/element';

/** Pixels a mouse moves before a drag starts. */
export const MOUSE_SLOP = 4;
/** Hover time (ms) before a collapsed row opens. */
export const EXPAND_AFTER = 700;
/** Edge (px) where the page scrolls. */
export const SCROLL_EDGE = 48;

/**
 * The drop zone of a pointer over a row.
 *
 * @param {number}  y            Pointer Y (viewport).
 * @param {Object}  rect         The row's {top, height}.
 * @param {boolean} [onlyInside] The root row (only "inside").
 * @return {'before'|'inside'|'after'} Zone.
 */
export function zoneOf( y, rect, onlyInside = false ) {
	if ( onlyInside ) {
		return 'inside';
	}
	const h = Math.max( 1, rect.height );
	const f = ( y - rect.top ) / h;
	if ( f < 0.25 ) {
		return 'before';
	}
	if ( f > 0.75 ) {
		return 'after';
	}
	return 'inside';
}

/**
 * The scroll speed near an edge of the viewport (negative = up), 0 elsewhere.
 *
 * @param {number} y      Pointer Y.
 * @param {number} height Viewport height.
 * @param {number} [edge] Edge size.
 * @param {number} [max]  Fastest (px per frame).
 * @return {number} Pixels per frame.
 */
export function scrollSpeed( y, height, edge = SCROLL_EDGE, max = 16 ) {
	if ( y < edge ) {
		return -Math.ceil( ( max * ( edge - y ) ) / edge );
	}
	if ( y > height - edge ) {
		return Math.ceil( ( max * ( y - ( height - edge ) ) ) / edge );
	}
	return 0;
}

/**
 * The units a drag carries: the selection when the grabbed row is in it, else that row alone.
 *
 * @param {Array<*>} selection Selected IDs.
 * @param {*}        id        Grabbed row.
 * @return {Array<*>} IDs.
 */
export function dragIds( selection, id ) {
	return selection.includes( id ) ? [ ...selection ] : [ id ];
}

/**
 * The row element under a point, with its node ID.
 *
 * @param {number}      x    X.
 * @param {number}      y    Y.
 * @param {HTMLElement} root Tree element.
 * @return {{el: HTMLElement, id: string}|null} Row.
 */
function rowAt( x, y, root ) {
	if ( ! root || 'function' !== typeof document.elementFromPoint ) {
		return null;
	}
	const hit = document.elementFromPoint( x, y );
	const el = hit && hit.closest ? hit.closest( '[data-node]' ) : null;
	if ( ! el || ! root.contains( el ) ) {
		return null;
	}
	return { el, id: el.getAttribute( 'data-node' ) };
}

/**
 * SB-FX: the Levels pane's type row under a point (`[data-rl-type]`, inside the same builder as the tree).
 *
 * @param {number}      x    X.
 * @param {number}      y    Y.
 * @param {HTMLElement} root Tree element.
 * @return {{el: HTMLElement, id: string}|null} Row.
 */
function typeRowAt( x, y, root ) {
	if ( ! root || 'function' !== typeof document.elementFromPoint ) {
		return null;
	}
	const hit = document.elementFromPoint( x, y );
	const el = hit && hit.closest ? hit.closest( '[data-rl-type]' ) : null;
	const scope = root.closest ? root.closest( '.rl-ob' ) : null;
	if ( ! el || ! scope || ! scope.contains( el ) ) {
		return null;
	}
	return { el, id: el.getAttribute( 'data-rl-type' ) };
}

/**
 * The drag controller (a React hook).
 *
 * @param {Object}   options              Options.
 * @param {Object}   options.rootRef      Ref of the tree element.
 * @param {Function} options.idOf         ( data-node string ) → the unit ID (number or tmp).
 * @param {Function} options.check        ( payload, targetId, zone ) → {ok, message?, noop?, retypeLabel?}.
 * @param {Function} options.onDrop       ( payload, targetId, zone, verdict ).
 * @param {Function} options.onExpand     ( id ) open a collapsed row.
 * @param {Function} options.isCollapsed  ( id ) → boolean.
 * @param {Function} options.isRoot       ( id ) → boolean.
 * @param {Function} options.onRefuse     ( message ) say why a drop was refused.
 * @param {Function} [options.typeIdOf]   ( data-rl-type string ) → the type ID (SB-FX).
 * @param {Function} [options.checkType]  ( payload, typeId, zone ) → verdict of a type dropped on a type (SB-FX).
 * @param {Function} [options.onTypeDrop] ( payload, typeId, zone, verdict ) (SB-FX).
 * @return {{drag: Object|null, gripDown: Function, startTypeDrag: Function}} Controller.
 */
export function useDrag( options ) {
	const opts = useRef( options );
	opts.current = options;
	const [ drag, setDrag ] = useState( null );
	const controller = useRef( null );
	if ( ! controller.current ) {
		controller.current = createDragController( opts, setDrag );
	}
	useEffect( () => () => controller.current.end( false ), [] );
	return {
		drag: drag && drag.started ? drag : null,
		/**
		 * pointerdown on a row's grip.
		 *
		 * @param {PointerEvent} event Event.
		 * @param {Array<*>}     ids   Units carried.
		 */
		gripDown: ( event, ids ) =>
			controller.current.begin( event, { kind: 'units', ids } ),
		/**
		 * pointerdown on a unit type in the Levels pane (drop on a unit = add a child of that type).
		 *
		 * @param {PointerEvent} event  Event.
		 * @param {*}            typeId Type.
		 */
		startTypeDrag: ( event, typeId ) =>
			controller.current.begin( event, { kind: 'type', typeId } ),
	};
}

/**
 * The drag controller behind useDrag() (one per tree; its handlers are created once so they can be removed).
 *
 * @param {{current: Object}} opts    Ref of the hook's options.
 * @param {Function}          publish ( state|null ) → React state.
 * @return {{begin: Function, end: Function}} Controller.
 */
export function createDragController( opts, publish ) {
	let live = null;
	let expandTimer = null;
	let frame = null;
	let marked = null;

	// SB-FX: the targeted type row says its zone (data-rl-drop: before | inside | after | refused).
	const mark = ( el, state ) => {
		if ( marked && marked !== el ) {
			marked.removeAttribute( 'data-rl-drop' );
		}
		marked = el || null;
		if ( marked ) {
			marked.setAttribute( 'data-rl-drop', state );
		}
	};

	const update = ( next ) => {
		live = next;
		publish( next ? { ...next } : null );
	};
	const stopExpand = () => {
		if ( expandTimer ) {
			clearTimeout( expandTimer );
			expandTimer = null;
		}
	};
	const stopTimers = () => {
		stopExpand();
		if ( frame ) {
			window.cancelAnimationFrame( frame );
			frame = null;
		}
	};

	const evaluate = ( x, y ) => {
		const d = live;
		const o = opts.current;
		const row = rowAt( x, y, o.rootRef.current );
		const typeRow =
			! row && 'type' === d.payload.kind && o.checkType
				? typeRowAt( x, y, o.rootRef.current )
				: null;
		if ( typeRow ) {
			// SB-FX: a type over another type's row of the Levels pane.
			const typeId = o.typeIdOf ? o.typeIdOf( typeRow.id ) : typeRow.id;
			const key = 'type:' + String( typeId );
			const typeZone = zoneOf( y, typeRow.el.getBoundingClientRect() );
			stopExpand();
			if ( key === d.target && typeZone === d.zone ) {
				update( { ...d, x, y } );
				return;
			}
			const verdict = o.checkType( d.payload, typeId, typeZone ) || {
				ok: false,
			};
			mark( typeRow.el, verdict.ok ? typeZone : 'refused' );
			update( {
				...d,
				x,
				y,
				target: key,
				targetType: typeId,
				zone: typeZone,
				verdict,
			} );
			return;
		}
		mark( null );
		if ( ! row ) {
			stopExpand();
			update( {
				...d,
				x,
				y,
				target: null,
				targetType: undefined,
				zone: null,
				verdict: null,
			} );
			return;
		}
		const id = o.idOf( row.id );
		const zone = zoneOf(
			y,
			row.el.getBoundingClientRect(),
			o.isRoot( id ) || 'type' === d.payload.kind
		);
		if ( id === d.target && zone === d.zone ) {
			update( { ...d, x, y } );
			return;
		}
		stopExpand();
		const verdict = o.check( d.payload, id, zone );
		if ( 'inside' === zone && o.isCollapsed( id ) ) {
			expandTimer = setTimeout( () => {
				expandTimer = null;
				opts.current.onExpand( id );
			}, EXPAND_AFTER );
		}
		update( {
			...d,
			x,
			y,
			target: id,
			targetType: undefined,
			zone,
			verdict,
		} );
	};

	const scroll = () => {
		if ( ! live || ! live.started ) {
			frame = null;
			return;
		}
		const speed = scrollSpeed( live.y, window.innerHeight || 0 );
		if ( speed ) {
			window.scrollBy( 0, speed );
			evaluate( live.x, live.y );
		}
		frame = window.requestAnimationFrame( scroll );
	};

	const onMove = ( event ) => {
		if ( ! live || event.pointerId !== live.pointerId ) {
			return;
		}
		if ( ! live.started ) {
			if (
				Math.hypot(
					event.clientX - live.startX,
					event.clientY - live.startY
				) < MOUSE_SLOP
			) {
				return;
			}
			live.started = true;
			document.documentElement.classList.add( 'rl-ob-dragging' );
			frame = window.requestAnimationFrame( scroll );
		}
		event.preventDefault();
		evaluate( event.clientX, event.clientY );
	};

	const end = ( commit ) => {
		const d = live;
		stopTimers();
		document.removeEventListener( 'pointermove', onMove, true );
		document.removeEventListener( 'pointerup', onUp, true );
		document.removeEventListener( 'pointercancel', onCancel, true );
		document.removeEventListener( 'keydown', onKey, true );
		document.documentElement.classList.remove( 'rl-ob-dragging' );
		mark( null );
		if ( ! d ) {
			return;
		}
		update( null );
		if ( ! commit || ! d.started || null === d.target ) {
			return;
		}
		if ( undefined !== d.targetType ) {
			// SB-FX: dropped on a type of the Levels pane.
			if ( d.verdict && d.verdict.ok ) {
				opts.current.onTypeDrop(
					d.payload,
					d.targetType,
					d.zone,
					d.verdict
				);
			} else if ( d.verdict && d.verdict.message ) {
				opts.current.onRefuse( d.verdict.message );
			}
			return;
		}
		if ( d.verdict && d.verdict.ok ) {
			opts.current.onDrop( d.payload, d.target, d.zone, d.verdict );
		} else if ( d.verdict && d.verdict.message ) {
			opts.current.onRefuse( d.verdict.message );
		}
	};

	function onUp( event ) {
		if ( live && event.pointerId === live.pointerId ) {
			end( true );
		}
	}

	function onCancel() {
		end( false );
	}

	function onKey( event ) {
		if ( 'Escape' === event.key ) {
			event.preventDefault();
			event.stopPropagation();
			end( false );
		}
	}

	const begin = ( event, payload ) => {
		if ( 'mouse' === event.pointerType && 0 !== event.button ) {
			return;
		}
		end( false );
		event.preventDefault();
		const touch = 'mouse' !== event.pointerType;
		update( {
			payload,
			pointerId: event.pointerId,
			startX: event.clientX,
			startY: event.clientY,
			x: event.clientX,
			y: event.clientY,
			started: touch,
			target: null,
			zone: null,
			verdict: null,
		} );
		if ( touch ) {
			document.documentElement.classList.add( 'rl-ob-dragging' );
			frame = window.requestAnimationFrame( scroll );
		}
		document.addEventListener( 'pointermove', onMove, true );
		document.addEventListener( 'pointerup', onUp, true );
		document.addEventListener( 'pointercancel', onCancel, true );
		document.addEventListener( 'keydown', onKey, true );
	};

	return { begin, end, state: () => live };
}
