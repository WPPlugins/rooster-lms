/**
 * The Saved indicator (SB-T; STRUCTURE-BUILDER-PLAN §2.8): "All changes saved" · "Saving…" (only after 300 ms in
 * flight, so quick steps do not flicker) · "Saved" (2 s, then back to "All changes saved") · "Offline — 3 changes
 * waiting" · "Couldn't save: <reason>" (with Reload). A polite `role=status` region.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Delays (ms). */
export const SAVING_AFTER = 300;
export const SAVED_FOR = 2000;

/**
 * The indicator's controller: feed it the queue's state and the refusals; it calls onChange( {state, waiting,
 * reason} ) with state ∈ contract SAVED_STATES.
 *
 * @param {Object}   options          Options.
 * @param {Function} options.onChange ( view ).
 * @param {Object}   [options.timers] {set, clear} (tests).
 * @return {{update: Function, fail: Function, settle: Function, view: Function, stop: Function}} Controller.
 */
export function createSaved( options ) {
	const onChange = options.onChange || ( () => {} );
	const timers = options.timers || {
		set: ( fn, ms ) => setTimeout( fn, ms ),
		clear: ( t ) => clearTimeout( t ),
	};
	let view = { state: 'idle', waiting: 0, reason: '' };
	let busy = false;
	let failed = false;
	let savingTimer = null;
	let savedTimer = null;

	const set = ( next ) => {
		if (
			next.state !== view.state ||
			next.waiting !== view.waiting ||
			next.reason !== view.reason
		) {
			view = next;
			onChange( view );
		}
	};
	const clear = () => {
		if ( savingTimer ) {
			timers.clear( savingTimer );
			savingTimer = null;
		}
		if ( savedTimer ) {
			timers.clear( savedTimer );
			savedTimer = null;
		}
	};

	return {
		/**
		 * The queue changed.
		 *
		 * @param {{waiting: number, inFlight: boolean, offline: boolean}} q Queue state.
		 */
		update( q ) {
			const waiting = Number( q.waiting ) || 0;
			if ( q.offline ) {
				clear();
				busy = true;
				set( { state: 'offline', waiting, reason: '' } );
				return;
			}
			if ( waiting > 0 ) {
				if ( ! busy ) {
					busy = true;
					failed = false;
					clear();
					savingTimer = timers.set( () => {
						savingTimer = null;
						if ( busy ) {
							set( { state: 'saving', waiting, reason: '' } );
						}
					}, SAVING_AFTER );
				} else if (
					'offline' === view.state ||
					'saving' === view.state
				) {
					set( { state: 'saving', waiting, reason: '' } );
				}
				return;
			}
			if ( busy ) {
				busy = false;
				clear();
				if ( failed ) {
					return;
				}
				set( { state: 'saved', waiting: 0, reason: '' } );
				savedTimer = timers.set( () => {
					savedTimer = null;
					set( { state: 'idle', waiting: 0, reason: '' } );
				}, SAVED_FOR );
			}
		},
		/**
		 * A step was refused.
		 *
		 * @param {string} reason The message.
		 */
		fail( reason ) {
			failed = true;
			clear();
			set( {
				state: 'error',
				waiting: view.waiting,
				reason: reason || '',
			} );
		},
		/**
		 * SB-FIX BR-9: a refusal the app has already resolved (a conflict that came with the merged tree, explained by
		 * the banner): no "Couldn't save" beside it — back to "All changes saved".
		 */
		settle() {
			failed = false;
			busy = false;
			clear();
			set( { state: 'idle', waiting: 0, reason: '' } );
		},
		view: () => view,
		stop: clear,
	};
}

/**
 * The indicator's text.
 *
 * @param {{state: string, waiting: number, reason: string}} view View.
 * @return {string} Text.
 */
export function savedText( view ) {
	switch ( view.state ) {
		case 'saving':
			return __( 'Saving…', 'rooster-lms' );
		case 'saved':
			return __( 'Saved', 'rooster-lms' );
		case 'offline':
			return sprintf(
				/* translators: %d: number of changes. */
				_n(
					'Offline — %d change waiting',
					'Offline — %d changes waiting',
					view.waiting,
					'rooster-lms'
				),
				view.waiting
			);
		case 'error':
			return view.reason
				? sprintf(
						/* translators: %s: the reason. */
						__( 'Couldn’t save: %s', 'rooster-lms' ),
						view.reason
				  )
				: __( 'Couldn’t save', 'rooster-lms' );
		default:
			return __( 'All changes saved', 'rooster-lms' );
	}
}

/**
 * The Saved indicator.
 *
 * @param {Object}   props            Props.
 * @param {Object}   props.view       {state, waiting, reason}.
 * @param {Function} [props.onReload] Reload (shown with an error).
 * @param {Function} [props.onRetry]  Retry now (shown offline).
 * @return {Element} Indicator.
 */
export function SavedIndicator( { view, onReload, onRetry } ) {
	const state = view ? view.state : 'idle';
	return (
		<div className={ 'rl-ob-saved is-' + state }>
			<span className="rl-ob-saved__dot" aria-hidden="true" />
			<span
				role="status"
				aria-live="polite"
				className="rl-ob-saved__text"
			>
				{ savedText(
					view || { state: 'idle', waiting: 0, reason: '' }
				) }
			</span>
			{ 'offline' === state && onRetry && (
				<button
					type="button"
					className="rl-ob-link"
					onClick={ onRetry }
				>
					{ __( 'Retry now', 'rooster-lms' ) }
				</button>
			) }
			{ 'error' === state && onReload && (
				<button
					type="button"
					className="rl-ob-link"
					onClick={ onReload }
				>
					{ __( 'Reload', 'rooster-lms' ) }
				</button>
			) }
		</div>
	);
}
