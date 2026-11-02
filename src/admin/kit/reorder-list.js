/**
 * Kit (W2 cb0; COURSE-BUILDER-PLAN §5.5, §5.8): Rooster LMS's own reorderable list, original code with no third-party
 * library (FAQ links, points, course files, sections of a short list). Pointer drag from the grip (Pointer Events;
 * touch included), or the keyboard: Alt+↑ /
 * Alt+↓ moves the focused row, announced in the live region. The caller saves the new order (one write) and offers
 * Undo. Long trees use the tree table (CL-0), not this.
 */
import { useRef, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { cx } from './ui';

/**
 * The list with one item moved.
 *
 * @param {Array}  list List.
 * @param {number} from From index.
 * @param {number} to   To index.
 * @return {Array} New list.
 */
export function moveItem( list, from, to ) {
	if (
		from === to ||
		from < 0 ||
		to < 0 ||
		from >= list.length ||
		to >= list.length
	) {
		return list;
	}
	const out = list.slice();
	const [ item ] = out.splice( from, 1 );
	out.splice( to, 0, item );
	return out;
}

/**
 * The index a pointer at y drops on, from the rows' rectangles (their middles).
 *
 * @param {number} y     Pointer Y.
 * @param {Array}  rects [{top, height}] in order.
 * @return {number} Index.
 */
export function dropIndex( y, rects ) {
	for ( let i = 0; i < rects.length; i++ ) {
		if ( y < rects[ i ].top + rects[ i ].height / 2 ) {
			return i;
		}
	}
	return Math.max( 0, rects.length - 1 );
}

/**
 * The sortable list.
 *
 * @param {Object}   props            Props.
 * @param {Array}    props.items      Items, each with a unique `key`.
 * @param {Function} props.renderItem ( item, index ) → row content.
 * @param {Function} props.onMove     ( from, to ).
 * @param {Function} [props.nameOf]   ( item ) → its name for announcements.
 * @param {string}   props.label      Accessible name of the list.
 * @param {boolean}  [props.readOnly] No moving.
 * @return {Element} List.
 */
export function SortableList( {
	items,
	renderItem,
	onMove,
	nameOf = ( i ) => String( i.label || i.key ),
	label,
	readOnly,
} ) {
	const ref = useRef( null );
	const drag = useRef( null );
	const [ over, setOver ] = useState( -1 );
	const [ from, setFrom ] = useState( -1 );
	const rects = () =>
		Array.from( ref.current.children ).map( ( li ) =>
			li.getBoundingClientRect()
		);
	const move = ( a, b ) => {
		if ( a === b || b < 0 || b >= items.length ) {
			return;
		}
		onMove( a, b );
		speak(
			sprintf(
				/* translators: 1: item name, 2: position, 3: count. */
				__( '%1$s moved to position %2$d of %3$d.', 'rooster-lms' ),
				nameOf( items[ a ] ),
				b + 1,
				items.length
			)
		);
	};
	const onPointerDown = ( e, index ) => {
		if ( readOnly || ( 'mouse' === e.pointerType && 0 !== e.button ) ) {
			return;
		}
		e.preventDefault();
		e.currentTarget.setPointerCapture( e.pointerId );
		drag.current = { index, rects: rects() };
		setFrom( index );
		setOver( index );
	};
	const onPointerMove = ( e ) => {
		if ( drag.current ) {
			setOver( dropIndex( e.clientY, drag.current.rects ) );
		}
	};
	const end = ( commit ) => {
		const d = drag.current;
		drag.current = null;
		setFrom( -1 );
		setOver( -1 );
		if ( d && commit && over >= 0 ) {
			move( d.index, over );
		}
	};
	return (
		<ul className="rl-kit-sortable" aria-label={ label } ref={ ref }>
			{ items.map( ( item, index ) => (
				<li
					key={ item.key }
					className={ cx(
						'rl-kit-sortable__row',
						index === from && 'is-dragging',
						index === over &&
							from >= 0 &&
							index !== from &&
							( over > from ? 'is-drop-after' : 'is-drop-before' )
					) }
				>
					{ ! readOnly && (
						<button
							type="button"
							className="rl-kit-sortable__grip"
							aria-label={ sprintf(
								/* translators: %s: item name. */
								__( 'Move %s (Alt+↑ / Alt+↓)', 'rooster-lms' ),
								nameOf( item )
							) }
							onPointerDown={ ( e ) => onPointerDown( e, index ) }
							onPointerMove={ onPointerMove }
							onPointerUp={ () => end( true ) }
							onPointerCancel={ () => end( false ) }
							onKeyDown={ ( e ) => {
								if ( e.altKey && 'ArrowUp' === e.key ) {
									e.preventDefault();
									move( index, index - 1 );
								} else if (
									e.altKey &&
									'ArrowDown' === e.key
								) {
									e.preventDefault();
									move( index, index + 1 );
								} else if (
									'Escape' === e.key &&
									drag.current
								) {
									end( false );
								}
							} }
						>
							<svg
								viewBox="0 0 20 20"
								aria-hidden="true"
								focusable="false"
							>
								<path d="M7 4.5a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5Zm6 0a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5ZM7 8.75a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5Zm6 0a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5ZM7 13a1.25 1.25 0 1 1 0 2.5A1.25 1.25 0 0 1 7 13Zm6 0a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5Z" />
							</svg>
						</button>
					) }
					<div className="rl-kit-sortable__content">
						{ renderItem( item, index ) }
					</div>
				</li>
			) ) }
		</ul>
	);
}
