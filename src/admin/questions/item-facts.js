/**
 * AQ T3 (Adaptive Quiz plan §4.7): a question's raw item facts — answers, % correct of the graded ones, the median
 * response time, timed-out answers and the share of each option — from GET /questions/{id}/facts
 * (Assessment\Reports\ItemFacts). Raw counts only: calibrated values and flags are Rooster LMS Pro's. Self-contained:
 * give it the question row's ID; T1 mounts it on the question's screen (design/AQ-REQUESTS.md). No stylesheet of its
 * own: a definition list, native <progress> bars, the kit's notices and the admin chrome library's table for the
 * options (TABLES-PLAN step 3, 31 Oct 2026: a list, a card per answer on a phone).
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Notice } from '../kit/ui';
import { Table } from '../kit/table';

/**
 * The route of a question's facts.
 *
 * @param {number} question Question row.
 * @return {string} Path.
 */
export function factsPath( question ) {
	return '/rooster-lms/v1/questions/' + question + '/facts';
}

/**
 * A number in the reader's language.
 *
 * @param {number} n        Number.
 * @param {number} [digits] Fraction digits at most.
 * @return {string} Text.
 */
function num( n, digits = 0 ) {
	return new Intl.NumberFormat( undefined, {
		maximumFractionDigits: digits,
	} ).format( Number( n ) || 0 );
}

/**
 * Milliseconds as seconds with one decimal ("12.5 s").
 *
 * @param {number|null} ms Milliseconds.
 * @return {string} Text ('—' for none).
 */
export function secondsOf( ms ) {
	if ( null === ms || undefined === ms ) {
		return '—';
	}
	return sprintf(
		/* translators: %s: a duration in seconds. */
		__( '%s s', 'rooster-lms' ),
		num( Number( ms ) / 1000, 1 )
	);
}

/**
 * The facts.
 *
 * @param {Object}   props          Props.
 * @param {number}   props.question Question row.
 * @param {Function} [props.fetch]  ( {path} ) → Promise (apiFetch by default).
 * @return {Element} Panel.
 */
export default function ItemFacts( { question, fetch = apiFetch } ) {
	const [ facts, setFacts ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		let live = true;
		setFacts( null );
		setError( '' );
		Promise.resolve( fetch( { path: factsPath( question ) } ) ).then(
			( answer ) => live && setFacts( answer || {} ),
			( e ) =>
				live &&
				setError(
					( e && e.message ) ||
						__( 'The answer facts did not load.', 'rooster-lms' )
				)
		);
		return () => {
			live = false;
		};
	}, [ question, fetch ] );
	if ( error ) {
		return <Notice tone="destructive">{ error }</Notice>;
	}
	if ( ! facts ) {
		return (
			<p className="rl-item-facts__loading" aria-busy="true">
				{ __( 'Loading the answer facts…', 'rooster-lms' ) }
			</p>
		);
	}
	const answers = Number( facts.answers ) || 0;
	if ( ! answers ) {
		return (
			<Notice tone="info">
				{ __(
					'Nobody has answered this question in a submitted attempt yet.',
					'rooster-lms'
				) }
			</Notice>
		);
	}
	const options = Array.isArray( facts.options ) ? facts.options : [];
	return (
		<div className="rl-item-facts">
			<dl className="rl-item-facts__list">
				<dt>{ __( 'Answers', 'rooster-lms' ) }</dt>
				<dd>{ num( answers ) }</dd>
				<dt>{ __( 'Correct', 'rooster-lms' ) }</dt>
				<dd>
					{ null === facts.pct_correct ||
					undefined === facts.pct_correct
						? '—'
						: sprintf(
								/* translators: 1: percent correct, 2: correct answers, 3: graded answers. */
								__(
									'%1$s %% (%2$s of %3$s graded)',
									'rooster-lms'
								),
								num( facts.pct_correct, 1 ),
								num( facts.correct ),
								num( facts.graded )
						  ) }
				</dd>
				<dt>{ __( 'Median response time', 'rooster-lms' ) }</dt>
				<dd>{ secondsOf( facts.median_ms ) }</dd>
				{ Number( facts.timed_out ) > 0 && (
					<>
						<dt>{ __( 'Timed out', 'rooster-lms' ) }</dt>
						<dd>{ num( facts.timed_out ) }</dd>
					</>
				) }
				{ Number( facts.pending ) > 0 && (
					<>
						<dt>{ __( 'Waiting for grading', 'rooster-lms' ) }</dt>
						<dd>{ num( facts.pending ) }</dd>
					</>
				) }
			</dl>
			{ options.length > 0 && (
				<Table
					className="rl-item-facts__options"
					caption={ __(
						'How often each answer was chosen',
						'rooster-lms'
					) }
					cards
					columns={ [
						{
							key: 'answer',
							label: __( 'Answer', 'rooster-lms' ),
							rowHead: true,
						},
						{
							key: 'chosen',
							label: __( 'Chosen', 'rooster-lms' ),
							type: 'html',
						},
					] }
					rows={ options.map( ( option ) => ( {
						key: option.uuid,
						cells: {
							answer:
								option.label ||
								__(
									'(an answer of an earlier version)',
									'rooster-lms'
								),
							chosen: (
								<>
									<progress
										max="100"
										value={ Number( option.share ) || 0 }
										aria-hidden="true"
									/>{ ' ' }
									{ sprintf(
										/* translators: 1: percent of the answers, 2: number of answers. */
										__( '%1$s %% (%2$s)', 'rooster-lms' ),
										num( option.share, 1 ),
										num( option.count )
									) }
								</>
							),
						},
					} ) ) }
				/>
			) }
		</div>
	);
}
