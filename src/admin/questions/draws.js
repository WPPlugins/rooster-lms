/**
 * A quiz's question bank draws in the questions list (owner 2026-10-20, QD item 5): rows after the quiz's own
 * questions — an attempt asks them after its own questions (Assessment\Banks::draw()), so they are listed there (where
 * between the questions a draw sits is the owner's later choice: no schema change). Each row names its bank (the
 * bank's title), how many questions it draws and from which category; opened, the three are edited in place. Every
 * change replaces the quiz's draws through R253 (PUT /quizzes/{unit}/draws, Banks::set_draws()) with its Undo (the
 * list before); a delete gets a toast with Undo. "+ Question Bank" and the "+" menu's "Question bank draw" add a draft
 * row, saved once its bank is chosen. The banks (titles, question counts per category) come from R252 (GET
 * /question-banks) when a draw is opened or added.
 *
 * AQ T3 (Adaptive Quiz plan §4.7): a draw may also keep to a difficulty band (from / to, 1–5, "Any" = open on that
 * side; a question without a difficulty counts as 3) and to a skill with its sub-skills ("3 easy + 5 medium + 2 hard from
 * Fractions" is three draws). The fields travel as difficulty_min, difficulty_max and skill_id, only when set: a field
 * the server or the payload leaves out is "any". The active skills (the picker) come from GET /skills?state=active when
 * a draw is opened, or at once when a draw already names a skill (its name in the row's summary).
 *
 * AQ T6 (Adaptive Quiz plan §4.6): a draw may "choose as the learner answers" (question_draws.kind 1, the growing
 * attempt): nothing is drawn at the start; each next question is chosen when the one before is answered, up to the
 * draw's count. The checkbox shows when the quiz gives one question at a time (the quiz's `delivery`, from the page's
 * quiz payload) or when the draw already chooses so; the field travels as `kind: 1`, only when set. Such a draw on a
 * quiz shown all on one page is drawn at random at the start (a notice says so).
 */
import {
	Suspense,
	lazy,
	useEffect,
	useReducer,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge, cx } from '../kit/ui';

/**
 * AQ T6: an opened draw's fields (draw-body.js), a chunk of their own (the course builder's questions chunk keeps its
 * 30 KB gzip budget, SB\BundleBudgetTest).
 */
const DrawBody = lazy( () =>
	import( /* webpackChunkName: "questions-draw-body" */ './draw-body' )
);

/** R252: the banks the user may draw from. */
export const BANKS_PATH = '/rooster-lms/v1/question-banks';

/** Most questions one draw takes (Banks::MAX_COUNT). */
export const MAX_COUNT = 200;

/** AQ T3: the active skills, in tree order (the skill picker). */
export const SKILLS_PATH = '/rooster-lms/v1/skills?state=active';

/** AQ T3: the authored difficulty scale (Banks::DIFFICULTY_MAX). */
export const DIFFICULTY_MAX = 5;

/** AQ T6: the draw kinds (Banks::KIND_RANDOM, Banks::KIND_ADAPTIVE). */
export const KIND_RANDOM = 0;

export const KIND_ADAPTIVE = 1;

/**
 * R253's path of a quiz's draws.
 *
 * @param {number} unit Quiz unit.
 * @return {string} Path.
 */
export function drawsPath( unit ) {
	return '/rooster-lms/v1/quizzes/' + unit + '/draws';
}

/**
 * The draws as R253 takes them (drafts without a bank stay here).
 *
 * @param {Array<Object>} items Draws.
 * @return {Array<Object>} {bank_unit_id, category_id, count}.
 */
export function wireOf( items ) {
	return items
		.filter( ( d ) => ! d.draft && d.bank > 0 )
		.map( ( d ) => {
			const out = {
				bank_unit_id: d.bank,
				category_id: d.category || 0,
				count: d.count,
			};
			// AQ T3: the band and the skill only when set (missing = any on the server).
			if ( d.min > 0 ) {
				out.difficulty_min = d.min;
			}
			if ( d.max > 0 ) {
				out.difficulty_max = d.max;
			}
			if ( d.skill > 0 ) {
				out.skill_id = d.skill;
			}
			// AQ T6: an adaptive draw (chosen as the learner answers).
			if ( KIND_ADAPTIVE === d.kind ) {
				out.kind = KIND_ADAPTIVE;
			}
			return out;
		} );
}

/**
 * AQ T3: a difficulty as a draw keeps it (0 = any, else 1..DIFFICULTY_MAX).
 *
 * @param {*} value Value.
 * @return {number} Difficulty.
 */
export function difficultyOf( value ) {
	const n = Math.round( Number( value ) );
	return Number.isFinite( n ) && n > 0 ? Math.min( DIFFICULTY_MAX, n ) : 0;
}

/**
 * AQ T3: a band after one side changed, kept in order (the other side follows when it would cross).
 *
 * @param {number} min     From (0 = any).
 * @param {number} max     To (0 = any).
 * @param {string} changed 'min' or 'max'.
 * @return {{min: number, max: number}} Band.
 */
export function bandOf( min, max, changed ) {
	const lo = difficultyOf( min );
	const hi = difficultyOf( max );
	if ( lo > 0 && hi > 0 && lo > hi ) {
		return 'min' === changed ? { min: lo, max: lo } : { min: hi, max: hi };
	}
	return { min: lo, max: hi };
}

/**
 * AQ T3: the band in words for the row's summary ('' = any difficulty).
 *
 * @param {number} min From (0 = any).
 * @param {number} max To (0 = any).
 * @return {string} Text.
 */
export function bandLabel( min, max ) {
	if ( min > 0 && max > 0 ) {
		return min === max
			? sprintf(
					/* translators: %d: a difficulty from 1 (easiest) to 5. */
					__( 'difficulty %d', 'rooster-lms' ),
					min
			  )
			: sprintf(
					/* translators: 1: lowest difficulty, 2: highest difficulty (1 easiest to 5). */
					__( 'difficulty %1$d–%2$d', 'rooster-lms' ),
					min,
					max
			  );
	}
	if ( min > 0 ) {
		return sprintf(
			/* translators: %d: a difficulty from 1 (easiest) to 5. */
			__( 'difficulty %d or harder', 'rooster-lms' ),
			min
		);
	}
	if ( max > 0 ) {
		return sprintf(
			/* translators: %d: a difficulty from 1 (easiest) to 5. */
			__( 'difficulty up to %d', 'rooster-lms' ),
			max
		);
	}
	return '';
}

/**
 * AQ T6: a draw's kind (KIND_ADAPTIVE for 1, else KIND_RANDOM).
 *
 * @param {*} value Value.
 * @return {number} Kind.
 */
export function kindOf( value ) {
	return KIND_ADAPTIVE === Number( value ) ? KIND_ADAPTIVE : KIND_RANDOM;
}

/**
 * AQ T6: whether the quiz gives one question at a time (its `delivery` in the page's quiz payload).
 *
 * @param {Object} model The questions' model.
 * @return {boolean} Sequential.
 */
export function sequentialOf( model ) {
	const quiz = ( model && model.quiz && model.quiz() ) || {};
	return 'sequential' === quiz.delivery;
}

/**
 * AQ T3: the fields of a draw's row from a server row or the payload (missing = any); AQ T6: its kind.
 *
 * @param {Object} row Row ({difficulty_min, difficulty_max, skill_id, kind}).
 * @return {{min: number, max: number, skill: number, kind: number}} Fields.
 */
function filtersOf( row ) {
	return {
		min: difficultyOf( row && row.difficulty_min ),
		max: difficultyOf( row && row.difficulty_max ),
		skill: Number( row && row.skill_id ) || 0,
		kind: kindOf( row && row.kind ),
	};
}

/**
 * A count as a draw takes it (1..MAX_COUNT), or null.
 *
 * @param {string|number} value Value.
 * @return {number|null} Count.
 */
export function countOf( value ) {
	const n = Math.round( Number( String( value ).trim() ) );
	if ( ! Number.isFinite( n ) || '' === String( value ).trim() ) {
		return null;
	}
	return Math.min( MAX_COUNT, Math.max( 1, n ) );
}

let drafts = 0;

/**
 * The store of a quiz's draws.
 *
 * @param {Object}   options          Options.
 * @param {number}   options.unit     Quiz unit.
 * @param {Array}    options.initial  The payload's draws ({id, bank, title, category, count, available}).
 * @param {Function} options.save     ( write ) → Promise<answer|null> (the saver).
 * @param {Function} options.get      ( path ) → Promise<answer> (a GET).
 * @param {string}   [options.tab]    The saver's tab.
 * @param {Function} [options.reload] () after "Take theirs".
 * @return {Object} Store.
 */
export function createDraws( {
	unit,
	initial = [],
	save,
	get,
	tab = 'questions',
	reload,
} ) {
	const state = {
		items: ( initial || [] ).map( ( d ) => ( {
			...d,
			...filtersOf( d ),
			key: 'd' + d.id,
		} ) ),
		banks: null,
		error: '',
		loading: false,
		skills: null,
		skillsLoading: false,
	};
	const titles = new Map();
	state.items.forEach( ( d ) => titles.set( d.bank, d.title ) );
	const listeners = new Set();
	const emit = () => listeners.forEach( ( fn ) => fn() );
	const path = drawsPath( unit );
	// R253 answers {items: [{id, bank_unit_id, category_id, count}]} in the order sent: the rows keep their keys.
	const fromServer = ( answer ) => {
		if ( ! answer || ! Array.isArray( answer.items ) ) {
			return;
		}
		const sent = state.items.filter( ( d ) => ! d.draft && d.bank > 0 );
		const open = state.items.filter( ( d ) => d.draft );
		const known = new Map( state.items.map( ( d ) => [ d.bank, d ] ) );
		state.items = answer.items
			.map( ( row, i ) => {
				const bank = Number( row.bank_unit_id );
				const was = known.get( bank );
				return {
					id: Number( row.id ),
					key: sent[ i ] ? sent[ i ].key : 'd' + row.id,
					bank,
					title: titles.get( bank ) || ( was && was.title ) || '',
					category: Number( row.category_id ) || 0,
					count: Number( row.count ) || 1,
					available: was ? false !== was.available : true,
					...filtersOf( row ),
				};
			} )
			.concat( open );
		emit();
	};
	const store = {
		all: () => state.items,
		banks: () => state.banks,
		error: () => state.error,
		/** AQ T3: the active skills ({id, name, path, depth}), null until loaded. */
		skills: () => state.skills,
		/** AQ T3: reads the active skills once. */
		loadSkills() {
			if ( state.skills || state.skillsLoading ) {
				return;
			}
			state.skillsLoading = true;
			Promise.resolve( get( SKILLS_PATH ) )
				.then(
					( answer ) => {
						state.skills = Array.isArray( answer && answer.items )
							? answer.items.map( ( s ) => ( {
									id: Number( s.id ),
									name: String( s.name || '' ),
									path: String( s.path || s.name || '' ),
									depth: Number( s.depth ) || 0,
							  } ) )
							: [];
					},
					() => {
						state.skills = [];
					}
				)
				.finally( () => {
					state.skillsLoading = false;
					emit();
				} );
		},
		subscribe( fn ) {
			listeners.add( fn );
			return () => listeners.delete( fn );
		},
		/** Reads the banks once (R252). */
		loadBanks() {
			if ( state.banks || state.loading ) {
				return;
			}
			state.loading = true;
			state.error = '';
			Promise.resolve( get( BANKS_PATH ) )
				.then(
					( answer ) => {
						state.banks = Array.isArray( answer && answer.items )
							? answer.items
							: [];
						state.banks.forEach( ( b ) =>
							titles.set(
								Number( b.unit_id ),
								String( b.title || '' )
							)
						);
						state.items = state.items.map( ( d ) =>
							d.title || ! titles.get( d.bank )
								? d
								: { ...d, title: titles.get( d.bank ) }
						);
					},
					( error ) => {
						state.error =
							( error && error.message ) ||
							__(
								'The question banks did not load.',
								'rooster-lms'
							);
					}
				)
				.finally( () => {
					state.loading = false;
					emit();
				} );
		},
		/**
		 * Adds a draft row (saved once its bank is chosen).
		 *
		 * @return {string} Its key.
		 */
		addDraft() {
			drafts += 1;
			const key = 'draft-' + drafts;
			state.items = state.items.concat( [
				{
					key,
					draft: true,
					bank: 0,
					title: '',
					category: 0,
					count: 5,
					available: true,
				},
			] );
			emit();
			store.loadBanks();
			return key;
		},
		/**
		 * Changes a row here only (a draft before its bank is chosen).
		 *
		 * @param {string} key    Row.
		 * @param {Object} fields Fields.
		 */
		local( key, fields ) {
			state.items = state.items.map( ( d ) =>
				d.key === key ? { ...d, ...fields } : d
			);
			emit();
		},
		/**
		 * Drops a draft.
		 *
		 * @param {string} key Row.
		 */
		dropDraft( key ) {
			state.items = state.items.filter( ( d ) => d.key !== key );
			emit();
		},
		/**
		 * Saves the draws as `next` (shown at once); Undo puts the list before back.
		 *
		 * @param {Array}   next  Rows (drafts included: they stay here).
		 * @param {string}  label What changed.
		 * @param {boolean} toast A toast with Undo (adds and deletes).
		 * @return {Promise<Object|null>} Answer.
		 */
		set( next, label, toast = false ) {
			const old = state.items;
			const before = wireOf( old );
			state.items = next;
			emit();
			return Promise.resolve(
				save( {
					label,
					method: 'PUT',
					path,
					data: { draws: wireOf( next ) },
					undo: { method: 'PUT', path, data: { draws: before } },
					coalesce: toast ? undefined : 'draws:' + unit,
					toast,
					tab,
					apply: fromServer,
					revert: fromServer,
				} )
			)
				.then( ( answer ) => {
					if ( null === answer && reload ) {
						reload();
					}
					return answer;
				} )
				.catch( () => {
					state.items = old;
					emit();
					return null;
				} );
		},
	};
	if ( state.items.some( ( d ) => d.skill > 0 ) ) {
		store.loadSkills();
	}
	return store;
}

/**
 * AQ T3: a skill's name among the loaded skills ('' when not loaded or not active).
 *
 * @param {Object} store createDraws().
 * @param {number} id    Skill.
 * @return {string} Name.
 */
function skillName( store, id ) {
	const found = ( store.skills() || [] ).find( ( s ) => s.id === id );
	return found ? found.name : '';
}

/**
 * The draws after the questions.
 *
 * @param {Object} props       Props.
 * @param {Object} props.store createDraws().
 * @param {Object} props.model The questions' model.
 * @return {Element|null} Draws.
 */
export function DrawList( { store, model } ) {
	const [ , bump ] = useReducer( ( x ) => x + 1, 0 );
	useEffect( () => store.subscribe( bump ), [ store ] );
	const [ open, setOpen ] = useState( () => new Set() );
	const items = store.all();
	if ( ! items.length ) {
		return null;
	}
	const names = new Map(
		model.categories().map( ( c ) => [ Number( c.id ), c.name ] )
	);
	const anyAdaptive = items.some( ( d ) => KIND_ADAPTIVE === d.kind );
	const toggle = ( key ) =>
		setOpen( ( s ) => {
			const next = new Set( s );
			if ( next.has( key ) ) {
				next.delete( key );
			} else {
				next.add( key );
			}
			return next;
		} );
	return (
		<div className="rl-qd-draws">
			<p className="rl-qd-draws__head">
				<strong>{ __( 'Question bank draws', 'rooster-lms' ) }</strong>{ ' ' }
				<span className="rl-cb-muted">
					{ anyAdaptive
						? __(
								'Drawn at random for each attempt, or chosen as the learner answers, after the quiz’s own questions.',
								'rooster-lms'
						  )
						: __(
								'Drawn at random for each attempt, after the quiz’s own questions.',
								'rooster-lms'
						  ) }
				</span>
			</p>
			{ items.map( ( draw ) => {
				const isOpen = open.has( draw.key ) || !! draw.draft;
				const title =
					draw.draft && ! draw.bank
						? __( 'New question bank draw', 'rooster-lms' )
						: draw.title ||
						  sprintf(
								/* translators: %d: bank unit ID. */
								__( 'Bank #%d', 'rooster-lms' ),
								draw.bank
						  );
				const band = bandLabel( draw.min || 0, draw.max || 0 );
				const skill =
					draw.skill > 0
						? skillName( store, draw.skill ) || '#' + draw.skill
						: '';
				const summary =
					( KIND_ADAPTIVE === draw.kind
						? sprintf(
								/* translators: %d: the most questions an adaptive draw asks. */
								_n(
									'up to %d question, chosen as the learner answers',
									'up to %d questions, chosen as the learner answers',
									draw.count,
									'rooster-lms'
								),
								draw.count
						  )
						: sprintf(
								/* translators: %d: number of questions drawn. */
								_n(
									'%d question',
									'%d questions',
									draw.count,
									'rooster-lms'
								),
								draw.count
						  ) ) +
					' · ' +
					( draw.category
						? names.get( draw.category ) || '#' + draw.category
						: __( 'any category', 'rooster-lms' ) ) +
					( band ? ' · ' + band : '' ) +
					( skill ? ' · ' + skill : '' );
				return (
					<div
						key={ draw.key }
						className={ cx(
							'rl-qd-q',
							'rl-qd-draw',
							isOpen && 'is-open',
							! draw.available && 'is-unavailable'
						) }
						data-draw={ draw.key }
					>
						<div className="rl-qd-q__line">
							<span className="rl-qd-q__n" aria-hidden="true">
								<svg
									viewBox="0 0 24 24"
									width="16"
									height="16"
									focusable="false"
								>
									<path
										d="M4 7c0-1.7 3.6-3 8-3s8 1.3 8 3-3.6 3-8 3-8-1.3-8-3Zm0 0v5c0 1.7 3.6 3 8 3s8-1.3 8-3V7m-16 5v5c0 1.7 3.6 3 8 3s8-1.3 8-3v-5"
										fill="none"
										stroke="currentColor"
										strokeWidth="1.6"
									/>
								</svg>
							</span>
							<button
								type="button"
								className="rl-qd-q__text"
								aria-expanded={ isOpen }
								onClick={ () =>
									! draw.draft && toggle( draw.key )
								}
							>
								<span className="rl-qd-q__label">
									<span className="screen-reader-text">
										{ __(
											'Question bank draw:',
											'rooster-lms'
										) }{ ' ' }
									</span>
									{ title }
								</span>
							</button>
							<span className="rl-qd-draw__meta">
								{ summary }
							</span>
							<Badge className="rl-qd-q__type" tone="primary">
								{ __( 'Question bank', 'rooster-lms' ) }
							</Badge>
							<span className="rl-qd-q__tools">
								<button
									type="button"
									className="rl-qd-q__tool is-danger"
									aria-label={ sprintf(
										/* translators: %s: bank title. */
										__(
											'Delete the draw from %s',
											'rooster-lms'
										),
										title
									) }
									title={ __( 'Delete', 'rooster-lms' ) }
									onClick={ () =>
										draw.draft
											? store.dropDraft( draw.key )
											: store.set(
													store
														.all()
														.filter(
															( d ) =>
																d.key !==
																draw.key
														),
													__(
														'Delete a question bank draw',
														'rooster-lms'
													),
													true
											  )
									}
								>
									<svg
										viewBox="0 0 24 24"
										width="16"
										height="16"
										aria-hidden="true"
										focusable="false"
									>
										<path
											d="M4 7h16M10 11v6M14 11v6M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2l1-12M9 7V4h6v3"
											fill="none"
											stroke="currentColor"
											strokeWidth="2"
											strokeLinecap="round"
											strokeLinejoin="round"
										/>
									</svg>
								</button>
							</span>
						</div>
						{ isOpen && (
							<Suspense fallback={ null }>
								<DrawBody
									draw={ draw }
									store={ store }
									model={ model }
								/>
							</Suspense>
						) }
					</div>
				);
			} ) }
		</div>
	);
}
