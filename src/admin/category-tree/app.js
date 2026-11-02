/**
 * The category tree screen (M2-PLAN 8.2): loads R15 (edit context), renders the tree, sends one R17 call per drop
 * or button (R16 for the course order), and reloads the tree after every write. While a request runs the tree is
 * disabled (its buttons stay focusable); afterwards the focus goes back to the pressed button. An error shows the
 * REST message and the tree reloads.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { Notice, Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { errorMessage, fetchTree, moveCategory, setCourseOrder } from './api';
import { findNode, visibleRows } from './tree-ops';
import Tree from './tree';
import ObjectsPanel from './objects-panel';

/**
 * The button that takes the focus when the pressed move went (it reached the first or last place: an empty place).
 */
const OPPOSITE = {
	up: 'down',
	down: 'up',
	indent: 'outdent',
	outdent: 'indent',
};

/**
 * The flat tree of an R15 edit response.
 *
 * @param {Object} response R15 response.
 * @return {Array<Object>} Nodes.
 */
function nodesOf( response ) {
	const items =
		response && Array.isArray( response.items ) ? response.items : [];
	return items.map( ( item ) => ( {
		...item,
		id: Number( item.id ),
		parent_id: Number( item.parent_id ) || 0,
		position: Number( item.position ) || 0,
	} ) );
}

/**
 * The app.
 *
 * @param {Object}   props                 Props.
 * @param {string}   props.taxonomy        'course' | 'lesson'.
 * @param {boolean}  props.showCourseOrder Whether rows get the course-order select (course categories).
 * @param {boolean}  props.showObjects     Whether rows get the Courses button and its panel (course categories).
 * @param {number}   props.focusCategory   A category whose courses panel opens first (?category=; 0 = none).
 * @param {Function} props.onDrawn         Called once the first load is drawn (the shell releases its reserved height).
 * @return {Element} App.
 */
export default function App( {
	taxonomy,
	showCourseOrder,
	showObjects,
	focusCategory = 0,
	onDrawn,
} ) {
	const [ nodes, setNodes ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ status, setStatus ] = useState( '' );
	const [ collapsed, setCollapsed ] = useState( () => new Set() );
	const [ panelFor, setPanelFor ] = useState(
		showObjects && focusCategory > 0 ? focusCategory : 0
	);
	const [ focusRequest, setFocusRequest ] = useState(
		focusCategory > 0 ? { id: focusCategory, action: 'courses' } : null
	);
	const onFocused = useCallback( () => setFocusRequest( null ), [] );

	const load = useCallback(
		() =>
			fetchTree( taxonomy )
				.then( ( response ) => setNodes( nodesOf( response ) ) )
				.catch( ( failure ) =>
					setError(
						errorMessage(
							failure,
							__(
								'The categories could not be loaded.',
								'rooster-lms'
							)
						)
					)
				),
		[ taxonomy ]
	);

	useEffect( () => {
		load().finally( () => setLoading( false ) );
	}, [ load ] );

	// The rows are in the DOM after this render: the reserved height (CategoryTreePage) is no longer needed.
	useEffect( () => {
		if ( ! loading && onDrawn ) {
			onDrawn();
		}
	}, [ loading, onDrawn ] );

	const write = ( call, done, focus ) => {
		setBusy( true );
		setFocusRequest( focus || null );
		setError( '' );
		setStatus( '' );
		call()
			.then( () => setStatus( done ) )
			.catch( ( failure ) =>
				setError(
					errorMessage(
						failure,
						__( 'The change could not be saved.', 'rooster-lms' )
					)
				)
			)
			.then( load )
			.finally( () => setBusy( false ) );
	};

	const onMove = ( request, id, action ) => {
		if ( request ) {
			write(
				() => moveCategory( request ),
				__( 'Category moved.', 'rooster-lms' ),
				id ? { id, action, fallback: OPPOSITE[ action ] } : null
			);
		}
	};

	const onCourseOrder = ( id, value ) => {
		write(
			() => setCourseOrder( id, value ),
			__( 'Order of courses saved.', 'rooster-lms' ),
			{ id, action: 'save-order', fallback: 'order' }
		);
	};

	const closePanel = () => {
		const opener = panelFor;
		setPanelFor( 0 );
		setFocusRequest( opener ? { id: opener, action: 'courses' } : null );
	};

	const onToggle = ( id ) => {
		setCollapsed( ( current ) => {
			const copy = new Set( current );
			if ( copy.has( id ) ) {
				copy.delete( id );
			} else {
				copy.add( id );
			}
			return copy;
		} );
	};

	const panelCategory =
		showObjects && panelFor ? findNode( nodes, panelFor ) : undefined;

	return (
		<div className="rooster-lms-tree-app">
			{ error ? (
				<Notice status="error" onRemove={ () => setError( '' ) }>
					{ error }
				</Notice>
			) : null }
			<div className="screen-reader-text" aria-live="polite">
				{ status }
			</div>
			{ loading ? <Spinner /> : null }
			{ ! loading && 0 === nodes.length ? (
				<p>
					{ __(
						'No categories yet. Add them on the categories screen; they appear here.',
						'rooster-lms'
					) }
				</p>
			) : null }
			{ nodes.length > 0 ? (
				<div
					className={
						'rooster-lms-tree-wrap' + ( busy ? ' is-busy' : '' )
					}
				>
					<Tree
						rows={ visibleRows( nodes, collapsed ) }
						nodes={ nodes }
						disabled={ busy || loading }
						showCourseOrder={ showCourseOrder }
						showCourses={ showObjects }
						collapsed={ collapsed }
						onToggle={ onToggle }
						onMove={ onMove }
						onCourseOrder={ onCourseOrder }
						onCourses={ ( id ) => setPanelFor( id ) }
						focusRequest={ focusRequest }
						onFocused={ onFocused }
					/>
					{ busy ? (
						<div className="rooster-lms-tree-spinner">
							<Spinner />
						</div>
					) : null }
				</div>
			) : null }
			{ panelCategory ? (
				<ObjectsPanel
					key={ panelCategory.id }
					category={ panelCategory }
					courseOrder={ panelCategory.course_order || 'manual' }
					onClose={ closePanel }
				/>
			) : null }
		</div>
	);
}
