/**
 * The portal's isolated block editor (W2 cb4): core's BlockEditorProvider, BlockList, BlockTools, WritingFlow,
 * Inserter and BlockInspector, with our own small bar (add block, undo, redo, block settings). Every core block is
 * registered (content with other blocks than the allow-list stays intact and editable), but only the allow-list
 * can be inserted (`allowedBlockTypes`). Classic content (no blocks) is converted to blocks on load, as the block
 * editor's "Convert to blocks" does. Saved with POST `wp/v2/<type>/<id>` { content } (Save, Ctrl/⌘+S).
 */
import apiFetch from '@wordpress/api-fetch';
import {
	BlockEditorKeyboardShortcuts,
	BlockEditorProvider,
	BlockInspector,
	BlockList,
	BlockTools,
	Inserter,
	ObserveTyping,
	WritingFlow,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis -- core's editor styles (no stable export in 7.1).
	__unstableEditorStyles as EditorStyles,
} from '@wordpress/block-editor';
import {
	registerCoreBlocks,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis -- the list of core blocks (to register them once).
	__experimentalGetCoreBlocks,
} from '@wordpress/block-library';
import { getBlockType, parse, rawHandler, serialize } from '@wordpress/blocks';
import { Button, Popover, SlotFillProvider } from '@wordpress/components';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import '@wordpress/format-library';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import { ShortcutProvider } from '@wordpress/keyboard-shortcuts';
import { PortalMediaUpload } from './media';
import { createMediaUpload } from './upload';

/** Undo steps kept. */
const HISTORY = 100;

let mediaFilter = false;

/**
 * Registers core's blocks once (all of them: existing content keeps its blocks; the allow-list limits inserting),
 * and the Media Library (W2 gaps 2: our own MediaUpload on wp.media) for a user who may upload on a page with wp.media.
 *
 * @param {Array<string>} allowed     The allow-list (only used to decide nothing is missing).
 * @param {boolean}       [canUpload] Whether the user may upload (R291's can_upload).
 * @return {Array<string>} The allowed blocks that are registered.
 */
export function registerAllowed( allowed, canUpload = false ) {
	const missing = __experimentalGetCoreBlocks().filter(
		( b ) => ! getBlockType( b.name )
	);
	if ( missing.length ) {
		registerCoreBlocks( missing );
	}
	if ( ! mediaFilter && canUpload && window.wp && window.wp.media ) {
		mediaFilter = true;
		addFilter(
			'editor.MediaUpload',
			'rooster-lms/portal-editor',
			() => PortalMediaUpload
		);
	}
	return ( allowed || [] ).filter( ( name ) => !! getBlockType( name ) );
}

/**
 * The blocks of a post content (classic HTML converted).
 *
 * @param {string} raw Raw content.
 * @return {Array} Blocks.
 */
export function blocksOf( raw ) {
	const content = String( raw || '' );
	if ( '' === content.trim() ) {
		return [];
	}
	return content.includes( '<!-- wp:' )
		? parse( content )
		: rawHandler( { HTML: content } );
}

/**
 * The editor.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.summary  R290's answer (rest_path, title).
 * @param {Object}   props.answer   R291's answer ({settings, blocks, can_upload}).
 * @param {Function} [props.fetch]  apiFetch.
 * @param {Function} props.onStatus ( state, reason ).
 * @param {Object}   props.handle   Filled with save() and dirty().
 * @return {Element} Editor.
 */
export function PortalEditor( {
	summary,
	answer,
	fetch = apiFetch,
	onStatus,
	handle,
} ) {
	const [ blocks, setBlocks ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ sidebar, setSidebar ] = useState( false );
	const [ , setTick ] = useState( 0 );
	const saved = useRef( '' );
	const past = useRef( [] );
	const future = useRef( [] );
	const blocksRef = useRef( blocks );
	blocksRef.current = blocks;
	const stateRef = useRef( 'loading' );

	const report = useCallback(
		( state, why ) => {
			stateRef.current = state;
			onStatus( state, why || '' );
		},
		[ onStatus ]
	);

	useEffect( () => {
		fetch( {
			path: summary.rest_path + '?context=edit&_fields=id,content',
		} ).then(
			( post ) => {
				const list = blocksOf(
					post && post.content ? post.content.raw : ''
				);
				saved.current = serialize( list );
				setBlocks( list );
				report( 'clean' );
			},
			( e ) => {
				setError(
					( e && e.message ) ||
						__( 'The content could not be read.', 'rooster-lms' )
				);
				report( 'error', e && e.message );
			}
		);
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once per post.
	}, [ summary.rest_path ] );

	const touched = useCallback(
		( next ) => {
			setBlocks( next );
			if ( 'dirty' !== stateRef.current ) {
				report( 'dirty' );
			}
		},
		[ report ]
	);

	const onChange = useCallback(
		( next ) => {
			past.current = [ ...past.current, blocksRef.current ].slice(
				-HISTORY
			);
			future.current = [];
			touched( next );
		},
		[ touched ]
	);

	const save = useCallback( () => {
		if ( 'saving' === stateRef.current || null === blocksRef.current ) {
			return Promise.resolve();
		}
		const content = serialize( blocksRef.current );
		report( 'saving' );
		return fetch( {
			path: summary.rest_path,
			method: 'POST',
			data: { content },
		} ).then(
			() => {
				saved.current = content;
				report(
					serialize( blocksRef.current ) === content
						? 'saved'
						: 'dirty'
				);
			},
			( e ) => report( 'error', e && e.message )
		);
	}, [ fetch, summary.rest_path, report ] );

	handle.save = save;
	handle.dirty = () => 'dirty' === stateRef.current;

	const step = ( from, to ) => {
		if ( ! from.current.length ) {
			return;
		}
		const prev = from.current[ from.current.length - 1 ];
		from.current = from.current.slice( 0, -1 );
		to.current = [ ...to.current, blocksRef.current ];
		const same = serialize( prev ) === saved.current;
		setBlocks( prev );
		report( same ? 'clean' : 'dirty' );
		setTick( ( t ) => t + 1 );
	};

	const settings = useMemo( () => {
		const s = { ...( answer.settings || {} ) };
		s.allowedBlockTypes = registerAllowed(
			answer.blocks || [],
			!! answer.can_upload
		);
		s.mediaUpload = answer.can_upload
			? createMediaUpload( s, fetch )
			: undefined;
		s.__experimentalBlockPatterns = [];
		s.__experimentalBlockPatternCategories = [];
		s.templateLock = false;
		return s;
	}, [ answer, fetch ] );

	const onKeyDown = ( e ) => {
		const mod = e.ctrlKey || e.metaKey;
		if ( mod && ! e.altKey && 's' === e.key.toLowerCase() ) {
			e.preventDefault();
			save();
		}
	};

	if ( error && null === blocks ) {
		return <p className="rl-pce__error">{ error }</p>;
	}
	if ( null === blocks ) {
		return <div className="rl-pce__loading" aria-hidden="true" />;
	}
	const Register =
		BlockEditorKeyboardShortcuts && BlockEditorKeyboardShortcuts.Register;

	return (
		<ShortcutProvider>
			<SlotFillProvider>
				<BlockEditorProvider
					value={ blocks }
					onInput={ touched }
					onChange={ onChange }
					settings={ settings }
				>
					{ /* eslint-disable-next-line jsx-a11y/no-static-element-interactions -- Ctrl+S inside the editor. */ }
					<div className="rl-pce" onKeyDown={ onKeyDown }>
						<div
							className="rl-pce__bar"
							role="toolbar"
							aria-label={ __( 'Content tools', 'rooster-lms' ) }
						>
							<Inserter
								rootClientId={ undefined }
								position="bottom right"
							/>
							{ /* W2 gaps 2: core's buttons (the editor's own document has core's styles, not the theme's or ours). */ }
							<Button
								size="compact"
								variant="tertiary"
								className="rl-pce__undo"
								disabled={ ! past.current.length }
								accessibleWhenDisabled
								onClick={ () => step( past, future ) }
							>
								{ __( 'Undo', 'rooster-lms' ) }
							</Button>
							<Button
								size="compact"
								variant="tertiary"
								className="rl-pce__redo"
								disabled={ ! future.current.length }
								accessibleWhenDisabled
								onClick={ () => step( future, past ) }
							>
								{ __( 'Redo', 'rooster-lms' ) }
							</Button>
							<Button
								size="compact"
								variant="tertiary"
								className="rl-pce__inspector"
								isPressed={ sidebar }
								onClick={ () => setSidebar( ( v ) => ! v ) }
							>
								{ __( 'Block settings', 'rooster-lms' ) }
							</Button>
						</div>
						<div className="rl-pce__main">
							<div className="rl-pce__canvas editor-styles-wrapper">
								<EditorStyles
									styles={ settings.styles || [] }
									scope=".rl-pce__canvas"
								/>
								{ Register ? <Register /> : null }
								<BlockTools>
									<WritingFlow>
										<ObserveTyping>
											<BlockList />
										</ObserveTyping>
									</WritingFlow>
								</BlockTools>
							</div>
							{ sidebar && (
								<aside
									className="rl-pce__sidebar"
									aria-label={ __(
										'Block settings',
										'rooster-lms'
									) }
								>
									<BlockInspector />
								</aside>
							) }
						</div>
					</div>
					<Popover.Slot />
				</BlockEditorProvider>
			</SlotFillProvider>
		</ShortcutProvider>
	);
}
