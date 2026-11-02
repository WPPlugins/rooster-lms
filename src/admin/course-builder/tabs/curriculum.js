/**
 * The Curriculum tab (W2 cb1; COURSE-BUILDER-PLAN §5.1; lazy chunk course-builder-curriculum, counted with the shell in
 * the 60 KB budget): the outline on the left (sections and lessons, drag and keyboard moves, add / rename / delete
 * sections, the preview / optional / availability flags inline, Undo on every destructive step), the lesson editor on
 * the right (lazy chunk course-builder-lesson), the type picker (course-builder-picker) and Search materials
 * (course-builder-materials).
 *
 * Writes: the layout through R65 PUT under its rev (CB1-D02: the rev tracker keeps queued writes on the latest rev this
 * page received), the flags through R277, new lessons through R273, existing ones through R274.
 *
 * W2 review C-1: every layout step is also an intent (model.js applyStep()): after a 409, "Keep mine" re-applies only
 * that step to the server's newest state (never the page's whole stale layout: another editor's new sections, renames
 * and moves stay), and offers only "Take theirs" when its item or section is gone; every Undo re-applies the step's
 * inverse to the newest state this page knows when it is sent (a 409 of the Undo asks the same way).
 */
import {
	lazy,
	Suspense,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
	createPortal,
} from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { lessonKinds, restPath, ROUTES } from '../contract';
import { pickUnit, readDeepLink, withoutParams } from '../deep-link'; // W2 DSQ.
import { Skeleton } from '../../kit/frame';
import { utcToLocal, localToUtc } from '../../kit/datetime';
import { Button, Dialog, Empty, cx } from '../../kit/ui';
import {
	addSection,
	applyStep,
	availabilityText,
	inverseStep,
	layoutBody,
	mergeAnswer,
	moveItem,
	moveSection,
	patchItem,
	resolveStep,
} from '../curriculum/model';
import { createRevTracker } from '../curriculum/revs';
import { checkImpact, ImpactDialog } from '../curriculum/impact';
import { Outline } from '../curriculum/outline';
import { DockModes } from '../outline-dock';
import { chromeUi, kitClass } from '../../kit/chrome-kit';

/**
 * Owner 2026-10-20: a new lesson is created in the default language. "+ Lesson" in a translation keeps here which
 * dialog to open (and in which section), switches the Designer to the default language, and the tab mounted for that
 * language opens it: one click, never a dead end. {course, name, section}.
 *
 * @type {Object|null}
 */
let handover = null;

/**
 * Takes the hand-over meant for a course (once).
 *
 * @param {number} courseId Course.
 * @return {Object|null} {name, section} or null.
 */
export function takeHandover( courseId ) {
	const h = handover;
	if ( ! h || h.course !== courseId ) {
		return null;
	}
	handover = null;
	return h;
}

/**
 * The name of a language of the Designer's list ('' when unknown).
 *
 * @param {Object} lang {languages: [{code, name}]}.
 * @param {string} code Code.
 * @return {string} Name.
 */
export function langName( lang, code ) {
	const found = ( ( lang && lang.languages ) || [] ).find(
		( l ) => l.code === code
	);
	return found ? found.name : String( code || '' ).toUpperCase();
}

const LessonPane = lazy( () =>
	import( /* webpackChunkName: "course-builder-lesson" */ '../lesson/pane' )
);
const TypePicker = lazy( () =>
	import( /* webpackChunkName: "course-builder-picker" */ '../picker' )
);
const SearchMaterials = lazy( () =>
	import( /* webpackChunkName: "course-builder-materials" */ '../materials' )
);

/** The layout's key in the rev tracker. */
const LAYOUT = 'layout';

/**
 * Per course and language, kept while the page is open (the tab remounts when another tab was shown): the rev
 * tracker and the IDs that new and recreated sections got (W2 review C-1: Undo steps made earlier refer to them).
 */
const shared = new Map();

/**
 * The tracker and the section aliases of a course in a language.
 *
 * @param {number} courseId Course.
 * @param {string} lang     Language shown.
 * @return {{tracker: Object, alias: Map}} Shared state.
 */
function sharedFor( courseId, lang ) {
	const key = courseId + ':' + lang;
	if ( ! shared.has( key ) ) {
		shared.set( key, { tracker: createRevTracker(), alias: new Map() } );
	}
	return shared.get( key );
}

/**
 * The error of an Undo whose step can no longer be applied (never retried).
 *
 * @return {Object} StepError.
 */
function gone() {
	return {
		status: 422,
		code: 'rooster_lms_undo_gone',
		message: __(
			'This step cannot be undone any more: what it changed was removed meanwhile.',
			'rooster-lms'
		),
		data: {},
	};
}

/**
 * The local text of a UTC time (site zone).
 *
 * @param {string} utc  UTC 'Y-m-d H:i:s'.
 * @param {string} zone Zone.
 * @return {string} Text.
 */
function localText( utc, zone ) {
	return String( utcToLocal( utc, zone ) || '' ).replace( 'T', ' ' );
}

/**
 * "When it opens": saved as you choose (R277).
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.item    Item.
 * @param {string}   props.zone    Site zone.
 * @param {Function} props.onSave  ( patch ).
 * @param {Function} props.onClose ().
 * @return {Element} Dialog.
 */
function AvailabilityDialog( { item, zone, onSave, onClose } ) {
	const [ rule, setRule ] = useState( item.unlock || 'none' );
	const choose = ( next ) => {
		setRule( next );
		const patch = { unlock: next };
		if ( 'days' === next ) {
			patch.days = item.days || 1;
		} else if ( 'date' === next ) {
			const at = new Date( Date.now() + 86400000 );
			patch.at =
				item.at ||
				localToUtc( at.toISOString().slice( 0, 10 ) + 'T09:00', zone );
		}
		onSave( patch );
	};
	const options = [
		[ 'none', __( 'Always open', 'rooster-lms' ) ],
		[
			'after_previous',
			__( 'After the previous lesson is done', 'rooster-lms' ),
		],
		[ 'days', __( 'Some days after enrolment', 'rooster-lms' ) ],
		[ 'date', __( 'On a date', 'rooster-lms' ) ],
	];
	return (
		<Dialog
			title={ sprintf(
				/* translators: %s: lesson title. */
				__( 'When “%s” opens', 'rooster-lms' ),
				item.title
			) }
			onClose={ onClose }
			footer={
				<Button variant="primary" onClick={ onClose }>
					{ __( 'Done', 'rooster-lms' ) }
				</Button>
			}
		>
			<fieldset className="rl-cb-avail">
				<legend className="screen-reader-text">
					{ __( 'When it opens', 'rooster-lms' ) }
				</legend>
				{ options.map( ( [ value, label ] ) => (
					<label
						key={ value }
						className="rl-cb-avail__option"
						htmlFor={ 'rl-cb-avail-' + value }
					>
						<input
							id={ 'rl-cb-avail-' + value }
							type="radio"
							name="rl-cb-avail"
							value={ value }
							checked={ rule === value }
							onChange={ () => choose( value ) }
						/>{ ' ' }
						{ label }
					</label>
				) ) }
				{ 'days' === rule && (
					<label
						className="rl-cb-avail__value"
						htmlFor="rl-cb-avail-days"
					>
						{ __( 'Days after enrolment', 'rooster-lms' ) }{ ' ' }
						<input
							id="rl-cb-avail-days"
							className={ kitClass( 'rooster-lms-input' ) }
							type="number"
							min="0"
							max="65535"
							defaultValue={ item.days || 1 }
							onBlur={ ( e ) =>
								onSave( {
									unlock: 'days',
									days: Math.max(
										0,
										parseInt( e.target.value, 10 ) || 0
									),
								} )
							}
						/>
					</label>
				) }
				{ 'date' === rule && (
					<label
						className="rl-cb-avail__value"
						htmlFor="rl-cb-avail-at"
					>
						{ sprintf(
							/* translators: %s: the site's time zone. */
							__( 'Date and time (%s)', 'rooster-lms' ),
							zone || 'UTC'
						) }{ ' ' }
						<input
							id="rl-cb-avail-at"
							className={ kitClass( 'rooster-lms-input' ) }
							type="datetime-local"
							defaultValue={ utcToLocal( item.at, zone ) }
							onBlur={ ( e ) =>
								e.target.value &&
								onSave( {
									unlock: 'date',
									at: localToUtc( e.target.value, zone ),
								} )
							}
						/>
					</label>
				) }
			</fieldset>
		</Dialog>
	);
}

/**
 * The tab; docked (owner 2026-10-20), the outline alone, its lesson pane portalled into the shell's main pane.
 *
 * @param {Object}   props              Props.
 * @param {Object}   props.api          CourseBuilderApi.
 * @param {Object}   props.answer       TabAnswer.
 * @param {boolean}  [props.docked]     The outline is docked beside every tab (outline-dock.js).
 * @param {Element}  [props.paneSlot]   Docked: the main pane's element the lesson pane renders into.
 * @param {Function} [props.onSelected] Docked: ( unit ) the lesson open (0 = none).
 * @param {Object}   [props.closeRef]   Docked: a ref the shell calls to close the lesson (a tab chosen).
 * @return {Element} Tab.
 */
export default function CurriculumTab( {
	api,
	answer,
	docked = false,
	paneSlot = null,
	onSelected = null,
	closeRef = null,
} ) {
	const data = answer.data;
	const dataRef = useRef( data );
	dataRef.current = data;
	const tracker = useRef( null );
	const alias = useRef( null );
	if ( ! tracker.current ) {
		const own = sharedFor(
			api.course.id,
			( api.lang && api.lang.current ) || ''
		);
		tracker.current = own.tracker;
		alias.current = own.alias;
	}
	const seeded = useRef( {} );
	const pending = useRef( 0 );
	const [ selected, setSelected ] = useState(
		() => Number( api.boot.lesson ) || 0
	);
	const [ editing, setEditing ] = useState( null );
	const [ dialog, setDialog ] = useState( null );
	// The provider picked for a new live lesson (unit → provider): its form starts with it.
	const [ hints, setHints ] = useState( {} );
	const [ fresh, setFresh ] = useState( 0 );
	const { course, lang } = api;
	// Owner 2026-10-20: docked, the shell shows the open lesson in its main pane and closes it when a tab is chosen.
	useEffect( () => {
		if ( docked && 'function' === typeof onSelected ) {
			onSelected( selected );
		}
	}, [ docked, selected, onSelected ] );
	useEffect( () => {
		if ( ! docked || ! closeRef ) {
			return undefined;
		}
		closeRef.current = () => setSelected( 0 );
		return () => {
			closeRef.current = null;
		};
	}, [ docked, closeRef ] );
	const zone = ( api.boot.time && api.boot.time.zone ) || 'UTC';
	// Owner 2026-10-20: in a translation the section titles are that language's (textLang); the structure (order,
	// sections, items, flags) is shared by every language and stays editable in every one.
	const other = lang.current !== lang.default;
	const textLang = other ? lang.current : '';
	const r65 = restPath( ROUTES.R65( course.id ), lang );
	const kinds = useMemo( () => {
		const out = {};
		lessonKinds( api ).forEach( ( k ) => {
			out[ k.key ] = k.label;
		} );
		return out;
		// eslint-disable-next-line react-hooks/exhaustive-deps -- labels per mount.
	}, [] );

	// A rev this page did not produce (the layout was read again): bodies built on the older state keep their rev.
	useEffect( () => {
		if ( data.rev && data.rev !== tracker.current.current( LAYOUT ) ) {
			tracker.current.reset( LAYOUT, data.rev );
		}
	}, [ data.rev ] );

	// W2 review C-2: an item's flags rev read again (another tab or editor changed it) is the one its next write sends.
	useEffect( () => {
		( data.items || [] ).forEach( ( i ) => {
			const key = 'item:' + i.id;
			if ( i.flags_rev && seeded.current[ key ] !== i.flags_rev ) {
				seeded.current[ key ] = i.flags_rev;
				tracker.current.seen( key, i.flags_rev );
			}
		} );
	}, [ data.items ] );

	// The lesson open in the pane is in the URL (a reload opens it again).
	useEffect( () => {
		const url = new URL( window.location.href );
		if ( selected ) {
			url.searchParams.set( 'lesson', String( selected ) );
		} else {
			url.searchParams.delete( 'lesson' );
		}
		window.history.replaceState( window.history.state, '', url.toString() );
	}, [ selected ] );

	const set = useCallback(
		( fn ) => api.patchData( 'curriculum', fn ),
		[ api ]
	);

	/**
	 * Takes a curriculum answer: the rev, the IDs of sections created meanwhile, and (no other layout write waiting)
	 * the server's view.
	 *
	 * @param {Object} shape  R65 shape (or an R273 / R274 `curriculum`).
	 * @param {Object} [sent] The body that was sent (new sections' keys).
	 */
	const take = ( shape, sent ) => {
		if ( ! shape || ! Array.isArray( shape.items ) ) {
			return;
		}
		tracker.current.seen( LAYOUT, shape.rev );
		const ids = {};
		if ( sent && Array.isArray( sent.sections ) ) {
			sent.sections.forEach( ( s, i ) => {
				if ( ! s.id && shape.sections[ i ] ) {
					ids[ s.key ] = shape.sections[ i ].id;
					// W2 review C-1: later steps that name the new section by its key, or a recreated one by its old ID.
					alias.current.set(
						String( s.key ),
						shape.sections[ i ].id
					);
					if ( /^s\d+$/.test( String( s.key ) ) ) {
						alias.current.set(
							String( s.key ).slice( 1 ),
							shape.sections[ i ].id
						);
					}
				}
			} );
			tracker.current.each( LAYOUT, ( body ) =>
				( body.sections || [] ).forEach( ( s ) => {
					if ( ! s.id && ids[ s.key ] ) {
						s.id = ids[ s.key ];
					}
				} )
			);
		}
		if ( pending.current <= 1 ) {
			set( ( prev ) => mergeAnswer( prev, shape ) );
		} else if ( Object.keys( ids ).length ) {
			set( ( prev ) => ( {
				...prev,
				sections: prev.sections.map( ( s ) =>
					! s.id && ids[ s.key ] ? { ...s, id: ids[ s.key ] } : s
				),
			} ) );
		}
	};

	const run = ( write ) => {
		pending.current += 1;
		return api
			.save( { ...write, tab: 'curriculum' } )
			.catch( ( error ) => {
				if ( ! error || 'cleared' !== error.code ) {
					// The server's view again (the shell shows why it failed).
					api.load( 'curriculum', true ).catch( () => {} );
				}
				return null;
			} )
			.finally( () => {
				pending.current -= 1;
			} );
	};

	/**
	 * A step with its section references as they are now (new sections' keys, recreated sections' old IDs).
	 *
	 * @param {Object} step Step.
	 * @return {Object} Step.
	 */
	const resolve = ( step ) =>
		resolveStep( step, ( ref ) => {
			const id = alias.current.get( String( ref ) );
			return undefined === id ? ref : id;
		} );

	/**
	 * The newest layout this page knows (the tab's data as it is now; read again when the tab's data was dropped)
	 * and the rev a write built on it sends.
	 *
	 * @return {Promise<{state: Object, rev: string}>} Layout.
	 */
	const latest = () => {
		const now = api.peek ? api.peek( 'curriculum' ) : null;
		if ( now && now.data && Array.isArray( now.data.items ) ) {
			return Promise.resolve( {
				state: now.data,
				rev: tracker.current.current( LAYOUT ) || now.data.rev,
			} );
		}
		return api.load( 'curriculum', true ).then( ( a ) => {
			tracker.current.reset( LAYOUT, a.data.rev );
			return { state: a.data, rev: a.data.rev };
		} );
	};

	/**
	 * The server's layout after the writes on their way answered (a 409's "Keep mine" is rebuilt on it).
	 *
	 * @return {Promise<Object>} State.
	 */
	const serverLayout = () =>
		( api.idle ? api.idle() : Promise.resolve() )
			.then( () => api.load( 'curriculum', true ) )
			.then( ( a ) => {
				tracker.current.reset( LAYOUT, a.data.rev );
				return a.data;
			} );

	/**
	 * The R65 write of a step on a state (its own rev; null when the step no longer applies there).
	 *
	 * @param {Object} base  State.
	 * @param {Object} step  Step.
	 * @param {string} label Step name.
	 * @return {Object|null} Write.
	 */
	const stepWrite = ( base, step, label ) => {
		const r = applyStep( base, resolve( step ) );
		if ( ! r ) {
			return null;
		}
		const body = {
			...layoutBody( r.state, {
				removed: r.removed,
				recreated: r.recreated,
				textLang,
			} ),
			rev: base.rev,
		};
		return {
			label,
			method: 'PUT',
			path: r65,
			data: body,
			tab: 'curriculum',
			prepare: () => set( () => r.state ),
			apply: ( shape ) => take( shape, body ),
			revert: ( shape ) =>
				take( shape && shape.curriculum ? shape.curriculum : shape ),
		};
	};

	/**
	 * The Undo of a layout step: its inverse applied, when it is sent, to the newest layout this page knows; after a
	 * 409, to the server's (W2 review C-1).
	 *
	 * @param {Object} inverse Inverse step.
	 * @param {string} label   Step name.
	 * @return {Object} Undo op.
	 */
	const undoOp = ( inverse, label ) => ( {
		method: 'PUT',
		path: r65,
		data: () =>
			latest().then( ( { state, rev } ) => {
				const r = applyStep( state, resolve( inverse ) );
				if ( ! r ) {
					throw gone();
				}
				return {
					...layoutBody( r.state, {
						removed: r.removed,
						recreated: r.recreated,
						textLang,
					} ),
					rev,
				};
			} ),
		rebase: () =>
			serverLayout().then( ( base ) =>
				stepWrite( base, inverse, label )
			),
	} );

	/**
	 * A layout step: shown at once, saved through R65 PUT (its rev follows this page's writes), undone by its inverse.
	 *
	 * @param {Object}  step         Step (model.js applyStep()).
	 * @param {string}  label        Step name.
	 * @param {Object}  [opts]       Options.
	 * @param {Array}   [opts.undo]  Undo ops (default: the step's inverse).
	 * @param {boolean} [opts.toast] Undo toast.
	 * @return {Promise} Save.
	 */
	const layout = ( step, label, opts = {} ) => {
		const before = dataRef.current;
		const r = applyStep( before, resolve( step ) );
		if ( ! r ) {
			return Promise.resolve( null );
		}
		set( () => r.state );
		const body = tracker.current.bind(
			LAYOUT,
			layoutBody( r.state, {
				removed: r.removed,
				recreated: r.recreated,
				textLang,
			} )
		);
		const inverse = inverseStep( before, resolve( step ) );
		const write = {
			label,
			method: 'PUT',
			path: r65,
			data: body,
			undo:
				opts.undo || ( inverse ? undoOp( inverse, label ) : undefined ),
			toast: !! opts.toast,
			apply: ( shape ) => take( shape, body ),
			revert: ( shape ) =>
				take( shape && shape.curriculum ? shape.curriculum : shape ),
		};
		// "Keep mine": this step again on the server's newest layout, nothing else of this page's view.
		write.rebase = () =>
			serverLayout().then( ( base ) => {
				const again = stepWrite( base, step, label );
				return again ? { ...write, ...again } : null;
			} );
		return run( write );
	};

	const onMoveItem = ( itemId, section, index ) => {
		const item = data.items.find( ( i ) => i.id === itemId );
		const next = moveItem( data, itemId, section, index );
		if ( next !== data && item ) {
			layout(
				{ op: 'moveItem', item: itemId, section, index },
				sprintf(
					/* translators: %s: lesson title. */
					__( 'Move %s', 'rooster-lms' ),
					item.title
				)
			);
		}
	};
	const onMoveSection = ( sectionId, index ) => {
		const s = data.sections.find( ( x ) => x.id === sectionId );
		const next = moveSection( data, sectionId, index );
		if ( next !== data && s ) {
			layout(
				{ op: 'moveSection', section: sectionId, index },
				sprintf(
					/* translators: %s: section title. */
					__( 'Move %s', 'rooster-lms' ),
					s.title
				)
			);
		}
	};
	const onRenameSection = ( s, title ) =>
		layout(
			{ op: 'renameSection', section: s.id || s.key, title },
			sprintf(
				/* translators: %s: new section title. */
				__( 'Rename the section to %s', 'rooster-lms' ),
				title
			)
		);
	const onRemoveSection = ( s ) => {
		if ( ! s.id ) {
			return;
		}
		layout(
			{ op: 'removeSection', section: s.id },
			sprintf(
				/* translators: %s: section title. */
				__( 'Delete the section %s', 'rooster-lms' ),
				s.title
			),
			{ toast: true }
		);
		api.say(
			sprintf(
				/* translators: %s: section title. */
				__(
					'Section %s deleted; its lessons stay in the course. Undo with Ctrl+Z.',
					'rooster-lms'
				),
				s.title
			)
		);
	};
	// W2 review C-7: a removal or "optional" that touches learners asks first, with the counts (R292).
	const askFor = ( item, change ) => ( impact ) =>
		new Promise( ( settle ) =>
			setDialog( {
				name: 'impact',
				item,
				change,
				impact,
				resolve: settle,
			} )
		);
	const removeNow = ( item ) => {
		const siblings = dataRef.current.items.filter(
			( i ) => ( i.section_id || null ) === ( item.section_id || null )
		);
		const position = siblings.findIndex( ( i ) => i.id === item.id );
		layout(
			{ op: 'removeItems', items: [ item.id ] },
			sprintf(
				/* translators: %s: lesson title. */
				__( 'Remove %s', 'rooster-lms' ),
				item.title
			),
			{
				toast: true,
				// The placement comes back with its item ID and the learners' progress (R274 reactivates it), in its
				// section as it is when the Undo is sent (none when the section is gone).
				undo: [
					{
						method: 'POST',
						path: restPath( ROUTES.R274( course.id ), lang ),
						data: () =>
							latest().then( ( { state } ) => {
								const sid = resolve( {
									op: 'moveItem',
									section: item.section_id || null,
								} ).section;
								return {
									unit_ids: [ item.unit_id ],
									section_id:
										sid &&
										state.sections.some(
											( s ) => s.id === sid
										)
											? sid
											: 0,
									position,
								};
							} ),
					},
				],
			}
		);
		if ( item.unit_id === selected ) {
			setSelected( 0 );
		}
		api.say(
			sprintf(
				/* translators: %s: lesson title. */
				__(
					'%s removed from the course. Undo with Ctrl+Z.',
					'rooster-lms'
				),
				item.title
			)
		);
	};
	const onRemoveItem = ( item ) =>
		checkImpact( api, item, 'remove', askFor( item, 'remove' ) ).then(
			( yes ) => ( yes ? removeNow( item ) : null )
		);
	/**
	 * Adds a section (at the end, or at an index: "New section before / after") and starts renaming it.
	 *
	 * @param {number} [index] Index among the sections (none = the end).
	 */
	const onAddSection = ( index ) => {
		const key = 'n' + Date.now().toString( 36 );
		const title = __( 'New section', 'rooster-lms' );
		const at = 'number' === typeof index ? index : undefined;
		const next = addSection( data, key, title, at );
		layout(
			{ op: 'addSection', key, title, index: at },
			__( 'Add a section', 'rooster-lms' )
		);
		setEditing( {
			section:
				next.sections.find( ( s ) => s.key === key ) ||
				next.sections[ next.sections.length - 1 ],
		} );
	};

	/**
	 * Owner 2026-10-20: the "⋯" menu of a section or an item, with the Courses list's actions and labels, in every
	 * language (the structure is shared).
	 *
	 * @param {Object} target {type: 'section', section|null} or {type: 'item', item}.
	 * @return {Array<Object>} Menu items.
	 */
	const menuFor = ( target ) => {
		const now = dataRef.current;
		const list = now.sections || [];
		if ( 'section' === target.type ) {
			const s = target.section;
			const out = [
				{
					id: 'new-lesson',
					label: __( 'Add a lesson here…', 'rooster-lms' ),
					run: () => openPicker( s ),
				},
				{
					id: 'add-existing',
					label: __( 'Add an existing lesson here…', 'rooster-lms' ),
					run: () => setDialog( { name: 'search', section: s } ),
				},
			];
			if ( ! s ) {
				return out;
			}
			const at = list.findIndex(
				( x ) =>
					x === s ||
					( s.id && x.id === s.id ) ||
					( s.key && x.key === s.key )
			);
			const edge = __( 'It is already there.', 'rooster-lms' );
			const others = list.filter( ( x ) => x !== list[ at ] );
			return out.concat( [
				{
					id: 'rename',
					label: __( 'Rename', 'rooster-lms' ),
					run: () => setEditing( { section: s } ),
				},
				{
					id: 'move-up',
					label: __( 'Move up', 'rooster-lms' ),
					disabled: at <= 0,
					description: at <= 0 ? edge : undefined,
					run: () => onMoveSection( s.id, at - 1 ),
				},
				{
					id: 'move-down',
					label: __( 'Move down', 'rooster-lms' ),
					disabled: at >= list.length - 1,
					description: at >= list.length - 1 ? edge : undefined,
					run: () => onMoveSection( s.id, at + 1 ),
				},
				{
					id: 'move-to',
					label: __( 'Move to…', 'rooster-lms' ),
					children: [
						{
							id: 'move-top',
							label: __( 'To the top', 'rooster-lms' ),
							disabled: 0 === at,
							run: () => onMoveSection( s.id, 0 ),
						},
					].concat(
						others.map( ( x, i ) => ( {
							id: 'move-after-' + ( x.id || x.key ),
							label: sprintf(
								/* translators: %s: section title. */
								__( 'After “%s”', 'rooster-lms' ),
								x.title
							),
							disabled: at === i + 1,
							run: () => onMoveSection( s.id, i + 1 ),
						} ) )
					),
				},
				{
					id: 'new-before',
					label: __( 'New section before', 'rooster-lms' ),
					run: () => onAddSection( Math.max( 0, at ) ),
				},
				{
					id: 'new-after',
					label: __( 'New section after', 'rooster-lms' ),
					run: () => onAddSection( at + 1 ),
				},
				{
					id: 'delete',
					label: __(
						'Delete the section (its lessons stay)',
						'rooster-lms'
					),
					disabled: ! s.id,
					run: () => onRemoveSection( s ),
				},
			] );
		}
		const it = target.item;
		const sid = it.section_id || null;
		const siblings = ( now.items || [] ).filter(
			( i ) => ( i.section_id || null ) === sid
		);
		const index = siblings.findIndex( ( i ) => i.id === it.id );
		const endOf = ( to ) =>
			( now.items || [] ).filter(
				( i ) => ( i.section_id || null ) === to && i.id !== it.id
			).length;
		return [
			{
				id: 'open',
				label: _x( 'Open', 'action', 'rooster-lms' ),
				run: () => setSelected( it.unit_id ),
			},
			{
				id: 'required',
				label: it.required
					? __( 'Make it optional', 'rooster-lms' )
					: __( 'Make it required', 'rooster-lms' ),
				run: () => onFlag( it, { required: ! it.required } ),
			},
			{
				id: 'preview',
				label: it.preview
					? __( 'End the free preview', 'rooster-lms' )
					: __( 'Make it a free preview', 'rooster-lms' ),
				run: () => onFlag( it, { preview: ! it.preview } ),
			},
			{
				id: 'availability',
				label: __( 'When it opens…', 'rooster-lms' ),
				run: () => setDialog( { name: 'availability', item: it } ),
			},
			{
				id: 'move-up',
				label: __( 'Move up', 'rooster-lms' ),
				disabled: index <= 0,
				run: () => onMoveItem( it.id, sid, index - 1 ),
			},
			{
				id: 'move-down',
				label: __( 'Move down', 'rooster-lms' ),
				disabled: index >= siblings.length - 1,
				run: () => onMoveItem( it.id, sid, index + 1 ),
			},
			{
				id: 'move-to',
				label: __( 'Move to…', 'rooster-lms' ),
				children: list
					.filter( ( x ) => x.id )
					.map( ( x ) => ( {
						id: 'move-to-' + x.id,
						label: x.title || __( '(no title)', 'rooster-lms' ),
						disabled: x.id === sid,
						run: () => onMoveItem( it.id, x.id, endOf( x.id ) ),
					} ) )
					.concat( [
						{
							id: 'move-to-none',
							label: __( 'Without a section', 'rooster-lms' ),
							disabled: null === sid,
							run: () => onMoveItem( it.id, null, endOf( null ) ),
						},
					] ),
			},
			{
				id: 'remove',
				label: __( 'Remove from the course', 'rooster-lms' ),
				run: () => onRemoveItem( it ),
			},
		];
	};

	const flagNow = ( item, patch ) => {
		const key = 'item:' + item.id;
		if ( ! tracker.current.current( key ) ) {
			tracker.current.seen( key, item.flags_rev );
		}
		const old = {};
		Object.keys( patch ).forEach( ( k ) => {
			old[ k ] = item[ k ];
		} );
		if ( 'unlock' in patch ) {
			Object.assign( old, {
				unlock: item.unlock || 'none',
				days: item.days,
				at: item.at,
			} );
		}
		set( ( prev ) => patchItem( prev, item.id, patch ) );
		const path = restPath( ROUTES.R277( course.id, item.id ), lang );
		const clean = ( o ) => {
			const out = { ...o };
			Object.keys( out ).forEach( ( k ) => {
				if ( null === out[ k ] || undefined === out[ k ] ) {
					delete out[ k ];
				}
			} );
			return out;
		};
		const back = ( row ) => {
			if ( row && row.flags_rev ) {
				tracker.current.seen( key, row.flags_rev );
				set( ( prev ) => patchItem( prev, item.id, row ) );
			}
		};
		let label = __( 'Change when it opens', 'rooster-lms' );
		if ( 'preview' in patch ) {
			label = patch.preview
				? __( 'Make it a free preview', 'rooster-lms' )
				: __( 'End the free preview', 'rooster-lms' );
		} else if ( 'required' in patch ) {
			label = patch.required
				? __( 'Make it required', 'rooster-lms' )
				: __( 'Make it optional', 'rooster-lms' );
		}
		return run( {
			label: label + ': ' + item.title,
			method: 'PATCH',
			path,
			data: tracker.current.bind( key, clean( patch ) ),
			undo: {
				method: 'PATCH',
				path,
				data: tracker.current.bind( key, clean( old ) ),
			},
			apply: back,
			revert: back,
		} );
	};
	const onFlag = ( item, patch ) =>
		false === patch.required && item.required
			? checkImpact(
					api,
					item,
					'optional',
					askFor( item, 'optional' )
			  ).then( ( yes ) => ( yes ? flagNow( item, patch ) : null ) )
			: flagNow( item, patch );

	const onCreate = ( kind, section, provider = '' ) => {
		const sid = section ? section.id : null;
		const count = data.items.filter(
			( i ) => ( i.section_id || null ) === sid
		).length;
		const undo = { method: 'PUT', path: r65, data: {} };
		const label = sprintf(
			/* translators: %s: lesson kind ("Video"). */
			__( 'Add a %s lesson', 'rooster-lms' ),
			( kinds[ kind ] || kind ).toLowerCase()
		);
		return run( {
			label,
			method: 'POST',
			path: restPath( ROUTES.R273( course.id ), lang ),
			data: { kind, title: '', section_id: sid || 0, position: count },
			undo,
			apply: ( made ) => {
				if ( ! made || ! made.curriculum ) {
					return;
				}
				take( made.curriculum );
				// W2 review C-1: the Undo removes this item from the layout as it is then.
				Object.assign(
					undo,
					undoOp(
						{ op: 'removeItems', items: [ made.item_id ] },
						label
					)
				);
				if ( provider ) {
					setHints( ( h ) => ( {
						...h,
						[ made.unit_id ]: provider,
					} ) );
				}
				setFresh( made.unit_id );
				setSelected( made.unit_id );
				api.say(
					__( 'Lesson added: give it a title.', 'rooster-lms' )
				);
			},
			revert: ( shape ) => take( shape ),
		} );
	};

	/**
	 * Opens the lesson type picker for a section; in a translation, first switches to the default language (a new
	 * lesson is created there), whose tab opens the picker.
	 *
	 * @param {Object|null} section Section.
	 */
	const openPicker = ( section ) => {
		if ( ! other || 'function' !== typeof api.setLang ) {
			setDialog( { name: 'picker', section } );
			return;
		}
		handover = { course: course.id, name: 'picker', section };
		api.toast(
			sprintf(
				/* translators: %s: the default language's name ("Ελληνικά"). */
				__(
					'New lessons are created in %s: switched to it to add one. Write its translation afterwards.',
					'rooster-lms'
				),
				langName( lang, lang.default )
			),
			{ tone: 'info' }
		);
		api.setLang( lang.default );
	};

	const onPick = ( unitIds, section ) => {
		const sid = section ? section.id : null;
		const count = data.items.filter(
			( i ) => ( i.section_id || null ) === sid
		).length;
		const undo = { method: 'PUT', path: r65, data: {} };
		const label = sprintf(
			/* translators: %d: number of lessons. */
			_n(
				'Add %d lesson',
				'Add %d lessons',
				unitIds.length,
				'rooster-lms'
			),
			unitIds.length
		);
		return run( {
			label,
			method: 'POST',
			path: restPath( ROUTES.R274( course.id ), lang ),
			data: { unit_ids: unitIds, section_id: sid || 0, position: count },
			undo,
			toast: true,
			apply: ( made ) => {
				if ( ! made || ! made.curriculum ) {
					return;
				}
				take( made.curriculum );
				const added = ( made.added || [] ).map( ( a ) => a.item_id );
				// W2 review C-1: the Undo removes these items from the layout as it is then.
				Object.assign(
					undo,
					undoOp( { op: 'removeItems', items: added }, label )
				);
			},
			revert: ( shape ) => take( shape ),
		} );
	};

	// The pane reports what the outline shows of a lesson (title, kind, duration, status).
	const onLesson = useCallback(
		( unitId, patch ) =>
			set( ( prev ) => ( {
				...prev,
				items: prev.items.map( ( i ) =>
					i.unit_id === unitId ? { ...i, ...patch } : i
				),
			} ) ),
		[ set ]
	);

	const items = data.items || [];
	const sections = data.sections || [];
	const item = items.find( ( i ) => i.unit_id === selected ) || null;
	const empty = ! items.length && ! sections.length;

	// W2 DSQ: a documentation deep link (deep-link.js): ?kind= opens the first lesson of that kind, ?pane= a part of the
	// lesson pane (the first lesson when none is chosen), ?open=picker|search its dialog; once, with the first data.
	const linked = useRef( false );
	useEffect( () => {
		if ( linked.current || 'undefined' === typeof window ) {
			return;
		}
		linked.current = true;
		const link = readDeepLink( window.location.href );
		if ( ! selected && ( link.kind || link.pane ) ) {
			const unit = pickUnit( items, link );
			if ( unit ) {
				setSelected( unit );
			} else if ( link.kind ) {
				api.toast(
					sprintf(
						/* translators: %s: lesson kind ("Video"). */
						__(
							'This course has no lesson of the kind “%s” yet: add one with “+ Lesson”.',
							'rooster-lms'
						),
						kinds[ link.kind ] || link.kind
					),
					{ tone: 'info' }
				);
			}
		}
		const handed = takeHandover( course.id );
		if ( handed && ! other ) {
			setDialog( {
				name: handed.name,
				section:
					( handed.section &&
						sections.find(
							( s ) => s.id === handed.section.id
						) ) ||
					handed.section ||
					null,
			} );
		} else if ( link.open && ( ! other || 'search' === link.open ) ) {
			setDialog( {
				name: link.open,
				section: sections[ sections.length - 1 ] || null,
			} );
		}
		if ( link.kind || link.open ) {
			window.history.replaceState(
				window.history.state,
				'',
				withoutParams( window.location.href, [ 'kind', 'open' ] )
			);
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once, with the tab's first data.
	}, [] );

	return (
		<div
			className={
				docked ? 'rl-cb-curriculum is-docked' : 'rl-cb-curriculum'
			}
		>
			<section
				className="rl-cb-curriculum__outline"
				aria-labelledby="rl-cb-curriculum-title"
			>
				<div className="rl-cb-curriculum__head">
					<h2
						className="rl-cb-section__title"
						id="rl-cb-curriculum-title"
					>
						{ __( 'Curriculum', 'rooster-lms' ) }{ ' ' }
						<span className="rl-cb-section__count">
							{ sprintf(
								/* translators: %d: number of lessons and quizzes. */
								_n(
									'%d item',
									'%d items',
									items.length,
									'rooster-lms'
								),
								items.length
							) }
						</span>
					</h2>
					<span className="rl-cb-curriculum__tools">
						{ ! docked && api.dock && (
							<DockModes
								mode={ api.dock.mode }
								setMode={ api.dock.setMode }
							/>
						) }
						<Button
							size="sm"
							variant="outline"
							onClick={ () => onAddSection() }
						>
							{ __( '+ Section', 'rooster-lms' ) }
						</Button>
						<Button
							size="sm"
							variant="outline"
							onClick={ () =>
								setDialog( {
									name: 'search',
									section:
										sections[ sections.length - 1 ] || null,
								} )
							}
						>
							{ __( 'Search materials', 'rooster-lms' ) }
						</Button>
						<Button
							size="sm"
							variant="primary"
							onClick={ () =>
								openPicker(
									sections[ sections.length - 1 ] || null
								)
							}
						>
							{ __( '+ Lesson', 'rooster-lms' ) }
						</Button>
					</span>
				</div>
				{ other && (
					<div className="rl-cb-langbanner" role="note">
						<span>
							{ sprintf(
								/* translators: %s: the language shown ("English"). */
								__(
									'You are editing the %s texts of this course. The structure is shared by every language.',
									'rooster-lms'
								),
								langName( lang, lang.current )
							) }
						</span>
						{ 'function' === typeof api.setLang && (
							<Button
								size="sm"
								variant="outline"
								onClick={ () => api.setLang( lang.default ) }
							>
								{ sprintf(
									/* translators: %s: the default language's name ("Ελληνικά"). */
									__( 'Edit in %s', 'rooster-lms' ),
									langName( lang, lang.default )
								) }
							</Button>
						) }
					</div>
				) }
				{ empty ? (
					<Empty
						title={ __( 'No lessons yet', 'rooster-lms' ) }
						text={ __(
							'Start with a section, then add lessons, quizzes and assignments, or reuse lessons you already have.',
							'rooster-lms'
						) }
						action={
							<Button
								variant="primary"
								size="sm"
								onClick={ () => onAddSection() }
							>
								{ __( 'Add a section', 'rooster-lms' ) }
							</Button>
						}
					/>
				) : (
					<Outline
						state={ data }
						kinds={ kinds }
						selected={ selected }
						readOnly={ false }
						onOpen={ ( i ) => setSelected( i.unit_id ) }
						onMoveItem={ onMoveItem }
						onMoveSection={ onMoveSection }
						onRenameSection={ onRenameSection }
						onRemoveSection={ onRemoveSection }
						onRemoveItem={ onRemoveItem }
						onFlag={ onFlag }
						onAvailability={ ( i ) =>
							setDialog( { name: 'availability', item: i } )
						}
						onAdd={ ( s ) => openPicker( s ) }
						onSearch={ ( s ) =>
							setDialog( { name: 'search', section: s } )
						}
						availability={ ( i ) =>
							availabilityText( i, ( utc ) =>
								localText( utc, zone )
							)
						}
						say={ api.say }
						editing={ editing }
						setEditing={ setEditing }
						menu={ menuFor }
					/>
				) }
				{ ! empty && (
					<Button
						// The full width of the outline: the kit's block button on a chrome screen.
						className={ cx(
							'rl-cb-curriculum__new-section',
							chromeUi() && 'rooster-lms-button--block'
						) }
						variant="outline"
						onClick={ () => onAddSection() }
					>
						{ __( 'New section', 'rooster-lms' ) }
					</Button>
				) }
			</section>
			{ ( () => {
				const pane = (
					<section
						className="rl-cb-curriculum__pane"
						aria-label={ __( 'Designer: lesson', 'rooster-lms' ) }
					>
						{ selected ? (
							<Suspense fallback={ <Skeleton /> }>
								<LessonPane
									key={ selected + ':' + lang.current }
									api={ api }
									unitId={ selected }
									item={ item }
									provider={ hints[ selected ] || '' }
									fresh={ fresh === selected }
									onFlag={ onFlag }
									onLesson={ onLesson }
									onClose={ () => setSelected( 0 ) }
								/>
							</Suspense>
						) : (
							<Empty
								title={ __( 'Pick a lesson', 'rooster-lms' ) }
								text={ __(
									'Its settings, files and questions open here. Enter on a lesson opens it too.',
									'rooster-lms'
								) }
							/>
						) }
					</section>
				);
				if ( ! docked ) {
					return pane;
				}
				return selected && paneSlot
					? createPortal( pane, paneSlot )
					: null;
			} )() }
			{ dialog && 'availability' === dialog.name && (
				<AvailabilityDialog
					item={
						items.find( ( i ) => i.id === dialog.item.id ) ||
						dialog.item
					}
					zone={ zone }
					onSave={ ( patch ) =>
						onFlag(
							items.find( ( i ) => i.id === dialog.item.id ) ||
								dialog.item,
							patch
						)
					}
					onClose={ () => setDialog( null ) }
				/>
			) }
			{ dialog && 'impact' === dialog.name && (
				<ImpactDialog
					item={ dialog.item }
					change={ dialog.change }
					impact={ dialog.impact }
					onAnswer={ ( yes ) => {
						setDialog( null );
						dialog.resolve( yes );
					} }
				/>
			) }
			{ dialog && 'picker' === dialog.name && (
				<Suspense fallback={ null }>
					<TypePicker
						api={ api }
						section={ dialog.section }
						sections={ sections }
						onPick={ ( kind, section, provider ) => {
							setDialog( null );
							onCreate( kind, section, provider );
						} }
						onClose={ () => setDialog( null ) }
					/>
				</Suspense>
			) }
			{ dialog && 'search' === dialog.name && (
				<Suspense fallback={ null }>
					<SearchMaterials
						api={ api }
						kinds={ kinds }
						section={ dialog.section }
						sections={ sections }
						onAdd={ ( ids, section ) => {
							setDialog( null );
							onPick( ids, section );
						} }
						onClose={ () => setDialog( null ) }
					/>
				</Suspense>
			) }
		</div>
	);
}
