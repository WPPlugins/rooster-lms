/**
 * The Q&A tab (lazy chunk course-builder-moderation; W2 cb3, COURSE-BUILDER-PLAN §5.1, MA §4.7): the course's Q&A
 * mode, the learners' questions by lesson (curriculum order) with the filters Waiting / Unanswered / Hidden / All and
 * a lesson filter, and per question Approve / Hide / Show / Pin / Trash and its replies (Approve / Hide / Mark as the
 * answer / Trash, and a reply as staff). Every step saves at once through R231–R234 with Undo (a posted reply is
 * removed with its own Trash). Keys on a focused question: ↑ / ↓ (j / k) move, A approve, H hide or show, P pin,
 * Enter open the replies, Delete to the trash.
 */
import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { RichTextField } from '../../kit/rich-text';
import { Badge, Button, cx } from '../../kit/ui';
import { Empty } from '../../kit/frame';
import {
	Chips,
	Html,
	ModeField,
	MoreNote,
	cardKeys,
	changeItem,
	moveCount,
	when,
} from './moderation';
import { kitClass } from '../../kit/chrome-kit';

/**
 * Whether a question is waiting for the staff: itself or one of its replies held.
 *
 * @param {Object} q Question.
 * @return {boolean} Waiting.
 */
export function isWaiting( q ) {
	return 'pending' === q.state || q.waiting_replies > 0;
}

/**
 * Whether a question has no answer yet: no visible reply and none marked as the answer.
 *
 * @param {Object} q Question.
 * @return {boolean} Unanswered.
 */
export function isUnanswered( q ) {
	return ! q.answered && ! q.reply_count && 'hidden' !== q.state;
}

/**
 * The questions a filter shows, grouped by lesson in the curriculum's order (lessons without questions left out;
 * questions of lessons no longer in the course last).
 *
 * @param {Array}  items   Questions.
 * @param {Array}  lessons [{unit_id, title}].
 * @param {string} filter  waiting | unanswered | hidden | all.
 * @param {number} unit    Lesson (0 = every lesson).
 * @return {Array} [{unit_id, title, items}].
 */
export function groupQuestions( items, lessons, filter, unit ) {
	const keep = ( q ) => {
		if ( unit && q.unit_id !== unit ) {
			return false;
		}
		switch ( filter ) {
			case 'waiting':
				return isWaiting( q );
			case 'unanswered':
				return isUnanswered( q );
			case 'hidden':
				return 'hidden' === q.state;
			default:
				return true;
		}
	};
	const by = new Map();
	( items || [] ).filter( keep ).forEach( ( q ) => {
		if ( ! by.has( q.unit_id ) ) {
			by.set( q.unit_id, [] );
		}
		by.get( q.unit_id ).push( q );
	} );
	const out = [];
	( lessons || [] ).forEach( ( l ) => {
		if ( by.has( l.unit_id ) ) {
			out.push( { ...l, items: by.get( l.unit_id ) } );
			by.delete( l.unit_id );
		}
	} );
	by.forEach( ( list, id ) =>
		out.push( {
			unit_id: id,
			title: __( 'A lesson no longer in the course', 'rooster-lms' ),
			items: list,
		} )
	);
	return out;
}

/**
 * The tab's data with a question changed (counts follow its state).
 *
 * @param {Object} data    Tab data.
 * @param {number} id      Question.
 * @param {Object} changes Changes.
 * @return {Object} Data.
 */
export function withQuestion( data, id, changes ) {
	const q = ( data.items || [] ).find( ( x ) => x.id === id );
	if ( ! q ) {
		return data;
	}
	let items = changeItem( data.items, id, changes );
	if ( 'trashed' === changes.state ) {
		items = items.filter( ( x ) => x.id !== id );
	}
	return {
		...data,
		items,
		counts: changes.state
			? moveCount( data.counts, q.state, changes.state )
			: data.counts,
	};
}

/**
 * State words.
 *
 * @return {Object} slug → label.
 */
function stateLabels() {
	return {
		visible: __( 'Visible', 'rooster-lms' ),
		pending: __( 'Waiting', 'rooster-lms' ),
		hidden: __( 'Hidden', 'rooster-lms' ),
		trashed: __( 'In the trash', 'rooster-lms' ),
		external: __( 'From the provider', 'rooster-lms' ),
	};
}

const TONE = {
	visible: 'success',
	pending: 'warning',
	hidden: 'secondary',
	trashed: 'secondary',
	external: 'info',
};

/**
 * One question with its replies.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.api      CourseBuilderApi.
 * @param {Object}   props.q        Question.
 * @param {Function} props.onChange ( id, changes ) the question changed (saved).
 * @return {Element} Card.
 */
function Question( { api, q, onChange } ) {
	const [ open, setOpen ] = useState( false );
	const [ thread, setThread ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ draftKey, setDraftKey ] = useState( 0 );
	const draft = useRef( '' );
	const labels = stateLabels();
	const path = ( id ) => '/rooster-lms/v1/discussions/' + id;
	const external = 'external' === q.state;

	const loadThread = () => {
		setError( '' );
		return api.rest( path( q.id ) ).then(
			( t ) => setThread( t ),
			( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The replies did not load.', 'rooster-lms' )
				)
		);
	};
	const toggle = () => {
		const next = ! open;
		setOpen( next );
		if ( next && ! thread ) {
			loadThread();
		}
	};
	// A step on the question (state, pin) with its Undo.
	const step = ( changes, old, label, destructive ) => {
		onChange( q.id, changes );
		api.say( label );
		return api
			.save( {
				label,
				method: 'PATCH',
				path: path( q.id ),
				data: changes,
				undo: { method: 'PATCH', path: path( q.id ), data: old },
				// A trashed question left the list: the tab reloads to show it again.
				revert: () =>
					'trashed' === changes.state
						? api.load( 'qa', true ).catch( () => {} )
						: onChange( q.id, old ),
				toast: !! destructive,
			} )
			.catch( () =>
				'trashed' === changes.state
					? api.load( 'qa', true ).catch( () => {} )
					: onChange( q.id, old )
			);
	};
	// A step on a reply, kept in the thread.
	const setReply = ( r, changes, old, label, destructive ) => {
		const put = ( c ) =>
			setThread( ( t ) =>
				t
					? {
							...t,
							replies:
								'trashed' === c.state
									? t.replies.filter( ( x ) => x.id !== r.id )
									: changeItem( t.replies, r.id, c ),
					  }
					: t
			);
		put( changes );
		api.say( label );
		return api
			.save( {
				label,
				method: 'PATCH',
				path: path( r.id ),
				data: changes,
				undo: { method: 'PATCH', path: path( r.id ), data: old },
				revert: () => loadThread(),
				apply: () => {
					if ( undefined !== changes.state ) {
						loadThread();
					}
				},
				toast: !! destructive,
			} )
			.catch( () => loadThread() );
	};
	const post = () => {
		const body = String( draft.current || '' ).trim();
		if ( ! body ) {
			return;
		}
		setBusy( true );
		api.save( {
			label: __( 'Reply as staff', 'rooster-lms' ),
			method: 'POST',
			path: '/rooster-lms/v1/courses/' + api.course.id + '/discussions',
			data: { parent_id: q.id, body },
		} ).then(
			( row ) => {
				setBusy( false );
				draft.current = '';
				setDraftKey( ( k ) => k + 1 );
				setThread( ( t ) =>
					t ? { ...t, replies: [ ...t.replies, row ] } : t
				);
				onChange( q.id, {
					reply_count: q.reply_count + 1,
				} );
				api.say( __( 'Your reply is posted.', 'rooster-lms' ) );
			},
			() => setBusy( false )
		);
	};

	return (
		// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- the card's moderation keys.
		<li
			className={ cx(
				'rl-cb-card',
				'is-' + q.state,
				q.pinned && 'is-pinned'
			) }
			// eslint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- a card is a keyboard stop for its keys.
			tabIndex={ 0 }
			data-question={ q.id }
			aria-keyshortcuts="A H P Enter Delete"
			onKeyDown={ ( e ) =>
				! external &&
				cardKeys( e, {
					a: () =>
						'pending' === q.state &&
						step(
							{ state: 'visible' },
							{ state: q.state },
							__( 'Approve the question', 'rooster-lms' )
						),
					h: () =>
						step(
							{
								state:
									'hidden' === q.state ? 'visible' : 'hidden',
							},
							{ state: q.state },
							'hidden' === q.state
								? __( 'Show the question', 'rooster-lms' )
								: __( 'Hide the question', 'rooster-lms' ),
							'hidden' !== q.state
						),
					p: () =>
						step(
							{ pinned: ! q.pinned },
							{ pinned: q.pinned },
							q.pinned
								? __( 'Unpin the question', 'rooster-lms' )
								: __( 'Pin the question', 'rooster-lms' )
						),
					Enter: toggle,
					Delete: () =>
						step(
							{ state: 'trashed' },
							{ state: q.state },
							__(
								'Move the question to the trash',
								'rooster-lms'
							),
							true
						),
				} )
			}
		>
			<div className="rl-cb-card__head">
				<Badge tone={ TONE[ q.state ] }>
					{ labels[ q.state ] || q.state }
				</Badge>
				{ q.pinned && (
					<Badge tone="info">
						{ __( 'Pinned at the top', 'rooster-lms' ) }
					</Badge>
				) }
				{ q.private && (
					<Badge tone="secondary">
						{ __( 'Private', 'rooster-lms' ) }
					</Badge>
				) }
				{ q.answered && (
					<Badge tone="success">
						{ __( 'Has an answer', 'rooster-lms' ) }
					</Badge>
				) }
				{ q.waiting_replies > 0 && (
					<Badge tone="warning">
						{ sprintf(
							/* translators: %d: replies waiting for approval. */
							_n(
								'%d reply waiting',
								'%d replies waiting',
								q.waiting_replies,
								'rooster-lms'
							),
							q.waiting_replies
						) }
					</Badge>
				) }
			</div>
			<p className="rl-cb-card__meta">
				{ q.author } · { when( q.created_at, api.boot.time ) }
			</p>
			<Html html={ q.body } />
			<div className="rl-cb-card__actions">
				{ ! external && 'pending' === q.state && (
					<Button
						size="sm"
						variant="primary"
						onClick={ () =>
							step(
								{ state: 'visible' },
								{ state: q.state },
								__( 'Approve the question', 'rooster-lms' )
							)
						}
					>
						{ __( 'Approve', 'rooster-lms' ) }
					</Button>
				) }
				{ ! external && (
					<Button
						size="sm"
						variant="outline"
						onClick={ () =>
							step(
								{
									state:
										'hidden' === q.state
											? 'visible'
											: 'hidden',
								},
								{ state: q.state },
								'hidden' === q.state
									? __( 'Show the question', 'rooster-lms' )
									: __( 'Hide the question', 'rooster-lms' ),
								'hidden' !== q.state
							)
						}
					>
						{ 'hidden' === q.state
							? __( 'Show', 'rooster-lms' )
							: __( 'Hide', 'rooster-lms' ) }
					</Button>
				) }
				{ ! external && (
					<Button
						size="sm"
						variant="ghost"
						aria-pressed={ q.pinned }
						onClick={ () =>
							step(
								{ pinned: ! q.pinned },
								{ pinned: q.pinned },
								q.pinned
									? __( 'Unpin the question', 'rooster-lms' )
									: __( 'Pin the question', 'rooster-lms' )
							)
						}
					>
						{ q.pinned
							? __( 'Unpin', 'rooster-lms' )
							: __( 'Pin', 'rooster-lms' ) }
					</Button>
				) }
				<Button
					size="sm"
					variant="ghost"
					aria-expanded={ open }
					onClick={ toggle }
				>
					{ sprintf(
						/* translators: %d: replies. */
						_n(
							'%d reply',
							'%d replies',
							q.reply_count,
							'rooster-lms'
						),
						q.reply_count
					) }
				</Button>
				{ ! external && (
					<Button
						size="sm"
						variant="ghost"
						onClick={ () =>
							step(
								{ state: 'trashed' },
								{ state: q.state },
								__(
									'Move the question to the trash',
									'rooster-lms'
								),
								true
							)
						}
					>
						{ __( 'Trash', 'rooster-lms' ) }
					</Button>
				) }
			</div>
			{ open && (
				<div className="rl-cb-thread">
					{ error && (
						<p className="rl-cb-thread__error" role="alert">
							{ error }{ ' ' }
							<button
								type="button"
								className="rl-ob-link"
								onClick={ loadThread }
							>
								{ __( 'Try again', 'rooster-lms' ) }
							</button>
						</p>
					) }
					{ ! thread && ! error && (
						<p className="rl-cb-thread__loading" role="status">
							{ __( 'Loading…', 'rooster-lms' ) }
						</p>
					) }
					{ thread && (
						<ul
							className="rl-cb-thread__list"
							aria-label={ __( 'Replies', 'rooster-lms' ) }
						>
							{ thread.replies.map( ( r ) => (
								<li
									key={ r.id }
									className={ cx(
										'rl-cb-reply',
										'is-' + r.state,
										r.is_answer && 'is-answer'
									) }
								>
									<p className="rl-cb-card__meta">
										{ r.author ||
											__(
												'Former learner',
												'rooster-lms'
											) }{ ' ' }
										·{ ' ' }
										{ when( r.created_at, api.boot.time ) }{ ' ' }
										{ 'visible' !== r.state && (
											<Badge tone={ TONE[ r.state ] }>
												{ labels[ r.state ] || r.state }
											</Badge>
										) }{ ' ' }
										{ r.is_answer && (
											<Badge tone="success">
												{ __(
													'The answer',
													'rooster-lms'
												) }
											</Badge>
										) }
									</p>
									<Html html={ r.body } />
									{ ! external && (
										<div className="rl-cb-card__actions">
											{ 'pending' === r.state && (
												<Button
													size="sm"
													variant="primary"
													onClick={ () =>
														setReply(
															r,
															{
																state: 'visible',
															},
															{ state: r.state },
															__(
																'Approve the reply',
																'rooster-lms'
															)
														)
													}
												>
													{ __(
														'Approve',
														'rooster-lms'
													) }
												</Button>
											) }
											<Button
												size="sm"
												variant="outline"
												onClick={ () =>
													setReply(
														r,
														{
															state:
																'hidden' ===
																r.state
																	? 'visible'
																	: 'hidden',
														},
														{ state: r.state },
														'hidden' === r.state
															? __(
																	'Show the reply',
																	'rooster-lms'
															  )
															: __(
																	'Hide the reply',
																	'rooster-lms'
															  ),
														'hidden' !== r.state
													)
												}
											>
												{ 'hidden' === r.state
													? __(
															'Show',
															'rooster-lms'
													  )
													: __(
															'Hide',
															'rooster-lms'
													  ) }
											</Button>
											<Button
												size="sm"
												variant="ghost"
												aria-pressed={ !! r.is_answer }
												onClick={ () => {
													setReply(
														r,
														{
															is_answer:
																! r.is_answer,
														},
														{
															is_answer:
																!! r.is_answer,
														},
														r.is_answer
															? __(
																	'Unmark the answer',
																	'rooster-lms'
															  )
															: __(
																	'Mark as the answer',
																	'rooster-lms'
															  )
													);
													onChange( q.id, {
														answered: ! r.is_answer,
													} );
												} }
											>
												{ r.is_answer
													? __(
															'Not the answer',
															'rooster-lms'
													  )
													: __(
															'Mark as the answer',
															'rooster-lms'
													  ) }
											</Button>
											<Button
												size="sm"
												variant="ghost"
												onClick={ () =>
													setReply(
														r,
														{ state: 'trashed' },
														{ state: r.state },
														__(
															'Move the reply to the trash',
															'rooster-lms'
														),
														true
													)
												}
											>
												{ __( 'Trash', 'rooster-lms' ) }
											</Button>
										</div>
									) }
								</li>
							) ) }
						</ul>
					) }
					{ thread && ! external && (
						<div className="rl-cb-compose">
							<RichTextField
								key={ draftKey }
								label={ __( 'Reply as staff', 'rooster-lms' ) }
								name={ 'qa-reply-' + q.id }
								stacked
								value=""
								minRows={ 6 }
								onCommit={ ( html ) => {
									draft.current = html;
								} }
							/>
							<Button
								size="sm"
								variant="primary"
								disabled={ busy }
								// The editor commits its text on blur, before this click.
								onClick={ post }
							>
								{ __( 'Post reply', 'rooster-lms' ) }
							</Button>
						</div>
					) }
				</div>
			) }
		</li>
	);
}

/**
 * The tab.
 *
 * @param {Object} props        Props.
 * @param {Object} props.api    CourseBuilderApi.
 * @param {Object} props.answer TabAnswer ({data: {mode, site_on, site_mode, counts, items, lessons, …}}).
 * @return {Element} Tab.
 */
export default function QaTab( { api, answer } ) {
	const d = answer.data || {};
	const items = d.items || [];
	const [ filter, setFilter ] = useState(
		items.some( isWaiting ) ? 'waiting' : 'all'
	);
	const [ unit, setUnit ] = useState( 0 );
	const onChange = ( id, changes ) =>
		api.patchData( 'qa', ( x ) => withQuestion( x, id, changes ) );
	const modes = {
		1: __( 'Off', 'rooster-lms' ),
		2: __( 'Open: questions show at once', 'rooster-lms' ),
		3: __( 'A learner’s first question waits for approval', 'rooster-lms' ),
		4: __( 'Every question waits for approval', 'rooster-lms' ),
		5: __(
			'Instructor-led: the staff start the questions, learners reply',
			'rooster-lms'
		),
	};
	const siteWord = d.site_on
		? modes[ d.site_mode ] || ''
		: __( 'Q&A is off on this site', 'rooster-lms' );
	const groups = groupQuestions( items, d.lessons, filter, unit );
	const chips = [
		{
			key: 'waiting',
			label: __( 'Waiting', 'rooster-lms' ),
			count: items.filter( isWaiting ).length,
		},
		{
			key: 'unanswered',
			label: __( 'Unanswered', 'rooster-lms' ),
			count: items.filter( isUnanswered ).length,
		},
		{
			key: 'hidden',
			label: __( 'Hidden', 'rooster-lms' ),
			count: items.filter( ( q ) => 'hidden' === q.state ).length,
		},
		{ key: 'all', label: __( 'All', 'rooster-lms' ), count: items.length },
	];
	const withQuestions = ( d.lessons || [] ).filter( ( l ) =>
		items.some( ( q ) => q.unit_id === l.unit_id )
	);

	return (
		<section
			className="rl-cb-section rl-cb-qa"
			aria-labelledby="rl-cb-qa-title"
		>
			<h2 className="rl-cb-section__title" id="rl-cb-qa-title">
				{ __( 'Questions and answers', 'rooster-lms' ) }
			</h2>
			<ModeField
				api={ api }
				tab="qa"
				field="qa_mode"
				value={ d.mode || 0 }
				label={ __( 'Questions in the lessons', 'rooster-lms' ) }
				help={ __(
					'Learners ask in each lesson; you and the course’s staff answer here or in the lesson.',
					'rooster-lms'
				) }
				options={ [
					{
						value: 0,
						label: sprintf(
							/* translators: %s: the site's setting. */
							__( 'As the site’s setting (%s)', 'rooster-lms' ),
							siteWord
						),
					},
					...[ 1, 2, 3, 4, 5 ].map( ( m ) => ( {
						value: m,
						label: modes[ m ],
					} ) ),
				] }
			/>
			<div className="rl-cb-filters">
				<Chips
					label={ __( 'Show questions', 'rooster-lms' ) }
					items={ chips }
					current={ filter }
					onSelect={ setFilter }
				/>
				{ withQuestions.length > 1 && (
					<label
						className="rl-cb-lesson-filter"
						htmlFor="rl-cb-qa-lesson"
					>
						<span>{ __( 'Lesson', 'rooster-lms' ) }</span>
						<select
							id="rl-cb-qa-lesson"
							className={ kitClass( 'rooster-lms-select' ) }
							data-rl-native=""
							value={ unit }
							onChange={ ( e ) =>
								setUnit( Number( e.target.value ) || 0 )
							}
						>
							<option value={ 0 }>
								{ __( 'Every lesson', 'rooster-lms' ) }
							</option>
							{ withQuestions.map( ( l ) => (
								<option key={ l.unit_id } value={ l.unit_id }>
									{ l.title }
								</option>
							) ) }
						</select>
					</label>
				) }
			</div>
			{ ! groups.length ? (
				<Empty
					title={
						items.length
							? __( 'No questions here', 'rooster-lms' )
							: __( 'No questions yet', 'rooster-lms' )
					}
					text={
						items.length
							? __( 'Pick another filter above.', 'rooster-lms' )
							: __(
									'Learners’ questions in this course’s lessons show here, by lesson, the waiting ones first.',
									'rooster-lms'
							  )
					}
				/>
			) : (
				groups.map( ( g ) => (
					<div className="rl-cb-qa__lesson" key={ g.unit_id }>
						<h3 className="rl-cb-qa__lesson-title">
							{ g.title }{ ' ' }
							<span className="rl-cb-section__count">
								{ g.items.length }
							</span>
						</h3>
						<ul className="rl-cb-cards" aria-label={ g.title }>
							{ g.items.map( ( q ) => (
								<Question
									key={ q.id }
									api={ api }
									q={ q }
									onChange={ onChange }
								/>
							) ) }
						</ul>
					</div>
				) )
			) }
			<MoreNote
				shown={ items.length }
				total={ d.total || 0 }
				url={ d.moderation_url }
			/>
		</section>
	);
}
