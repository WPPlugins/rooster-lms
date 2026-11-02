/**
 * Kit (W2 cb4; COURSE-BUILDER-PLAN §5.2, CB-D02): the content editor — a lazy chunk (course-builder-content-editor),
 * loaded by kit/content-editor.js `openContentEditor()` only when someone presses "Edit content".
 *
 * - wp-admin: the real block editor of the post (`post.php?…&rooster_lms_frame=1`: CourseBuilder\ContentFrame trims
 *   it to the body) in a full-screen frame under the Designer's top bar; the block editor never loads into the
 *   Designer's page. The frame reports its save state (assets/admin/content-frame.js, postMessage, same origin only)
 *   and the Designer's top bar shows it; "Save" here saves the editor.
 * - portal: the isolated block editor (the `portal-content-editor` script and its core packages, loaded from the
 *   page's manifest); without the manifest, the frame for users who reach wp-admin, else the small rich-text field
 *   for content without blocks (core's REST route saves it, with core's kses).
 *
 * Closing (Close, Escape, or another builder tab) asks first when something is not saved: Save and close / Close
 * without saving / Keep editing. Then R290 is read again and the promise resolves with { changed, summary }.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	createRoot,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { addAction, doAction, removeAction } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import {
	CONTENT_CLOSED,
	CONTENT_ROUTES,
	langCode,
	summaryPath,
} from './content-editor';
import { loadManifest } from './lazy-assets';
import { RichTextField } from './rich-text';
import { kitClass } from './chrome-kit';

/** The frame script's message source (PHP ContentFrame::MESSAGE_SOURCE). */
export const FRAME_SOURCE = 'rooster-lms-content-frame';

/** Our messages' source (content-frame.js accepts only these). */
export const DESIGNER_SOURCE = 'rooster-lms-designer';

/** The builder's tab change (contract.js EVENTS.tabChanged): another tab closes the editor. */
const TAB_CHANGED = 'rooster_lms.courseBuilder.tabChanged';

/** States that are not saved. */
const UNSAVED = [ 'dirty', 'saving', 'error' ];

let instances = 0;

/**
 * The top of the overlay: under the Designer's top bar (pinned while the editor is open), else 0.
 *
 * @param {Document} [doc] Document.
 * @return {number} Pixels.
 */
export function frameTop( doc = document ) {
	const bar =
		doc.querySelector( '.rl-cb .rl-kit-topbar' ) ||
		doc.querySelector( '.rl-kit-topbar' );
	if ( ! bar ) {
		return 0;
	}
	const r = bar.getBoundingClientRect();
	return r.height > 0 ? Math.max( 0, Math.round( r.bottom ) ) : 0;
}

/**
 * Which editor shows a body.
 *
 * @param {Object}  summary  R290's answer.
 * @param {string}  surface  'admin' | 'portal'.
 * @param {boolean} manifest The portal editor's manifest is on the page.
 * @return {string} 'missing' | 'frame' | 'blocks' | 'text'.
 */
export function editorMode( summary, surface, manifest ) {
	if ( ! summary || ! summary.exists ) {
		return 'missing';
	}
	if ( 'portal' !== surface ) {
		return 'frame';
	}
	if ( manifest && summary.rest_path ) {
		return 'blocks';
	}
	if ( summary.can_admin && summary.frame_url ) {
		return 'frame';
	}
	return 'text';
}

/**
 * The state's words.
 *
 * @param {string} state  State.
 * @param {string} reason Reason of an error.
 * @return {string} Text.
 */
export function stateText( state, reason ) {
	switch ( state ) {
		case 'loading':
			return __( 'Loading the editor…', 'rooster-lms' );
		case 'dirty':
			return __( 'Changes not saved yet', 'rooster-lms' );
		case 'saving':
			return __( 'Saving…', 'rooster-lms' );
		case 'saved':
			return __( 'Saved', 'rooster-lms' );
		case 'error':
			return reason
				? sprintf(
						/* translators: %s: the reason. */
						__( 'Not saved: %s', 'rooster-lms' ),
						reason
				  )
				: __( 'Not saved', 'rooster-lms' );
		default:
			return '';
	}
}

/**
 * The portal's isolated block editor inside the frame body.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.summary  Summary.
 * @param {string}   props.lang     Language code.
 * @param {Function} props.fetch    apiFetch.
 * @param {Function} props.onStatus ( state, reason ).
 * @param {Object}   props.control  Ref: { save() } for the bar.
 * @param {Function} props.onFail   ( error ): the editor could not load.
 * @return {Element} Editor host.
 */
function PortalBlocks( { summary, lang, fetch, onStatus, control, onFail } ) {
	const host = useRef( null );
	useEffect( () => {
		let live = true;
		let handle = null;
		const settingsPath =
			CONTENT_ROUTES.R291( summary.post_id ) +
			( lang ? '?lang=' + encodeURIComponent( lang ) : '' );
		Promise.all( [
			loadManifest( window.roosterLmsPortalEditor ),
			fetch( { path: settingsPath } ),
		] )
			.then( ( [ , settings ] ) => {
				const api =
					window.roosterLms && window.roosterLms.portalContentEditor;
				if ( ! live ) {
					return;
				}
				if ( ! api || ! host.current ) {
					throw new Error(
						__( 'The editor could not start.', 'rooster-lms' )
					);
				}
				handle = api.mount( host.current, {
					summary,
					settings,
					fetch,
					onStatus,
				} );
				control.current = handle;
			} )
			.catch( ( error ) => live && onFail( error ) );
		return () => {
			live = false;
			control.current = null;
			if ( handle ) {
				handle.unmount();
			}
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- one editor per summary.
	}, [ summary.post_id ] );
	return <div className="rl-cef__blocks" ref={ host } />;
}

/**
 * The rich-text fallback (content without blocks only; blocks are never edited outside a block editor).
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.summary  Summary.
 * @param {Function} props.fetch    apiFetch.
 * @param {Function} props.onStatus ( state, reason ).
 * @return {Element} Field.
 */
function TextFallback( { summary, fetch, onStatus } ) {
	const [ raw, setRaw ] = useState( null );
	useEffect( () => {
		fetch( {
			path: summary.rest_path + '?context=edit&_fields=id,content',
		} ).then(
			( post ) =>
				setRaw(
					post && post.content ? String( post.content.raw || '' ) : ''
				),
			( e ) => onStatus( 'error', e && e.message )
		);
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once per post.
	}, [ summary.post_id ] );
	if ( null === raw ) {
		return null;
	}
	if ( raw.includes( '<!-- wp:' ) ) {
		return (
			<p className="rl-cef__note">
				{ __(
					'This content is made of blocks. Ask a site editor to change it in the block editor: editing it here would break its blocks.',
					'rooster-lms'
				) }
			</p>
		);
	}
	return (
		<RichTextField
			label={ __( 'Content', 'rooster-lms' ) }
			wide
			value={ raw }
			minRows={ 12 }
			onCommit={ ( html ) => {
				onStatus( 'saving' );
				return fetch( {
					path: summary.rest_path,
					method: 'POST',
					data: { content: html },
				} ).then(
					() => onStatus( 'saved' ),
					( e ) => onStatus( 'error', e && e.message )
				);
			} }
		/>
	);
}

/**
 * The content editor.
 *
 * @param {Object}        props           Props.
 * @param {number}        props.postId    Post (any language of it).
 * @param {string|Object} [props.lang]    Language.
 * @param {Object}        [props.api]     The builder's api.
 * @param {string}        [props.surface] 'admin' | 'portal' (default: the builder's).
 * @param {boolean}       [props.inline]  Inside a page element (no overlay).
 * @param {Function}      [props.fetch]   apiFetch (tests).
 * @param {Function}      props.onClose   ( { changed, summary } ).
 * @return {Element} Editor.
 */
export function ContentEditorFrame( {
	postId,
	lang,
	api,
	surface,
	inline = false,
	fetch = apiFetch,
	onClose,
} ) {
	const code = langCode( lang );
	const where = surface || ( api && api.boot && api.boot.surface ) || 'admin';
	const [ summary, setSummary ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ state, setState ] = useState( 'loading' );
	const [ reason, setReason ] = useState( '' );
	const [ asking, setAsking ] = useState( false );
	const [ elementorOk, setElementorOk ] = useState( false );
	const [ forced, setForced ] = useState( '' );
	const [ top, setTop ] = useState( () => ( inline ? 0 : frameTop() ) );
	const frame = useRef( null );
	const control = useRef( null );
	const title = useRef( null );
	const closing = useRef( '' );
	const summaryRef = useRef( null );
	summaryRef.current = summary;
	const stateRef = useRef( state );
	stateRef.current = state;
	const [ id ] = useState( () => ++instances );

	const mode =
		forced ||
		editorMode(
			summary,
			where,
			'undefined' !== typeof window && !! window.roosterLmsPortalEditor
		);

	// The summary (which post, the URLs).
	useEffect( () => {
		let live = true;
		fetch( { path: summaryPath( postId, code ) } ).then(
			( s ) => {
				if ( live ) {
					setSummary( s );
					if ( ! s || ! s.exists ) {
						setState( 'clean' );
					}
				}
			},
			( e ) => {
				if ( live ) {
					setError(
						( e && e.message ) ||
							__( 'The site did not answer.', 'rooster-lms' )
					);
					setState( 'clean' );
				}
			}
		);
		return () => {
			live = false;
		};
	}, [ postId, code, fetch ] );

	const finish = useCallback( () => {
		const before = summaryRef.current;
		const done = ( fresh ) => {
			const result = {
				changed:
					!! fresh &&
					!! before &&
					( fresh.modified !== before.modified ||
						fresh.words !== before.words ||
						fresh.excerpt !== before.excerpt ),
				summary: fresh || before,
				postId,
			};
			doAction( CONTENT_CLOSED, result );
			onClose( result );
		};
		if ( ! before ) {
			done( null );
			return;
		}
		fetch( { path: summaryPath( postId, code ) } ).then( done, () =>
			done( null )
		);
	}, [ fetch, postId, code, onClose ] );

	const changeState = useCallback(
		( next, why = '' ) => {
			setState( next );
			setReason( why || '' );
			if ( api && api.editorStatus ) {
				api.editorStatus( next, why || '' );
			}
			if ( 'save' === closing.current ) {
				if ( 'saved' === next || 'clean' === next ) {
					closing.current = 'done';
					finish();
				} else if ( 'error' === next ) {
					closing.current = '';
				}
			}
		},
		[ api, finish ]
	);

	// The frame's messages (same origin, this frame's window, this post).
	useEffect( () => {
		const onMessage = ( e ) => {
			const d = e.data || {};
			const s = summaryRef.current;
			if (
				e.origin !== window.location.origin ||
				FRAME_SOURCE !== d.source ||
				! s ||
				d.postId !== s.post_id ||
				( frame.current && e.source !== frame.current.contentWindow )
			) {
				return;
			}
			if ( 'ready' === d.type ) {
				if ( 'loading' === stateRef.current ) {
					changeState( 'clean' );
				}
			} else if ( 'status' === d.type ) {
				changeState( String( d.state || 'clean' ), d.reason );
			}
		};
		window.addEventListener( 'message', onMessage );
		return () => window.removeEventListener( 'message', onMessage );
	}, [ changeState ] );

	const save = useCallback( () => {
		const s = summaryRef.current;
		if ( 'frame' === mode && frame.current && s ) {
			frame.current.contentWindow.postMessage(
				{ source: DESIGNER_SOURCE, type: 'save', postId: s.post_id },
				window.location.origin
			);
		} else if ( control.current && control.current.save ) {
			control.current.save();
		} else {
			changeState( 'saved' );
		}
	}, [ mode, changeState ] );

	const requestClose = useCallback( () => {
		if ( UNSAVED.includes( stateRef.current ) ) {
			setAsking( true );
			return;
		}
		finish();
	}, [ finish ] );

	// Escape closes (the dialog first); another builder tab closes too.
	useEffect( () => {
		const onKey = ( e ) => {
			if ( 'Escape' !== e.key ) {
				return;
			}
			e.preventDefault();
			if ( asking ) {
				setAsking( false );
			} else {
				requestClose();
			}
		};
		const ns = 'rooster-lms/content-editor-' + id;
		document.addEventListener( 'keydown', onKey );
		addAction( TAB_CHANGED, ns, () => requestClose() );
		return () => {
			document.removeEventListener( 'keydown', onKey );
			removeAction( TAB_CHANGED, ns );
		};
	}, [ asking, requestClose, id ] );

	// The overlay: under the top bar, the page behind does not scroll; focus moves in and comes back.
	useEffect( () => {
		if ( inline ) {
			return undefined;
		}
		const before = title.current
			? title.current.ownerDocument.activeElement
			: null;
		const html = document.documentElement;
		const overflow = html.style.overflow;
		html.style.overflow = 'hidden';
		// The Designer's top bar is pinned across the top of the screen while the editor is open (kit CSS).
		html.classList.add( 'rl-cef-open' );
		setTop( frameTop() );
		const onResize = () => setTop( frameTop() );
		window.addEventListener( 'resize', onResize );
		if ( title.current ) {
			title.current.focus();
		}
		return () => {
			html.style.overflow = overflow;
			html.classList.remove( 'rl-cef-open' );
			window.removeEventListener( 'resize', onResize );
			if ( before && before.focus ) {
				before.focus();
			}
		};
	}, [ inline ] );

	const heading = summary
		? sprintf(
				/* translators: %s: post title. */
				__( 'Content: %s', 'rooster-lms' ),
				summary.title || __( '(no title)', 'rooster-lms' )
		  )
		: __( 'Content', 'rooster-lms' );
	const showEditor =
		summary &&
		summary.exists &&
		( ! summary.elementor_built || elementorOk );

	return (
		<div
			className={ 'rl-cef' + ( inline ? ' is-inline' : '' ) }
			style={ inline ? undefined : { top } }
			role={ inline ? 'region' : 'dialog' }
			aria-modal={ inline ? undefined : true }
			aria-label={ heading }
			data-mode={ mode }
		>
			<div className="rl-cef__bar">
				<h2 className="rl-cef__title" tabIndex={ -1 } ref={ title }>
					{ heading }
					{ code && summary && summary.exists ? (
						<span className="rl-cef__lang">
							{ code.toUpperCase() }
						</span>
					) : null }
				</h2>
				<span
					className={ 'rl-cef__state is-' + state }
					role="status"
					aria-live="polite"
				>
					{ stateText( state, reason ) }
				</span>
				<span className="rl-cef__tools">
					{ showEditor && 'missing' !== mode && (
						<button
							type="button"
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline rl-cef__save'
							) }
							disabled={
								'saving' === state || 'loading' === state
							}
							onClick={ save }
						>
							{ __( 'Save', 'rooster-lms' ) }
						</button>
					) }
					{ summary && summary.edit_url && 'portal' !== where && (
						<a
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost rl-cef__full'
							) }
							href={ summary.edit_url }
							target="_blank"
							rel="noreferrer"
						>
							{ __( 'Open the full editor', 'rooster-lms' ) }
						</a>
					) }
					{ summary && summary.elementor_url && (
						<a
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost rl-cef__elementor'
							) }
							href={ summary.elementor_url }
							target="_blank"
							rel="noreferrer"
						>
							{ __( 'Edit with Elementor', 'rooster-lms' ) }
						</a>
					) }
					<button
						type="button"
						className={ kitClass(
							'rooster-lms-button rooster-lms-button--sm rooster-lms-button--primary rl-cef__close'
						) }
						onClick={ requestClose }
					>
						{ __( 'Close', 'rooster-lms' ) }
					</button>
				</span>
			</div>
			{ asking && (
				<div
					className="rl-cef__ask"
					role="alertdialog"
					aria-label={ __( 'Unsaved changes', 'rooster-lms' ) }
				>
					<p>
						{ __(
							'The content has changes that are not saved.',
							'rooster-lms'
						) }
					</p>
					<button
						type="button"
						className={ kitClass(
							'rooster-lms-button rooster-lms-button--sm rooster-lms-button--primary rl-cef__save-close'
						) }
						onClick={ () => {
							setAsking( false );
							closing.current = 'save';
							save();
						} }
					>
						{ __( 'Save and close', 'rooster-lms' ) }
					</button>
					<button
						type="button"
						className={ kitClass(
							'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline rl-cef__discard'
						) }
						onClick={ () => {
							setAsking( false );
							if ( api && api.editorStatus ) {
								api.editorStatus( 'clean', '' );
							}
							finish();
						} }
					>
						{ __( 'Close without saving', 'rooster-lms' ) }
					</button>
					<button
						type="button"
						className={ kitClass(
							'rooster-lms-button rooster-lms-button--sm rooster-lms-button--ghost rl-cef__keep'
						) }
						onClick={ () => setAsking( false ) }
					>
						{ __( 'Keep editing', 'rooster-lms' ) }
					</button>
				</div>
			) }
			<div className="rl-cef__body">
				{ error && <p className="rl-cef__note is-error">{ error }</p> }
				{ ! summary && ! error && (
					<div className="rl-cef__loading" aria-hidden="true" />
				) }
				{ summary && ! summary.exists && (
					<div className="rl-cef__note">
						<p>
							{ sprintf(
								/* translators: %s: language code ("EL"). */
								__(
									'This post has no %s translation yet. Create the translation with your translation plugin first, then edit its content here.',
									'rooster-lms'
								),
								code.toUpperCase()
							) }
						</p>
						{ summary.edit_url && (
							<a href={ summary.edit_url }>
								{ __(
									'Open the post in the block editor',
									'rooster-lms'
								) }
							</a>
						) }
					</div>
				) }
				{ summary &&
					summary.exists &&
					summary.elementor_built &&
					! elementorOk && (
						<div className="rl-cef__note">
							<p>
								{ __(
									'This page is laid out with Elementor. Visitors see the Elementor layout; changes to the blocks do not show there.',
									'rooster-lms'
								) }
							</p>
							{ summary.elementor_url && (
								<a
									className={ kitClass(
										'rooster-lms-button rooster-lms-button--sm rooster-lms-button--primary'
									) }
									href={ summary.elementor_url }
									target="_blank"
									rel="noreferrer"
								>
									{ __(
										'Edit with Elementor',
										'rooster-lms'
									) }
								</a>
							) }{ ' ' }
							<button
								type="button"
								className={ kitClass(
									'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline rl-cef__blocks-anyway'
								) }
								onClick={ () => setElementorOk( true ) }
							>
								{ __(
									'Edit the blocks anyway',
									'rooster-lms'
								) }
							</button>
						</div>
					) }
				{ showEditor && 'frame' === mode && (
					<iframe
						ref={ frame }
						name={ 'rooster-lms-content-frame-' + id }
						className="rl-cef__frame"
						src={ summary.frame_url }
						title={ heading }
					/>
				) }
				{ showEditor && 'blocks' === mode && (
					<PortalBlocks
						summary={ summary }
						lang={ code }
						fetch={ fetch }
						onStatus={ changeState }
						control={ control }
						onFail={ ( e ) => {
							setError( e && e.message );
							setForced(
								summary.can_admin && summary.frame_url
									? 'frame'
									: 'text'
							);
						} }
					/>
				) }
				{ showEditor && 'text' === mode && (
					<TextFallback
						summary={ summary }
						fetch={ fetch }
						onStatus={ ( s, why ) => {
							changeState( s, why );
						} }
					/>
				) }
			</div>
		</div>
	);
}

/**
 * Opens the editor (an overlay on the page, or inside `opts.container`) and resolves when it closes.
 *
 * @param {Object} opts Options (kit/content-editor.js openContentEditor()).
 * @return {Promise<{changed: boolean, summary: Object|null}>} Closed.
 */
export function open( opts ) {
	return new Promise( ( resolve ) => {
		const host = opts.container || document.body;
		const el = document.createElement( 'div' );
		// `rooster-lms`: the components' scope (their buttons), which the page around has in wp-admin
		// (.rooster-lms-admin) but not on <body> of a front-end page (W2-LEFT 2).
		el.className = 'rl-cef-host rooster-lms';
		host.appendChild( el );
		const root = createRoot( el );
		const close = ( result ) => {
			root.unmount();
			el.remove();
			resolve( result );
			if ( opts.onClose ) {
				opts.onClose( result );
			}
		};
		root.render(
			<ContentEditorFrame
				postId={ opts.postId }
				lang={ opts.lang }
				api={ opts.api }
				surface={ opts.surface }
				inline={ !! opts.container }
				fetch={ opts.fetch || apiFetch }
				onClose={ close }
			/>
		);
	} );
}
