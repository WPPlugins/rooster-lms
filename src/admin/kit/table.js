/**
 * The admin chrome library's table for the React apps (TABLES-PLAN step 2 and 3, 31 Oct 2026; the library's CONTRACT
 * §8.2 "The table twin", 0.74.1; the owner's ecosystem rule T1: every data table is the library's). On a chrome screen
 * the component prints the twin's tree in its own JSX with the contract's names (`roosterAdmin.ui.names`,
 * `classes.table()`, `classes.cell()`), never classes of its own, so the library's stylesheet draws it and it takes
 * its kind on a phone (§8.5 "Every table on a phone"): `cards` (a list of records, one card per row under 40 rem of
 * the frame, each value under its column's name), a column's `group` (a grid: one heading over the run of short
 * heads), a column's `priority` 'low' (a wide table: the column goes under 40 rem, the frame's data-ra-drop) and
 * `stickyFirst` (the first column stays while the rest scrolls). After the first paint the engine wires the frame
 * (`roosterAdminTable.enhance()`: the scroll cue at both edges, the dropped columns, the region's name). Where the
 * twin is absent (the unit tests, a screen without the chrome) it prints the LMS's own table, as the apps did.
 *
 * The cells are the app's React nodes (a control, a link, a badge): the library's `html` cell. A column's `type`
 * (text, num, html) gives the cell its class; `rowHead` prints the cell as a `<th scope="row">` off the chrome (the
 * library's rows are all `td`: the first cell is the row's name). A row across the table (`span`, a section label)
 * is the library's label row.
 */
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { cx } from './ui';
import { chromeUi } from './chrome-kit';

/** Guidance::HIDE_MAX: a column past it cannot be hidden by its place (the twin's rule). */
const HIDE_MAX = 32;

/** The library's row across the table (Ui::table_rows()'s `_span` with kind label): not in the twin's names yet. */
const SPAN_ROW = 'rooster-admin-table__detail is-span is-label';
const SPAN_CELL = 'rooster-admin-table__td is-span';

/**
 * The twin's names and class builders on a chrome screen (the table twin loaded, library 0.74.0), else null.
 *
 * @return {Object|null} roosterAdmin.ui with `names`, `classes.table` and `classes.cell`.
 */
export function tableUi() {
	const ui = chromeUi();
	return ui && ui.names && ui.classes.table && ui.classes.cell ? ui : null;
}

/**
 * A cell's spec: a node, or {content, tone, colSpan, attrs, className (off the chrome)}.
 *
 * @param {*} cell The cell as the row gives it.
 * @return {Object} The spec.
 */
function specOf( cell ) {
	return cell &&
		'object' === typeof cell &&
		! Array.isArray( cell ) &&
		! cell.$$typeof &&
		'content' in cell
		? cell
		: { content: cell };
}

/**
 * A data table.
 *
 * @param {Object}   props               Props.
 * @param {Object[]} props.columns       {key, label, head (a node in place of the label), srOnly (the label for screen
 *                                       readers alone), type (text, num, html; text by default), align (start, center,
 *                                       end), width (min, xs, sm, md, lg), group (a heading over the run of columns
 *                                       that share it; never the first), priority ('low': the column may go on a
 *                                       narrow table; never the first), rowHead (off the chrome: a `<th scope="row">`)}.
 * @param {Object[]} props.rows          {key, cells (column key => a node, or {content, tone, colSpan, attrs}), tone
 *                                       (the row's: success, warning, destructive, info), attrs (the row's own
 *                                       data-* attributes), className (off the chrome), span (a node: a row across the
 *                                       table, a section label)}.
 * @param {string}   [props.caption]     The table's name (screen readers; the region's name on a phone).
 * @param {boolean}  [props.cards]       A list of records: a card per row under 40 rem.
 * @param {boolean}  [props.stickyFirst] A grid: the first column stays while the rest scrolls.
 * @param {boolean}  [props.dense]       The dense table.
 * @param {boolean}  [props.striped]     Striped rows.
 * @param {string}   [props.id]          The frame's id.
 * @param {string}   [props.className]   The app's own class, off the chrome (the LMS's table: `rooster-lms-table …`);
 *                                       on the chrome it names the frame for the app's tests and scripts (data-rl-class).
 * @param {*}        [props.empty]       What the empty row says (a node, or words).
 * @param {Object}   [props.attrs]       The frame's (or the table's) own attributes.
 * @return {Element} The table.
 */
export function Table( {
	columns,
	rows,
	caption,
	cards,
	stickyFirst,
	dense,
	striped,
	id,
	className,
	empty,
	attrs,
} ) {
	const ui = tableUi();
	const frame = useRef( null );
	const cols = ( columns || [] ).filter( Boolean );
	const list = ( rows || [] ).filter( Boolean );
	// The engine's wiring after the first paint (CONTRACT §8.2 "A table drawn later"): the scroll cue, the columns that
	// go under 40 rem, the region's focus and name while it overflows. Each part is wired once, however often asked.
	useEffect( () => {
		const el = frame.current;
		const engine =
			'undefined' === typeof window ? null : window.roosterAdminTable;
		if ( ui && el && engine && engine.enhance ) {
			engine.enhance( el );
		}
	}, [ ui ] );
	if ( ! ui ) {
		return (
			<LmsTable
				cols={ cols }
				list={ list }
				caption={ caption }
				id={ id }
				className={ className }
				empty={ empty }
				attrs={ attrs }
			/>
		);
	}
	const { names, classes } = ui;
	const drop = [];
	cols.forEach( ( col, i ) => {
		if ( i > 0 && 'low' === col.priority && i + 1 <= HIDE_MAX ) {
			drop.push( i + 1 );
		}
	} );
	const region = stickyFirst
		? {
				tabIndex: 0,
				role: 'region',
				'aria-label': caption || __( 'Table', 'rooster-lms' ),
				'data-ra-region': '',
		  }
		: {};
	const grouped = cols.some( ( col, i ) => i > 0 && col.group );
	return (
		<div
			ref={ frame }
			className={ classes.table( {
				striped,
				dense,
				stickyFirst,
				cards,
			} ) }
			id={ id || undefined }
			data-ra-drop={ drop.length ? drop.join( ',' ) : undefined }
			data-rl-class={ className || undefined }
			{ ...( attrs || {} ) }
		>
			<div className={ names.scroll } { ...region }>
				<table className={ names.table }>
					{ caption && (
						<caption className={ names.caption }>
							{ caption }
						</caption>
					) }
					<thead>
						{ grouped && (
							<GroupRow
								cols={ cols }
								names={ names }
								stickyFirst={ stickyFirst }
							/>
						) }
						<tr>
							{ cols.map( ( col, i ) => (
								<th
									key={ col.key }
									scope="col"
									className={ classes.cell(
										col.type || 'text',
										{
											head: true,
											first: stickyFirst && 0 === i,
											width: col.width,
											align: col.align,
										}
									) }
								>
									{ col.srOnly ? (
										<span className="screen-reader-text">
											{ col.label }
										</span>
									) : (
										col.head || col.label
									) }
								</th>
							) ) }
						</tr>
					</thead>
					<tbody>
						{ ! list.length && (
							<tr>
								<td
									className={ names.empty }
									colSpan={ cols.length }
								>
									<div className={ names.emptyIn }>
										{ empty ||
											__(
												'Nothing here yet.',
												'rooster-lms'
											) }
									</div>
								</td>
							</tr>
						) }
						{ list.map( ( row ) =>
							'span' in row ? (
								<tr
									key={ row.key }
									className={ SPAN_ROW }
									{ ...( row.attrs || {} ) }
								>
									<td
										className={ SPAN_CELL }
										colSpan={ cols.length }
									>
										{ row.span }
									</td>
								</tr>
							) : (
								<tr
									key={ row.key }
									className={ cx(
										names.row,
										row.tone && 'is-' + row.tone
									) }
									{ ...( row.attrs || {} ) }
								>
									{ cells( cols, row, ( col, i, spec ) => (
										<td
											key={ col.key }
											className={ classes.cell(
												col.type || 'text',
												{
													first: 0 === i,
													width: col.width,
													align: col.align,
													tone: spec.tone,
												}
											) }
											data-ra-label={
												cards &&
												i > 0 &&
												'actions' !== col.type
													? col.label
													: undefined
											}
											colSpan={
												spec.colSpan > 1
													? spec.colSpan
													: undefined
											}
											{ ...( spec.attrs || {} ) }
										>
											{ spec.content }
										</td>
									) ) }
								</tr>
							)
						) }
					</tbody>
				</table>
			</div>
		</div>
	);
}

/**
 * The row of group headings (Ui::group_row(), 0.72.0; the twin's groupRow()): a heading cell over each run of columns
 * that share a group (scope colgroup), a blank cell over the first column (it sticks with stickyFirst) and over every
 * ungrouped one; each cell says its places for table.js (data-ra-places). Nothing is hidden at a script's first paint.
 *
 * @param {Object}   props             Props.
 * @param {Object[]} props.cols        The columns.
 * @param {Object}   props.names       The twin's names.
 * @param {boolean}  props.stickyFirst Whether the first column stays.
 * @return {Element} The row.
 */
function GroupRow( { cols, names, stickyFirst } ) {
	const out = [];
	let place = 0;
	for ( let i = 0; i < cols.length; i++ ) {
		const group = 0 === i ? '' : String( cols[ i ].group || '' );
		if ( '' === group ) {
			out.push(
				<td
					key={ cols[ i ].key }
					className={ cx(
						names.th,
						names.groupGap,
						stickyFirst && 0 === i && names.first
					) }
					data-ra-places={ ++place }
				/>
			);
			continue;
		}
		const places = [];
		let j = i;
		while ( j < cols.length && group === String( cols[ j ].group || '' ) ) {
			places.push( ++place );
			j++;
		}
		out.push(
			<th
				key={ cols[ i ].key }
				className={ cx( names.th, names.groupHead ) }
				scope="colgroup"
				colSpan={ places.length }
				data-ra-places={ places.join( ',' ) }
			>
				{ group }
			</th>
		);
		i = j - 1;
	}
	return <tr className={ names.groups }>{ out }</tr>;
}

/**
 * A row's cells in the columns' order, a cell's colSpan covering the columns after it.
 *
 * @param {Object[]} cols The columns.
 * @param {Object}   row  The row.
 * @param {Function} draw ( column, index, spec ) → the cell.
 * @return {Element[]} The cells.
 */
function cells( cols, row, draw ) {
	const out = [];
	let covered = 0;
	cols.forEach( ( col, i ) => {
		if ( covered > 0 ) {
			covered--;
			return;
		}
		const spec = specOf( ( row.cells || {} )[ col.key ] );
		covered = spec.colSpan > 1 ? spec.colSpan - 1 : 0;
		out.push( draw( col, i, spec ) );
	} );
	return out;
}

/**
 * Off the chrome: the LMS's own table, as the apps printed it (its classes, a `th scope="row"` where the column asks).
 *
 * @param {Object}   props           Props (Table's, resolved).
 * @param {Object[]} props.cols      The columns.
 * @param {Object[]} props.list      The rows.
 * @param {string}   props.caption   The caption.
 * @param {string}   props.id        The table's id.
 * @param {string}   props.className The table's classes after `rooster-lms-table`.
 * @param {*}        props.empty     What the empty row says.
 * @param {Object}   props.attrs     The table's own attributes.
 * @return {Element} The table.
 */
function LmsTable( { cols, list, caption, id, className, empty, attrs } ) {
	return (
		<table
			className={ cx( 'rooster-lms-table', className ) }
			id={ id || undefined }
			{ ...( attrs || {} ) }
		>
			{ caption && (
				<caption className="screen-reader-text">{ caption }</caption>
			) }
			<thead>
				<tr>
					{ cols.map( ( col ) => (
						<th key={ col.key } scope="col">
							{ col.srOnly ? (
								<span className="screen-reader-text">
									{ col.label }
								</span>
							) : (
								col.head || col.label
							) }
						</th>
					) ) }
				</tr>
			</thead>
			<tbody>
				{ ! list.length && (
					<tr>
						<td colSpan={ cols.length }>
							{ empty ||
								__( 'Nothing here yet.', 'rooster-lms' ) }
						</td>
					</tr>
				) }
				{ list.map( ( row ) =>
					'span' in row ? (
						<tr
							key={ row.key }
							className={ row.className }
							{ ...( row.attrs || {} ) }
						>
							<th scope="colgroup" colSpan={ cols.length }>
								{ row.span }
							</th>
						</tr>
					) : (
						<tr
							key={ row.key }
							className={ row.className }
							{ ...( row.attrs || {} ) }
						>
							{ cells( cols, row, ( col, i, spec ) => {
								const Tag = col.rowHead ? 'th' : 'td';
								return (
									<Tag
										key={ col.key }
										scope={
											col.rowHead ? 'row' : undefined
										}
										className={ spec.className }
										colSpan={
											spec.colSpan > 1
												? spec.colSpan
												: undefined
										}
										{ ...( spec.attrs || {} ) }
									>
										{ spec.content }
									</Tag>
								);
							} ) }
						</tr>
					)
				) }
			</tbody>
		</table>
	);
}
