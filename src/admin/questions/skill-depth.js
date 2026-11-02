/**
 * AQ T3 (Adaptive Quiz plan §4.7): the difficulty mix and the depth table of a bank's or a quiz's own active
 * questions — per effective skill × difficulty 1–5 (a question without a difficulty counted as 3, as draws count it),
 * a warning badge on every cell below `warn_below` (5: a draw by that skill and band may run short; Gate 1 of the plan),
 * from GET /question-banks/{unit}/depth (Assessment\Banks::depth()). Self-contained: give it the unit; T1 mounts it on
 * the bank's screen (design/AQ-REQUESTS.md). No stylesheet of its own: the admin chrome library's table (TABLES-PLAN
 * step 3, 31 Oct 2026: a grid, "Difficulty" once over the short heads 1 to 5, the skill column kept in place while the
 * rest scrolls, a thin cell in the warning tone) and the kit's notices; off the chrome the LMS's table and badges.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Badge, Notice } from '../kit/ui';
import { Table, tableUi } from '../kit/table';

/** The difficulties of the table. */
export const LEVELS = [ 1, 2, 3, 4, 5 ];

/**
 * The route of a unit's depth.
 *
 * @param {number} unit Bank or quiz unit.
 * @return {string} Path.
 */
export function depthPath( unit ) {
	return '/rooster-lms/v1/question-banks/' + unit + '/depth';
}

/**
 * A count in the reader's language.
 *
 * @param {number} n Number.
 * @return {string} Text.
 */
function num( n ) {
	return new Intl.NumberFormat().format( Number( n ) || 0 );
}

/**
 * One cell of the grid: the count; below the line, the library's warning tone on the chrome (the thin cells in a
 * tone) or the LMS's warning badge off it, and the words for a screen reader.
 *
 * @param {number}  count Questions.
 * @param {boolean} thin  Below the line.
 * @param {number}  line  The line (5).
 * @return {Object} The cell's spec (kit/table.js).
 */
function cell( count, thin, line ) {
	if ( ! thin ) {
		return { content: num( count ), className: 'rl-skill-depth__cell' };
	}
	const said = (
		<span className="screen-reader-text">
			{ sprintf(
				/* translators: %d: the fewest questions a cell should hold. */
				__( '(fewer than %d)', 'rooster-lms' ),
				line
			) }
		</span>
	);
	if ( tableUi() ) {
		return {
			content: (
				<>
					{ num( count ) }
					{ said }
				</>
			),
			tone: 'warning',
		};
	}
	return {
		content: (
			<>
				<Badge tone="warning">{ num( count ) }</Badge>
				{ said }
			</>
		),
		className: 'rl-skill-depth__cell is-thin',
	};
}

/**
 * The table and the mix.
 *
 * @param {Object}   props         Props.
 * @param {number}   props.unit    Bank or quiz unit.
 * @param {Function} [props.fetch] ( {path} ) → Promise (apiFetch by default).
 * @return {Element} Panel.
 */
export default function SkillDepth( { unit, fetch = apiFetch } ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		let live = true;
		setData( null );
		setError( '' );
		Promise.resolve( fetch( { path: depthPath( unit ) } ) ).then(
			( answer ) => live && setData( answer || {} ),
			( e ) =>
				live &&
				setError(
					( e && e.message ) ||
						__( 'The depth table did not load.', 'rooster-lms' )
				)
		);
		return () => {
			live = false;
		};
	}, [ unit, fetch ] );
	if ( error ) {
		return <Notice tone="destructive">{ error }</Notice>;
	}
	if ( ! data ) {
		return (
			<p className="rl-skill-depth__loading" aria-busy="true">
				{ __( 'Loading the difficulty mix…', 'rooster-lms' ) }
			</p>
		);
	}
	const rows = Array.isArray( data.rows ) ? data.rows : [];
	const line = Number( data.warn_below ) || 5;
	if ( ! rows.length ) {
		return (
			<Notice tone="info">
				{ __(
					'No active questions yet: the difficulty mix appears once there are some.',
					'rooster-lms'
				) }
			</Notice>
		);
	}
	const mix = data.mix || {};
	const thin = rows.reduce( ( n, row ) => n + ( row.thin || [] ).length, 0 );
	return (
		<div className="rl-skill-depth">
			<p className="rl-skill-depth__mix">
				{ __( 'Difficulty mix:', 'rooster-lms' ) + ' ' }
				{ LEVELS.map( ( level ) =>
					sprintf(
						/* translators: 1: a difficulty from 1 (easiest) to 5, 2: number of questions. */
						__( '%1$d: %2$s', 'rooster-lms' ),
						level,
						num( mix[ level ] )
					)
				).join( ' · ' ) }
				{ Number( data.unset ) > 0 &&
					' ' +
						sprintf(
							/* translators: %s: number of questions. */
							_n(
								'(%s question has no difficulty and counts as 3)',
								'(%s questions have no difficulty and count as 3)',
								Number( data.unset ),
								'rooster-lms'
							),
							num( data.unset )
						) }
			</p>
			<Table
				className="rl-skill-depth__table"
				caption={ __(
					'Active questions per skill and difficulty',
					'rooster-lms'
				) }
				stickyFirst
				columns={ [
					{
						key: 'skill',
						label: __( 'Skill', 'rooster-lms' ),
						rowHead: true,
					},
					...LEVELS.map( ( level ) => ( {
						key: 'd' + level,
						label: String( level ),
						type: 'num',
						group: __( 'Difficulty', 'rooster-lms' ),
					} ) ),
					{
						key: 'total',
						label: __( 'Total', 'rooster-lms' ),
						type: 'num',
					},
				] }
				rows={ rows.map( ( row ) => {
					const cells = row.cells || {};
					const thinLevels = row.thin || [];
					const byLevel = {};
					LEVELS.forEach( ( level ) => {
						byLevel[ 'd' + level ] = cell(
							Number( cells[ level ] ) || 0,
							thinLevels.includes( level ),
							line
						);
					} );
					return {
						key: row.skill_id,
						cells: {
							skill: {
								content: row.skill_id
									? row.name
									: __( 'No skill', 'rooster-lms' ),
								attrs: { title: row.path || undefined },
							},
							...byLevel,
							total: num( row.total ),
						},
					};
				} ) }
			/>
			{ thin > 0 && (
				<Notice tone="warning">
					{ sprintf(
						/* translators: %d: the fewest questions a cell should hold. */
						__(
							'Marked cells hold fewer than %d active questions: a draw by that skill and difficulty may run short, and adaptive quizzes need at least that many.',
							'rooster-lms'
						),
						line
					) }
				</Notice>
			) }
		</div>
	);
}
