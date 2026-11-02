/**
 * The course builder's shell (W2 cb0; COURSE-BUILDER-PLAN §5.1, §5.3, §5.4, §5.6, §5.8): the frame, the top bar
 * (tabs, save status, language chip, Undo, Publish), routing with the tab and the language in the URL (no reloads),
 * the tabs as lazy chunks with their data loaded once (the opening tab's from the boot: no request before the first
 * paint), the save queue with Undo toasts, `409 stale` handling (Keep mine / Take theirs), and the publish checks.
 *
 * W2 review C-1: a 409 opens one dialog at a time; "Keep mine" sends the write's `rebase()` (the user's own change
 * re-applied to the server's newest state, after the writes before it answered) or, for a field, the same value with
 * the current rev; a change that no longer applies offers only "Take theirs". An Undo that answers 409 asks the same
 * way.
 *
 * Keyboard: ← / → / Home / End in the tabs; Alt+PageDown / Alt+PageUp next / previous tab from anywhere; Ctrl/⌘+Z
 * undo (outside text fields); Ctrl/⌘+S saves now (everything saves as you type anyway); Shift+? lists the keys;
 * Escape closes dialogs.
 */
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import {
	lazy,
	memo,
	Suspense,
	useCallback,
	useDeferredValue,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { addFilter, doAction, removeFilter } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import {
	CONFLICT,
	CourseBuilderContext,
	EVENTS,
	ROUTES,
	canonicalTab,
	clientChecks,
	restPath,
	tabsFor,
} from './contract';
import { createSaver } from './saver';
import { CONTENT_EDITOR_HOOK, routeUrl } from './portal'; // W2 cb5.
import { SaveStatus, useSaveStatus } from './status';
import { Frame, LanguageChip, Skeleton, Tabs, TopBar } from '../kit/frame';
import { Toasts, addToast } from '../kit/toast';
import { undoLabel } from '../kit/undo';
import { useBeforeUnload } from '../kit/hooks';
import { isTextField } from '../kit/keyboard';
import { Button, Empty, Notice, cx } from '../kit/ui';
import { kitClass } from '../kit/chrome-kit';
import { syncStatus } from './course-status';
import { openContentEditor } from '../kit/content-editor'; // W2 cb4.
import { OutlineDock, useOutlineDock } from './outline-dock'; // Owner 2026-10-20.

/** The tabs' lazy chunks (course-builder-<tab>: their translations load with the main script). */
export const LOADERS = {
	curriculum: () =>
		import(
			/* webpackChunkName: "course-builder-curriculum" */ './tabs/curriculum'
		),
	sequencing: () =>
		import(
			/* webpackChunkName: "course-builder-sequencing" */ './tabs/sequencing'
		),
	settings: () =>
		import(
			/* webpackChunkName: "course-builder-settings" */ './tabs/settings'
		),
	pricing: () =>
		import(
			/* webpackChunkName: "course-builder-pricing" */ './tabs/pricing'
		),
	faq: () =>
		import( /* webpackChunkName: "course-builder-faq" */ './tabs/faq' ),
	notice: () =>
		import(
			/* webpackChunkName: "course-builder-notice" */ './tabs/notice'
		),
	reviews: () =>
		import(
			/* webpackChunkName: "course-builder-moderation" */ './tabs/reviews'
		),
	qa: () =>
		import(
			/* webpackChunkName: "course-builder-moderation" */ './tabs/qa'
		),
};

const Dialogs = lazy( () =>
	import( /* webpackChunkName: "course-builder-dialogs" */ './dialogs' )
);

/** The id prefix of the tabs and their panels. */
const ID = 'rl-cb';

/**
 * W2 review C-2: tabs that show the same rows. After a write of one of them answers, the others read theirs again
 * when they are next shown (the Curriculum and Sequencing tabs share the items: flags, rules, titles, placements).
 */
export const SHARED = Object.freeze( {
	curriculum: [ 'sequencing' ],
	sequencing: [ 'curriculum' ],
} );

/**
 * W2 DSQ: the tabs whose part is in the URL as `section` (a Settings section, a Sequencing part); a deep link of the
 * documentation opens it (?tab=settings&section=prerequisites).
 */
export const SECTION_TABS = Object.freeze( [ 'settings', 'sequencing' ] );

/**
 * W2 DSQ: the part a deep link asks for: {tab, section} when the URL has a `section` for the opening tab, else null.
 *
 * @param {string} href Current URL.
 * @param {string} tab  The opening tab.
 * @return {Object|null} Focus.
 */
export function focusFromUrl( href, tab ) {
	let section = '';
	try {
		section = new URL( href ).searchParams.get( 'section' ) || '';
	} catch ( e ) {
		return null;
	}
	return SECTION_TABS.includes( tab ) &&
		/^[a-z][a-z0-9_-]{0,31}$/.test( section )
		? { tab, section }
		: null;
}

/**
 * W2 DSQ: a URL with the part of the tab shown and without the parts another tab asked for: `section` is the focus's
 * part when it is this tab's (setTab( tab, {section} ), a deep link), kept on Settings (its side menu writes its own),
 * dropped elsewhere; `kind` (a lesson kind to open) only on the Curriculum tab.
 *
 * @param {string}      href    URL.
 * @param {string}      tab     The tab shown.
 * @param {Object|null} [focus] The builder's focus {tab, section}.
 * @return {string} URL.
 */
export function tidyParts( href, tab, focus = null ) {
	const url = new URL( href );
	const asked =
		focus &&
		focus.tab === tab &&
		SECTION_TABS.includes( tab ) &&
		focus.section
			? String( focus.section )
			: '';
	if ( asked ) {
		url.searchParams.set( 'section', asked );
	} else if ( 'settings' !== tab ) {
		url.searchParams.delete( 'section' );
	}
	if ( 'curriculum' !== tab ) {
		url.searchParams.delete( 'kind' );
	}
	return url.toString();
}

/**
 * The URL of a tab and a language (the page's own URL with `tab` and `lang` set, tidyParts() applied).
 *
 * @param {string}      href    Current URL.
 * @param {string}      tab     Tab.
 * @param {Object}      lang    LangInfo.
 * @param {Object|null} [focus] The builder's focus {tab, section}.
 * @return {string} URL.
 */
export function urlFor( href, tab, lang, focus = null ) {
	const url = new URL( tidyParts( href, tab, focus ) );
	url.searchParams.set( 'tab', tab );
	if ( lang && lang.current && lang.current !== lang.default ) {
		url.searchParams.set( 'lang', lang.current );
	} else {
		url.searchParams.delete( 'lang' );
	}
	return url.toString();
}

/**
 * The message of a failed request.
 *
 * @param {Object} error Error.
 * @return {string} Message.
 */
/**
 * A tab's content, kept mounted (KTUI's tabs: every pane in the page, a switch only shows another). While hidden it
 * never re-renders (its answer, error and build state aside), so a panel being typed in pays nothing for the others;
 * shown, it renders as the app does.
 *
 * @param {Object}   props         Props.
 * @param {Function} props.Panel   The tab's (lazy) component.
 * @param {Object}   props.api     The app's api.
 * @param {Object}   props.answer  The tab's data (R270), or null while it loads.
 * @param {string}   props.error   Its load error.
 * @param {boolean}  props.active  The tab shown (the deferred one: rendering it may wait for a frame).
 * @param {boolean}  props.built   Built yet (a new panel is built in the deferred render, a loader meanwhile).
 * @param {Function} props.onRetry Loads the tab again.
 * @return {Element} The content.
 */
const TabBody = memo(
	function TabBody( { Panel, api, answer, error, built, onRetry } ) {
		return (
			<>
				{ error && ! answer ? (
					<Notice tone="warning">
						{ error }{ ' ' }
						<button
							type="button"
							className="rl-ob-link"
							onClick={ onRetry }
						>
							{ __( 'Try again', 'rooster-lms' ) }
						</button>
					</Notice>
				) : null }
				{ ( ! answer || ! built ) && ! error && <Skeleton /> }
				{ answer && built && Panel && (
					<Suspense fallback={ <Skeleton /> }>
						<Panel api={ api } answer={ answer } />
					</Suspense>
				) }
			</>
		);
	},
	( prev, next ) =>
		! next.active &&
		prev.answer === next.answer &&
		prev.error === next.error &&
		prev.built === next.built &&
		prev.Panel === next.Panel
);

function messageOf( error ) {
	return (
		( error && error.message ) ||
		__( 'The site did not answer. Check your connection.', 'rooster-lms' )
	);
}

/**
 * The app.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.boot    Boot (contract.js Boot).
 * @param {Function} [props.fetch] apiFetch (tests).
 * @return {Element} App.
 */
export default function App( { boot, fetch = apiFetch } ) {
	const [ course, setCourse ] = useState( boot.course );
	const [ lang, setLang ] = useState( boot.lang );
	const [ tab, setTabState ] = useState( boot.tab );
	const tabRef = useRef( tab );
	tabRef.current = tab;
	// KTUI's tabs (the owner, 26 Oct 2026): the panels built so far stay mounted, hidden; the tab strip and their
	// visibility follow a click at once, their content in a deferred render (a new panel is built there).
	const [ mounted, setMounted ] = useState( () => [ boot.tab ] );
	const shownTab = useDeferredValue( tab );
	const built = useDeferredValue( mounted );
	const [ cache, setCache ] = useState( () => ( {
		...( boot.data || {} ),
	} ) );
	const [ errors, setErrors ] = useState( {} );
	const [ toasts, setToasts ] = useState( [] );
	const [ stack, setStack ] = useState( [] );
	const [ dialog, setDialog ] = useState( null );
	// W2 DSQ: a deep link's Settings section or Sequencing part (?section=).
	const [ focus, setFocus ] = useState( () =>
		'undefined' !== typeof window
			? focusFromUrl( window.location.href, boot.tab )
			: null
	);
	const focusRef = useRef( focus ); // W2 DSQ: the URL effect reads the part asked with the tab.
	focusRef.current = focus;
	const cacheRef = useRef( cache );
	cacheRef.current = cache;
	// W2 review C-1: the cache as it is now (an Undo built when it is sent reads it), updated with the state.
	const updateCache = useCallback( ( fn ) => {
		cacheRef.current = fn( cacheRef.current );
		setCache( cacheRef.current );
	}, [] );
	const conflicts = useRef( Promise.resolve() );
	const langRef = useRef( lang );
	langRef.current = lang;
	// Owner 2026-10-20: the curriculum outline docked beside every tab (or floating), or in its tab as before. When it
	// is docked, a lesson or quiz chosen there opens in the main pane whatever tab is shown (paneEl), and choosing a
	// tab closes it (closeLesson).
	const dock = useOutlineDock( boot, fetch );
	const [ paneEl, setPaneEl ] = useState( null );
	const [ lessonOpen, setLessonOpen ] = useState( 0 );
	const closeLesson = useRef( null );
	const lastFailed = useRef( null );
	const status = useSaveStatus();
	const statusRef = useRef( status ); // W2 cb4: the content editor's save state.
	statusRef.current = status;

	const saver = useMemo( () => {
		const s = createSaver( { fetch, onState: status.update } );
		s.onStack( setStack );
		return s;
		// eslint-disable-next-line react-hooks/exhaustive-deps -- one saver per mount.
	}, [] );
	useBeforeUnload(
		status.view.state === 'saving' ||
			status.view.state === 'offline' ||
			status.view.waiting > 0
	);

	const tabs = useMemo( () => tabsFor( LOADERS, boot ), [ boot ] );
	const components = useMemo( () => {
		const out = {};
		tabs.forEach( ( t ) => {
			out[ t.key ] = lazy( t.load );
		} );
		return out;
	}, [ tabs ] );

	const toast = useCallback(
		( message, opts ) =>
			setToasts( ( list ) => addToast( list, message, opts ) ),
		[]
	);
	const say = useCallback( ( message ) => speak( message, 'polite' ), [] );

	const openDialog = useCallback(
		( name, props = {} ) =>
			new Promise( ( resolve ) =>
				setDialog( {
					name,
					props,
					close: ( result ) => {
						setDialog( null );
						resolve( result ?? null );
					},
				} )
			),
		[]
	);

	const load = useCallback(
		( key, force = false ) => {
			const have = cacheRef.current[ key ];
			if ( have && ! force ) {
				return Promise.resolve( have );
			}
			setErrors( ( e ) => ( { ...e, [ key ]: '' } ) );
			return fetch( {
				path: restPath(
					ROUTES.R270( course.id, key ),
					langRef.current
				),
			} ).then(
				( answer ) => {
					updateCache( ( c ) => ( { ...c, [ key ]: answer } ) );
					doAction( EVENTS.loaded, key, answer, {
						course: { id: course.id },
						lang: langRef.current,
					} );
					return answer;
				},
				( error ) => {
					setErrors( ( e ) => ( {
						...e,
						[ key ]: messageOf( error ),
					} ) );
					throw error;
				}
			);
		},
		[ course.id, fetch, updateCache ]
	);

	const patchData = useCallback(
		( key, fn ) => {
			updateCache( ( c ) =>
				c[ key ]
					? {
							...c,
							[ key ]: { ...c[ key ], data: fn( c[ key ].data ) },
					  }
					: c
			);
		},
		[ updateCache ]
	);

	/**
	 * W2 review C-2: other tabs' copies of what a write changed read again: the tab shown at once, the others when
	 * they are next shown (their cached data is dropped).
	 *
	 * @param {Array<string>} keys Tabs.
	 */
	const invalidate = useCallback(
		( keys ) => {
			( keys || [] ).forEach( ( key ) => {
				if ( ! cacheRef.current[ key ] ) {
					return;
				}
				if ( key === tabRef.current ) {
					load( key, true ).catch( () => {} );
					return;
				}
				updateCache( ( c ) => {
					const next = { ...c };
					delete next[ key ];
					return next;
				} );
			} );
		},
		[ load, updateCache ]
	);

	const setTab = useCallback(
		( asked, opts = {} ) => {
			const key = canonicalTab( asked ); // W2 DSQ: 'drip' opens Sequencing.
			if ( ! tabs.some( ( t ) => t.key === key ) ) {
				return;
			}
			setTabState( key );
			setMounted( ( m ) => ( m.includes( key ) ? m : [ ...m, key ] ) );
			setFocus(
				opts.section || opts.field ? { ...opts, tab: key } : null
			);
			// A tab chosen while the docked outline's lesson is open shows the tab.
			if ( closeLesson.current && ! opts.keepLesson ) {
				closeLesson.current();
			}
		},
		[ tabs ]
	);

	// The URL follows the tab and the language (a reload or a shared link opens the same place).
	useEffect( () => {
		window.history.replaceState(
			window.history.state,
			'',
			// W2 cb5: in the portal the tab is in the path (boot.route.pattern).
			boot.route && boot.route.pattern
				? tidyParts(
						routeUrl(
							window.location.href,
							boot.route.pattern,
							tab,
							lang
						),
						tab,
						focusRef.current
				  )
				: urlFor( window.location.href, tab, lang, focusRef.current )
		);
		doAction( EVENTS.tabChanged, tab );
		load( tab ).catch( () => {} );
	}, [ tab, lang, load, boot.route ] );

	// KTUI keeps every pane in the page from the start. Here, once the tab asked first is up, the browser's idle
	// moments fetch each other tab's code and data, one tab at a time: a first visit only renders, a return only
	// shows (building the panels hidden as well competed with the clicks). Again for a language.
	const firstUp = !! cache[ tab ];
	const langCode = lang.current;
	const preloaded = useRef( '' );
	useEffect( () => {
		if ( ! firstUp || preloaded.current === langCode ) {
			return undefined;
		}
		preloaded.current = langCode;
		let cancelled = false;
		const idle = ( fn ) =>
			'function' === typeof window.requestIdleCallback
				? window.requestIdleCallback( fn, { timeout: 2000 } )
				: window.setTimeout( fn, 200 );
		const queue = tabs.slice();
		const next = () => {
			const t = queue.shift();
			if ( cancelled || ! t ) {
				return;
			}
			Promise.all( [ t.load(), load( t.key ) ] ).then(
				() => ! cancelled && idle( next ),
				() => ! cancelled && idle( next )
			);
		};
		idle( next );
		return () => {
			cancelled = true;
		};
	}, [ firstUp, langCode, tabs, load ] );

	const resolveConflict = useCallback(
		( error, write ) => {
			doAction( EVENTS.conflict, error, write );
			// One dialog at a time: the next waits for this one's choice (not for the write it sends).
			const decide = () => {
				const rev =
					error.data && 'string' === typeof error.data.rev
						? error.data.rev
						: '';
				// "Keep mine": the write's rebase() (the user's own change on the newest state; null = it no longer
				// applies), else the same field write with the current rev.
				const prepared =
					'function' === typeof write.rebase
						? Promise.resolve()
								.then( () => write.rebase( error ) )
								.catch( () => null )
						: Promise.resolve( {
								...write,
								rev: rev || write.rev,
						  } );
				return prepared.then( ( mine ) =>
					openDialog( 'conflict', {
						label: write.label,
						mine: !! mine,
					} ).then( ( choice ) => ( { choice, mine } ) )
				);
			};
			const decided = conflicts.current.then( decide, decide );
			conflicts.current = decided.then(
				() => {},
				() => {}
			);
			return decided.then( ( { choice, mine } ) => {
				if ( 'mine' === choice && mine ) {
					const { prepare, ...again } = mine;
					if ( 'function' === typeof prepare ) {
						prepare();
					}
					// eslint-disable-next-line no-use-before-define -- save and resolveConflict call each other.
					return save( again );
				}
				saver.forget( write.tab || tab );
				return load( write.tab || tab, true ).then( () => {
					toast( __( 'You now see their version.', 'rooster-lms' ), {
						tone: 'info',
					} );
					return null;
				} );
			} );
		},
		// eslint-disable-next-line react-hooks/exhaustive-deps -- save is stable through its ref.
		[ openDialog, load, saver, tab, toast ]
	);

	const save = useCallback(
		( write ) => {
			const w = { ...write, tab: write.tab || tab };
			return saver.save( w ).then(
				( { answer, entry } ) => {
					lastFailed.current = null;
					invalidate( SHARED[ w.tab ] );
					doAction( EVENTS.saved, answer, w );
					// Field edits: the status says Saved and Undo is in the top bar (Ctrl+Z); destructive steps get a toast.
					if ( entry && w.toast ) {
						toast(
							sprintf(
								/* translators: %s: what was done ("Change the notice"). */ __(
									'Saved: %s',
									'rooster-lms'
								),
								w.label
							),
							{ tone: 'success', entry }
						);
					}
					return answer;
				},
				( error ) => {
					if ( error && error.code === 'cleared' ) {
						throw error;
					}
					if (
						error &&
						409 === error.status &&
						( CONFLICT.stale === error.code ||
							CONFLICT.curriculumStale === error.code )
					) {
						status.settle();
						return resolveConflict( error, w );
					}
					lastFailed.current = w;
					status.fail( messageOf( error ) );
					doAction( EVENTS.failed, error, w );
					throw error;
				}
			);
		},
		[ saver, tab, toast, status, resolveConflict, invalidate ]
	);

	const undo = useCallback(
		( entry ) => {
			const top = entry || stack[ stack.length - 1 ];
			if ( ! top ) {
				return Promise.resolve( null );
			}
			const undone = ( answer ) => {
				say(
					sprintf(
						/* translators: %s: step name. */ __(
							'Undone: %s.',
							'rooster-lms'
						),
						top.label
					)
				);
				doAction( EVENTS.undone, top );
				invalidate( SHARED[ top.touches[ 0 ] ] );
				return answer;
			};
			return saver.undo( top ).then( undone, ( error ) => {
				// W2 review C-1: someone else changed it since: ask as for a write (Keep mine = undo the step on their
				// version, Take theirs = leave it); the entry is settled by the choice.
				if (
					error &&
					409 === error.status &&
					( CONFLICT.stale === error.code ||
						CONFLICT.curriculumStale === error.code ) &&
					1 === top.ops.length
				) {
					saver.drop( top );
					status.settle();
					const op = top.ops[ 0 ];
					return resolveConflict( error, {
						label: undoLabel( top ),
						method: op.method,
						path: op.path,
						data: op.data,
						rebase: op.rebase,
						tab: top.touches[ 0 ] || tab,
						apply: top.revert,
					} ).then( ( answer ) =>
						null === answer ? null : undone( answer )
					);
				}
				if ( error && 'rooster_lms_undo_gone' === error.code ) {
					// What the step changed is gone: its entry can never be undone, the older ones still can.
					saver.drop( top );
					status.settle();
					toast( messageOf( error ), { tone: 'info' } );
					return;
				}
				status.fail( messageOf( error ) );
				toast( messageOf( error ), { tone: 'error' } );
			} );
		},
		[ saver, stack, say, status, toast, resolveConflict, tab, invalidate ]
	);

	const retry = useCallback( () => {
		saver.retryNow();
		const failed = lastFailed.current;
		if ( failed ) {
			lastFailed.current = null;
			status.settle();
			save( failed ).catch( () => {} );
		}
	}, [ saver, save, status ] );

	const changeLang = useCallback(
		( code ) => {
			const next = { ...langRef.current, current: code };
			saver.forget( '' );
			updateCache( () => ( {} ) );
			setLang( next );
			say(
				sprintf(
					/* translators: %s: language name. */ __(
						'Showing %s.',
						'rooster-lms'
					),
					( lang.languages.find( ( l ) => l.code === code ) || {} )
						.name || code
				)
			);
			doAction( EVENTS.langChanged, code );
		},
		[ saver, say, lang, updateCache ]
	);

	const publish = useCallback( () => {
		const api = apiRef.current; // eslint-disable-line no-use-before-define
		const local = clientChecks( api );
		// W2 gaps 1: only blocks hold the course back; warnings are shown with the answer.
		if ( local.some( ( c ) => 'warning' !== c.level ) ) {
			return openDialog( 'checks', { checks: local } );
		}
		return fetch( {
			method: 'POST',
			path: restPath( ROUTES.R271( course.id ), langRef.current ),
		} ).then(
			( answer ) => {
				if ( answer && answer.course ) {
					setCourse( answer.course );
				}
				doAction( EVENTS.published, answer );
				toast(
					'publish' === ( answer && answer.status )
						? __( 'The course is published.', 'rooster-lms' )
						: __(
								'The course was sent for review.',
								'rooster-lms'
						  ),
					{
						tone: 'success',
						action: course.view_url
							? {
									label: __( 'View', 'rooster-lms' ),
									href: course.view_url,
							  }
							: null,
					}
				);
				const notes = local.concat( ( answer && answer.checks ) || [] );
				if ( notes.length ) {
					openDialog( 'checks', { checks: notes } );
				}
			},
			( error ) => {
				if ( error && CONFLICT.publishChecks === error.code ) {
					return openDialog( 'checks', {
						checks: local.concat(
							( error.data && error.data.checks ) || []
						),
					} );
				}
				toast( messageOf( error ), { tone: 'error' } );
			}
		);
	}, [ course.id, course.view_url, fetch, openDialog, toast ] );

	const api = useMemo(
		() => ( {
			boot,
			course,
			lang,
			tabs,
			focus,
			data: ( key ) => cache[ key ] || null,
			// W2 review C-1: the data as it is now (not as this render saw it), and the end of the writes on their way.
			peek: ( key ) => cacheRef.current[ key ] || null,
			idle: () => saver.idle(),
			load,
			patchData,
			save,
			undo,
			setTab,
			setCourse,
			// Owner 2026-10-20: the curriculum's "Edit in <default language>" (the language chip's switch).
			setLang: changeLang,
			// Owner 2026-10-20: where the outline shows (outline-dock.js).
			dock: { mode: dock.mode, setMode: dock.setMode },
			toast,
			say,
			openDialog,
			rest: ( path, opts = {} ) =>
				fetch( { ...opts, path: restPath( path, lang ) } ),
			// W2 cb4: "Edit content" (the lazy content editor; resolves {changed, summary} when it closes).
			openContentEditor: ( opts ) =>
				openContentEditor( {
					api: apiRef.current,
					lang: apiRef.current.lang, // The language shown: its own post (WPML).
					...opts,
				} ),
			// W2 cb4: the content editor (kit/content-editor.js) reports its saves in the top bar's status.
			editorStatus: ( state, reason ) => {
				if ( 'saving' === state ) {
					statusRef.current.update( { waiting: 1 } );
				} else if ( 'error' === state ) {
					statusRef.current.fail( reason );
				} else if ( 'saved' === state ) {
					statusRef.current.update( { waiting: 0 } );
				}
			},
		} ),
		[
			boot,
			course,
			lang,
			tabs,
			focus,
			cache,
			load,
			patchData,
			save,
			undo,
			setTab,
			changeLang,
			dock.mode,
			dock.setMode,
			toast,
			say,
			openDialog,
			fetch,
			saver,
		]
	);
	const apiRef = useRef( api );
	apiRef.current = api;

	useEffect( () => {
		// W2 review C-2: the opening tab's data was read with the page.
		Object.keys( boot.data || {} ).forEach( ( key ) =>
			doAction( EVENTS.loaded, key, boot.data[ key ], {
				course: { id: boot.course.id },
				lang: boot.lang,
			} )
		);
		doAction( EVENTS.ready, apiRef.current );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once, with the page.
	}, [] );

	// W2 cb4 x cb5: "Edit content" opens cb4's content editor (the block editor frame in wp-admin, the portal editor
	// on the front end when the page prepared it); a portal page without it keeps cb5's link / nothing.
	useEffect( () => {
		const portal = boot && boot.portal;
		if ( portal && 'portal' !== portal.content_editor ) {
			return undefined;
		}
		addFilter(
			CONTENT_EDITOR_HOOK,
			'rooster-lms/course-builder-content-editor',
			( open, { postId } ) =>
				open || ( () => apiRef.current.openContentEditor( { postId } ) )
		);
		return () =>
			removeFilter(
				CONTENT_EDITOR_HOOK,
				'rooster-lms/course-builder-content-editor'
			);
	}, [ boot ] );

	// A publish check's link: once the tab shows its field, focus it.
	useEffect( () => {
		if ( ! focus || focus.tab !== tab || ! cache[ tab ] || ! focus.field ) {
			return undefined;
		}
		const t = setTimeout( () => {
			const panel = document.getElementById( ID + '-panel-' + tab );
			const row =
				panel &&
				panel.querySelector( '[data-field="' + focus.field + '"]' );
			const el =
				row &&
				row.querySelector(
					'input, textarea, select, [contenteditable="true"], button'
				);
			if ( el ) {
				el.focus();
			}
		}, 50 );
		return () => clearTimeout( t );
	}, [ focus, tab, cache ] );

	// Keys of the whole builder.
	useEffect( () => {
		const onKey = ( e ) => {
			const mod = e.ctrlKey || e.metaKey;
			if ( e.altKey && ( 'PageDown' === e.key || 'PageUp' === e.key ) ) {
				e.preventDefault();
				const at = tabs.findIndex( ( t ) => t.key === tab );
				const next =
					tabs[
						( at +
							( 'PageDown' === e.key ? 1 : -1 ) +
							tabs.length ) %
							tabs.length
					];
				setTab( next.key );
				const el = document.getElementById( ID + '-tab-' + next.key );
				if ( el ) {
					el.focus();
				}
				return;
			}
			if ( mod && ! e.shiftKey && 's' === e.key.toLowerCase() ) {
				e.preventDefault();
				saver.retryNow();
				say( __( 'Everything saves as you type.', 'rooster-lms' ) );
				return;
			}
			if (
				isTextField( e.target ) ||
				( e.target && e.target.isContentEditable )
			) {
				return;
			}
			if ( mod && ! e.shiftKey && 'z' === e.key.toLowerCase() ) {
				e.preventDefault();
				undo();
			} else if ( '?' === e.key && ! mod ) {
				e.preventDefault();
				openDialog( 'keys' );
			}
		};
		document.addEventListener( 'keydown', onKey );
		return () => document.removeEventListener( 'keydown', onKey );
	}, [ tabs, tab, setTab, saver, say, undo, openDialog ] );

	const docked =
		'tab' !== dock.mode && tabs.some( ( t ) => 'curriculum' === t.key );
	useEffect( () => {
		if ( docked && ! cacheRef.current.curriculum ) {
			load( 'curriculum' ).catch( () => {} );
		}
	}, [ docked, load, lang ] );
	useEffect( () => {
		if ( ! docked ) {
			setLessonOpen( 0 );
			closeLesson.current = null;
		}
	}, [ docked ] );

	const top = stack[ stack.length - 1 ];
	const current = tabs.find( ( t ) => t.key === tab ) || tabs[ 0 ];
	const published = 'publish' === course.status;
	// The status sits on the course's title line, in the page head (the owner, 26 Oct 2026); without a head (the
	// portal) it stays in the tools.
	const [ headStatus, setHeadStatus ] = useState( false );
	useEffect( () => {
		setHeadStatus( syncStatus( course.status ) );
	}, [ course.status ] );

	const tools = (
		<>
			<SaveStatus view={ status.view } onRetry={ retry } />
			<LanguageChip lang={ lang } onChange={ changeLang } />
			{ /* Undo is offered once there is a step to undo (the library's FR7: no control disabled without saying why; as the board's Reset layout, FR8). */ }
			{ top && (
				<Button
					size="sm"
					variant="ghost"
					className="rl-cb-undo"
					title={ undoLabel( top ) + ' (Ctrl+Z)' }
					onClick={ () => undo() }
				>
					{ __( 'Undo', 'rooster-lms' ) }
				</Button>
			) }
			{ /* W2 ed: the other editor one click away (wp-admin only; the portal has no block editor). */ }
			{ ! boot.portal && course.edit_url && (
				<a
					className={ kitClass(
						'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost rl-cb-blockeditor'
					) }
					href={ course.edit_url }
				>
					{ __( 'Open in the block editor', 'rooster-lms' ) }
				</a>
			) }
			{ /* CS: the course's learners, statistics and grades (wp-admin only). */ }
			{ ! boot.portal && course.learners_url && (
				<a
					className={ kitClass(
						'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost rl-cb-learners'
					) }
					href={ course.learners_url }
				>
					{ __( 'Learners', 'rooster-lms' ) }
				</a>
			) }
			{ course.view_url && (
				<a
					className={ kitClass(
						'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline rl-obp-btn'
					) }
					href={ course.view_url }
					target="_blank"
					rel="noreferrer"
				>
					{ __( 'View', 'rooster-lms' ) }
				</a>
			) }
			{ published ? (
				! headStatus && (
					<span
						className={ kitClass(
							'rl-cb-published rooster-lms-badge rooster-lms-badge--success'
						) }
					>
						{ __( 'Published', 'rooster-lms' ) }
					</span>
				)
			) : (
				<Button
					size="sm"
					variant="primary"
					className="rl-cb-publish"
					onClick={ publish }
				>
					{ course.can_publish
						? __( 'Publish', 'rooster-lms' )
						: __( 'Submit for review', 'rooster-lms' ) }
				</Button>
			) }
		</>
	);

	// The docked outline, the same element while its data, the api and its slot are (a tab switch leaves them: it
	// does not render the outline again; KTUI's tabs, the owner, 26 Oct 2026).
	const dockedOutline = useMemo(
		() =>
			cache.curriculum && components.curriculum ? (
				<Suspense fallback={ <Skeleton /> }>
					<components.curriculum
						key={ 'dock:' + langCode }
						api={ api }
						answer={ cache.curriculum }
						docked
						paneSlot={ paneEl }
						onSelected={ setLessonOpen }
						closeRef={ closeLesson }
					/>
				</Suspense>
			) : (
				<Skeleton />
			),
		[ cache.curriculum, components, api, langCode, paneEl ]
	);

	// Owner 2026-10-20: the tabs' panels beside the docked outline (in the workspace's main column), else alone. KTUI's
	// tabs (the owner, 26 Oct 2026): each built panel stays, hidden unless its tab is shown; the curriculum, docked,
	// is the outline itself; a lesson open beside the outline hides them all.
	const hideAll = docked && ( lessonOpen || 'curriculum' === tab );
	const tabPanel = mounted
		.filter(
			( key ) => components[ key ] && ! ( docked && 'curriculum' === key )
		)
		.map( ( key ) => {
			const shown = key === tab && ! hideAll;
			const ready = !! cache[ key ] && built.includes( key );
			return (
				<div
					key={ key + ':' + lang.current }
					className={ cx(
						'rl-cb-panel',
						docked && 'rl-cb-panel--docked is-' + dock.mode
					) }
					role="tabpanel"
					id={ ID + '-panel-' + key }
					aria-labelledby={ ID + '-tab-' + key }
					tabIndex={ 0 }
					hidden={ ! shown }
					aria-busy={ shown && ! ready ? 'true' : undefined }
				>
					<TabBody
						Panel={ components[ key ] }
						api={ api }
						answer={ cache[ key ] || null }
						error={ errors[ key ] || '' }
						active={ key === shownTab }
						built={ built.includes( key ) }
						onRetry={ () => load( key, true ).catch( () => {} ) }
					/>
				</div>
			);
		} );

	return (
		<CourseBuilderContext.Provider value={ api }>
			<Frame
				className="rl-cb"
				topbar={
					<TopBar
						tabs={
							<Tabs
								items={ tabs }
								current={ tab }
								onSelect={ setTab }
								idBase={ ID }
								label={ __(
									'Rooster LMS Designer',
									'rooster-lms'
								) }
							/>
						}
						tools={ tools }
					/>
				}
			>
				{ docked ? (
					<div className={ 'rl-cb-workspace is-' + dock.mode }>
						<OutlineDock dock={ dock }>
							{ dockedOutline }
						</OutlineDock>
						<div className="rl-cb-workspace__main">
							<div
								ref={ setPaneEl }
								className="rl-cb-workspace__pane"
								hidden={ ! lessonOpen }
							/>
							{ ! lessonOpen &&
								current &&
								'curriculum' === current.key && (
									<div className="rl-cb-panel rl-cb-panel--hint">
										<Empty
											title={ __(
												'Pick a lesson in the curriculum',
												'rooster-lms'
											) }
											text={ __(
												'Its settings, files and questions open here, beside the curriculum. Enter on a lesson opens it too.',
												'rooster-lms'
											) }
										/>
									</div>
								) }
							{ tabPanel }
						</div>
					</div>
				) : null }
				{ ! docked && tabPanel }
				{ lang.current !== lang.default && (
					<p className="rl-cb-langnote">
						{ sprintf(
							/* translators: %s: language name ("Ελληνικά"). */
							__(
								'You are editing the %s translation: fields that are not translated are read-only here.',
								'rooster-lms'
							),
							(
								lang.languages.find(
									( l ) => l.code === lang.current
								) || {}
							).name || lang.current
						) }
					</p>
				) }
			</Frame>
			<Toasts
				toasts={ toasts }
				top={ top }
				onUndo={ ( t ) => undo( t.entry ) }
				onClose={ ( id ) =>
					setToasts( ( list ) => list.filter( ( x ) => x.id !== id ) )
				}
			/>
			{ dialog && (
				<Suspense fallback={ null }>
					<Dialogs
						name={ dialog.name }
						props={ dialog.props }
						api={ api }
						onClose={ dialog.close }
					/>
				</Suspense>
			) }
		</CourseBuilderContext.Provider>
	);
}
