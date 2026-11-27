/**
 * The Structure Builder app (SB-T; STRUCTURE-BUILDER-PLAN §2, SB-D02–SB-D05, SB-D15; design/SB-CONTRACT.md §9.3).
 *
 * State: the CONFIRMED model (what the server answered) plus the steps in flight; the model on screen = the pending
 * steps applied optimistically over the confirmed one, so a refused step simply drops out (reverted) and a late
 * answer merges cleanly. One user step = one adapter.apply() = one R135 request = one Undo entry. Undo entries come from
 * the server's inverse ops; tmp IDs are remapped everywhere once answered; others' changes (poll, conflict, a merged
 * tree) remove the undo entries touching them.
 *
 * Layout (§2.1): SLOTS.Topbar and SLOTS.Checklist on top; Levels (SLOTS.LevelsPane) · Structure (the treegrid) ·
 * Details (contract panels( freePanels(), node, api ) as tabs) at ≥ 1280 px; Levels as a tab beside Structure at
 * 768–1279; one pane with Details as a bottom sheet below 768. Everything inside <BuilderContext.Provider value={api}>.
 *
 * The BuilderApi (contract.js) is provided in full; SB-T adds (documented in its report): actions, clipboard, view /
 * setView, search / setSearch, expandAll / collapseTo, toggle / collapsed, selectNode, openMenu, startTypeDrag,
 * steps (the step builders of ops.js bound to the model), reasonMessage, retry, layout, components {SavedIndicator,
 * SearchBox, UndoButton}.
 */
import {
	useCallback,
	useEffect,
	useLayoutEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, _x, isRTL, sprintf } from '@wordpress/i18n';
import { doAction } from '@wordpress/hooks';
import { speak } from '@wordpress/a11y';
import {
	BuilderContext,
	CONFLICT,
	EVENTS,
	hasCapability,
	menuItems,
	panels,
} from './contract';
import { runShortcut } from './panels/common';
import { managerTitle } from './titles';
import { DIALOGS, SLOTS, freePanels, preloadPanels } from './slots';
import ApparentRootPath from './apparent-root';
import {
	applyOps,
	bigTreeCollapsed,
	changedIds,
	childTypesOf,
	childrenOf,
	fromPayload,
	levelsBelowTop,
	remapOps,
	replaceTree,
	rootOf,
	unitOf,
	visibleRows,
} from './model';
import { columnsOf } from './columns';
import {
	archiveStep,
	checkDrop,
	checkMove,
	createStep,
	defaultChildType,
	defaultName,
	deleteStep,
	indentCheck,
	lookStep,
	moveByStep,
	moveOps,
	nameOf,
	newTmp,
	orgLookStep,
	outdentCheck,
	parsePasteList,
	pasteStep,
	poolStep,
	reasonMessage,
	renameStep,
	restoreStep,
	topMost,
	typeStep,
	withTypesMode,
} from './ops';
import {
	dropTouching,
	droppedMessage,
	pushEntry,
	remapStack,
	removeEntry,
	undoLabel,
} from './undo';
import { createSaved, SavedIndicator } from './saved';
import { addToast, Toasts } from './toast';
import { lazyPart, loadParts } from './parts';
import {
	SearchBox,
	matchesMessage,
	noMatchMessage,
	searchTree,
	stepMatch,
} from './search';
import { focusAfterRemoval, focusRow, remapId, remapList } from './focus-map';
import { isTextField, keyMenuPoint, shortcutLetter } from './keyboard';
import {
	useBeforeUnload,
	useCoarsePointer,
	useCollapsed,
	useEvent,
	useLayout,
	useLocal,
	usePolling,
} from './hooks';
import Tree from './tree';
import { DockPanel, useDockPanel } from '../kit/dock-panel';
import { dragIds } from './drag';
import './tree.scss';

/** Above this many units the tree opens collapsed below level 2 (§2.6). */
export const BIG_TREE = 200;

/** SB-FX: the right-click menu, from the lazy `org-builder-ui` chunk (parts.js; plan §6 budget). */
const MenuHost = lazyPart( 'MenuHost' );

/**
 * Says a sentence through the live region.
 *
 * @param {string} message      Sentence.
 * @param {string} [politeness] 'polite' | 'assertive'.
 */
function say( message, politeness = 'polite' ) {
	if ( message ) {
		speak( message, politeness );
	}
}

/**
 * The sentence of a move's effect on people (§2.3).
 *
 * @param {Object}  impact  R135 impact.
 * @param {string}  where   The new parent's name.
 * @param {?Object} [title] managerTitle() of the new parent (SB-FIX UX-11).
 * @return {string} Sentence.
 */
export function impactSentence( impact, where, title = null ) {
	if ( ! impact || 'object' !== typeof impact ) {
		return '';
	}
	const parts = [];
	if ( impact.members_subtree > 0 ) {
		// SB-FIX UX-11 (§1c): the new place's managers by their title ("… under the Hotel managers of Hotel Patras").
		parts.push(
			title && title.named
				? sprintf(
						/* translators: 1: number of members, 2: unit name, 3: what the managers of that unit are called, plural ("Hotel managers"). */
						_n(
							'%1$d member now comes under the %3$s of %2$s.',
							'%1$d members now come under the %3$s of %2$s.',
							impact.members_subtree,
							'rooster-lms'
						),
						impact.members_subtree,
						where,
						title.plural
				  )
				: sprintf(
						/* translators: 1: number of members, 2: unit name. */
						_n(
							'%1$d member now under the managers of %2$s.',
							'%1$d members now under the managers of %2$s.',
							impact.members_subtree,
							'rooster-lms'
						),
						impact.members_subtree,
						where
				  )
		);
	}
	( impact.addons || [] ).forEach( ( line ) => {
		if ( line && line.label ) {
			parts.push( line.label + '.' );
		}
	} );
	return parts.join( ' ' );
}

/**
 * The sentence of an unarchive's skipped lines (§4.4).
 *
 * @param {Object} skipped {members, placements, assignments}.
 * @return {string} Sentence.
 */
export function skippedSentence( skipped ) {
	if ( ! skipped ) {
		return '';
	}
	const people =
		( Number( skipped.members ) || 0 ) +
		( Number( skipped.placements ) || 0 );
	const roles = Number( skipped.assignments ) || 0;
	const parts = [];
	if ( people ) {
		parts.push(
			sprintf(
				/* translators: %d: number of people. */
				_n(
					'%d person had left and was not placed back.',
					'%d people had left and were not placed back.',
					people,
					'rooster-lms'
				),
				people
			)
		);
	}
	if ( roles ) {
		parts.push(
			sprintf(
				/* translators: %d: number of roles. */
				_n(
					'%d role could not be given back.',
					'%d roles could not be given back.',
					roles,
					'rooster-lms'
				),
				roles
			)
		);
	}
	return parts.join( ' ' );
}

/**
 * Whether an R136 impact means the step must ask first (SB-D09, SB-Q9).
 *
 * @param {Object|null} impact Impact.
 * @return {boolean} Whether.
 */
export function needsAsking( impact ) {
	if ( ! impact ) {
		return true; // No numbers (network, no impact route): ask without them.
	}
	return (
		impact.members_subtree > 0 ||
		impact.members > 0 ||
		impact.extras > 0 ||
		impact.managers > 0 ||
		impact.cohorts_open > 0 ||
		impact.offerings_open > 0 ||
		( Array.isArray( impact.addons ) && impact.addons.length > 0 )
	);
}

/**
 * The message of a refused step.
 *
 * @param {import('./contract').StepError} error Error.
 * @param {import('./contract').Model}     model Model.
 * @param {import('./contract').Step}      step  Step.
 * @return {string} Message.
 */
export function errorMessage( error, model, step ) {
	const data = ( error && error.data ) || {};
	if ( error && error.code === CONFLICT.STRUCTURE ) {
		const op = step && step.ops && step.ops[ Number( data.op ) || 0 ];
		const unit = op && op.id ? unitOf( model, op.id ) : null;
		return unit
			? sprintf(
					/* translators: %s: unit name. */
					__(
						'%s was changed by someone else meanwhile; your step was not applied.',
						'rooster-lms'
					),
					unit.name
			  )
			: reasonMessage( 'conflict' );
	}
	if ( error && 'in_use' === error.code ) {
		return reasonMessage( 'in_use', data );
	}
	if ( error && 403 === error.status ) {
		return reasonMessage( 'forbidden' );
	}
	if ( error && 404 === error.status ) {
		return reasonMessage( 'not_found' );
	}
	if ( data.reason ) {
		return reasonMessage( data.reason, { ...data, max: model.maxDepth } );
	}
	return ( error && error.message ) || reasonMessage( '' );
}

/**
 * The app.
 *
 * @param {Object}                            props         Props.
 * @param {import('./contract').Boot}         props.boot    The boot object.
 * @param {import('./contract').Adapter|null} props.adapter The adapter of the boot's mode (null: none registered).
 * @return {Element} App.
 */
export default function App( { boot, adapter } ) {
	const [ model, setModel ] = useState( null );
	const [ failedLoad, setFailedLoad ] = useState( '' );
	useEffect( () => {
		if ( ! adapter ) {
			return;
		}
		let alive = true;
		Promise.resolve()
			.then( () => adapter.load( boot ) )
			.then(
				( loaded ) => alive && setModel( loaded ),
				( error ) =>
					alive &&
					setFailedLoad(
						( error && error.message ) ||
							__(
								'The structure could not be loaded.',
								'rooster-lms'
							)
					)
			);
		return () => {
			alive = false;
		};
	}, [ boot, adapter ] );

	if ( ! adapter ) {
		return (
			<div className="rl-ob rl-ob--empty">
				<p>
					{ __(
						'The builder is not available for this page.',
						'rooster-lms'
					) }
				</p>
			</div>
		);
	}
	if ( failedLoad ) {
		return (
			<div className="rl-ob rl-ob--empty" role="alert">
				<p>{ failedLoad }</p>
			</div>
		);
	}
	if ( ! model ) {
		return (
			<div className="rl-ob rl-ob--loading" aria-busy="true">
				<span className="rl-ob-spinner" aria-hidden="true" />
				<span>{ __( 'Loading the structure…', 'rooster-lms' ) }</span>
			</div>
		);
	}
	return <Builder boot={ boot } adapter={ adapter } initial={ model } />;
}

/** Owner 2026-10-23: where the details pane shows (the dock pattern of the Designer's outline). */
const PANE_MODES = [ 'right', 'left', 'floating' ];

/**
 * The pane's place saved through core's wp.apiFetch (read at call time, as panels/common.js rest() does).
 *
 * @param {Object} opts apiFetch options.
 * @return {Promise<*>} Answer.
 */
function paneFetch( opts ) {
	const apiFetch =
		'undefined' !== typeof window && window.wp && window.wp.apiFetch;
	return 'function' === typeof apiFetch
		? apiFetch( opts )
		: Promise.reject( new Error( 'apiFetch' ) );
}

/**
 * The builder once its first model is loaded.
 *
 * @param {Object} props         Props.
 * @param {Object} props.boot    Boot.
 * @param {Object} props.adapter Adapter.
 * @param {Object} props.initial First model.
 * @return {Element} Builder.
 */
export function Builder( { boot, adapter, initial } ) {
	const rootRef = useRef( null );
	const treeRef = useRef( null );
	const detailsRef = useRef( null );
	const rtl = isRTL();
	const coarse = useCoarsePointer();
	const layout = useLayout( rootRef );

	// ---- The model: confirmed + pending steps.
	const confirmed = useRef( initial );
	const pending = useRef( [] );
	const [ model, setModel ] = useState( initial );
	const modelRef = useRef( initial );
	// Owner 2026-10-23: the details pane docks on the right (the default) or the left, or floats over the page.
	const dock = useDockPanel( {
		saved: ( initial && initial.pane ) || null,
		prefKey: 'builder_pane',
		modes: PANE_MODES,
		start: ( saved ) =>
			saved && PANE_MODES.includes( saved.mode ) ? saved.mode : 'right',
		fetch: paneFetch,
	} );

	const recompute = useCallback( () => {
		const next = pending.current.reduce( ( m, p ) => {
			// SB-FIX BR-8: the adapter's own projection first (Pro's template mode: a slug that follows a name at once).
			const own =
				'function' === typeof adapter.optimistic
					? adapter.optimistic( m, p.step )
					: null;
			if ( own ) {
				return own;
			}
			return 'function' === typeof p.step.optimistic
				? p.step.optimistic( m )
				: applyOps( m, p.step.ops );
		}, confirmed.current );
		modelRef.current = next;
		setModel( next );
		return next;
	}, [ adapter ] );

	// ---- UI state.
	const [ undoStack, setUndoStack ] = useState( [] );
	const undoRef = useRef( [] );
	const setUndo = ( next ) => {
		undoRef.current = next;
		setUndoStack( next );
	};
	const [ selection, setSelection ] = useState( [] );
	const [ anchor, setAnchor ] = useState( null );
	const [ nodeOverride, setNodeOverride ] = useState( null );
	const [ focusId, setFocusId ] = useState(
		() => ( rootOf( initial ) || {} ).id
	);
	const [ cell, setCell ] = useState( -1 );
	const [ editing, setEditing ] = useState( null );
	const [ draft, setDraft ] = useState( null );
	const [ errors, setErrors ] = useState( () => new Map() );
	const [ clipboard, setClipboard ] = useState( [] );
	const [ menu, setMenu ] = useState( null );
	const [ dialogs, setDialogs ] = useState( [] );
	const [ toasts, setToasts ] = useState( [] );
	const [ query, setQuery ] = useState( '' );
	const [ matchIndex, setMatchIndex ] = useState( -1 );
	const [ searchFocus, setSearchFocus ] = useState( 0 );
	const [ typeFilter, setTypeFilter ] = useState( null );
	const [ banner, setBanner ] = useState( '' );
	const [ savedView, setSavedView ] = useState( {
		state: 'idle',
		waiting: 0,
		reason: '',
	} );
	const [ queueState, setQueueState ] = useState( {
		waiting: 0,
		inFlight: false,
		offline: false,
	} );
	const [ levelsTab, setLevelsTab ] = useState( 'units' );
	const [ sheetOpen, setSheetOpen ] = useState( false );
	const [ panelTab, setPanelTab ] = useLocal( 'rl-ob-panel', 'details' );
	const typeDrag = useRef( null );
	const focusAfter = useRef( null );
	const keyboardFocus = useRef( false );

	const orgKey = 'rl-ob-collapsed-' + ( model.org && model.org.id );
	const [ collapsed, setCollapsed ] = useCollapsed( orgKey, () => {
		if ( confirmed.current.units.length <= BIG_TREE ) {
			return [];
		}
		return bigTreeCollapsed( confirmed.current ); // SB-FIX BR-12.
	} );

	// ---- Saved indicator, fed by the adapter's queue (when it offers one) and by our own pending count.
	const saved = useRef( null );
	if ( ! saved.current ) {
		saved.current = createSaved( { onChange: setSavedView } );
	}
	useEffect( () => {
		if ( 'function' !== typeof adapter.subscribe ) {
			return undefined;
		}
		return adapter.subscribe( ( state ) => {
			setQueueState( state );
			saved.current.update( state );
		} );
	}, [ adapter ] );
	useEffect( () => () => saved.current.stop(), [] );
	useEffect( () => {
		const online = () => adapter.retryNow && adapter.retryNow();
		window.addEventListener( 'online', online );
		return () => window.removeEventListener( 'online', online );
	}, [ adapter ] );

	const pendingCount = pending.current.length;
	useBeforeUnload( pendingCount > 0 || queueState.waiting > 0 );

	// ---- Helpers.
	const toast = useEvent( ( message, opts = {} ) => {
		if ( message ) {
			setToasts( ( list ) => addToast( list, message, opts ) );
		}
	} );
	const setNodeError = useEvent( ( ids, message ) => {
		setErrors( ( map ) => {
			const next = new Map( map );
			ids.forEach( ( id ) => next.set( id, message ) );
			return next;
		} );
	} );
	const clearNodeErrors = useEvent( ( ids ) => {
		setErrors( ( map ) => {
			if ( ! ids.some( ( id ) => map.has( id ) ) ) {
				return map;
			}
			const next = new Map( map );
			ids.forEach( ( id ) => next.delete( id ) );
			return next;
		} );
	} );

	/**
	 * Replaces tmp IDs in every piece of state once a step's answer names them.
	 */
	const remapEverywhere = useEvent( ( ids ) => {
		if ( ! ids || ! Object.keys( ids ).length ) {
			return;
		}
		pending.current = pending.current.map( ( p ) => ( {
			...p,
			step: { ...p.step, ops: remapOps( p.step.ops, ids ) },
		} ) );
		setUndo( remapStack( undoRef.current, ids ) );
		setSelection( ( s ) => remapList( s, ids ) );
		setAnchor( ( a ) => remapId( a, ids ) );
		setFocusId( ( f ) => remapId( f, ids ) );
		setClipboard( ( c ) => remapList( c, ids ) );
		setEditing( ( e ) => ( e ? { ...e, id: remapId( e.id, ids ) } : e ) );
		setDraft( ( d ) =>
			d ? { ...d, parent: remapId( d.parent, ids ) } : d
		);
		if ( focusAfter.current ) {
			focusAfter.current = remapId( focusAfter.current, ids );
		}
	} );

	/**
	 * Others changed the tree (poll, conflict, a merged tree): drop the undo entries touching what changed.
	 */
	const othersChanged = useEvent( ( before, after, mine = [] ) => {
		const changed = changedIds( before, after );
		mine.forEach( ( id ) => changed.delete( id ) );
		if ( ! changed.size ) {
			return 0;
		}
		const { stack, dropped } = dropTouching( undoRef.current, changed );
		if ( dropped ) {
			setUndo( stack );
			toast( droppedMessage( dropped ), { tone: 'warning' } );
		}
		return changed.size;
	} );

	// ---- Running steps.
	// Steps coalesced by the queue share one answer: it is merged, pushed on the undo stack and toasted once.
	const answered = useRef( new WeakSet() );
	// SB-FIX BR-4: the units whose archive confirmation is open or loading.
	const archiving = useRef( new Set() );
	// SB-FIX BR-1: when the focus was in the tree as a step started (a keyboard move, a menu move, a drop, an undo).
	const stepFocus = useRef( 0 );
	const run = useEvent( ( step, opts = {} ) => {
		if ( ! step || ! step.ops || ! step.ops.length ) {
			return Promise.resolve( null );
		}
		const tree = treeRef.current;
		const doc = tree && tree.ownerDocument;
		stepFocus.current =
			doc && tree.contains( doc.activeElement ) ? Date.now() : 0;
		const before = modelRef.current;
		const entry = { step, id: newTmp( 'p' ) };
		pending.current = pending.current.concat( [ entry ] );
		const shown = recompute();
		if ( step.removes ) {
			focusAfter.current = focusAfterRemoval(
				before,
				step.removes,
				focusId
			);
		} else if ( undefined !== step.focus ) {
			focusAfter.current = step.focus;
		}
		doAction( EVENTS.changed, shown, step );
		const call = opts.entry
			? adapter.undo( opts.entry, confirmed.current )
			: adapter.apply( step, confirmed.current );
		return Promise.resolve( call ).then(
			( result ) => {
				pending.current = pending.current.filter(
					( p ) => p !== entry
				);
				const answer = ( result && result.answer ) || {};
				const sent = ( result && result.step ) || entry.step;
				if (
					result &&
					result.answer &&
					answered.current.has( result.answer )
				) {
					recompute();
					return result;
				}
				if (
					result &&
					result.answer &&
					'object' === typeof result.answer
				) {
					answered.current.add( result.answer );
				}
				const prev = confirmed.current;
				let next;
				if ( 'function' === typeof adapter.merge ) {
					next = adapter.merge( prev, answer, sent );
				} else {
					next = result && result.model ? result.model : prev;
				}
				confirmed.current = next;
				remapEverywhere( answer.ids || {} );
				if ( answer.tree ) {
					// base_rev was behind but every expect held: others changed things too.
					const mine = sent.ops
						.flatMap( ( o ) => [ o.id, o.parent, o.unit ] )
						.filter( ( x ) => undefined !== x );
					if (
						othersChanged( applyOps( prev, sent.ops ), next, mine )
					) {
						setBanner(
							__(
								'Updated with changes by others.',
								'rooster-lms'
							)
						);
					}
				}
				const shownNext = recompute();
				clearNodeErrors(
					sent.ops
						.map( ( o ) => o.id )
						.filter( ( x ) => undefined !== x )
				);

				let sentence = step.announce || '';
				if ( answer.impact ) {
					const move = sent.ops.find( ( o ) => 'unit.move' === o.op );
					const target = move
						? unitOf( shownNext, move.parent )
						: null;
					const where = target ? nameOf( shownNext, target ) : '';
					sentence = [
						sentence,
						impactSentence(
							answer.impact,
							where,
							target ? managerTitle( shownNext, target ) : null
						),
					]
						.filter( Boolean )
						.join( ' ' );
				}
				if ( answer.skipped ) {
					sentence = [ sentence, skippedSentence( answer.skipped ) ]
						.filter( Boolean )
						.join( ' ' );
				}
				if (
					step.switchesMode ||
					( prev.structure === 'levels' &&
						next.structure === 'types' )
				) {
					sentence = [
						sentence,
						__(
							'Levels became unit types so this step could be saved.',
							'rooster-lms'
						),
					]
						.filter( Boolean )
						.join( ' ' );
				}
				if ( opts.entry ) {
					setUndo( removeEntry( undoRef.current, opts.entry ) );
					doAction( EVENTS.undone, opts.entry );
					say( sentence );
					if ( answer.skipped ) {
						toast( skippedSentence( answer.skipped ), {
							tone: 'warning',
						} );
					}
				} else {
					const undoEntry = result ? result.undo : null;
					if ( undoEntry ) {
						setUndo( pushEntry( undoRef.current, undoEntry ) );
					}
					say( sentence );
					if ( ! step.quiet ) {
						let text = sentence || step.label;
						if (
							! undoEntry &&
							result &&
							'levels_shape' === result.reason
						) {
							text = __(
								'Saved. This step can’t be undone: levels can’t come back with this shape.',
								'rooster-lms'
							);
						}
						toast( text, { tone: 'success', entry: undoEntry } );
					}
				}
				doAction( EVENTS.saved, answer, sent );
				doAction( EVENTS.changed, shownNext, null );
				return result;
			},
			( error ) => {
				pending.current = pending.current.filter(
					( p ) => p !== entry
				);
				const err = error || {};
				if ( 'cleared' === err.code ) {
					recompute();
					return null;
				}
				const merged = !! (
					err.code === CONFLICT.STRUCTURE &&
					err.data &&
					err.data.tree
				);
				if ( merged ) {
					const prev = confirmed.current;
					confirmed.current = replaceTree( prev, err.data.tree );
					if ( adapter.setRev ) {
						adapter.setRev( confirmed.current.rev );
					}
					othersChanged( prev, confirmed.current );
					setBanner(
						__( 'Updated with changes by others.', 'rooster-lms' )
					);
					doAction( EVENTS.conflict, err );
				} else if ( 404 === err.status ) {
					resync();
				}
				// SB-FIX BR-9: named from the confirmed tree (the server's names, after a merge), never from this step's
				// own refused value.
				const message = errorMessage( err, confirmed.current, step );
				recompute();
				const touched = step.ops
					.map( ( o ) => o.id || o.unit || o.parent )
					.filter(
						( x ) =>
							undefined !== x && unitOf( confirmed.current, x )
					);
				if ( touched.length ) {
					setNodeError( touched.slice( 0, 1 ), message );
				}
				if ( opts.entry ) {
					// An undo the server refuses keeps its entry and says why (§2.8) — unless the adapter says the entry
					// no longer fits the current state (SB-FIX CORRECT-2: reason stale_undo), which drops it.
					if ( err.data && 'stale_undo' === err.data.reason ) {
						setUndo( removeEntry( undoRef.current, opts.entry ) );
					}
					toast( message, { tone: 'error' } );
				} else if ( ! err.dependent ) {
					toast( message, { tone: 'error' } );
				}
				if ( merged ) {
					// The banner explains it and the tree is current: no "Couldn't save" beside it (SB-FIX BR-9).
					saved.current.settle();
				} else {
					saved.current.fail( message );
				}
				say( message, 'assertive' );
				doAction( EVENTS.failed, err, step );
				return Promise.reject( err );
			}
		);
	} );

	/**
	 * A user step (errors are reported by run(); callers inside the app do not handle them).
	 */
	const apply = useEvent( ( step ) => run( step ).catch( () => null ) );

	const resync = useEvent( () => {
		if ( 'function' !== typeof adapter.poll ) {
			return Promise.resolve();
		}
		return adapter.poll( '' ).then(
			( fresh ) => {
				if ( fresh ) {
					const prev = confirmed.current;
					confirmed.current = { ...fresh, view: prev.view };
					othersChanged( prev, confirmed.current );
					recompute();
				}
			},
			() => {}
		);
	} );

	// ---- Polling (§2.9).
	const idle =
		0 === pendingCount &&
		! editing &&
		! draft &&
		! menu &&
		! dialogs.length;
	usePolling( idle && 'function' === typeof adapter.poll, () =>
		adapter.poll( confirmed.current.rev ).then( ( fresh ) => {
			if ( ! fresh || pending.current.length ) {
				return;
			}
			const prev = confirmed.current;
			confirmed.current = { ...fresh, view: prev.view };
			if ( othersChanged( prev, confirmed.current ) ) {
				setBanner(
					__( 'Updated with changes by others.', 'rooster-lms' )
				);
				doAction( EVENTS.conflict, {
					status: 200,
					code: 'poll',
					message: '',
					data: {},
				} );
			}
			recompute();
		} )
	);

	// ---- Focus after renders.
	useEffect( () => {
		const wanted = focusAfter.current;
		if ( null !== wanted && unitOf( model, wanted ) ) {
			// The node a step asked for (a new row once named, the next sibling after an archive).
			focusAfter.current = null;
			setFocusId( wanted );
			keyboardFocus.current = true;
			return;
		}
		if (
			! unitOf( model, focusId ) &&
			( null === wanted || 'string' !== typeof wanted )
		) {
			const root = rootOf( model );
			if ( root ) {
				setFocusId( root.id );
			}
		}
	}, [ model, focusId ] );
	useEffect( () => {
		if (
			keyboardFocus.current &&
			! editing &&
			! draft &&
			! menu &&
			! dialogs.length
		) {
			// SB-FIX BR-4: kept for the next render when the row is not there yet (a dialog closing in the same render
			// as an archive: the focus moves on to the next row once the app picked it).
			if ( focusRow( treeRef.current, focusId, cell ) ) {
				keyboardFocus.current = false;
			}
		}
	}, [ focusId, cell, editing, draft, menu, dialogs.length ] );

	// ---- SB-FIX BR-1: a step that reorders or reparents rows moves the focused row in the DOM (insertBefore), which
	// blurs it in Chromium: the keyboard user was left on <body>. When the focus was in the tree as the step started
	// (within the last seconds) and is now nowhere (body), the roving row gets it back.
	const restoreStepFocus = () => {
		const tree = treeRef.current;
		const doc = tree && tree.ownerDocument;
		if (
			! stepFocus.current ||
			Date.now() - stepFocus.current > 3000 ||
			! doc ||
			editing ||
			draft ||
			menu ||
			dialogs.length
		) {
			return;
		}
		const active = doc.activeElement;
		if ( active && active !== doc.body ) {
			if ( ! tree.contains( active ) ) {
				stepFocus.current = 0; // The focus went elsewhere on purpose.
			}
			return;
		}
		focusRow( tree, focusId, cell );
	};

	// ---- Search and filters.
	const search = useMemo(
		() => searchTree( model, query ),
		[ model, query ]
	);
	const keep = useMemo( () => {
		if ( typeFilter ) {
			const ids = new Set();
			model.units.forEach( ( u ) => {
				if ( u.type_id === typeFilter ) {
					ids.add( u.id );
					let p = unitOf( model, u.parent_id );
					while ( p && ! ids.has( p.id ) ) {
						ids.add( p.id );
						p = unitOf( model, p.parent_id );
					}
				}
			} );
			const root = rootOf( model );
			if ( root ) {
				ids.add( root.id );
			}
			return search.keep
				? new Set(
						[ ...ids ].filter( ( id ) => search.keep.has( id ) )
				  )
				: ids;
		}
		return search.keep;
	}, [ model, search, typeFilter ] );
	const rows = useMemo(
		() => visibleRows( model, collapsed, keep ),
		[ model, collapsed, keep ]
	);
	// SB-FIX BR-1: after the rows changed (restoreStepFocus() above).
	// eslint-disable-next-line react-hooks/exhaustive-deps -- runs when the rows change.
	useLayoutEffect( restoreStepFocus, [ rows ] );
	useEffect( () => {
		if ( query.trim() ) {
			say( matchesMessage( search.matches.length ) );
		}
		setMatchIndex( -1 );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- announce when the query changes.
	}, [ query ] );

	// ---- The current node.
	const current = useMemo( () => {
		if ( nodeOverride ) {
			if ( 'type' === nodeOverride.kind ) {
				const type = model.types.find(
					( t ) => t.id === nodeOverride.id
				);
				return type ? { kind: 'type', id: type.id, data: type } : null;
			}
			if ( 'level' === nodeOverride.kind ) {
				const level = model.levels.find(
					( l ) => l.depth === nodeOverride.id
				);
				return level
					? { kind: 'level', id: level.depth, data: level }
					: null;
			}
			return nodeOverride;
		}
		const unit = unitOf(
			model,
			selection.length ? selection[ 0 ] : focusId
		);
		if ( ! unit ) {
			return null;
		}
		if ( 0 === unit.depth ) {
			return { kind: 'org', id: model.org.id, data: model.org, unit };
		}
		return { kind: 'unit', id: unit.id, data: unit };
	}, [ model, selection, focusId, nodeOverride ] );

	// ---- Collapse / expand.
	const toggle = useEvent( ( id ) => {
		const next = new Set( collapsed );
		if ( next.has( id ) ) {
			next.delete( id );
		} else {
			next.add( id );
		}
		setCollapsed( next );
	} );
	const expand = useEvent( ( ids ) => {
		const next = new Set( collapsed );
		ids.forEach( ( id ) => next.delete( id ) );
		setCollapsed( next );
	} );
	const expandAll = useEvent( () => setCollapsed( new Set() ) );
	const collapseTo = useEvent( ( level ) => {
		const parents = new Set( model.units.map( ( u ) => u.parent_id ) );
		// SB-FIX BR-12: levels count from the top row (an apparent root unit keeps its true depth).
		const top = rootOf( model );
		const base = top ? Number( top.depth ) || 0 : 0;
		setCollapsed(
			new Set(
				model.units
					.filter(
						( u ) => u.depth - base >= level && parents.has( u.id )
					)
					.map( ( u ) => u.id )
			)
		);
	} );

	// ---- Dialogs.
	const openDialog = useEvent( ( name, props = {} ) => {
		const loader = DIALOGS[ name ];
		if ( ! loader ) {
			return Promise.resolve( null );
		}
		return new Promise( ( resolve ) => {
			Promise.resolve()
				.then( loader )
				.then(
					( mod ) => {
						const Component = mod && ( mod.default || mod );
						if ( 'function' !== typeof Component ) {
							resolve( null );
							return;
						}
						const key = newTmp( 'd' );
						const returnTo = rootRef.current
							? rootRef.current.ownerDocument.activeElement
							: null;
						setDialogs( ( list ) =>
							list.concat( [
								{
									key,
									name,
									props,
									Component,
									close: ( result ) => {
										setDialogs( ( l ) =>
											l.filter( ( d ) => d.key !== key )
										);
										if (
											returnTo &&
											'function' ===
												typeof returnTo.focus &&
											returnTo.isConnected
										) {
											returnTo.focus();
										} else {
											keyboardFocus.current = true;
										}
										resolve(
											undefined === result ? null : result
										);
									},
								},
							] )
						);
					},
					() => {
						toast(
							__(
								'This part of the builder could not be loaded.',
								'rooster-lms'
							),
							{ tone: 'error' }
						);
						resolve( null );
					}
				);
		} );
	} );

	const impact = useEvent( ( op ) =>
		'function' === typeof adapter.impact
			? Promise.resolve( adapter.impact( op ) ).catch( () => null )
			: Promise.resolve( null )
	);

	// ---- Selection.
	const select = useEvent( ( id, how = 'one' ) => {
		setNodeOverride( null );
		const unit = unitOf( modelRef.current, id );
		if ( ! unit ) {
			return;
		}
		setFocusId( id );
		setCell( -1 );
		let next;
		if ( 'toggle' === how && unit.depth > 0 ) {
			next = selection.includes( id )
				? selection.filter( ( s ) => s !== id )
				: selection.concat( [ id ] );
			setAnchor( id );
		} else if ( 'range' === how && unit.depth > 0 ) {
			const from =
				null !== anchor && unitOf( modelRef.current, anchor )
					? anchor
					: focusId;
			const list = [];
			const a = rows.findIndex( ( r ) => r.unit.id === from );
			const b = rows.findIndex( ( r ) => r.unit.id === id );
			if ( a >= 0 && b >= 0 ) {
				const [ lo, hi ] = a < b ? [ a, b ] : [ b, a ];
				rows.slice( lo, hi + 1 ).forEach( ( r ) => {
					if ( r.unit.depth > 0 && ! r.unit.context ) {
						list.push( r.unit.id );
					}
				} );
			}
			next = list.length ? list : [ id ];
		} else {
			next = [ id ];
			setAnchor( id );
		}
		setSelection( next );
		doAction( EVENTS.selected, next );
	} );

	// ---- Opening the Details.
	const openPanel = useEvent( ( tab, nodeId ) => {
		if (
			undefined !== nodeId &&
			null !== nodeId &&
			unitOf( modelRef.current, nodeId )
		) {
			select( nodeId, 'one' );
		}
		if ( tab ) {
			setPanelTab( tab );
		}
		setSheetOpen( true );
		setTimeout( () => {
			const el =
				detailsRef.current &&
				detailsRef.current.querySelector( '[role="tabpanel"]' );
			if ( el ) {
				el.focus();
			}
		}, 0 );
	} );

	// ---- Actions (menu items, keys, panels).
	const actions = useMemo( () => {
		const m = () => modelRef.current;
		const a = {
			addChild( parentId, typeId ) {
				const parent = unitOf( m(), parentId );
				if ( ! parent || ! parent.can.add || 'archived' === m().view ) {
					return;
				}
				const type = typeId || defaultChildType( m(), parentId );
				expand( [ parentId ] );
				setEditing( null );
				setDraft( {
					key: newTmp( 'r' ),
					parent: parentId,
					type_id: type,
					value: defaultName( m(), type, parent.depth + 1 ),
					level: parent.depth + 2,
				} );
			},
			addSeveral( parentId ) {
				const parent = unitOf( m(), parentId );
				if ( ! parent || ! parent.can.add ) {
					return;
				}
				openDialog( 'paste', { parent: parentId } ).then(
					( result ) => {
						if ( ! result ) {
							return;
						}
						const lines = Array.isArray( result.lines )
							? result.lines
							: parsePasteList(
									result.text || '',
									m().limits.max_paste
							  ).lines;
						const verdict = pasteStep( m(), parentId, lines );
						if ( ! verdict.ok ) {
							toast( verdict.message, { tone: 'error' } );
							say( verdict.message, 'assertive' );
							return;
						}
						expand( [ parentId ] );
						apply( verdict.step );
					}
				);
			},
			rename( id, field = 'name' ) {
				const unit = unitOf( m(), id );
				if ( ! unit ) {
					return;
				}
				if ( 0 === unit.depth ) {
					openPanel( 'org', id );
					return;
				}
				if ( ! unit.can.rename ) {
					say(
						__(
							'Only the managers above it can rename it.',
							'rooster-lms'
						),
						'assertive'
					);
					return;
				}
				setDraft( null );
				setEditing( {
					id,
					field,
					value: 'address' === field ? unit.address : unit.name,
				} );
			},
			moveTo( ids ) {
				const moved = topMost( m(), ids );
				if ( ! moved.length ) {
					return;
				}
				openDialog( 'moveTo', { ids: moved } ).then( ( result ) => {
					if ( ! result || undefined === result.parent ) {
						return;
					}
					a.moveInto(
						moved,
						result.parent,
						result.position || 0,
						result.type_id
					);
				} );
			},
			moveInto( ids, parentId, position, typeId ) {
				const model2 = m();
				const verdict = checkMove( model2, ids, parentId );
				if ( ! verdict.ok ) {
					toast( verdict.message, { tone: 'error' } );
					say( verdict.message, 'assertive' );
					return;
				}
				const siblings = childrenOf( model2, parentId ).filter(
					( u ) => ! ids.includes( u.id )
				);
				const placement =
					position > 0 && siblings[ position - 1 ]
						? {
								parentId,
								anchor: siblings[ position - 1 ].id,
								zone: 'before',
						  }
						: { parentId, anchor: null, zone: 'inside' };
				const retype = { ...( verdict.retype || {} ) };
				if ( typeId ) {
					ids.forEach( ( id ) => {
						retype[ id ] = typeId;
					} );
				}
				const ops = moveOps( model2, ids, placement, retype );
				if ( ! ops.length ) {
					return;
				}
				const parent = unitOf( model2, parentId );
				apply( {
					label:
						1 === ids.length
							? sprintf(
									/* translators: %s: unit name. */
									__( 'Move %s', 'rooster-lms' ),
									unitOf( model2, ids[ 0 ] ).name
							  )
							: sprintf(
									/* translators: %d: number of units. */
									_n(
										'Move %d unit',
										'Move %d units',
										ids.length,
										'rooster-lms'
									),
									ids.length
							  ),
					ops,
					focus: ids[ 0 ],
					announce: sprintf(
						/* translators: %s: unit name. */
						__( 'Moved into %s.', 'rooster-lms' ),
						nameOf( model2, parent )
					),
				} );
			},
			moveBy( id, delta ) {
				const step = moveByStep( m(), id, delta );
				if ( step ) {
					apply( step );
				}
			},
			indent( id ) {
				a.runVerdict( indentCheck( m(), id ) );
			},
			outdent( id ) {
				a.runVerdict( outdentCheck( m(), id ) );
			},
			runVerdict( verdict ) {
				if ( verdict.ok ) {
					apply( verdict.step );
				} else if ( verdict.message ) {
					say( verdict.message, 'assertive' );
					toast( verdict.message, { tone: 'error' } );
				}
			},
			cut( ids ) {
				const moved = topMost( m(), ids ).filter(
					( id ) => unitOf( m(), id ).can.move_out
				);
				setClipboard( moved );
				if ( moved.length ) {
					say(
						sprintf(
							/* translators: %d: number of units. */
							_n(
								'%d unit cut: paste it inside (Ctrl+V) or after (Ctrl+Shift+V) another unit.',
								'%d units cut: paste them inside (Ctrl+V) or after (Ctrl+Shift+V) another unit.',
								moved.length,
								'rooster-lms'
							),
							moved.length
						)
					);
				}
			},
			paste( targetId, zone ) {
				if ( ! clipboard.length ) {
					return;
				}
				const verdict = checkDrop( m(), clipboard, targetId, zone );
				if ( verdict.ok ) {
					setClipboard( [] );
				}
				a.runVerdict( verdict );
			},
			changeType( ids, typeId ) {
				const step = typeStep( m(), ids, typeId );
				if ( step ) {
					apply( step );
				}
			},
			openPanel,
			invite( id ) {
				openDialog( 'invite', { unit: id } );
			},
			viewMembers( id ) {
				const links = ( boot && boot.links ) || {};
				if ( links.members ) {
					const url = new URL( links.members, window.location.href );
					url.searchParams.set( 'rl_unit', String( id ) );
					window.location.assign( url.toString() );
				}
			},
			look( ids, key ) {
				const step = lookStep( m(), ids, key );
				if ( step ) {
					apply( step );
				}
			},
			orgLook( key ) {
				const step = orgLookStep( m(), key );
				if ( step ) {
					apply( step );
				}
			},
			pool( id, limit ) {
				const step = poolStep( m(), id, limit );
				if ( step ) {
					apply( step );
				}
			},
			archive( ids ) {
				const step = archiveStep( m(), ids );
				if ( ! step ) {
					return;
				}
				// SB-FIX BR-4: one pending confirmation per set of units (a second Delete while it loads does nothing),
				// and the dialog opens at once in its loading state ("Checking what this would change…"), filled in when
				// R136 answers; nothing to ask (an empty unit) closes it and archives at once, as before.
				const key = step.ops
					.map( ( op ) => String( op.id ) )
					.join( ',' );
				if ( archiving.current.has( key ) ) {
					return;
				}
				archiving.current.add( key );
				const first = step.ops[ 0 ];
				const load = () =>
					Promise.all(
						step.ops.map( ( op ) =>
							impact( {
								op: 'unit.archive',
								id: op.id,
								cascade: true,
							} )
						)
					).then( ( answers ) => {
						const refused = answers.find( ( x ) => x && x.refused );
						if ( refused ) {
							return { refused: refused.refused };
						}
						return answers.some( ( x ) => null === x )
							? null
							: sumImpacts( answers );
					} );
				openDialog( 'confirmImpact', {
					op: first,
					title: step.label,
					load,
					quiet: ( total ) =>
						!! total && ! total.refused && ! needsAsking( total ),
				} ).then( ( ok ) => {
					archiving.current.delete( key );
					if ( true === ok || ( ok && ok.confirmed ) ) {
						apply( step );
					}
				} );
			},
			restore( id, typeId ) {
				const step = restoreStep( m(), id, typeId );
				if ( step ) {
					apply( step );
				}
			},
			deletePermanently( id ) {
				const step = deleteStep( m(), id );
				if ( ! step ) {
					return;
				}
				impact( { op: 'unit.delete', id } ).then( ( answer ) =>
					openDialog( 'confirmImpact', {
						op: step.ops[ 0 ],
						title: step.label,
						impact: answer,
						permanent: true,
					} ).then( ( ok ) => {
						if ( true === ok || ( ok && ok.confirmed ) ) {
							apply( { ...step, quiet: false } );
						}
					} )
				);
			},
			applyTemplate() {
				// The gallery only picks; the apply flow (mapping or ask-first, R122 PUT, reload) is SB-P's (in the lazy
				// `org-builder-ui` chunk, SB-FX).
				return loadParts().then( ( parts ) =>
					parts.applyTemplate( apiRef.current )
				);
			},
			// Unit types (Levels pane / type menu).
			addType( parentTypeId ) {
				const tmp = newTmp( 't' );
				const op = {
					op: 'type.add',
					tmp,
					singular: __( 'New type', 'rooster-lms' ),
					plural: __( 'New types', 'rooster-lms' ),
					top: null === parentTypeId,
				};
				if ( null !== parentTypeId ) {
					op.parents = [ parentTypeId ];
				}
				const step = withTypesMode( m(), {
					label: __( 'Add a unit type', 'rooster-lms' ),
					ops: [ op ],
					announce: __( 'Unit type added.', 'rooster-lms' ),
				} );
				run( step )
					.then( ( result ) => {
						const id =
							result && result.answer && result.answer.ids
								? result.answer.ids[ tmp ]
								: null;
						if ( id ) {
							a.openTypePanel( id );
						}
					} )
					.catch( () => null );
			},
			typeUpdate( typeId, fields ) {
				const type = m().types.find( ( t ) => t.id === typeId );
				if ( ! type ) {
					return;
				}
				const expect = {};
				Object.keys( fields ).forEach( ( k ) => {
					expect[ k ] = type[ k ];
				} );
				apply( {
					label: sprintf(
						/* translators: %s: unit type ("Department"). */
						__( 'Change %s', 'rooster-lms' ),
						type.singular
					),
					ops: [
						{ op: 'type.update', id: typeId, ...fields, expect },
					],
					announce: sprintf(
						/* translators: %s: unit type ("Department"). */
						__( '%s saved.', 'rooster-lms' ),
						type.singular
					),
				} );
			},
			typeMove( typeId, delta ) {
				const ids = m().types.map( ( t ) => t.id );
				const i = ids.indexOf( typeId );
				const j = i + delta;
				if ( i < 0 || j < 0 || j >= ids.length ) {
					return;
				}
				ids.splice( i, 1 );
				ids.splice( j, 0, typeId );
				apply( {
					label: __( 'Reorder unit types', 'rooster-lms' ),
					ops: [ { op: 'type.order', ids } ],
					coalesce: 'type.order',
					announce: __( 'Unit types reordered.', 'rooster-lms' ),
				} );
			},
			removeType( typeId ) {
				const type = m().types.find( ( t ) => t.id === typeId );
				if ( ! type ) {
					return;
				}
				impact( { op: 'type.remove', id: typeId } ).then(
					( answer ) => {
						if ( answer && answer.refused ) {
							const message = reasonMessage(
								answer.refused.reason,
								answer.refused
							);
							toast( message, { tone: 'error' } );
							say( message, 'assertive' );
							return;
						}
						const label = sprintf(
							/* translators: %s: unit type ("Department"). */
							__( 'Remove the type %s', 'rooster-lms' ),
							type.singular
						);
						openDialog( 'confirmImpact', {
							op: { op: 'type.remove', id: typeId },
							title: label,
							impact: answer,
							permanent: true,
						} ).then( ( ok ) => {
							if ( true === ok || ( ok && ok.confirmed ) ) {
								apply( {
									label,
									ops: [ { op: 'type.remove', id: typeId } ],
									announce: sprintf(
										/* translators: %s: unit type ("Department"). */
										__( 'Type %s removed.', 'rooster-lms' ),
										type.singular
									),
								} );
								setNodeOverride( null );
							}
						} );
					}
				);
			},
			// SB-FX: a type dropped onto another type's middle: it may now hold this type (type.update children, with
			// expect; the server's inverse is the Undo).
			makeChildType( childId, parentTypeId ) {
				const step = childTypeStep( m(), childId, parentTypeId );
				if ( step ) {
					apply( step );
				}
			},
			// SB-FX: a type dropped before / after another type (type.order).
			typePlace( typeId, targetId, zone ) {
				const ids = m().types.map( ( t ) => t.id );
				const from = ids.indexOf( typeId );
				if ( from < 0 || typeId === targetId ) {
					return;
				}
				ids.splice( from, 1 );
				const at = ids.indexOf( targetId );
				if ( at < 0 ) {
					return;
				}
				ids.splice( 'after' === zone ? at + 1 : at, 0, typeId );
				apply( {
					label: __( 'Reorder unit types', 'rooster-lms' ),
					ops: [ { op: 'type.order', ids } ],
					coalesce: 'type.order',
					announce: __( 'Unit types reordered.', 'rooster-lms' ),
				} );
			},
			openTypePanel( typeId ) {
				setNodeOverride( { kind: 'type', id: typeId } );
				setPanelTab( 'type' );
				setSheetOpen( true );
			},
			filterType( typeId ) {
				setTypeFilter( typeId );
				setLevelsTab( 'units' );
			},
		};
		return a;
		// eslint-disable-next-line react-hooks/exhaustive-deps -- reads the model through modelRef.
	}, [ clipboard, boot ] );

	// ---- Undo.
	const undoBusy = useRef( false );
	const undo = useEvent( () => {
		const top = undoRef.current[ undoRef.current.length - 1 ];
		if ( ! top || undoBusy.current ) {
			if ( ! top ) {
				say( __( 'Nothing to undo.', 'rooster-lms' ) );
			}
			return Promise.resolve();
		}
		undoBusy.current = true;
		const step = {
			label: top.label,
			ops: top.ops,
			undo: true,
			announce: sprintf(
				/* translators: %s: step name ("Move Kitchen"). */
				__( 'Undone: %s.', 'rooster-lms' ),
				top.label
			),
		};
		return run( step, { entry: top } )
			.catch( () => null )
			.then( () => {
				undoBusy.current = false;
			} );
	} );

	// ---- Reload (a template applied, an organisation switch, Reload after an error).
	const reload = useEvent( ( replacement ) => {
		const done = ( fresh ) => {
			if ( ! fresh ) {
				return;
			}
			const next =
				fresh.units && fresh.org && ! fresh.mode
					? fromPayload( fresh )
					: fresh;
			const switched = confirmed.current.org.id !== next.org.id;
			confirmed.current = next;
			pending.current = [];
			if ( switched ) {
				setUndo( [] );
				setSelection( [] );
				setClipboard( [] );
				setTypeFilter( null );
			} else {
				setUndo( [] );
			}
			setEditing( null );
			setDraft( null );
			setErrors( new Map() );
			recompute();
			doAction( EVENTS.changed, next, null );
		};
		if ( replacement ) {
			done( replacement );
			return Promise.resolve();
		}
		if ( 'function' === typeof adapter.fetch ) {
			return adapter
				.fetch( { archived: 'archived' === confirmed.current.view } )
				.then( done, () => {} );
		}
		return resync();
	} );

	// SB-FIX UX-14: a local change of the confirmed model that no step carries (e.g. the checklist's course count after
	// an offering or intake was created elsewhere): the undo stack and the steps in flight stay.
	const patchModel = useEvent( ( fn ) => {
		const next = 'function' === typeof fn ? fn( confirmed.current ) : null;
		if ( next && next !== confirmed.current ) {
			confirmed.current = next;
			recompute();
		}
	} );

	const setView = useEvent( ( view ) => {
		if (
			view === confirmed.current.view ||
			'function' !== typeof adapter.fetch
		) {
			return Promise.resolve();
		}
		return adapter.fetch( { archived: 'archived' === view } ).then(
			( fresh ) => {
				confirmed.current = fresh;
				pending.current = [];
				setSelection( [] );
				setEditing( null );
				setDraft( null );
				setNodeOverride( null );
				recompute();
				say(
					'archived' === view
						? __( 'Showing archived units.', 'rooster-lms' )
						: __( 'Showing active units.', 'rooster-lms' )
				);
			},
			() =>
				toast( __( 'The view could not be loaded.', 'rooster-lms' ), {
					tone: 'error',
				} )
		);
	} );

	const switchOrg = useEvent( ( orgId ) => {
		if ( 'function' !== typeof adapter.fetch ) {
			return Promise.resolve();
		}
		return adapter.fetch( { orgId } ).then(
			( fresh ) => reload( fresh ),
			() =>
				toast(
					__(
						'The organisation could not be loaded.',
						'rooster-lms'
					),
					{ tone: 'error' }
				)
		);
	} );

	// ---- Tree callbacks.
	const cb = useRef( null );
	// SB-FIX UX-4: the tree's columns follow the adapter's capabilities and the mode.
	const columns = useMemo(
		() => columnsOf( modelRef.current, adapter ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- the mode never changes in place.
		[ adapter ]
	);
	const openMenu = useEvent( ( id, position ) => {
		const unit = unitOf( modelRef.current, id );
		if ( ! unit || unit.context ) {
			return;
		}
		if ( ! selection.includes( id ) ) {
			select( id, 'one' );
		} else {
			setFocusId( id );
		}
		setMenu( {
			id,
			position,
			node:
				0 === unit.depth
					? {
							kind: 'org',
							id: modelRef.current.org.id,
							data: modelRef.current.org,
							unit,
					  }
					: { kind: 'unit', id, data: unit },
		} );
	} );
	const openNodeMenu = useEvent( ( node, position ) => {
		setMenu( { id: null, position, node } );
	} );

	const editCommit = useEvent( ( id, field, value, how ) => {
		const step = renameStep( modelRef.current, id, { [ field ]: value } );
		setEditing( null );
		keyboardFocus.current = 'blur' !== how;
		if ( step ) {
			apply( step );
		}
		if ( 'tab' === how && 'name' === field ) {
			const unit = unitOf( modelRef.current, id );
			if ( unit ) {
				setEditing( { id, field: 'address', value: unit.address } );
				keyboardFocus.current = false;
			}
		}
		return true;
	} );

	const draftCommit = useEvent( ( value, how ) => {
		const d = draft;
		if ( ! d ) {
			return true;
		}
		if ( 'blur' === how && value === d.value ) {
			setDraft( null );
			return true;
		}
		const step = createStep( modelRef.current, d.parent, {
			name: value,
			type_id: d.type_id,
		} );
		apply( step );
		if ( 'enter' === how ) {
			// Fast entry: a new sibling row opens at once.
			setDraft( { ...d, key: newTmp( 'r' ) } );
		} else {
			setDraft( null );
			focusAfter.current = step.tmp;
		}
		return true;
	} );

	const doAct = useEvent( ( action, id ) => {
		const mdl = modelRef.current;
		const ids =
			selection.length > 1 && selection.includes( id )
				? selection
				: [ id ];
		switch ( action ) {
			case 'open': {
				const showing =
					current &&
					( current.id === id ||
						( current.unit && current.unit.id === id ) );
				const visible = 'narrow' !== layout || sheetOpen;
				if ( showing && visible ) {
					setCell( 0 );
					keyboardFocus.current = true;
				} else {
					select( id, 'one' );
					openPanel( null );
				}
				return;
			}
			case 'rename':
				actions.rename( id, 'name' );
				return;
			case 'add-child': {
				if ( ! unitOf( mdl, id ) ) {
					return;
				}
				const types = childTypesOf( mdl, id );
				if ( types.length > 1 ) {
					const el =
						treeRef.current &&
						treeRef.current.querySelector(
							`[data-node="${ String( id ) }"]`
						);
					const rect = el
						? el.getBoundingClientRect()
						: { left: 0, bottom: 0 };
					openMenu( id, keyMenuPoint( rect, rtl ) ); // SB-FIX I18N-10.
					return;
				}
				actions.addChild( id, types.length ? types[ 0 ].id : 0 );
				return;
			}
			case 'add-several':
				actions.addSeveral( id );
				return;
			case 'archive':
				if ( 'archived' === mdl.view ) {
					actions.deletePermanently( id );
				} else if (
					hasCapability( adapter, 'archive' ) &&
					archiveStep( mdl, ids )
				) {
					actions.archive( ids );
				} else {
					// SB-FIX UX-6: nothing to archive here (template mode, a unit the viewer may not archive, the
					// apparent root): run the node's own Delete item (Pro's Remove section), or say why not.
					loadParts().then( ( parts ) => {
						const unit = unitOf( modelRef.current, id );
						const api = apiRef.current;
						if ( ! unit || ! api ) {
							return;
						}
						const node = {
							kind: 0 === unit.depth ? 'org' : 'unit',
							id,
							data: unit,
						};
						runShortcut(
							api,
							menuItems( parts.freeMenu( node, api ), node, api ),
							'Delete',
							__(
								'There is nothing to delete here.',
								'rooster-lms'
							)
						);
					} );
				}
				return;
			case 'move-up':
				actions.moveBy( id, -1 );
				return;
			case 'move-down':
				actions.moveBy( id, 1 );
				return;
			case 'indent':
				actions.indent( id );
				return;
			case 'outdent':
				actions.outdent( id );
				return;
			case 'cut':
				actions.cut( ids );
				return;
			case 'paste-inside':
				actions.paste( id, 'inside' );
				return;
			case 'paste-after':
				actions.paste( id, 'after' );
				return;
			case 'move-to':
				actions.moveTo( ids );
				return;
			case 'search':
				setSearchFocus( ( n ) => n + 1 );
				return;
			case 'select-toggle':
				select( id, 'toggle' );
				return;
			case 'undo':
				undo();
				return;
			case 'escape':
				if ( clipboard.length ) {
					setClipboard( [] );
					say( __( 'Cut cancelled.', 'rooster-lms' ) );
				} else if ( selection.length > 1 ) {
					select( id, 'one' );
				} else if ( errors.size ) {
					setErrors( new Map() );
				}
				break;
			default:
		}
	} );

	cb.current = {
		focus: ( id, opts = {} ) => {
			if ( id !== focusId ) {
				setCell( -1 );
			}
			setFocusId( id );
			if ( opts.keyboard ) {
				keyboardFocus.current = true;
			}
		},
		select,
		action: doAct,
		toggle,
		expand,
		cell: ( action ) => {
			const last = columns.length - 1; // SB-FIX UX-4: the columns shown.
			if ( 'cell-exit' === action ) {
				setCell( -1 );
			} else if ( 'cell-first' === action ) {
				setCell( 0 );
			} else if ( 'cell-last' === action ) {
				setCell( last );
			} else if ( 'cell-next' === action ) {
				setCell( Math.min( last, cell + 1 ) );
			} else {
				setCell( Math.max( 0, cell - 1 ) );
			}
			keyboardFocus.current = true;
		},
		openMenu,
		editCommit,
		editCancel: () => {
			setEditing( null );
			keyboardFocus.current = true;
		},
		draftCommit,
		draftCancel: () => {
			setDraft( null );
			keyboardFocus.current = true;
		},
		check: ( payload, target, zone ) => {
			const mdl = modelRef.current;
			if ( 'type' === payload.kind ) {
				const unit = unitOf( mdl, target );
				if ( ! unit || ! unit.can.add || unit.context ) {
					return { ok: false, message: reasonMessage( 'forbidden' ) };
				}
				const allowed = childTypesOf( mdl, target );
				if (
					'types' === mdl.structure &&
					! allowed.some( ( t ) => t.id === payload.typeId )
				) {
					return {
						ok: false,
						message: reasonMessage( 'type_children' ),
					};
				}
				return { ok: true };
			}
			return checkDrop( mdl, payload.ids, target, zone );
		},
		drop: ( payload, target, zone, verdict ) => {
			if ( 'type' === payload.kind ) {
				actions.addChild( target, payload.typeId );
				return;
			}
			const fresh = checkDrop(
				modelRef.current,
				payload.ids,
				target,
				zone
			);
			if ( fresh.ok ) {
				apply( fresh.step );
			} else if ( verdict && verdict.ok && verdict.step ) {
				apply( verdict.step );
			}
		},
		refuse: ( message ) => {
			say( message, 'assertive' );
			toast( message, { tone: 'error' } );
		},
		// SB-FX (§2.3 "Levels pane"): a type dropped on another type — its middle makes it that type's child type, its
		// top / bottom quarter puts it before / after (type.order); organisation managers only (manage_org).
		checkType: ( payload, typeId, zone ) =>
			typeDropVerdict( modelRef.current, payload, typeId, zone ),
		typeDrop: ( payload, typeId, zone ) => {
			if ( 'type' !== payload.kind ) {
				return;
			}
			if ( 'inside' === zone ) {
				actions.makeChildType( payload.typeId, typeId );
			} else {
				actions.typePlace( payload.typeId, typeId, zone );
			}
		},
		dragIds: ( id ) => dragIds( selection, id ),
		registerTypeDrag: ( start ) => {
			typeDrag.current = start;
		},
	};

	// ---- Global keys: Ctrl+Z while the focus is inside the builder and not in a text field (SB-D15).
	useEffect( () => {
		const el = rootRef.current;
		if ( ! el ) {
			return undefined;
		}
		const onKey = ( event ) => {
			const ctrl = event.ctrlKey || event.metaKey;
			if (
				ctrl &&
				! event.altKey &&
				! event.shiftKey &&
				'z' === shortcutLetter( event ) && // SB-FIX I18N-1: any layout.
				! isTextField( event.target ) &&
				! event.defaultPrevented
			) {
				event.preventDefault();
				undo();
			}
		};
		el.addEventListener( 'keydown', onKey );
		return () => el.removeEventListener( 'keydown', onKey );
	}, [ undo ] );

	// ---- The API every slot and panel receives.
	const steps = useMemo(
		() => ( {
			create: ( parentId, fields ) =>
				createStep( modelRef.current, parentId, fields ),
			rename: ( id, fields ) =>
				renameStep( modelRef.current, id, fields ),
			pool: ( id, limit ) => poolStep( modelRef.current, id, limit ),
			type: ( ids, typeId ) => typeStep( modelRef.current, ids, typeId ),
			look: ( ids, key ) => lookStep( modelRef.current, ids, key ),
			orgLook: ( key ) => orgLookStep( modelRef.current, key ),
			archive: ( ids ) => archiveStep( modelRef.current, ids ),
			restore: ( id, typeId ) =>
				restoreStep( modelRef.current, id, typeId ),
			remove: ( id ) => deleteStep( modelRef.current, id ),
			paste: ( parentId, lines ) =>
				pasteStep( modelRef.current, parentId, lines ),
			drop: ( ids, targetId, zone ) =>
				checkDrop( modelRef.current, ids, targetId, zone ),
			withTypesMode: ( step ) => withTypesMode( modelRef.current, step ),
			parsePaste: ( text ) =>
				parsePasteList( text, modelRef.current.limits.max_paste ),
		} ),
		[]
	);

	const UndoButton = useCallback(
		() => {
			const top = undoRef.current[ undoRef.current.length - 1 ];
			// UI wave 2 (the library's FR7: no control disabled without saying why): offered once there is a step to
			// undo, as the Designer's.
			if ( ! top ) {
				return null;
			}
			return (
				<button
					type="button"
					className="rl-ob-btn rl-ob-btn--sm rl-ob-btn--ghost rl-ob-undo"
					onClick={ () => undo() }
					title={ undoLabel( top ) + ' (Ctrl+Z)' }
				>
					<svg
						viewBox="0 0 20 20"
						aria-hidden="true"
						focusable="false"
					>
						<path d="M8 4.5V2L3.5 6 8 10V7.5h3.25a3.75 3.75 0 0 1 0 7.5H6v1.5h5.25a5.25 5.25 0 0 0 0-10.5H8Z" />
					</svg>
					<span className="rl-ob-undo__text">
						{ undoLabel( top ) }
					</span>
				</button>
			);
		},
		// eslint-disable-next-line react-hooks/exhaustive-deps -- re-created with the stack.
		[ undoStack ]
	);

	const api = useMemo(
		() => ( {
			boot,
			model,
			adapter,
			has: ( capability ) => hasCapability( adapter, capability ),
			selection,
			select: ( ids ) => {
				const list = ( Array.isArray( ids ) ? ids : [ ids ] ).filter(
					( id ) => unitOf( modelRef.current, id )
				);
				setNodeOverride( null );
				setSelection( list );
				if ( list.length ) {
					setFocusId( list[ 0 ] );
				}
				doAction( EVENTS.selected, list );
			},
			current,
			apply: ( step ) => run( step ),
			impact,
			undo,
			undoStack,
			saved: savedView.state,
			waiting: Math.max( pendingCount, queueState.waiting || 0 ),
			openDialog,
			announce: say,
			toast: ( message, opts = {} ) =>
				toast( message, {
					tone: opts.tone || 'info',
					entry: opts.undo
						? undoRef.current[ undoRef.current.length - 1 ]
						: null,
					action: opts.action || null, // SB-FIX UX-13: {label, href}.
				} ),
			openPanel: ( tab ) => openPanel( tab ),
			focusNode: ( id ) => {
				focusAfter.current = id;
				setFocusId( id );
				keyboardFocus.current = true;
			},
			reload: ( replacement ) => reload( replacement ),
			patchModel: ( fn ) => patchModel( fn ),
			// SB-T additions.
			actions,
			clipboard,
			view: model.view,
			setView,
			switchOrg,
			search: {
				query,
				setQuery,
				count: search.matches.length,
				index: matchIndex,
			},
			setSearch: setQuery,
			typeFilter,
			setTypeFilter,
			expandAll,
			collapseTo,
			collapsed,
			toggle,
			selectNode: ( node ) => setNodeOverride( node ),
			filterType: ( typeId ) => actions.filterType( typeId ),
			focusLevels: () => {
				setLevelsTab( 'levels' );
				setTimeout( () => {
					const pane =
						rootRef.current &&
						rootRef.current.querySelector( '.rl-ob__levels' );
					const target =
						pane &&
						( pane.querySelector( 'button, [tabindex="0"]' ) ||
							pane );
					if ( target && target.focus ) {
						if ( pane.scrollIntoView ) {
							pane.scrollIntoView( { block: 'nearest' } );
						}
						target.focus();
					}
				}, 0 );
			},
			openMenu: ( node, position ) => openNodeMenu( node, position ),
			startTypeDrag: ( event, typeId ) =>
				typeDrag.current && typeDrag.current( event, typeId ),
			steps,
			reasonMessage,
			retry: () => adapter.retryNow && adapter.retryNow(),
			layout,
			savedView,
			components: { SavedIndicator, SearchBox, UndoButton },
		} ),
		[
			boot,
			model,
			adapter,
			selection,
			current,
			impact,
			undo,
			undoStack,
			savedView,
			pendingCount,
			queueState,
			openDialog,
			toast,
			openPanel,
			reload,
			patchModel,
			actions,
			clipboard,
			setView,
			switchOrg,
			query,
			search,
			matchIndex,
			typeFilter,
			expandAll,
			collapseTo,
			collapsed,
			toggle,
			openNodeMenu,
			steps,
			layout,
			UndoButton,
			run,
		]
	);
	const apiRef = useRef( api );
	apiRef.current = api;

	useEffect( () => {
		doAction( EVENTS.ready, modelRef.current, apiRef.current );
		// SB-FX: the menu, the Levels pane and the checklist (the `org-builder-ui` chunk) at once — they are on the
		// first screen or one right-click away.
		loadParts().catch( () => null );
		// The Details tabs' chunk loads while the browser is idle, so the first selection opens without a wait.
		const whenIdle =
			'undefined' !== typeof window && window.requestIdleCallback
				? ( fn ) => window.requestIdleCallback( fn, { timeout: 2000 } )
				: ( fn ) => setTimeout( fn, 300 );
		whenIdle( () => preloadPanels().catch( () => null ) );
	}, [] );

	// ---- Rendering.
	const tabs = current ? panels( freePanels(), current, api ) : [];
	const tab = tabs.find( ( t ) => t.id === panelTab ) || tabs[ 0 ] || null;
	const menuNode = menu ? menu.node : null;
	const root = rootOf( model );
	// SB-FIX UX-3: the rows below the top row (the organisation, or an apparent root unit with its true depth).
	const below = ( u ) => ! root || u.id !== root.id;
	const hasUnits = model.units.some( below );
	const archivedView = 'archived' === model.view;
	const nothingToManage =
		! archivedView &&
		hasUnits &&
		! model.units.some( ( u ) => below( u ) && ! u.context ) &&
		! ( root && root.can.add );
	const showLevels = 'wide' === layout || 'units' !== levelsTab;
	const matches = search.matches;

	const stepSearch = ( back ) => {
		const index = stepMatch( matches.length, matchIndex, back );
		setMatchIndex( index );
		if ( index >= 0 ) {
			setFocusId( matches[ index ] );
			keyboardFocus.current = false;
			setTimeout( () => {
				const el =
					treeRef.current &&
					treeRef.current.querySelector(
						`[data-node="${ String( matches[ index ] ) }"]`
					);
				if ( el && el.scrollIntoView ) {
					el.scrollIntoView( { block: 'nearest' } );
				}
			}, 0 );
		}
	};

	const tree = (
		<section
			className="rl-ob__structure"
			aria-label={ __( 'Structure', 'rooster-lms' ) }
		>
			<div className="rl-ob-toolbar">
				<SearchBox
					query={ query }
					onChange={ setQuery }
					count={ matches.length }
					index={ matchIndex }
					onStep={ stepSearch }
					onExit={ () => {
						keyboardFocus.current = true;
						focusRow( treeRef.current, focusId );
					} }
					focus={ searchFocus > 0 ? searchFocus : false }
				/>
				<div className="rl-ob-toolbar__group">
					<button
						type="button"
						className="rl-ob-btn rl-ob-btn--sm rl-ob-btn--ghost"
						onClick={ expandAll }
					>
						{ __( 'Expand all', 'rooster-lms' ) }
					</button>
					<label
						className="screen-reader-text"
						htmlFor={ 'rl-ob-collapse-' + model.org.id }
					>
						{ __( 'Collapse to level', 'rooster-lms' ) }
					</label>
					<select
						id={ 'rl-ob-collapse-' + model.org.id }
						// 28 px like Expand all: both comboboxes leave it native (wave 1 review, Track D audit; the
						// library's since UI wave 2).
						data-rl-native=""
						data-ra-native=""
						data-rl-skin="none"
						className="rl-ob-select"
						value=""
						onChange={ ( e ) => {
							if ( e.target.value ) {
								collapseTo( Number( e.target.value ) );
							}
						} }
					>
						<option value="">
							{ __( 'Collapse to level…', 'rooster-lms' ) }
						</option>
						{ Array.from(
							{ length: levelsBelowTop( model ) },
							( v, i ) => i + 1
						).map( ( n ) => (
							<option key={ n } value={ n }>
								{ sprintf(
									/* translators: %d: level number. */
									__( 'Level %d', 'rooster-lms' ),
									n
								) }
							</option>
						) ) }
					</select>
				</div>
				<div className="rl-ob-toolbar__end">
					<UndoButton />
					<SavedIndicator
						view={ savedView }
						onReload={ () => reload() }
						onRetry={
							adapter.retryNow
								? () => adapter.retryNow()
								: undefined
						}
					/>
				</div>
			</div>
			{ typeFilter && (
				<div className="rl-ob-filter">
					<span>
						{ sprintf(
							/* translators: %s: unit type (plural). */
							__( 'Showing only %s', 'rooster-lms' ),
							(
								model.types.find(
									( t ) => t.id === typeFilter
								) || {}
							).plural || ''
						) }
					</span>
					<button
						type="button"
						className="rl-ob-link"
						onClick={ () => setTypeFilter( null ) }
					>
						{ __( 'Show all', 'rooster-lms' ) }
					</button>
				</div>
			) }
			{ banner && (
				<div className="rl-ob-banner" role="status">
					<span>{ banner }</span>
					<button
						type="button"
						className="rl-ob-link"
						onClick={ () => setBanner( '' ) }
					>
						{ __( 'Dismiss', 'rooster-lms' ) }
					</button>
				</div>
			) }
			{ nothingToManage ? (
				<div className="rl-ob-empty">
					<p>
						{ __(
							'There is nothing for you to manage here.',
							'rooster-lms'
						) }
					</p>
					{ ( model.org.managers || [] ).length > 0 && (
						<p className="rl-ob-muted">
							{ sprintf(
								/* translators: 1: what the organisation's managers are called, plural ("Group directors"); 2: their names. */
								_x(
									'%1$s: %2$s',
									'a manager title and the names of the managers',
									'rooster-lms'
								),
								// SB-FIX UX-11 (§1c): named by the organisation's own title.
								managerTitle( model, null ).plural,
								model.org.managers
									.map( ( mg ) => mg.display )
									.join( ', ' )
							) }
						</p>
					) }
				</div>
			) : (
				<Tree
					model={ model }
					rows={ rows }
					focusId={ focusId }
					cell={ cell }
					selection={ selection }
					editing={ editing }
					draft={ draft }
					errors={ errors }
					cutIds={ new Set( clipboard ) }
					columns={ columns }
					query={ query }
					collapsed={ collapsed }
					rtl={ rtl }
					coarse={ coarse }
					treeRef={ treeRef }
					label={ sprintf(
						/* translators: %s: organisation name. */
						__( 'Structure of %s', 'rooster-lms' ),
						model.org.name || ''
					) }
					cb={ cb }
				/>
			) }
			{ query.trim() && ! matches.length && (
				<div className="rl-ob-empty">
					<p>{ noMatchMessage( query ) }</p>
					<button
						type="button"
						className="rl-ob-btn"
						onClick={ () => setQuery( '' ) }
					>
						{ __( 'Clear', 'rooster-lms' ) }
					</button>
				</div>
			) }
			{ archivedView && ! hasUnits && (
				<div className="rl-ob-empty">
					<p>{ __( 'Nothing archived', 'rooster-lms' ) }</p>
				</div>
			) }
			{ ! archivedView &&
				! hasUnits &&
				root &&
				root.can.add &&
				! draft && (
					<EmptyStart model={ model } api={ api } root={ root } />
				) }
		</section>
	);

	const detailsSection = current && tab && (
		<section
			ref={ detailsRef }
			className={
				'rl-ob__details' +
				( 'narrow' === layout
					? ' is-sheet' + ( sheetOpen ? ' is-open' : '' )
					: ' is-docked' )
			}
			aria-label={ __( 'Details', 'rooster-lms' ) }
		>
			{ 'narrow' === layout && (
				<button
					type="button"
					className="rl-ob-sheet-handle"
					aria-expanded={ sheetOpen ? 'true' : 'false' }
					onClick={ () => setSheetOpen( ! sheetOpen ) }
				>
					<span
						className="rl-ob-sheet-handle__bar"
						aria-hidden="true"
					/>
					<span>{ nodeTitle( model, current ) }</span>
				</button>
			) }
			{ ( 'narrow' !== layout || sheetOpen ) && (
				<>
					{ 'narrow' !== layout && (
						<h2 className="rl-ob__details-title">
							{ nodeTitle( model, current ) }
						</h2>
					) }
					<DetailsTabs
						tabs={ tabs }
						tab={ tab }
						setTab={ setPanelTab }
						node={ current }
						api={ api }
					/>
				</>
			) }
		</section>
	);
	// Phones keep the bottom sheet; wider screens dock the pane (or float it).
	const details =
		detailsSection &&
		( 'narrow' === layout ? (
			detailsSection
		) : (
			<DockPanel
				dock={ dock }
				prefix="rl-ob"
				title={ __( 'Details', 'rooster-lms' ) }
				label={ __( 'Details', 'rooster-lms' ) }
				foldLabel={ __( 'Fold or unfold the details', 'rooster-lms' ) }
				moveLabel={ __(
					'Move the details with the arrow keys',
					'rooster-lms'
				) }
				modesLabel={ __( 'Where the details show', 'rooster-lms' ) }
			>
				{ detailsSection }
			</DockPanel>
		) );

	return (
		<BuilderContext.Provider value={ api }>
			<div
				ref={ rootRef }
				className={
					'rl-ob is-' +
					layout +
					( 'narrow' !== layout ? ' is-dock-' + dock.mode : '' ) +
					( archivedView ? ' is-archived' : '' ) +
					( coarse ? ' is-coarse' : '' )
				}
				data-status={ archivedView ? 'archived' : undefined }
				dir={ rtl ? 'rtl' : undefined }
			>
				<SLOTS.Topbar api={ api } />
				<ApparentRootPath api={ api } />
				<SLOTS.Checklist api={ api } />
				{ 'wide' !== layout && (
					<div
						className="rl-ob-panes-tabs"
						role="tablist"
						aria-label={ __( 'Units · Levels', 'rooster-lms' ) }
					>
						{ [
							[ 'units', __( 'Units', 'rooster-lms' ) ],
							[
								'levels',
								'types' === model.structure
									? __( 'Unit types', 'rooster-lms' )
									: __( 'Levels', 'rooster-lms' ),
							],
						].map( ( [ id, label ] ) => (
							<button
								key={ id }
								type="button"
								role="tab"
								aria-selected={
									levelsTab === id ? 'true' : 'false'
								}
								className={
									'rl-ob-pane-tab' +
									( levelsTab === id ? ' is-active' : '' )
								}
								onClick={ () => setLevelsTab( id ) }
							>
								{ label }
							</button>
						) ) }
					</div>
				) }
				<div className="rl-ob__body">
					{ showLevels && (
						<aside
							className="rl-ob__levels"
							aria-label={
								'types' === model.structure
									? __( 'Unit types', 'rooster-lms' )
									: __( 'Levels', 'rooster-lms' )
							}
						>
							<SLOTS.LevelsPane api={ api } />
						</aside>
					) }
					{ ( 'wide' === layout || 'units' === levelsTab ) && tree }
					{ details }
				</div>
				<Toasts
					toasts={ toasts }
					top={ undoStack[ undoStack.length - 1 ] }
					onUndo={ () => undo() }
					onClose={ ( id ) =>
						setToasts( ( list ) =>
							list.filter( ( t ) => t.id !== id )
						)
					}
				/>
				{ menu && menuNode && (
					<MenuHost
						position={ menu.position }
						rtl={ rtl }
						node={ menuNode }
						api={ api }
						label={ sprintf(
							/* translators: %s: unit name. */
							__( 'Actions for %s', 'rooster-lms' ),
							nodeTitle( model, menuNode )
						) }
						onClose={ ( reason ) => {
							setMenu( null );
							if ( 'run' !== reason && null !== menu.id ) {
								keyboardFocus.current = true;
								focusRow( treeRef.current, menu.id, -1 );
							}
						} }
					/>
				) }
				{ dialogs.map( ( d ) => (
					<d.Component
						key={ d.key }
						api={ api }
						props={ d.props }
						onClose={ d.close }
					/>
				) ) }
			</div>
		</BuilderContext.Provider>
	);
}

/**
 * SB-FX: whether a dragged type may land on another type of the Levels pane (§2.3): organisation managers only; its
 * middle ("inside") lets the target hold it — refused when it already does; its top or bottom quarter reorders.
 *
 * @param {import('./contract').Model} model   Model.
 * @param {Object}                     payload Drag payload ({kind: 'type', typeId}).
 * @param {*}                          typeId  The type under the pointer.
 * @param {string}                     zone    before | inside | after.
 * @return {{ok: boolean, message?: string, hint?: string}} Verdict.
 */
export function typeDropVerdict( model, payload, typeId, zone ) {
	const types = model.types || [];
	const dragged = types.find( ( t ) => t.id === payload.typeId );
	const target = types.find( ( t ) => t.id === typeId );
	if ( 'type' !== payload.kind || ! dragged || ! target ) {
		return { ok: false };
	}
	if ( ! ( model.org && model.org.can && model.org.can.types ) ) {
		return {
			ok: false,
			message: __(
				'Only the organisation’s managers can change unit types.',
				'rooster-lms'
			),
		};
	}
	if ( 'inside' !== zone ) {
		return dragged.id === target.id
			? { ok: false }
			: { ok: true, hint: __( 'Move the type here', 'rooster-lms' ) };
	}
	if ( ( target.children || [] ).includes( dragged.id ) ) {
		return {
			ok: false,
			message: sprintf(
				/* translators: 1: unit type ("Hotel"), 2: unit type, plural ("Bars"). */
				__( 'A %1$s can already hold %2$s.', 'rooster-lms' ),
				target.singular,
				dragged.plural
			),
		};
	}
	return {
		ok: true,
		hint: sprintf(
			/* translators: 1: unit type ("Hotel"), 2: unit type, plural ("Bars"). */
			__( 'A %1$s may hold %2$s', 'rooster-lms' ),
			target.singular,
			dragged.plural
		),
	};
}

/**
 * SB-FX: the step that lets a type hold another (type.update of the parent type's children, with expect: one Undo).
 *
 * @param {import('./contract').Model} model        Model.
 * @param {*}                          childId      The type it may now hold.
 * @param {*}                          parentTypeId The type that holds it.
 * @return {import('./contract').Step|null} Step.
 */
export function childTypeStep( model, childId, parentTypeId ) {
	const types = model.types || [];
	const child = types.find( ( t ) => t.id === childId );
	const parent = types.find( ( t ) => t.id === parentTypeId );
	const old = parent ? [ ...( parent.children || [] ) ] : [];
	if ( ! child || ! parent || old.includes( child.id ) ) {
		return null;
	}
	return {
		label: sprintf(
			/* translators: 1: unit type ("Hotel"), 2: unit type, plural ("Bars"). */
			__( 'Let a %1$s hold %2$s', 'rooster-lms' ),
			parent.singular,
			child.plural
		),
		ops: [
			{
				op: 'type.update',
				id: parent.id,
				children: old.concat( [ child.id ] ),
				expect: { children: old },
			},
		],
		announce: sprintf(
			/* translators: 1: unit type ("Hotel"), 2: unit type, plural ("Bars"). */
			__( 'A %1$s can now hold %2$s.', 'rooster-lms' ),
			parent.singular,
			child.plural
		),
	};
}

/**
 * The sum of several R136 answers (archiving several units at once).
 *
 * @param {Array<Object>} list Answers.
 * @return {Object} Impact.
 */
export function sumImpacts( list ) {
	const out = {
		members: 0,
		members_subtree: 0,
		extras: 0,
		managers: 0,
		cohorts_open: 0,
		offerings_open: 0,
		pools: 0,
		moves_members_to: null,
		units_affected: [],
		addons: [],
	};
	list.forEach( ( x ) => {
		if ( ! x ) {
			return;
		}
		[
			'members',
			'members_subtree',
			'extras',
			'managers',
			'cohorts_open',
			'offerings_open',
			'pools',
		].forEach( ( k ) => {
			out[ k ] += Number( x[ k ] ) || 0;
		} );
		out.moves_members_to =
			out.moves_members_to || x.moves_members_to || null;
		out.units_affected = out.units_affected
			.concat( x.units_affected || [] )
			.slice( 0, 100 );
		out.addons = out.addons.concat( x.addons || [] );
	} );
	return out;
}

/**
 * A node's title for the Details pane and the menu's name.
 *
 * @param {import('./contract').Model} model Model.
 * @param {import('./contract').Node}  node  Node.
 * @return {string} Title.
 */
function nodeTitle( model, node ) {
	if ( ! node ) {
		return '';
	}
	if ( 'org' === node.kind ) {
		return model.org.name || __( 'Organisation', 'rooster-lms' );
	}
	if ( 'type' === node.kind || 'level' === node.kind ) {
		return node.data.singular || '';
	}
	return node.data.name || '';
}

/**
 * The Details tabs (ARIA tabs; ←/→ between tabs, Home / End).
 *
 * @param {Object}   props        Props.
 * @param {Array}    props.tabs   Panels.
 * @param {Object}   props.tab    Active panel.
 * @param {Function} props.setTab ( id ).
 * @param {Object}   props.node   Node.
 * @param {Object}   props.api    API.
 * @return {Element} Tabs.
 */
function DetailsTabs( { tabs, tab, setTab, node, api } ) {
	const list = useRef( null );
	const Component = tab.Component;
	const onKeyDown = ( e ) => {
		const i = tabs.indexOf( tab );
		let j = -1;
		const rtl = isRTL();
		if ( ( rtl ? 'ArrowLeft' : 'ArrowRight' ) === e.key ) {
			j = ( i + 1 ) % tabs.length;
		} else if ( ( rtl ? 'ArrowRight' : 'ArrowLeft' ) === e.key ) {
			j = ( i + tabs.length - 1 ) % tabs.length;
		} else if ( 'Home' === e.key ) {
			j = 0;
		} else if ( 'End' === e.key ) {
			j = tabs.length - 1;
		}
		if ( j >= 0 ) {
			e.preventDefault();
			setTab( tabs[ j ].id );
			const el =
				list.current &&
				list.current.querySelectorAll( '[role="tab"]' )[ j ];
			if ( el ) {
				el.focus();
			}
		}
	};
	const base = 'rl-ob-tab-' + String( node.kind ) + '-' + String( node.id );
	return (
		<>
			{ tabs.length > 1 && (
				<div
					ref={ list }
					role="tablist"
					tabIndex={ -1 }
					className="rl-ob-tabs"
					aria-label={ __( 'Details', 'rooster-lms' ) }
					onKeyDown={ onKeyDown }
				>
					{ tabs.map( ( t ) => (
						<button
							key={ t.id }
							type="button"
							role="tab"
							id={ base + '-' + t.id }
							aria-selected={ t === tab ? 'true' : 'false' }
							aria-controls={ base + '-panel' }
							tabIndex={ t === tab ? 0 : -1 }
							className={
								'rl-ob-tab' + ( t === tab ? ' is-active' : '' )
							}
							onClick={ () => setTab( t.id ) }
						>
							{ t.label }
						</button>
					) ) }
				</div>
			) }
			<div
				role="tabpanel"
				id={ base + '-panel' }
				aria-labelledby={
					tabs.length > 1 ? base + '-' + tab.id : undefined
				}
				aria-label={ tabs.length > 1 ? undefined : tab.label }
				tabIndex={ -1 }
				className="rl-ob-tabpanel"
			>
				<Component node={ node } api={ api } tab={ tab.id } />
			</div>
		</>
	);
}

/**
 * The empty state of an organisation without units (§2.7): the template gallery when it has no template, "Add the
 * first <Hotel>" and "Paste a list".
 *
 * @param {Object} props       Props.
 * @param {Object} props.model Model.
 * @param {Object} props.api   API.
 * @param {Object} props.root  Root unit.
 * @return {Element} Empty state.
 */
export function EmptyStart( { model, api, root } ) {
	const types = childTypesOf( model, root.id );
	const word = types.length ? types[ 0 ].singular : '';
	return (
		<div className="rl-ob-empty rl-ob-empty--start">
			<p className="rl-ob-empty__title">
				{ /* SB-FIX UX-17: template wording in template mode (plan §2.7). */ }
				{ 'template' === model.mode
					? __( 'Start building this template', 'rooster-lms' )
					: __( 'Start building your organisation', 'rooster-lms' ) }
			</p>
			<div className="rl-ob-empty__actions">
				{ ! model.org.template &&
					! ( model.apparentRoot && model.apparentRoot.unit_id ) &&
					api.has( 'template' ) &&
					model.org.can &&
					model.org.can.template && (
						<button
							type="button"
							className="rl-ob-btn rl-ob-btn--primary"
							onClick={ () => api.actions.applyTemplate() }
						>
							{ __( 'Choose a template', 'rooster-lms' ) }
						</button>
					) }
				<button
					type="button"
					className="rl-ob-btn"
					onClick={ () =>
						api.actions.addChild(
							root.id,
							types.length ? types[ 0 ].id : 0
						)
					}
				>
					{ word
						? sprintf(
								/* translators: %s: unit type ("Hotel"). */
								__( 'Add the first %s', 'rooster-lms' ),
								word
						  )
						: __( 'Add the first unit', 'rooster-lms' ) }
				</button>
				{ api.has( 'paste' ) && (
					<button
						type="button"
						className="rl-ob-btn"
						onClick={ () => api.actions.addSeveral( root.id ) }
					>
						{ __( 'Paste a list', 'rooster-lms' ) }
					</button>
				) }
			</div>
		</div>
	);
}
