/**
 * The save status of the top bar (CB-D03): "Saved" · "Saving…" (only after 300 ms in flight, so quick saves do not
 * flicker) · "Not saved: <reason>" with Retry · "Not saved: offline" with Retry (the queue retries by itself too).
 * The kit's controller (kit/saved.js createSaved) drives it; this file only words it for the course builder.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { createSaved } from '../kit/saved';

/**
 * The controller in a hook: {view, update( queueState ), fail( reason ), settle()}.
 *
 * @return {Object} Status.
 */
export function useSaveStatus() {
	const [ view, setView ] = useState( {
		state: 'idle',
		waiting: 0,
		reason: '',
	} );
	const ctl = useMemo( () => createSaved( { onChange: setView } ), [] );
	return useMemo(
		() => ( {
			view,
			update: ( q ) => ctl.update( q ),
			fail: ( reason ) => ctl.fail( reason ),
			settle: () => ctl.settle(),
		} ),
		[ view, ctl ]
	);
}

/**
 * The status's words.
 *
 * @param {{state: string, waiting: number, reason: string}} view View.
 * @return {string} Text.
 */
export function statusText( view ) {
	switch ( view.state ) {
		case 'saving':
			return __( 'Saving…', 'rooster-lms' );
		case 'offline':
			return __( 'Not saved: offline', 'rooster-lms' );
		case 'error':
			return view.reason
				? sprintf(
						/* translators: %s: the reason. */
						__( 'Not saved: %s', 'rooster-lms' ),
						view.reason
				  )
				: __( 'Not saved', 'rooster-lms' );
		default:
			return __( 'Saved', 'rooster-lms' );
	}
}

/**
 * The status (a polite live region) with Retry when something is not saved.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.view    View.
 * @param {Function} props.onRetry Retry now.
 * @return {Element} Status.
 */
export function SaveStatus( { view, onRetry } ) {
	const state = view ? view.state : 'idle';
	return (
		<div className={ 'rl-ob-saved rl-cb-status is-' + state }>
			<span className="rl-ob-saved__dot" aria-hidden="true" />
			<span
				role="status"
				aria-live="polite"
				className="rl-ob-saved__text"
			>
				{ statusText(
					view || { state: 'idle', waiting: 0, reason: '' }
				) }
			</span>
			{ ( 'error' === state || 'offline' === state ) && (
				<button
					type="button"
					className="rl-ob-link"
					onClick={ onRetry }
				>
					{ __( 'Retry', 'rooster-lms' ) }
				</button>
			) }
		</div>
	);
}
