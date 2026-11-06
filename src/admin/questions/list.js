/**
 * The questions as a list (owner 2026-10-20: "the UI we compete with" — MasterStudy's quiz editor): each question one
 * line — its number, its full text and its type as a badge, delete and expand on the right, a drag handle — and one
 * or more open INLINE (an accordion): the type, the text, required and the category, the answers editable in place
 * (Answer key), then Scoring, Images and hint, Explanation, Metadata (AQ T1) and Advanced one click below. A round "+" between two
 * questions (owner 2026-10-20) adds one there: the types the quiz takes, and "Question bank draw" where the quiz
 * draws (its draws are asked after its own questions); "+ Question ▾" and "+ Question Bank" at the end. The new
 * question opens. Every change saves itself through `writes` (writes.js) with Undo.
 * The Designer's quiz pane shows it (course-builder/lesson/questions.js); the questions page offers it beside its
 * table (List / Table).
 */
import { useEffect, useReducer, useRef, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { SortableList, moveItem } from '../kit/reorder-list';
import { Menu } from '../kit/menu';
import { Badge, Button, Empty, cx } from '../kit/ui';
import { TYPES, typeLabel } from './helpers';
import { neighbours, plainText } from './writes';
import { AnsweredNote, DeleteAnswered } from './answered';
import { PreviewDialog } from './preview';
import {
	AdvancedSection,
	ExplanationSection,
	KeySection,
	MediaSection,
	QuestionSection,
	ScoringSection,
} from './sections';
import { MetadataSection, SuspendedNote } from './metadata';

/** The parts below a question's answers. */
const MORE = [
	{
		key: 'scoring',
		label: () => __( 'Scoring', 'rooster-lms' ),
		Part: ScoringSection,
	},
	{
		key: 'media',
		label: () => __( 'Images and hint', 'rooster-lms' ),
		Part: MediaSection,
	},
	{
		key: 'explanation',
		label: () => __( 'Explanation', 'rooster-lms' ),
		Part: ExplanationSection,
	},
	// AQ T1 (plan §4.3): expected time, variant family, a new calibration, Pro's extra fields.
	{
		key: 'metadata',
		label: () => __( 'Metadata', 'rooster-lms' ),
		Part: MetadataSection,
	},
	{
		key: 'advanced',
		label: () => __( 'Advanced', 'rooster-lms' ),
		Part: AdvancedSection,
	},
];

/**
 * The tone of a type's badge (the table's colours: choices, typed, matching, essay, rating).
 *
 * @param {string} type Type slug.
 * @return {string} Tone.
 */
export function typeTone( type ) {
	if ( [ 'single', 'multiple', 'truefalse' ].includes( type ) ) {
		return 'info';
	}
	if ( [ 'gaps', 'short' ].includes( type ) ) {
		return 'success';
	}
	if ( [ 'order', 'match', 'hotspot', 'label', 'mark' ].includes( type ) ) {
		return 'warning';
	}
	if ( 'h5p' === type ) {
		return 'primary';
	}
	return 'rating' === type ? 'primary' : 'secondary';
}

/**
 * The menu of the types a quiz takes (the rating only in a survey).
 *
 * @param {boolean}  survey Whether the quiz is a survey.
 * @param {Function} run    ( type ).
 * @return {Array<Object>} Menu items.
 */
export function typeItems( survey, run ) {
	const items = TYPES.filter( ( t ) => 'rating' !== t || survey ).map(
		( t ) => ( {
			id: 'add-' + t,
			label: typeLabel( t ),
			section: 'types',
			run: () => run( t ),
		} )
	);
	// QT S8 (N5): the Numeric preset: a short answer with a number (value, tolerance), a unit and a slider.
	items.push( {
		id: 'add-numeric',
		label: __( 'Numeric', 'rooster-lms' ),
		section: 'types',
		run: () =>
			run( 'short', {
				attrs: { number: { value: 0, tolerance: 0 }, answers: [] },
			} ),
	} );
	// QT S9: sort into groups (a matching question whose items share groups) and, in surveys, the recommend score.
	items.push( {
		id: 'add-groups',
		label: __( 'Sort into groups', 'rooster-lms' ),
		section: 'types',
		run: () => run( 'match', { attrs: { many: true } } ),
	} );
	if ( survey ) {
		items.push( {
			id: 'add-nps',
			label: __( 'Recommend score (NPS)', 'rooster-lms' ),
			section: 'types',
			run: () =>
				run( 'rating', {
					attrs: {
						nps: true,
						scale: { min: 0, max: 10 },
						lowLabel: __( 'Not at all likely', 'rooster-lms' ),
						highLabel: __( 'Extremely likely', 'rooster-lms' ),
					},
				} ),
		} );
	}
	return items;
}

/**
 * The interactive types' menu while the catalogue loads (owner 2026-10-22): a spinner line and placeholder rows, so
 * the new menu shows at once.
 *
 * @return {Array<Object>} Menu items.
 */
export function h5pLoading() {
	return [
		{
			id: 'add-h5p-loading',
			label: __(
				'Loading the interactive (H5P) question types…',
				'rooster-lms'
			),
			section: 'h5p',
			loading: true,
			disabled: true,
			run: () => {},
		},
		...[ '72%', '58%', '66%' ].map( ( width, i ) => ( {
			id: 'add-h5p-skeleton-' + i,
			label: '',
			section: 'h5p',
			skeleton: width,
			disabled: true,
			run: () => {},
		} ) ),
	];
}

/**
 * QT S11: the menu of the catalogue's question types (installed ones run; the others say so), or one disabled line
 * when there is none.
 *
 * @param {Array<Object>} list The catalogue's list A.
 * @param {Function}      run  ( entry ).
 * @return {Array<Object>} Menu items.
 */
export function h5pItems( list, run ) {
	if ( ! list || ! list.length ) {
		return [
			{
				id: 'add-h5p-none',
				label: __(
					'No interactive question type is installed.',
					'rooster-lms'
				),
				section: 'h5p',
				disabled: true,
				run: () => {},
			},
		];
	}
	// Owner 2026-10-22: the installed types first; a missing one leads to where it is installed (Settings →
	// Integrations, its field marked), not a dead "(not installed)" line.
	const installed = list.filter( ( entry ) => entry.installed );
	const missing = list.filter( ( entry ) => ! entry.installed );
	return [
		...installed.map( ( entry ) => ( {
			id: 'add-h5p-' + entry.name,
			label: entry.title,
			section: 'h5p',
			run: () => run( entry ),
		} ) ),
		...missing.map( ( entry ) => ( {
			id: 'add-h5p-' + entry.name,
			label: entry.title,
			note: entry.get
				? __( 'Not installed yet: see how to add it', 'rooster-lms' )
				: __(
						'Not installed yet: an administrator adds it in Settings → Integrations',
						'rooster-lms'
				  ),
			section: 'h5p-missing',
			disabled: ! entry.get,
			run: () => {
				if ( entry.get ) {
					window.location.assign( entry.get );
				}
			},
		} ) ),
	];
}

/**
 * Where "+" above a question adds one: before the first, else after the question above.
 *
 * @param {Array<Object>} list  Questions in order.
 * @param {number}        index The question's index.
 * @return {Object} {position: 1} | {after: uuid}.
 */
export function insertAt( list, index ) {
	return 0 === index ? { position: 1 } : { after: list[ index - 1 ].uuid };
}

/**
 * One question open inline.
 *
 * @param {Object} props     Props.
 * @param {Object} props.ctx The sections' context.
 * @return {Element} Body.
 */
function QuestionBody( { ctx } ) {
	const [ part, setPart ] = useState( '' );
	const shown = MORE.find( ( m ) => m.key === part );
	return (
		<div className="rl-qd-q__body">
			<AnsweredNote question={ ctx.question } />
			<SuspendedNote question={ ctx.question } release={ ctx.release } />
			<QuestionSection { ...ctx } />
			<div className="rl-qd-q__answers">
				<h4 className="rl-qd-q__heading">
					{ __( 'Answers', 'rooster-lms' ) }
				</h4>
				<KeySection { ...ctx } />
			</div>
			<div
				className="rl-qd-q__more"
				role="group"
				aria-label={ __( 'More settings', 'rooster-lms' ) }
			>
				{ MORE.map( ( m ) => (
					<button
						key={ m.key }
						type="button"
						className={ cx(
							'rl-qd-q__more-tab',
							part === m.key && 'is-on'
						) }
						aria-pressed={ part === m.key }
						onClick={ () => setPart( part === m.key ? '' : m.key ) }
					>
						{ m.label() }
					</button>
				) ) }
			</div>
			{ shown && (
				<div className="rl-qd-q__part">
					<shown.Part { ...ctx } />
				</div>
			) }
		</div>
	);
}

/**
 * The list.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.model       The model (model.js).
 * @param {Object}   props.writes      createQuestionWrites().
 * @param {Object}   props.boot        {media: whether the user may pick files}.
 * @param {Object}   props.lang        {current, default} of the fields (the default language: questions are its).
 * @param {Function} [props.say]       ( text ) the live region.
 * @param {Object}   [props.register]  A ref the container fills with {open( uuid )} (a question added opens).
 * @param {string}   [props.initial]   A question to open at first.
 * @param {Function} [props.onAddDraw] () adds a question bank draw (the quiz draws; none for a bank).
 * @param {Element}  [props.after]     What follows the questions (the draws).
 * @return {Element} List.
 */
export function QuestionList( {
	model,
	writes,
	boot,
	lang,
	say,
	register,
	initial,
	onAddDraw,
	after,
} ) {
	const [ , bump ] = useReducer( ( x ) => x + 1, 0 );
	useEffect( () => model.subscribe( bump ), [ model ] );
	const [ open, setOpen ] = useState(
		() => new Set( initial ? [ initial ] : [] )
	);
	const [ menu, setMenu ] = useState( null );
	// Owner 2026-10-20: an answered question is archived by a delete; the list asks first and says so.
	const [ confirm, setConfirm ] = useState( null );
	// Owner 2026-10-20: one question's preview (R396): its tool, or P on the focused question.
	const [ preview, setPreview ] = useState( null );
	const askRemove = ( q, number ) =>
		q.answered
			? setConfirm( { uuid: q.uuid, number } )
			: writes.remove( q.uuid );
	const listRef = useRef( null );
	const editRef = useRef( () => {} );
	useEffect( () => {
		if ( ! register ) {
			return undefined;
		}
		register.current = {
			// Owner 2026-10-20: the caret in a question's text editor (a question just added from the Quizzes list).
			edit: ( uuid ) => editRef.current( uuid ),
			open: ( uuid ) => {
				setOpen( ( s ) => new Set( s ).add( uuid ) );
				setTimeout( () => {
					const el =
						listRef.current &&
						listRef.current.querySelector(
							'[data-uuid="' + uuid + '"]'
						);
					if ( el && el.scrollIntoView ) {
						el.scrollIntoView( { block: 'nearest' } );
					}
				}, 0 );
			},
		};
		return () => {
			register.current = null;
		};
	}, [ register ] );
	const quiz = model.quiz() || {};
	const survey = !! quiz.survey;
	const bank = !! quiz.bank;
	const list = model.all();
	const toggle = ( uuid ) =>
		setOpen( ( s ) => {
			const next = new Set( s );
			if ( next.has( uuid ) ) {
				next.delete( uuid );
			} else {
				next.add( uuid );
			}
			return next;
		} );
	// Owner 2026-10-20: the header's text is not a field — a click opens the question (if closed) and puts the caret
	// at the end of its full editor below.
	const editText = ( uuid ) => {
		setOpen( ( s ) => ( s.has( uuid ) ? s : new Set( s ).add( uuid ) ) );
		setTimeout( () => {
			const area =
				listRef.current &&
				listRef.current.querySelector(
					'[data-uuid="' +
						uuid +
						'"] .rl-qd-q__body [data-field="text"] [role="textbox"]'
				);
			if ( ! area ) {
				return;
			}
			area.focus();
			try {
				const doc = area.ownerDocument;
				const range = doc.createRange();
				range.selectNodeContents( area );
				range.collapse( false );
				const sel = doc.defaultView.getSelection();
				sel.removeAllRanges();
				sel.addRange( range );
			} catch ( e ) {
				// The caret stays where the browser put it.
			}
		}, 0 );
	};
	editRef.current = editText;
	const openTypes = ( el, where, label, withDraw ) => {
		const rect = el.getBoundingClientRect();
		const items = typeItems( survey, ( t, extra ) =>
			writes.add( t, { ...where, ...( extra || {} ) } )
		);
		if ( writes.h5pCatalogue ) {
			// QT S11: "Interactive (H5P)" lists the catalogue's question types (list A) in a second menu. Owner
			// 2026-10-22: first in the menu; the second menu opens at once with the loader while the types arrive.
			const h5pMenu = ( menuItems ) =>
				setMenu( {
					items: menuItems,
					position: { x: rect.left, y: rect.bottom, flipY: rect.top },
					label: __( 'Interactive question types', 'rooster-lms' ),
					trigger: el,
				} );
			items.unshift( {
				id: 'add-h5p',
				label: __( 'Interactive (H5P)', 'rooster-lms' ),
				note: __( 'Opens the H5P question types', 'rooster-lms' ),
				more: true, // Owner 2026-10-22: reads as an entry that opens another menu.
				section: 'h5p',
				run: () => {
					h5pMenu( h5pLoading() );
					return writes
						.h5pCatalogue()
						.then( ( entries ) =>
							h5pMenu(
								h5pItems( entries, ( entry ) =>
									writes.addH5P( entry, where )
								)
							)
						);
				},
			} );
		}
		if ( withDraw && onAddDraw && ! bank ) {
			items.push( {
				id: 'add-draw',
				label: __( 'Question bank draw', 'rooster-lms' ),
				section: 'draw',
				run: () => onAddDraw(),
			} );
		}
		setMenu( {
			items,
			position: { x: rect.left, y: rect.bottom, flipY: rect.top },
			label,
			trigger: el,
		} );
	};
	const onMove = ( from, to ) => {
		const order = model.order();
		const uuid = order[ from ];
		const next = moveItem( order, from, to );
		const was = neighbours( order, uuid );
		model.setOrder( next );
		writes.move( uuid, neighbours( next, uuid ), was );
	};
	const ctxOf = ( q ) => ( {
		boot,
		model,
		question: q,
		quiz,
		patch: ( fields, label ) => writes.patch( q.uuid, fields, label ),
		say: say || ( () => {} ),
		survey,
		bank,
		lang,
		remove: () => askRemove( q, model.order().indexOf( q.uuid ) + 1 ),
		// AQ T1: a new calibration (AQ-D5) and the release of a suspended question (AQ-D17); writes of the list's
		// owner (absent in a writes object without them).
		newEpoch: writes.newEpoch ? () => writes.newEpoch( q.uuid ) : null,
		release: writes.release ? () => writes.release( q.uuid ) : null,
	} );
	const row = ( q, index ) => {
		const type = q.type || q.qtype;
		const text = plainText( q.text );
		const isOpen = open.has( q.uuid );
		const number = index + 1;
		return (
			// eslint-disable-next-line jsx-a11y/no-static-element-interactions -- P previews the focused question.
			<div
				className={ cx( 'rl-qd-q', isOpen && 'is-open' ) }
				data-uuid={ q.uuid }
				onKeyDown={ ( e ) => {
					if (
						( 'p' === e.key || 'P' === e.key ) &&
						! e.ctrlKey &&
						! e.metaKey &&
						! e.altKey &&
						! /^(INPUT|TEXTAREA|SELECT)$/.test(
							e.target.tagName
						) &&
						! e.target.isContentEditable
					) {
						e.preventDefault();
						setPreview( { uuid: q.uuid, number } );
					}
				} }
			>
				<button
					type="button"
					className="rl-qd-q__insert"
					aria-haspopup="menu"
					aria-label={
						0 === index
							? __(
									'Add a question before question 1',
									'rooster-lms'
							  )
							: sprintf(
									/* translators: %d: question number. */
									__(
										'Add a question after question %d',
										'rooster-lms'
									),
									index
							  )
					}
					onClick={ ( e ) =>
						openTypes(
							e.currentTarget,
							insertAt( list, index ),
							__( 'Question type', 'rooster-lms' ),
							true
						)
					}
				>
					<span aria-hidden="true">+</span>
				</button>
				<div className="rl-qd-q__line">
					<span className="rl-qd-q__n" aria-hidden="true">
						{ number }
					</span>
					<button
						type="button"
						className={ cx(
							'rl-qd-q__text',
							! text && 'is-empty'
						) }
						title={ text }
						onClick={ () => editText( q.uuid ) }
					>
						<span className="rl-qd-q__label is-clamped">
							<span className="screen-reader-text">
								{ sprintf(
									/* translators: %d: question number. */
									__( 'Question %d:', 'rooster-lms' ),
									number
								) }{ ' ' }
							</span>
							{ text || __( '(no text yet)', 'rooster-lms' ) }
						</span>
					</button>
					{ 'suspended' === q.state && (
						<Badge
							className="rl-qd-q__type is-state"
							tone="warning"
						>
							{ _x(
								'Suspended',
								'a question taken out of delivery',
								'rooster-lms'
							) }
						</Badge>
					) }
					<Badge className="rl-qd-q__type" tone={ typeTone( type ) }>
						{ typeLabel( type ) }
					</Badge>
					<span className="rl-qd-q__tools">
						<button
							type="button"
							className="rl-qd-q__tool rl-qd-q__preview"
							aria-label={ sprintf(
								/* translators: %d: question number. */
								__( 'Preview question %d (P)', 'rooster-lms' ),
								number
							) }
							title={ __( 'Preview', 'rooster-lms' ) }
							onClick={ () =>
								setPreview( { uuid: q.uuid, number } )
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
									d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Zm10 3a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z"
									fill="none"
									stroke="currentColor"
									strokeWidth="2"
									strokeLinejoin="round"
								/>
							</svg>
						</button>
						<button
							type="button"
							className="rl-qd-q__tool is-danger"
							aria-label={ sprintf(
								/* translators: %d: question number. */
								__( 'Delete question %d', 'rooster-lms' ),
								number
							) }
							title={ __( 'Delete', 'rooster-lms' ) }
							onClick={ () => askRemove( q, number ) }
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
						<button
							type="button"
							className="rl-qd-q__tool"
							aria-expanded={ isOpen }
							aria-label={
								isOpen
									? sprintf(
											/* translators: %d: question number. */
											__(
												'Collapse question %d',
												'rooster-lms'
											),
											number
									  )
									: sprintf(
											/* translators: %d: question number. */
											__(
												'Expand question %d',
												'rooster-lms'
											),
											number
									  )
							}
							onClick={ () => toggle( q.uuid ) }
						>
							<span aria-hidden="true">
								{ isOpen ? '▴' : '▾' }
							</span>
						</button>
					</span>
				</div>
				{ isOpen && <QuestionBody ctx={ ctxOf( q ) } /> }
			</div>
		);
	};
	return (
		<div className="rl-qd-list" ref={ listRef }>
			<div className="rl-qd-list__head">
				<span className="rl-qd-list__count">
					{ sprintf(
						/* translators: %d: number of questions. */
						_n(
							'%d question',
							'%d questions',
							list.length,
							'rooster-lms'
						),
						list.length
					) }
				</span>
				{ list.length > 0 && (
					<Button
						size="sm"
						variant="ghost"
						onClick={ () =>
							setOpen(
								open.size
									? new Set()
									: new Set( list.map( ( q ) => q.uuid ) )
							)
						}
					>
						{ open.size
							? __( 'Collapse all', 'rooster-lms' )
							: __( 'Expand all', 'rooster-lms' ) }
					</Button>
				) }
			</div>
			{ list.length ? (
				<SortableList
					items={ list.map( ( q ) => ( { ...q, key: q.uuid } ) ) }
					label={ __( 'Questions', 'rooster-lms' ) }
					nameOf={ ( q ) =>
						plainText( q.text ) || typeLabel( q.type || q.qtype )
					}
					onMove={ onMove }
					renderItem={ row }
				/>
			) : (
				<Empty
					title={ __( 'No questions yet', 'rooster-lms' ) }
					text={ __(
						'Add the first question: choose its type, then write it here.',
						'rooster-lms'
					) }
				/>
			) }
			{ after }
			<div className="rl-qd-list__foot">
				<Button
					variant="outline"
					aria-haspopup="menu"
					onClick={ ( e ) =>
						openTypes(
							e.currentTarget,
							{},
							__( 'Question type', 'rooster-lms' )
						)
					}
				>
					{ __( '+ Question', 'rooster-lms' ) }{ ' ' }
					<span aria-hidden="true">▾</span>
				</Button>
				{ onAddDraw && ! bank && (
					<Button variant="outline" onClick={ () => onAddDraw() }>
						{ __( '+ Question Bank', 'rooster-lms' ) }
					</Button>
				) }
			</div>
			{ preview && (
				<PreviewDialog
					unit={ quiz.unit }
					uuid={ preview.uuid }
					title={ sprintf(
						/* translators: %d: question number. */
						__( 'Question %d', 'rooster-lms' ),
						preview.number
					) }
					onClose={ () => setPreview( null ) }
				/>
			) }
			{ confirm && (
				<DeleteAnswered
					number={ confirm.number }
					onClose={ () => setConfirm( null ) }
					onConfirm={ () => {
						const uuid = confirm.uuid;
						setConfirm( null );
						writes.remove( uuid );
					} }
				/>
			) }
			{ menu && (
				<Menu
					items={ menu.items }
					position={ menu.position }
					label={ menu.label }
					onClose={ ( reason ) => {
						const trigger = menu.trigger;
						setMenu( null );
						// Escape gives the focus back to the button that opened the menu.
						if ( 'escape' === reason && trigger && trigger.focus ) {
							trigger.focus();
						}
					} }
				/>
			) }
		</div>
	);
}
