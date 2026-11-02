/**
 * The category tree: a nested list of rows (aria-level, set size and position on each list item) with drag and drop
 * (before, after or inside a row) and per-row buttons. Every action is turned into one R17 request by tree-ops.js
 * and handed to onMove().
 *
 * Keyboard and screen readers (M2 review wporg-1..3): the buttons are the tab stops, each named with its category
 * ("Move up: Reception"); while a request runs they stay focusable (aria-disabled), so the focus is not dropped to
 * the page, and the app puts it back on the pressed button afterwards. The course order is saved with its own
 * button, never on a change of the select.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, isRTL, sprintf } from '@wordpress/i18n';
import {
	dropToRequest,
	formatCount,
	indent,
	moveBy,
	outdent,
	toggleIcon,
} from './tree-ops';
import { restoreFocus } from './focus';
import { chromeUi, kitClass, KitIcon } from '../kit/chrome-kit';

/**
 * A glyph of a row (UI wave 2): the library's icon on a chrome screen (CategoryTreePage puts its symbol in the page's
 * sprite), else the dashicon.
 *
 * @param {Object} props          Props.
 * @param {string} props.icon     The library's icon (a Lucide name).
 * @param {string} props.dashicon The dashicon's class off the chrome.
 * @return {Element} Glyph.
 */
export function Glyph( { icon, dashicon } ) {
	return chromeUi() ? (
		<KitIcon name={ icon } />
	) : (
		<span className={ 'dashicons ' + dashicon } aria-hidden="true" />
	);
}

/**
 * The course-order options (labels as CourseOrder::label()).
 *
 * @return {Array<{value:string,label:string}>} Options.
 */
export function courseOrderOptions() {
	return [
		{ value: 'manual', label: __( 'Manual order', 'rooster-lms' ) },
		{ value: 'title', label: __( 'Title', 'rooster-lms' ) },
		{ value: 'newest', label: __( 'Newest first', 'rooster-lms' ) },
		{
			value: 'popularity',
			label: __( 'Most learners first', 'rooster-lms' ),
		},
	];
}

/**
 * The drop zone of a pointer over a row: top quarter before, bottom quarter after, else inside.
 *
 * @param {DragEvent}   event Drag event.
 * @param {HTMLElement} row   Row element.
 * @return {string} Zone.
 */
function zoneOf( event, row ) {
	const rect = row.getBoundingClientRect();
	const offset = event.clientY - rect.top;
	if ( offset < rect.height / 4 ) {
		return 'before';
	}
	if ( offset > ( rect.height * 3 ) / 4 ) {
		return 'after';
	}
	return 'inside';
}

/**
 * One row action button: named with its category, focusable while disabled, and inert while disabled.
 *
 * @param {Object}   props          Props.
 * @param {string}   props.action   data-action (focus restore).
 * @param {string}   props.text     Visible text.
 * @param {string}   props.label    Accessible name (starts with the visible text).
 * @param {boolean}  props.disabled Whether it does nothing now.
 * @param {boolean}  props.gap      Whether the move cannot go there (the first row's Move up): an empty place.
 * @param {Function} props.onPress  Action.
 * @param {string}   props.variant  Button variant.
 * @return {Element} Button.
 */
function RowButton( { action, text, label, disabled, gap, onPress, variant } ) {
	if ( gap ) {
		// UI wave 2 (FR7: a disabled control says why): a move that cannot go is no button but its empty place, the
		// same width, so the row's other buttons stay in their columns.
		return (
			<span
				className={
					kitClass(
						'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost'
					) + ' rooster-lms-tree-gap'
				}
				aria-hidden="true"
			>
				{ text }
			</span>
		);
	}
	// The design system's small buttons (owner 2026-10-19: the same controls as every other page): primary = Save,
	// secondary = Courses, ghost = the moves. A disabled button keeps aria-disabled and its focus (see the header).
	return (
		<button
			type="button"
			className={ kitClass(
				`rooster-lms-button rooster-lms-button--sm rooster-lms-button--${
					variant || 'ghost'
				}`
			) }
			data-action={ action }
			aria-label={ label }
			aria-disabled={ disabled ? 'true' : undefined }
			onClick={ () => {
				if ( ! disabled ) {
					onPress();
				}
			} }
		>
			{ text }
		</button>
	);
}

/**
 * The course order of a row: a select and a Save button (a change of the select alone sends nothing).
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.node     Category node.
 * @param {string}   props.name     Category name.
 * @param {boolean}  props.disabled Whether a request runs.
 * @param {Function} props.onSave   Saves ( id, value ).
 * @return {Element} Control.
 */
function CourseOrder( { node, name, disabled, onSave } ) {
	const stored = node.course_order || 'manual';
	const [ value, setValue ] = useState( stored );
	useEffect( () => setValue( stored ), [ stored ] );
	const changed = value !== stored;
	return (
		// The compact native select (24 px, like the row's small buttons): data-rl-native keeps select.js from turning
		// it into a 40 px combobox (wave 1 review, Track D audit: one control height per row).
		<span
			className="rooster-lms-tree-order"
			data-rl-native=""
			data-ra-native=""
		>
			<select
				className={ kitClass(
					'rooster-lms-select rooster-lms-select--sm'
				) }
				data-action="order"
				aria-label={ sprintf(
					/* translators: %s: category name. */
					__( 'Order of courses in %s', 'rooster-lms' ),
					name
				) }
				value={ value }
				onChange={ ( e ) => setValue( e.target.value ) }
			>
				{ courseOrderOptions().map( ( o ) => (
					<option key={ o.value } value={ o.value }>
						{ o.label }
					</option>
				) ) }
			</select>
			{ /* UI wave 2 (H11, FR7): Save shows once the order changed, so the card has one primary, not one per row. */ }
			<RowButton
				action="save-order"
				variant="primary"
				text={ __( 'Save', 'rooster-lms' ) }
				label={ sprintf(
					/* translators: %s: category name. */
					__( 'Save the order of courses in %s', 'rooster-lms' ),
					name
				) }
				disabled={ disabled }
				gap={ ! changed }
				onPress={ () => onSave( node.id, value ) }
			/>
		</span>
	);
}

/**
 * One row.
 *
 * @param {Object} props Props.
 * @return {Element} Row.
 */
function Row( props ) {
	const {
		row,
		nodes,
		disabled,
		showCourseOrder,
		showCourses,
		collapsed,
		drag,
		onToggle,
		onMove,
		onCourseOrder,
		onCourses,
	} = props;
	const { node, depth, hasChildren, setSize, posInSet } = row;
	const rowRef = useRef( null );
	const name = node.name || __( '(no name)', 'rooster-lms' );
	const up = moveBy( nodes, node.id, -1 );
	const down = moveBy( nodes, node.id, 1 );
	const into = indent( nodes, node.id );
	const out = outdent( nodes, node.id );
	const zone = drag.over && drag.over.id === node.id ? drag.over.zone : '';
	const classes = [ 'rooster-lms-tree-row' ];
	if ( zone ) {
		classes.push( 'is-drop-' + zone );
	}
	if ( drag.dragged === node.id ) {
		classes.push( 'is-dragged' );
	}

	return (
		<tr
			ref={ rowRef }
			role="row"
			aria-level={ depth + 1 }
			aria-setsize={ setSize }
			aria-posinset={ posInSet }
			data-category={ node.id }
			className={ classes.join( ' ' ) }
			style={ { '--rooster-lms-depth': depth } }
			onDragOver={ ( event ) => {
				if ( disabled || ! drag.dragged ) {
					return;
				}
				event.preventDefault();
				drag.setOver( {
					id: node.id,
					zone: zoneOf( event, rowRef.current ),
				} );
			} }
			onDragLeave={ () => drag.setOver( null ) }
			onDrop={ ( event ) => {
				event.preventDefault();
				const dragged = drag.dragged;
				const where = rowRef.current
					? zoneOf( event, rowRef.current )
					: 'inside';
				drag.end();
				if ( ! disabled && dragged ) {
					onMove( dropToRequest( nodes, dragged, node.id, where ) );
				}
			} }
		>
			<td className="rooster-lms-tree-cell rooster-lms-tree-cell--name">
				<span
					className="rooster-lms-tree-handle"
					draggable={ ! disabled }
					title={ __( 'Drag to move', 'rooster-lms' ) }
					aria-hidden="true"
					onDragStart={ ( event ) => {
						event.dataTransfer.effectAllowed = 'move';
						event.dataTransfer.setData(
							'text/plain',
							String( node.id )
						);
						if (
							rowRef.current &&
							event.dataTransfer.setDragImage
						) {
							event.dataTransfer.setDragImage(
								rowRef.current,
								12,
								12
							);
						}
						drag.start( node.id );
					} }
					onDragEnd={ () => drag.end() }
				>
					<Glyph icon="grip-vertical" dashicon="dashicons-move" />
				</span>
				{ hasChildren ? (
					<Button
						className="rooster-lms-tree-toggle"
						size="small"
						data-action="toggle"
						aria-expanded={ ! collapsed }
						label={
							collapsed
								? sprintf(
										/* translators: %s: category name. */
										__( 'Expand %s', 'rooster-lms' ),
										name
								  )
								: sprintf(
										/* translators: %s: category name. */
										__( 'Collapse %s', 'rooster-lms' ),
										name
								  )
						}
						onClick={ () => onToggle( node.id ) }
					>
						<Glyph
							icon={
								collapsed ? 'chevron-right' : 'chevron-down'
							}
							dashicon={ toggleIcon( collapsed, isRTL() ) }
						/>
					</Button>
				) : (
					<span
						className="rooster-lms-tree-toggle is-empty"
						aria-hidden="true"
					/>
				) }
				<span className="rooster-lms-tree-thumb" aria-hidden="true">
					{ node.image && node.image.url ? (
						<img src={ node.image.url } alt="" />
					) : null }
				</span>
				{ node.icon ? (
					<span
						className={
							'rooster-lms-tree-icon dashicons dashicons-' +
							node.icon
						}
						aria-hidden="true"
					/>
				) : null }
				{ node.color ? (
					<span
						className="rooster-lms-tree-swatch"
						style={ { backgroundColor: node.color } }
						aria-hidden="true"
					/>
				) : null }
				<span className="rooster-lms-tree-name">
					{ node.edit_url ? (
						<a href={ node.edit_url }>{ name }</a>
					) : (
						name
					) }
				</span>
			</td>
			<td className="rooster-lms-tree-cell rooster-lms-tree-cell--counts">
				{ node.counts ? (
					<span
						className="rooster-lms-tree-counts"
						title={ __(
							'Public items filed directly / in this category and below',
							'rooster-lms'
						) }
					>
						{ sprintf(
							/* translators: 1: courses or lessons filed directly in the category, 2: those filed in it or below. */
							__( '%1$s / %2$s', 'rooster-lms' ),
							formatCount( node.counts.direct ),
							formatCount( node.counts.subtree )
						) }
					</span>
				) : null }
			</td>
			{ showCourseOrder ? (
				<td className="rooster-lms-tree-cell rooster-lms-tree-cell--order">
					<CourseOrder
						node={ node }
						name={ name }
						disabled={ disabled }
						onSave={ onCourseOrder }
					/>
				</td>
			) : null }
			<td className="rooster-lms-tree-cell rooster-lms-tree-cell--actions">
				<span className="rooster-lms-tree-actions">
					<RowButton
						action="up"
						text={ __( 'Move up', 'rooster-lms' ) }
						label={ sprintf(
							/* translators: %s: the name of the category or course to move. */
							__( 'Move up: %s', 'rooster-lms' ),
							name
						) }
						disabled={ disabled }
						gap={ ! up }
						onPress={ () => onMove( up, node.id, 'up' ) }
					/>
					<RowButton
						action="down"
						text={ __( 'Move down', 'rooster-lms' ) }
						label={ sprintf(
							/* translators: %s: the name of the category or course to move. */
							__( 'Move down: %s', 'rooster-lms' ),
							name
						) }
						disabled={ disabled }
						gap={ ! down }
						onPress={ () => onMove( down, node.id, 'down' ) }
					/>
					<RowButton
						action="indent"
						text={ __( 'Indent', 'rooster-lms' ) }
						label={ sprintf(
							/* translators: %s: category name. */
							__( 'Indent: %s', 'rooster-lms' ),
							name
						) }
						disabled={ disabled }
						gap={ ! into }
						onPress={ () => onMove( into, node.id, 'indent' ) }
					/>
					<RowButton
						action="outdent"
						text={ __( 'Outdent', 'rooster-lms' ) }
						label={ sprintf(
							/* translators: %s: category name. */
							__( 'Outdent: %s', 'rooster-lms' ),
							name
						) }
						disabled={ disabled }
						gap={ ! out }
						onPress={ () => onMove( out, node.id, 'outdent' ) }
					/>
					{ showCourses ? (
						<RowButton
							action="courses"
							variant="secondary"
							text={ __( 'Courses', 'rooster-lms' ) }
							label={ sprintf(
								/* translators: %s: category name. */
								__( 'Courses: %s', 'rooster-lms' ),
								name
							) }
							disabled={ disabled }
							onPress={ () => onCourses( node.id ) }
						/>
					) : null }
				</span>
			</td>
		</tr>
	);
}

/**
 * The tree.
 *
 * @param {Object} props Props: rows (visibleRows()), nodes (the flat tree), disabled, showCourseOrder, showCourses,
 *                       collapsed (Set), onToggle, onMove ( request, id, action ), onCourseOrder, onCourses,
 *                       focusRequest ({ id, action } to focus once the tree is idle) and onFocused.
 * @return {Element} Tree.
 */
export default function Tree( props ) {
	const { rows, collapsed, disabled, focusRequest, onFocused } = props;
	const treeRef = useRef( null );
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

	// After a write the rows re-render (the moved one at its new place): the pressed button gets the focus back.
	useEffect( () => {
		if ( focusRequest && ! disabled ) {
			restoreFocus( treeRef.current, focusRequest );
			if ( onFocused ) {
				onFocused();
			}
		}
	}, [ focusRequest, disabled, rows, onFocused ] );

	// The look of our data tables (UI\TreeTable): a table with a head row; the rows keep the tree's drag and drop,
	// its buttons and its order control (owner 2026-10-19).
	return (
		<table
			ref={ treeRef }
			role="treegrid"
			aria-label={ __( 'Categories', 'rooster-lms' ) }
			aria-busy={ disabled }
			className="rooster-lms-table rooster-lms-tree"
			data-ra-legacy-table="the category tree: a hierarchy, rows dropped inside a row, indented and outdented (the library moves flat rows)"
		>
			<thead>
				<tr>
					<th scope="col">{ __( 'Category', 'rooster-lms' ) }</th>
					<th
						scope="col"
						className="rooster-lms-tree-cell--counts"
						title={ __(
							'Public items filed directly / in this category and below',
							'rooster-lms'
						) }
					>
						{ props.showCourses
							? __( 'Courses', 'rooster-lms' )
							: __( 'Lessons', 'rooster-lms' ) }
					</th>
					{ props.showCourseOrder ? (
						<th scope="col">
							{ __( 'Order of courses', 'rooster-lms' ) }
						</th>
					) : null }
					<th scope="col">
						<span className="screen-reader-text">
							{ __( 'Actions', 'rooster-lms' ) }
						</span>
					</th>
				</tr>
			</thead>
			<tbody>
				{ rows.map( ( row ) => (
					<Row
						key={ row.node.id }
						{ ...props }
						row={ row }
						collapsed={ collapsed.has( row.node.id ) }
						drag={ drag }
					/>
				) ) }
			</tbody>
		</table>
	);
}
