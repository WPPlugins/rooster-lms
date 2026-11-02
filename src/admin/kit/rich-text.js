/**
 * Kit (W2 cb0; COURSE-BUILDER-PLAN §5.2, CB-Q6): the small rich-text field for short HTML (FAQ answers, the notice,
 * about, the coming-soon message, Q&A posts, review replies). Not TinyMCE (121 KB gzipped), not TipTap: a
 * contenteditable with bold, italic, link, bulleted and numbered lists and two heading levels (h3, h4), a paste
 * cleaner, and the server's wp_kses on every save. Budget ≤ 6 KB gzipped (BundleBudgetTest).
 *
 * Keyboard: Ctrl/⌘+B bold, Ctrl/⌘+I italic, Ctrl/⌘+K link, Ctrl/⌘+Shift+7 / 8 numbered / bulleted list. The
 * toolbar is one tab stop (arrow keys move inside it). Saved on blur or 600 ms after typing stops.
 */
import { useEffect, useId, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { FieldRow, TYPING_SAVE_AFTER } from './fields';
import { useRememberedHeight } from './field-size';
import { kitClass } from './chrome-kit';

/**
 * The line counts the stylesheet sizes (`rl-kit-rte__area--rows-N`, kit/_kit.scss; UI wave 2: no inline style). Any
 * other count keeps its inline height.
 */
const ROWS = [ 3, 5, 6, 7, 8, 12, 16 ];

/** Tags kept (→ the tag written). Headings fold into h3 / h4; div and blockquote become paragraphs. */
const KEEP = {
	P: 'p',
	DIV: 'p',
	BLOCKQUOTE: 'p',
	TR: 'p',
	BR: 'br',
	STRONG: 'strong',
	B: 'strong',
	EM: 'em',
	I: 'em',
	A: 'a',
	UL: 'ul',
	OL: 'ol',
	LI: 'li',
	H1: 'h3',
	H2: 'h3',
	H3: 'h3',
	H4: 'h4',
	H5: 'h4',
	H6: 'h4',
};

/** Tags dropped with everything inside them. */
const DROP =
	/^(SCRIPT|STYLE|TEMPLATE|IFRAME|OBJECT|EMBED|HEAD|META|LINK|TITLE|XML|SVG|MATH|NOSCRIPT|BUTTON|INPUT|SELECT|TEXTAREA|FORM|CANVAS|AUDIO|VIDEO|IMG|PICTURE)$/;

/** Blocks: never inside another block of ours (a paragraph inside a paragraph is unwrapped). */
const BLOCK = /^(p|h3|h4|ul|ol|li)$/;

/**
 * Whether a link target is safe to keep: http(s), mailto, tel, a fragment or a relative path.
 *
 * @param {string} href Href.
 * @return {boolean} Safe.
 */
export function safeHref( href ) {
	const h = String( href || '' ).trim();
	return (
		'' !== h &&
		( /^(https?:|mailto:|tel:)/i.test( h ) || /^[#/?]/.test( h ) ) &&
		! /^\/\//.test( h )
	);
}

/**
 * The tag a source element becomes ('' = unwrap it): KEEP, plus the inline styles of Google Docs and Word (bold or
 * italic spans; a "bold" wrapper with font-weight normal is unwrapped).
 *
 * @param {Element} el Source element.
 * @return {string} Tag.
 */
function targetOf( el ) {
	const style = String( el.getAttribute( 'style' ) || '' ).toLowerCase();
	if (
		'B' === el.tagName &&
		/font-weight:\s*(normal|[1-4]00)/.test( style )
	) {
		return '';
	}
	if ( KEEP[ el.tagName ] ) {
		return KEEP[ el.tagName ];
	}
	if ( 'SPAN' === el.tagName ) {
		if ( /font-weight:\s*(bold|[6-9]00)/.test( style ) ) {
			return 'strong';
		}
		if ( /font-style:\s*italic/.test( style ) ) {
			return 'em';
		}
	}
	return '';
}

/**
 * Copies the cleaned children of a source node into a target node.
 *
 * @param {Node}     from Source.
 * @param {Node}     to   Target.
 * @param {Document} doc  Target document.
 */
function copy( from, to, doc ) {
	from.childNodes.forEach( ( node ) => {
		if ( 3 === node.nodeType ) {
			to.appendChild( doc.createTextNode( node.nodeValue ) );
			return;
		}
		if ( 1 !== node.nodeType || DROP.test( node.tagName ) ) {
			return;
		}
		let tag = targetOf( node );
		const inBlock =
			1 === to.nodeType && BLOCK.test( to.tagName.toLowerCase() );
		if ( ( 'p' === tag || 'h3' === tag || 'h4' === tag ) && inBlock ) {
			tag = '';
		}
		if ( 'li' === tag && ! /^(UL|OL)$/.test( to.tagName || '' ) ) {
			tag = 'p';
		}
		if ( ! tag ) {
			copy( node, to, doc );
			if ( /^(TD|TH)$/.test( node.tagName ) ) {
				to.appendChild( doc.createTextNode( ' ' ) );
			}
			return;
		}
		const href = 'a' === tag ? node.getAttribute( 'href' ) : '';
		if ( 'a' === tag && ! safeHref( href ) ) {
			copy( node, to, doc );
			return;
		}
		const out = doc.createElement( tag );
		if ( 'a' === tag ) {
			out.setAttribute( 'href', href.trim() );
		}
		copy( node, out, doc );
		const empty = '' === out.textContent.replace( /[\s\u00a0]/g, '' );
		if (
			'br' === tag ||
			! empty ||
			( /^(ul|ol)$/.test( tag ) && out.childNodes.length )
		) {
			to.appendChild( out );
		}
	} );
}

/**
 * The paste cleaner (also run on every save): only the allowed tags, only safe link targets, no attributes, no
 * styles, no scripts, comments or Office markup; empty paragraphs and empty inline tags dropped.
 *
 * @param {string}   html  Pasted or edited HTML.
 * @param {Document} [doc] Document to build in (default: the page's).
 * @return {string} Clean HTML.
 */
export function cleanHtml( html, doc = document ) {
	const parsed = new window.DOMParser().parseFromString(
		'<!doctype html><body>' + String( html || '' ),
		'text/html'
	);
	const root = doc.createElement( 'div' );
	copy( parsed.body, root, doc );
	return root.innerHTML
		.replace( /(<br>\s*)+(<\/(p|h3|h4|li)>)/g, '$2' )
		.replace( /^(\s|<br>)+|(\s|<br>)+$/g, '' );
}

/**
 * Plain text as paragraphs (a paste without HTML): blank lines split paragraphs, single newlines become <br>.
 *
 * @param {string} text Text.
 * @return {string} HTML.
 */
export function textToHtml( text ) {
	const esc = ( s ) =>
		s
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	return String( text || '' )
		.split( /\r?\n\s*\r?\n/ )
		.map( ( p ) => p.trim() )
		.filter( Boolean )
		.map( ( p ) => '<p>' + esc( p ).replace( /\r?\n/g, '<br>' ) + '</p>' )
		.join( '' );
}

/**
 * Runs an editing command on the focused editor (document.execCommand: the one cross-browser editing API).
 *
 * @param {string} name  Command.
 * @param {string} [arg] Argument.
 */
function exec( name, arg ) {
	document.execCommand( name, false, arg );
}

/**
 * The block tag at the caret ('' when none).
 *
 * @return {string} Tag.
 */
function blockAtCaret() {
	try {
		return String(
			document.queryCommandValue( 'formatBlock' ) || ''
		).toLowerCase();
	} catch ( e ) {
		return '';
	}
}

/**
 * The rich-text field.
 *
 * @param {Object}   props           Props of FieldRow, plus:
 * @param {string}   props.value     Saved HTML.
 * @param {Function} props.onCommit  ( html ) → Promise|void.
 * @param {number}   [props.minRows] Height in lines.
 * @return {Element} Field.
 */
export function RichTextField( props ) {
	const { value, onCommit, minRows = 8 } = props;
	const ref = useRef( null );
	// The height the user drags the editor to follows them (kit/field-size.js).
	useRememberedHeight( props.sizeKey || props.name, ref );
	const saved = useRef( null );
	const timer = useRef( null );
	const range = useRef( null );
	const [ error, setError ] = useState( '' );
	const [ link, setLink ] = useState( null );
	const [ , setTick ] = useState( 0 );
	const labelId = useId();

	useEffect( () => {
		const el = ref.current;
		const clean = cleanHtml( value || '' );
		if (
			el &&
			( el.ownerDocument.activeElement !== el || null === saved.current )
		) {
			el.innerHTML = clean;
		}
		saved.current = clean;
	}, [ value ] );
	useEffect( () => () => clearTimeout( timer.current ), [] );

	const commit = () => {
		clearTimeout( timer.current );
		const el = ref.current;
		if ( ! el ) {
			return;
		}
		const html = cleanHtml( el.innerHTML );
		if ( html === saved.current ) {
			return;
		}
		const before = saved.current;
		saved.current = html;
		setError( '' );
		Promise.resolve( onCommit( html ) ).catch( ( e ) => {
			saved.current = before;
			setError(
				( e && e.message ) ||
					__( 'That did not save. Please try again.', 'rooster-lms' )
			);
		} );
	};
	const later = () => {
		clearTimeout( timer.current );
		timer.current = setTimeout( commit, TYPING_SAVE_AFTER );
	};
	const run = ( name, arg ) => {
		ref.current.focus();
		exec( name, arg );
		setTick( ( t ) => t + 1 );
		later();
	};
	const heading = ( tag ) =>
		run( 'formatBlock', blockAtCaret() === tag ? 'p' : tag );
	const openLink = () => {
		const sel = ref.current.ownerDocument.defaultView.getSelection();
		range.current =
			sel && sel.rangeCount ? sel.getRangeAt( 0 ).cloneRange() : null;
		const a =
			sel &&
			sel.anchorNode &&
			sel.anchorNode.parentElement &&
			sel.anchorNode.parentElement.closest( 'a' );
		setLink( a ? a.getAttribute( 'href' ) || '' : 'https://' );
	};
	const applyLink = ( href ) => {
		const el = ref.current;
		el.focus();
		const sel = ref.current.ownerDocument.defaultView.getSelection();
		if ( range.current ) {
			sel.removeAllRanges();
			sel.addRange( range.current );
		}
		if ( '' === href.trim() ) {
			exec( 'unlink' );
		} else if ( safeHref( href ) ) {
			exec( 'createLink', href.trim() );
		}
		setLink( null );
		later();
	};
	const onKeyDown = ( e ) => {
		const mod = e.ctrlKey || e.metaKey;
		if ( ! mod ) {
			return;
		}
		const k = e.key.toLowerCase();
		if ( 'k' === k ) {
			e.preventDefault();
			openLink();
		} else if ( e.shiftKey && ( '7' === k || '&' === k ) ) {
			e.preventDefault();
			run( 'insertOrderedList' );
		} else if ( e.shiftKey && ( '8' === k || '*' === k ) ) {
			e.preventDefault();
			run( 'insertUnorderedList' );
		} else if ( 'b' === k || 'i' === k ) {
			later();
		}
	};
	const onToolbarKey = ( e ) => {
		if ( 'ArrowRight' !== e.key && 'ArrowLeft' !== e.key ) {
			return;
		}
		const list = Array.from( e.currentTarget.querySelectorAll( 'button' ) );
		const rtl =
			'rtl' === window.getComputedStyle( e.currentTarget ).direction;
		const step = ( 'ArrowRight' === e.key ) !== rtl ? 1 : -1;
		const at = list.indexOf( e.currentTarget.ownerDocument.activeElement );
		const next = list[ ( at + step + list.length ) % list.length ];
		e.preventDefault();
		list.forEach( ( b ) =>
			b.setAttribute( 'tabindex', b === next ? '0' : '-1' )
		);
		next.focus();
	};
	const state = ( name ) => {
		try {
			return (
				!! ref.current &&
				ref.current.ownerDocument.activeElement === ref.current &&
				document.queryCommandState( name )
			);
		} catch ( err ) {
			return false;
		}
	};
	const tools = [
		[
			'bold',
			__( 'Bold', 'rooster-lms' ),
			'B',
			() => run( 'bold' ),
			state( 'bold' ),
		],
		[
			'italic',
			__( 'Italic', 'rooster-lms' ),
			'I',
			() => run( 'italic' ),
			state( 'italic' ),
		],
		// UI wave 2: Lucide's link (ISC), not an emoji (the visual scan).
		[
			'link',
			__( 'Link', 'rooster-lms' ),
			<svg
				key="link"
				viewBox="0 0 24 24"
				width="14"
				height="14"
				fill="none"
				stroke="currentColor"
				strokeWidth="2"
				strokeLinecap="round"
				strokeLinejoin="round"
				focusable="false"
			>
				<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71" />
				<path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71" />
			</svg>,
			openLink,
			false,
		],
		[
			'ul',
			__( 'Bulleted list', 'rooster-lms' ),
			'•',
			() => run( 'insertUnorderedList' ),
			state( 'insertUnorderedList' ),
		],
		[
			'ol',
			__( 'Numbered list', 'rooster-lms' ),
			'1.',
			() => run( 'insertOrderedList' ),
			state( 'insertOrderedList' ),
		],
		[
			'h3',
			__( 'Heading', 'rooster-lms' ),
			'H3',
			() => heading( 'h3' ),
			'h3' === blockAtCaret(),
		],
		[
			'h4',
			__( 'Subheading', 'rooster-lms' ),
			'H4',
			() => heading( 'h4' ),
			'h4' === blockAtCaret(),
		],
	];
	return (
		<FieldRow { ...props } wide error={ error || props.error }>
			{ ( { id, describedBy, readOnly } ) => {
				const off = readOnly || props.readOnly;
				return (
					<div className="rl-kit-rte">
						{ ! off && (
							<div
								className="rl-kit-rte__bar"
								role="toolbar"
								aria-label={ __( 'Formatting', 'rooster-lms' ) }
								aria-controls={ id }
								onKeyDown={ onToolbarKey }
							>
								{ tools.map(
									( [ key, label, glyph, act, on ], i ) => (
										<button
											key={ key }
											type="button"
											className={
												'rl-kit-rte__tool is-' + key
											}
											tabIndex={ 0 === i ? 0 : -1 }
											aria-label={ label }
											title={ label }
											aria-pressed={
												'link' === key
													? undefined
													: !! on
											}
											onMouseDown={ ( e ) =>
												e.preventDefault()
											}
											onClick={ act }
										>
											<span aria-hidden="true">
												{ glyph }
											</span>
										</button>
									)
								) }
							</div>
						) }
						{ null !== link && (
							<div className="rl-kit-rte__link">
								<input
									className={ kitClass(
										'rooster-lms-input'
									) }
									type="url"
									aria-label={ __(
										'Link address (empty removes the link)',
										'rooster-lms'
									) }
									defaultValue={ link }
									// eslint-disable-next-line jsx-a11y/no-autofocus -- opened by the user's own action.
									autoFocus
									onKeyDown={ ( e ) => {
										if ( 'Enter' === e.key ) {
											e.preventDefault();
											applyLink( e.target.value );
										} else if ( 'Escape' === e.key ) {
											e.preventDefault();
											e.stopPropagation();
											setLink( null );
											ref.current.focus();
										}
									} }
									onBlur={ ( e ) =>
										applyLink( e.target.value )
									}
								/>
							</div>
						) }
						<div
							ref={ ref }
							id={ id }
							className={
								ROWS.includes( minRows )
									? 'rl-kit-rte__area rl-kit-rte__area--rows-' +
									  minRows
									: 'rl-kit-rte__area'
							}
							role="textbox"
							aria-multiline="true"
							aria-labelledby={ labelId }
							aria-describedby={ describedBy }
							aria-readonly={ off || undefined }
							contentEditable={ ! off }
							suppressContentEditableWarning
							tabIndex={ 0 }
							style={
								ROWS.includes( minRows )
									? undefined
									: { minHeight: minRows * 1.6 + 'em' }
							}
							onInput={ later }
							onBlur={ commit }
							onKeyDown={ onKeyDown }
							onKeyUp={ () => setTick( ( t ) => t + 1 ) }
							onMouseUp={ () => setTick( ( t ) => t + 1 ) }
							onFocus={ () =>
								exec( 'defaultParagraphSeparator', 'p' )
							}
							onPaste={ ( e ) => {
								e.preventDefault();
								const data = e.clipboardData;
								const html = data.getData( 'text/html' );
								exec(
									'insertHTML',
									html
										? cleanHtml( html )
										: textToHtml(
												data.getData( 'text/plain' )
										  )
								);
								later();
							} }
							onDrop={ ( e ) => e.preventDefault() }
						/>
						<span id={ labelId } hidden>
							{ props.label }
						</span>
					</div>
				);
			} }
		</FieldRow>
	);
}
