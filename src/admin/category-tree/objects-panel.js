/**
 * The courses filed directly in one course category, in its manual order (M2-PLAN 8.2, M2-D28, M2-D52): R19 paged
 * by its cursor ("Load more"), and every drag, Move up / Move down and "Move to position N" sent as one R22 call,
 * so a concurrent filing never makes a save fail. After a move the loaded list is reordered in place from R22's
 * answer (no reload of the pages already shown, M2 review performance-6), and the focus stays on the pressed
 * button. The panel takes the focus when it opens (its heading).
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { Button, Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { errorMessage, fetchObjects, moveObject } from './api';
import {
	applyObjectMove,
	formatCount,
	objectDropPosition,
	objectMoveBy,
	objectMoveTo,
} from './tree-ops';
import { courseOrderOptions, Glyph } from './tree';
import { restoreFocus } from './focus';
import { chromeUi, kitClass } from '../kit/chrome-kit';

const PER_PAGE = 100;

/**
 * The empty place of a move that cannot go (the first course's Move up; UI wave 2, FR7: a disabled control says why):
 * the button's width, unseen, so the other buttons stay in their columns.
 *
 * @param {Object} props      Props.
 * @param {string} props.text The button's text.
 * @return {Element} Place.
 */
function Gap( { text } ) {
	return (
		<span
			className="components-button is-small is-tertiary rooster-lms-tree-gap"
			aria-hidden="true"
		>
			{ text }
		</span>
	);
}

/**
 * Badges of an object: its state when not active, its visibility when not public.
 *
 * @param {Object} item R19 item.
 * @return {Array<{key:string,label:string}>} Badges.
 */
function badges( item ) {
	const out = [];
	const states = {
		draft: __( 'Draft', 'rooster-lms' ),
		trashed: __( 'In the bin', 'rooster-lms' ),
		archived: __( 'Archived', 'rooster-lms' ),
	};
	const visibilities = {
		org_only: __( 'Organisation only', 'rooster-lms' ),
		link_only: __( 'Link only', 'rooster-lms' ),
	};
	if ( states[ item.state ] ) {
		out.push( { key: 'state-' + item.state, label: states[ item.state ] } );
	}
	if ( visibilities[ item.visibility ] ) {
		out.push( {
			key: 'visibility-' + item.visibility,
			label: visibilities[ item.visibility ],
		} );
	}
	return out;
}

/**
 * One object row.
 *
 * @param {Object}   props            Props.
 * @param {Object}   props.item       R19 item.
 * @param {number}   props.index      Its place in the loaded list (0-based).
 * @param {Array}    props.items      Loaded items in manual order.
 * @param {number}   props.total      Objects in the category.
 * @param {boolean}  props.disabled   Whether a request runs.
 * @param {Object}   props.drag       Shared drag state.
 * @param {Function} props.onPosition Sends one R22 call ( objectId, position ).
 * @return {Element} Row.
 */
function ObjectRow( {
	item,
	index,
	items,
	total,
	disabled,
	drag,
	onPosition,
} ) {
	const rowRef = useRef( null );
	const [ wanted, setWanted ] = useState( '' );
	const up = objectMoveBy( items, item.object_id, -1, total );
	const down = objectMoveBy( items, item.object_id, 1, total );
	const zone =
		drag.over && drag.over.id === item.object_id ? drag.over.zone : '';
	const zoneOf = ( event ) => {
		const rect = rowRef.current.getBoundingClientRect();
		return event.clientY - rect.top < rect.height / 2 ? 'before' : 'after';
	};
	const target = objectMoveTo(
		items,
		item.object_id,
		parseInt( wanted, 10 ),
		total
	);
	const inputId = 'rooster-lms-object-position-' + item.object_id;

	return (
		<li
			ref={ rowRef }
			data-object={ item.object_id }
			className={
				'rooster-lms-object-row' +
				( zone ? ' is-drop-' + zone : '' ) +
				( drag.dragged === item.object_id ? ' is-dragged' : '' )
			}
			onDragOver={ ( event ) => {
				if ( disabled || ! drag.dragged ) {
					return;
				}
				event.preventDefault();
				drag.setOver( { id: item.object_id, zone: zoneOf( event ) } );
			} }
			onDrop={ ( event ) => {
				event.preventDefault();
				const dragged = drag.dragged;
				const where = zoneOf( event );
				drag.end();
				if ( ! disabled && dragged ) {
					onPosition(
						dragged,
						objectDropPosition(
							items,
							dragged,
							item.object_id,
							where
						)
					);
				}
			} }
		>
			<span
				className="rooster-lms-tree-handle"
				draggable={ ! disabled }
				title={ __( 'Drag to move', 'rooster-lms' ) }
				aria-hidden="true"
				onDragStart={ ( event ) => {
					event.dataTransfer.effectAllowed = 'move';
					event.dataTransfer.setData(
						'text/plain',
						String( item.object_id )
					);
					if ( rowRef.current && event.dataTransfer.setDragImage ) {
						event.dataTransfer.setDragImage(
							rowRef.current,
							12,
							12
						);
					}
					drag.start( item.object_id );
				} }
				onDragEnd={ () => drag.end() }
			>
				<Glyph icon="grip-vertical" dashicon="dashicons-move" />
			</span>
			<span className="rooster-lms-object-place">
				{ formatCount( index + 1 ) }
			</span>
			<span className="rooster-lms-object-title">{ item.title }</span>
			{ badges( item ).map( ( badge ) => (
				<span
					key={ badge.key }
					className={
						chromeUi()
							? kitClass( 'rooster-lms-badge' )
							: 'rooster-lms-badge rooster-lms-badge-' + badge.key
					}
				>
					{ badge.label }
				</span>
			) ) }
			<span className="rooster-lms-tree-actions">
				{ up ? (
					<Button
						size="small"
						variant="tertiary"
						data-action="up"
						aria-label={ sprintf(
							/* translators: %s: the name of the category or course to move. */
							__( 'Move up: %s', 'rooster-lms' ),
							item.title
						) }
						disabled={ disabled }
						accessibleWhenDisabled
						onClick={ () =>
							! disabled && onPosition( item.object_id, up, 'up' )
						}
					>
						{ __( 'Move up', 'rooster-lms' ) }
					</Button>
				) : (
					<Gap text={ __( 'Move up', 'rooster-lms' ) } />
				) }
				{ down ? (
					<Button
						size="small"
						variant="tertiary"
						data-action="down"
						aria-label={ sprintf(
							/* translators: %s: the name of the category or course to move. */
							__( 'Move down: %s', 'rooster-lms' ),
							item.title
						) }
						disabled={ disabled }
						accessibleWhenDisabled
						onClick={ () =>
							! disabled &&
							onPosition( item.object_id, down, 'down' )
						}
					>
						{ __( 'Move down', 'rooster-lms' ) }
					</Button>
				) : (
					<Gap text={ __( 'Move down', 'rooster-lms' ) } />
				) }
				<label className="screen-reader-text" htmlFor={ inputId }>
					{ sprintf(
						/* translators: %s: course title. */
						__( 'New position of %s', 'rooster-lms' ),
						item.title
					) }
				</label>
				<input
					id={ inputId }
					type="number"
					min="1"
					max={ Math.max( total, items.length ) }
					step="1"
					className="small-text"
					value={ wanted }
					onChange={ ( event ) => setWanted( event.target.value ) }
				/>
				<Button
					size="small"
					variant="secondary"
					data-action="position"
					aria-label={ sprintf(
						/* translators: %s: course title. */
						__( 'Move to position: %s', 'rooster-lms' ),
						item.title
					) }
					disabled={ disabled || ! target }
					accessibleWhenDisabled
					onClick={ () => {
						if ( disabled || ! target ) {
							return;
						}
						setWanted( '' );
						onPosition( item.object_id, target, 'position' );
					} }
				>
					{ __( 'Move to position', 'rooster-lms' ) }
				</Button>
			</span>
		</li>
	);
}

/**
 * The panel.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.category    The category node (id, name).
 * @param {string}   props.courseOrder The category's current order of courses (follows the row's select).
 * @param {Function} props.onClose     Closes the panel (the app puts the focus back on its opener).
 * @return {Element} Panel.
 */
export default function ObjectsPanel( { category, courseOrder, onClose } ) {
	const [ items, setItems ] = useState( [] );
	const [ next, setNext ] = useState( '' );
	const [ total, setTotal ] = useState( 0 );
	const [ order, setOrder ] = useState( courseOrder || 'manual' );
	const [ focusRequest, setFocusRequest ] = useState( null );
	const headingRef = useRef( null );
	const listRef = useRef( null );
	const [ loading, setLoading ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ status, setStatus ] = useState( '' );
	const [ dragged, setDragged ] = useState( 0 );
	const [ over, setOver ] = useState( null );
	const drag = {
		dragged,
		over,
		setOver,
		start: ( id ) => setDragged( id ),
		end: () => {
			setDragged( 0 );
			setOver( null );
		},
	};

	// The first page (its total is counted only there).
	const load = useCallback( async () => {
		const page = await fetchObjects( category.id, '', PER_PAGE );
		setItems( page.items );
		setNext( page.next );
		setTotal( Math.max( page.total || 0, page.items.length ) );
		setOrder( page.course_order );
	}, [ category.id ] );

	// The panel opens below the whole tree: the focus moves to its heading.
	useEffect( () => {
		if ( headingRef.current ) {
			headingRef.current.focus();
		}
	}, [ category.id ] );

	// The row's select changed the category's order while the panel is open.
	useEffect( () => {
		if ( courseOrder ) {
			setOrder( courseOrder );
		}
	}, [ courseOrder ] );

	// After a move the reordered row gets the focus back on the pressed control.
	useEffect( () => {
		if ( focusRequest && ! busy ) {
			restoreFocus( listRef.current, focusRequest );
			setFocusRequest( null );
		}
	}, [ focusRequest, busy, items ] );

	useEffect( () => {
		setLoading( true );
		setError( '' );
		load()
			.catch( ( failure ) =>
				setError(
					errorMessage(
						failure,
						__( 'The courses could not be loaded.', 'rooster-lms' )
					)
				)
			)
			.finally( () => setLoading( false ) );
	}, [ load ] );

	const loadMore = () => {
		setBusy( true );
		fetchObjects( category.id, next, PER_PAGE )
			.then( ( page ) => {
				setItems( ( current ) => current.concat( page.items ) );
				setNext( page.next );
				if ( null !== page.total ) {
					setTotal( page.total );
				}
			} )
			.catch( ( failure ) =>
				setError(
					errorMessage(
						failure,
						__( 'The courses could not be loaded.', 'rooster-lms' )
					)
				)
			)
			.finally( () => setBusy( false ) );
	};

	const onPosition = ( objectId, position, action ) => {
		if ( ! position ) {
			return;
		}
		setBusy( true );
		setError( '' );
		setStatus( '' );
		setFocusRequest(
			action
				? {
						id: objectId,
						action,
						fallback: { up: 'down', down: 'up' }[ action ],
						attribute: 'data-object',
				  }
				: null
		);
		moveObject( category.id, objectId, position )
			.then( ( response ) => {
				const moved =
					response && Number.isInteger( response.position )
						? response.position
						: position;
				const applied = applyObjectMove( items, next, objectId, moved );
				setItems( applied.items );
				setNext( applied.next );
				setStatus( __( 'Course moved.', 'rooster-lms' ) );
			} )
			.catch( ( failure ) => {
				setError(
					errorMessage(
						failure,
						__( 'The course could not be moved.', 'rooster-lms' )
					)
				);
				// The order may have changed under us: show the stored one.
				return load();
			} )
			.catch( ( failure ) =>
				setError(
					errorMessage(
						failure,
						__( 'The courses could not be loaded.', 'rooster-lms' )
					)
				)
			)
			.finally( () => setBusy( false ) );
	};

	const orderLabel =
		(
			courseOrderOptions().find( ( option ) => option.value === order ) ||
			{}
		).label || order;

	return (
		<section
			className="rooster-lms-objects-panel"
			aria-labelledby="rooster-lms-objects-title"
		>
			<div className="rooster-lms-objects-header">
				<h2
					id="rooster-lms-objects-title"
					ref={ headingRef }
					tabIndex={ -1 }
				>
					{ sprintf(
						/* translators: %s: category name. */
						__( 'Courses in %s', 'rooster-lms' ),
						category.name
					) }
				</h2>
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Close', 'rooster-lms' ) }
				</Button>
			</div>
			<p className="description">
				{ __(
					'Only the courses filed directly in this category are listed. Courses without a manual place come last, newest first.',
					'rooster-lms'
				) }
			</p>
			{ 'manual' !== order ? (
				<Notice status="info" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: the category's order of courses, such as "Title". */
						__(
							'This category orders its courses by: %s. The manual order below is used only with "Manual order".',
							'rooster-lms'
						),
						orderLabel
					) }
				</Notice>
			) : null }
			{ error ? (
				<Notice status="error" onRemove={ () => setError( '' ) }>
					{ error }
				</Notice>
			) : null }
			<div className="screen-reader-text" aria-live="polite">
				{ status }
			</div>
			{ loading ? <Spinner /> : null }
			{ ! loading && 0 === items.length ? (
				<p>
					{ __(
						'No course is filed directly in this category.',
						'rooster-lms'
					) }
				</p>
			) : null }
			{ items.length > 0 ? (
				<ol
					ref={ listRef }
					className={
						'rooster-lms-objects' + ( busy ? ' is-busy' : '' )
					}
					aria-busy={ busy }
				>
					{ items.map( ( item, index ) => (
						<ObjectRow
							key={ item.object_id }
							item={ item }
							index={ index }
							items={ items }
							total={ total }
							disabled={ busy || loading }
							drag={ drag }
							onPosition={ onPosition }
						/>
					) ) }
				</ol>
			) : null }
			{ busy ? <Spinner /> : null }
			{ next && ! loading ? (
				<Button
					variant="secondary"
					disabled={ busy }
					onClick={ loadMore }
				>
					{ sprintf(
						/* translators: 1: courses loaded, 2: courses in the category. */
						__( 'Load more (%1$s of %2$s)', 'rooster-lms' ),
						formatCount( items.length ),
						formatCount( total )
					) }
				</Button>
			) : null }
		</section>
	);
}
