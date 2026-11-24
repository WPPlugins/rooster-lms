/**
 * Front-end script module of the course grid's catalogue (owner 2026-10-22, like the shop's product filters): the
 * search, the sort, the grid / list switch, the filter panel and the pages change the results without loading the
 * page, through the Interactivity API router. Its regions (Blocks\Render\CourseGrid): the block, or, beside the
 * filter panel's dock, the main column and the panel's form, so the dock itself stays as the visitor placed it.
 * The panel's choices apply at once ("Show results" is for pages without this module).
 *
 * Without this module every control is a plain GET form or link and works as before.
 */
import { store, getElement, withSyncEvent } from '@wordpress/interactivity';
import { formUrl, intentUrl, linkUrl, sentenceUrl } from './helpers';

/** How long the pointer rests on a control before its page is fetched ahead (a sweep across the panel fetches none). */
const DWELL_MS = 90;

let wanted = '';

const { state, actions } = store( 'rooster-lms/catalogue', {
	state: {
		live: false,
		busy: false,
	},
	actions: {
		/**
		 * Shows another state of the catalogue in place (a full load if the router fails).
		 *
		 * @param {string}           href The address.
		 * @param {HTMLElement|null} top  The grid, brought into view when it was scrolled past.
		 */
		*go( href, top ) {
			state.busy = true; // The results list dims (its data-wp-class--is-busy).
			try {
				const { actions: router } = yield import(
					'@wordpress/interactivity-router'
				);
				yield router.navigate( href );
			} catch ( e ) {
				window.location.assign( href );
				return;
			} finally {
				state.busy = false;
			}
			// The hover summaries and the auto-submitting selects of the new results (assets/ui/front.js, once loaded).
			if ( window.roosterLmsFront && window.roosterLmsFront.init ) {
				window.roosterLmsFront.init( document );
			}
			if ( top && top.getBoundingClientRect().top < 0 ) {
				top.scrollIntoView( { block: 'start' } );
			}
		},
		submit: withSyncEvent( function* ( event ) {
			const href = formUrl(
				event.target,
				event.submitter,
				window.location
			);
			if ( ! href ) {
				return;
			}
			event.preventDefault();
			yield actions.go( href, null );
		} ),
		change: withSyncEvent( function* ( event ) {
			const field = event.target;
			const form = field && field.form;
			// The sentence filters: a choice shows its courses here (the form's own action, the catalogue, is for
			// pages without this module); the focus stays on the select the visitor changed (FB6).
			const here = sentenceUrl( form, window.location );
			if ( here ) {
				const { ref } = getElement();
				const name = field.name;
				yield actions.go( here, null );
				if (
					ref &&
					ref.ownerDocument.activeElement === ref.ownerDocument.body
				) {
					const again = ref.querySelector(
						'.rooster-lms-sentence select[name="' + name + '"]'
					);
					if ( again ) {
						again.focus();
					}
				}
				return;
			}
			if ( ! form || 'function' !== typeof form.requestSubmit ) {
				return;
			}
			if ( field.matches( 'select[data-rl-autosubmit]' ) ) {
				// front.js submits it once it set the select up; before that, this does.
				if ( ! field.hasAttribute( 'data-rl-ready' ) ) {
					form.requestSubmit();
				}
				return;
			}
			if (
				form.matches( '.rooster-lms-catalogue-filters' ) &&
				field.matches( 'input[type="checkbox"], input[type="radio"]' )
			) {
				form.requestSubmit();
			}
		} ),
		/**
		 * Fetches ahead the page a control under the pointer or the focus leads to (the router keeps it, so the
		 * click shows it at once): a view, a page, a pill, or the panel with that box toggled.
		 *
		 * @param {Event} event pointerover or focusin.
		 */
		*intent( event ) {
			const href = intentUrl( event.target, window.location );
			if ( ! href || href === wanted ) {
				return;
			}
			wanted = href;
			yield new Promise( ( done ) => setTimeout( done, DWELL_MS ) );
			if ( href !== wanted ) {
				return;
			}
			try {
				const { actions: router } = yield import(
					'@wordpress/interactivity-router'
				);
				yield router.prefetch( href );
			} catch ( e ) {
				// The click fetches it then.
			}
		},
		click: withSyncEvent( function* ( event ) {
			const href = linkUrl( event, window.location );
			if ( ! href ) {
				return;
			}
			event.preventDefault();
			const { ref } = getElement();
			// «Show every course» of the sentence's empty state: then the focus goes to the sentence's first select.
			const reset = event.target.closest( '.rooster-lms-sentence__none' );
			yield actions.go( href, ref );
			if ( reset && ref ) {
				const first = ref.querySelector(
					'.rooster-lms-sentence select'
				);
				if ( first ) {
					first.focus();
				}
			}
		} ),
	},
	callbacks: {
		init() {
			state.live = true;
		},
	},
} );
