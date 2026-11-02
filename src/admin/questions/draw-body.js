/**
 * An opened question bank draw: its bank, how many, which category (QD item 5), the difficulty band and the skill
 * (AQ T3), and whether it chooses as the learner answers (AQ T6). Split from draws.js into its own chunk (loaded when a
 * draw opens) so the questions chunk keeps its 30 KB gzip budget.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Notice } from '../kit/ui';
import { kitClass } from '../kit/chrome-kit';
import {
	KIND_ADAPTIVE,
	KIND_RANDOM,
	MAX_COUNT,
	bandOf,
	countOf,
	sequentialOf,
} from './draws';

/**
 * The count field: commits on Enter or blur (1..200).
 *
 * @param {Object}   props          Props.
 * @param {number}   props.value    Count.
 * @param {Function} props.onCommit ( n ).
 * @param {string}   props.id       Input ID.
 * @return {Element} Input.
 */
function CountInput( { value, onCommit, id } ) {
	const [ draft, setDraft ] = useState( String( value ) );
	useEffect( () => setDraft( String( value ) ), [ value ] );
	const commit = () => {
		const n = countOf( draft );
		if ( null === n ) {
			setDraft( String( value ) );
			return;
		}
		setDraft( String( n ) );
		if ( n !== value ) {
			onCommit( n );
		}
	};
	return (
		<input
			id={ id }
			className={ kitClass( 'rooster-lms-input rl-qd-draw__count', {
				short: true,
			} ) }
			type="number"
			min="1"
			max={ MAX_COUNT }
			step="1"
			value={ draft }
			onChange={ ( e ) => setDraft( e.target.value ) }
			onBlur={ commit }
			onKeyDown={ ( e ) => {
				if ( 'Enter' === e.key ) {
					e.preventDefault();
					commit();
				}
			} }
		/>
	);
}

/**
 * AQ T3: the difficulty band (from / to; "Any" = open on that side).
 *
 * @param {Object}   props        Props.
 * @param {Object}   props.draw   The row.
 * @param {string}   props.id     The fields' ID prefix.
 * @param {Function} props.change ( fields, label ) saves.
 * @return {Element} Fields.
 */
function BandFields( { draw, id, change } ) {
	const levels = [ 1, 2, 3, 4, 5 ];
	const label = __( 'Change a question bank draw', 'rooster-lms' );
	const set = ( side, value ) => {
		const band = bandOf(
			'min' === side ? value : draw.min,
			'max' === side ? value : draw.max,
			side
		);
		if ( band.min !== draw.min || band.max !== draw.max ) {
			change( band, label );
		}
	};
	const options = ( any ) => [
		<option key="0" value="0">
			{ any }
		</option>,
		...levels.map( ( n ) => (
			<option key={ n } value={ String( n ) }>
				{ String( n ) }
			</option>
		) ),
	];
	return (
		<>
			<label className="rl-qd-draw__field" htmlFor={ id + '-min' }>
				<span className="rl-qd-draw__label">
					{ __( 'Difficulty from', 'rooster-lms' ) }
				</span>
				<select
					id={ id + '-min' }
					className={ kitClass( 'rooster-lms-select' ) }
					value={ String( draw.min || 0 ) }
					disabled={ ! draw.bank }
					onChange={ ( e ) => set( 'min', e.target.value ) }
				>
					{ options( __( 'Easiest (any)', 'rooster-lms' ) ) }
				</select>
			</label>
			<label className="rl-qd-draw__field" htmlFor={ id + '-max' }>
				<span className="rl-qd-draw__label">
					{ __( 'Difficulty to', 'rooster-lms' ) }
				</span>
				<select
					id={ id + '-max' }
					className={ kitClass( 'rooster-lms-select' ) }
					value={ String( draw.max || 0 ) }
					disabled={ ! draw.bank }
					onChange={ ( e ) => set( 'max', e.target.value ) }
				>
					{ options( __( 'Hardest (any)', 'rooster-lms' ) ) }
				</select>
			</label>
		</>
	);
}

/**
 * AQ T3: the skill scope (a skill and its sub-skills; "Any skill").
 *
 * @param {Object}   props        Props.
 * @param {Object}   props.draw   The row.
 * @param {string}   props.id     The fields' ID prefix.
 * @param {Function} props.change ( fields, label ) saves.
 * @param {Object}   props.store  createDraws().
 * @return {Element} Field.
 */
function SkillField( { draw, id, change, store } ) {
	const skills = store.skills() || [];
	const known = skills.some( ( s ) => s.id === draw.skill );
	return (
		<label className="rl-qd-draw__field" htmlFor={ id + '-skill' }>
			<span className="rl-qd-draw__label">
				{ __( 'Skill', 'rooster-lms' ) }
			</span>
			<select
				id={ id + '-skill' }
				className={ kitClass( 'rooster-lms-select' ) }
				value={ String( draw.skill || 0 ) }
				disabled={ ! draw.bank }
				onChange={ ( e ) =>
					change(
						{ skill: Number( e.target.value ) || 0 },
						__( 'Change a question bank draw', 'rooster-lms' )
					)
				}
			>
				<option value="0">{ __( 'Any skill', 'rooster-lms' ) }</option>
				{ draw.skill > 0 && ! known && (
					<option value={ String( draw.skill ) }>
						{ '#' + draw.skill }
					</option>
				) }
				{ skills.map( ( s ) => (
					<option key={ s.id } value={ String( s.id ) }>
						{ s.path }
					</option>
				) ) }
			</select>
		</label>
	);
}

/**
 * An opened draw: its bank, how many, which category.
 *
 * @param {Object} props       Props.
 * @param {Object} props.draw  The row.
 * @param {Object} props.store createDraws().
 * @param {Object} props.model The questions' model (the category names).
 * @return {Element} Body.
 */
export default function DrawBody( { draw, store, model } ) {
	const selectRef = useRef( null );
	useEffect( () => {
		store.loadBanks();
		store.loadSkills();
		if ( draw.draft && selectRef.current ) {
			selectRef.current.focus();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once per opening.
	}, [] );
	const banks = store.banks();
	const bank = ( banks || [] ).find(
		( b ) => Number( b.unit_id ) === draw.bank
	);
	const names = new Map(
		model.categories().map( ( c ) => [ Number( c.id ), c.name ] )
	);
	const id = 'rl-qd-draw-' + draw.key;
	const change = ( fields, label, toast = false ) =>
		store.set(
			store
				.all()
				.map( ( d ) =>
					d.key === draw.key ? { ...d, ...fields, draft: false } : d
				),
			label,
			toast
		);
	const changed = __( 'Change a question bank draw', 'rooster-lms' );
	// AQ T6: "Choose as the learner answers" for a quiz given one question at a time (or a draw that already does).
	const adaptive = KIND_ADAPTIVE === draw.kind;
	const sequential = sequentialOf( model );
	return (
		<div className="rl-qd-q__body rl-qd-draw__body">
			<p className="rl-cb-section__desc">
				{ adaptive
					? __(
							'Each attempt chooses up to this many questions from the bank (of one category, or of any; within a difficulty band and a skill with its sub-skills, when chosen) as the learner answers, one after another, after the quiz’s own questions; a question is never asked twice in one attempt, and going back is off.',
							'rooster-lms'
					  )
					: __(
							'Each attempt draws this many questions at random from the bank (of one category, or of any; within a difficulty band and a skill with its sub-skills, when chosen), after the quiz’s own questions; a question is never drawn twice in one attempt.',
							'rooster-lms'
					  ) }
			</p>
			{ adaptive && ! sequential && (
				<Notice tone="warning">
					{ __(
						'This quiz shows its questions all on one page: this draw is drawn at random when an attempt starts. Give one question at a time to choose as the learner answers.',
						'rooster-lms'
					) }
				</Notice>
			) }
			{ ! draw.available && (
				<Notice tone="warning">
					{ __(
						'This bank is no longer available: the draw adds no questions. Choose another bank or delete the draw.',
						'rooster-lms'
					) }
				</Notice>
			) }
			<div className="rl-qd-draw__fields">
				<label className="rl-qd-draw__field" htmlFor={ id + '-bank' }>
					<span className="rl-qd-draw__label">
						{ __( 'Question bank', 'rooster-lms' ) }
					</span>
					<select
						id={ id + '-bank' }
						ref={ selectRef }
						className={ kitClass( 'rooster-lms-select' ) }
						value={ String( draw.bank || 0 ) }
						onChange={ ( e ) => {
							const next = Number( e.target.value );
							const chosen = ( banks || [] ).find(
								( b ) => Number( b.unit_id ) === next
							);
							if ( ! next || ! chosen ) {
								return;
							}
							const keep = ( chosen.categories || [] ).some(
								( c ) =>
									Number( c.category_id ) === draw.category
							);
							change(
								{
									bank: next,
									title: String( chosen.title || '' ),
									available: true,
									category: keep ? draw.category : 0,
								},
								draw.draft
									? __(
											'Add a question bank draw',
											'rooster-lms'
									  )
									: changed,
								!! draw.draft
							);
						} }
					>
						{ ! draw.bank && (
							<option value="0">
								{ __( 'Choose a bank…', 'rooster-lms' ) }
							</option>
						) }
						{ draw.bank > 0 && ! bank && (
							<option value={ String( draw.bank ) }>
								{ draw.title }
							</option>
						) }
						{ ( banks || [] ).map( ( b ) => (
							<option
								key={ b.unit_id }
								value={ String( b.unit_id ) }
							>
								{ b.title +
									' (' +
									( Number( b.questions ) || 0 ) +
									')' }
							</option>
						) ) }
					</select>
				</label>
				<label className="rl-qd-draw__field" htmlFor={ id + '-count' }>
					<span className="rl-qd-draw__label">
						{ adaptive
							? __( 'At most', 'rooster-lms' )
							: __( 'Questions to draw', 'rooster-lms' ) }
					</span>
					<CountInput
						id={ id + '-count' }
						value={ draw.count }
						onCommit={ ( n ) =>
							draw.draft
								? store.local( draw.key, { count: n } )
								: change( { count: n }, changed )
						}
					/>
				</label>
				<label
					className="rl-qd-draw__field"
					htmlFor={ id + '-category' }
				>
					<span className="rl-qd-draw__label">
						{ __( 'Category', 'rooster-lms' ) }
					</span>
					<select
						id={ id + '-category' }
						className={ kitClass( 'rooster-lms-select' ) }
						value={ String( draw.category || 0 ) }
						disabled={ ! draw.bank }
						onChange={ ( e ) =>
							change(
								{ category: Number( e.target.value ) || 0 },
								changed
							)
						}
					>
						<option value="0">
							{ bank
								? sprintf(
										/* translators: %d: number of questions in the bank. */
										__(
											'Any category (%d)',
											'rooster-lms'
										),
										Number( bank.questions ) || 0
								  )
								: __( 'Any category', 'rooster-lms' ) }
						</option>
						{ draw.category > 0 &&
							! ( ( bank && bank.categories ) || [] ).some(
								( c ) =>
									Number( c.category_id ) === draw.category
							) && (
								<option value={ String( draw.category ) }>
									{ names.get( draw.category ) ||
										'#' + draw.category }
								</option>
							) }
						{ ( ( bank && bank.categories ) || [] )
							.filter( ( c ) => Number( c.category_id ) > 0 )
							.map( ( c ) => (
								<option
									key={ c.category_id }
									value={ String( c.category_id ) }
								>
									{ ( names.get( Number( c.category_id ) ) ||
										'#' + c.category_id ) +
										' (' +
										( Number( c.questions ) || 0 ) +
										')' }
								</option>
							) ) }
					</select>
				</label>
				<BandFields draw={ draw } id={ id } change={ change } />
				<SkillField
					draw={ draw }
					id={ id }
					change={ change }
					store={ store }
				/>
				{ ( sequential || adaptive ) && (
					<label
						className="rl-qd-draw__field rl-qd-draw__kind"
						htmlFor={ id + '-kind' }
					>
						<input
							id={ id + '-kind' }
							type="checkbox"
							checked={ adaptive }
							disabled={ ! draw.bank }
							onChange={ ( e ) =>
								change(
									{
										kind: e.target.checked
											? KIND_ADAPTIVE
											: KIND_RANDOM,
									},
									changed
								)
							}
						/>{ ' ' }
						<span className="rl-qd-draw__label">
							{ __(
								'Choose as the learner answers',
								'rooster-lms'
							) }
						</span>
					</label>
				) }
			</div>
			{ null === banks && ! store.error() && (
				<p className="rl-cb-muted">
					{ __( 'Loading the question banks…', 'rooster-lms' ) }
				</p>
			) }
			{ banks && ! banks.length && (
				<Notice tone="info">
					{ __(
						'There is no question bank you may draw from yet: make one in Question banks.',
						'rooster-lms'
					) }
				</Notice>
			) }
			<Notice tone="destructive">{ store.error() }</Notice>
		</div>
	);
}
