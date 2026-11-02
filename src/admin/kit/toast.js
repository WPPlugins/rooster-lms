/**
 * Toasts (SB-T; STRUCTURE-BUILDER-PLAN §2.8): after each step a toast for 6 s with Undo; refusals and conflicts as
 * toasts too. The toasts are not a live region (the app announces through wp.a11y.speak, so a screen reader hears each
 * sentence once); a toast stays while the pointer or the focus is on it.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { sameEntry } from './undo';

/** How long a toast stays (ms). */
export const TOAST_FOR = 6000;
/** Most toasts at once. */
export const TOAST_MAX = 3;

let toastCount = 0;

/**
 * The list with a new toast (the oldest dropped beyond TOAST_MAX).
 *
 * @param {Array}  list    Toasts.
 * @param {string} message Text.
 * @param {Object} [opts]  {tone: 'info'|'success'|'error'|'warning', entry: UndoEntry (adds Undo), action: {label,
 *                         href} (a link; SB-FIX UX-13)}.
 * @return {Array} Toasts.
 */
export function addToast( list, message, opts = {} ) {
	toastCount += 1;
	const toast = {
		id: 'toast-' + toastCount,
		message,
		tone: opts.tone || 'info',
		entry: opts.entry || null,
		action:
			opts.action && opts.action.label && opts.action.href
				? {
						label: String( opts.action.label ),
						href: String( opts.action.href ),
				  }
				: null,
	};
	const out = list.concat( [ toast ] );
	return out.length > TOAST_MAX ? out.slice( out.length - TOAST_MAX ) : out;
}

/**
 * One toast.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.toast   Toast.
 * @param {boolean}  props.canUndo Whether its entry is still the top of the stack.
 * @param {Function} props.onUndo  Undo.
 * @param {Function} props.onClose Close.
 * @return {Element} Toast.
 */
function Toast( { toast, canUndo, onUndo, onClose } ) {
	const [ paused, setPaused ] = useState( false );
	const close = useRef( onClose );
	close.current = onClose;
	useEffect( () => {
		if ( paused ) {
			return undefined;
		}
		const timer = setTimeout( () => close.current(), TOAST_FOR );
		return () => clearTimeout( timer );
	}, [ paused ] );
	return (
		<div
			className={ 'rl-ob-toast is-' + toast.tone }
			onMouseEnter={ () => setPaused( true ) }
			onMouseLeave={ () => setPaused( false ) }
			onFocus={ () => setPaused( true ) }
			onBlur={ () => setPaused( false ) }
		>
			<span className="rl-ob-toast__text">{ toast.message }</span>
			{ toast.action && (
				<a className="rl-ob-toast__undo" href={ toast.action.href }>
					{ toast.action.label }
				</a>
			) }
			{ toast.entry && canUndo && (
				<button
					type="button"
					className="rl-ob-toast__undo"
					onClick={ onUndo }
				>
					{ __( 'Undo', 'rooster-lms' ) }
				</button>
			) }
			<button
				type="button"
				className="rl-ob-toast__close"
				aria-label={ __( 'Dismiss', 'rooster-lms' ) }
				onClick={ onClose }
			>
				<svg viewBox="0 0 20 20" aria-hidden="true" focusable="false">
					<path d="M5.3 4.2 10 8.9l4.7-4.7 1.1 1.1-4.7 4.7 4.7 4.7-1.1 1.1-4.7-4.7-4.7 4.7-1.1-1.1 4.7-4.7-4.7-4.7z" />
				</svg>
			</button>
		</div>
	);
}

/**
 * The toast stack (bottom of the builder).
 *
 * @param {Object}   props         Props.
 * @param {Array}    props.toasts  Toasts.
 * @param {Object}   props.top     The undo stack's top entry (Undo is offered only for it).
 * @param {Function} props.onUndo  ( toast ).
 * @param {Function} props.onClose ( id ).
 * @return {Element|null} Stack.
 */
export function Toasts( { toasts, top, onUndo, onClose } ) {
	if ( ! toasts.length ) {
		return null;
	}
	return (
		<div className="rl-ob-toasts">
			{ toasts.map( ( toast ) => (
				<Toast
					key={ toast.id }
					toast={ toast }
					canUndo={ sameEntry( toast.entry, top ) }
					onUndo={ () => {
						onUndo( toast );
						onClose( toast.id );
					} }
					onClose={ () => onClose( toast.id ) }
				/>
			) ) }
		</div>
	);
}
