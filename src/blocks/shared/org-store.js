/**
 * The manager portal's Interactivity API store (rooster-lms/org), shared by the view modules of every org block
 * (their definitions merge). Labels come from PHP in each block's context; the REST nonce is in the store's
 * configuration, which exists for logged-in users only (CSRF protection only). Every change goes through REST
 * (rooster-lms/v1); a large change answers 409 with counts and a token, shown for confirmation and sent back.
 */
import * as interactivity from '@wordpress/interactivity';
import {
	confirmText,
	fill,
	formatNumber,
	ids,
	isEmptyDiff,
	outcomeOf,
	previewRows,
	ruleDiff,
	runState,
	totalsLines,
	withConfirm,
} from './org-helpers';
import {
	branchBody,
	controlValue,
	editUnits,
	fieldsOf,
	fieldsPatch,
	memberFields,
	noneAllowed,
	placementRequests,
	shownValue,
	switchBody,
	switchRefusal,
	switchState,
	unitIdList,
} from './portal-helpers';
import { reasonMessage } from '../org-structure/helpers';
import { askAbout } from './ask'; // FB10: the site's dialog.
import { lifecycleRun } from './lifecycle-helpers'; // HC-1.1 e.

const { store, getContext, getElement, getConfig } = interactivity;

// withSyncEvent (WordPress 6.8+) lets an action call preventDefault(); on 6.7 actions get the event directly. It
// is read by a computed name, so the bundle imports the module's namespace instead of a named export that 6.7's
// module does not have (a missing named import would stop the whole module).
const SYNC_EVENT = [ 'with', 'Sync', 'Event' ].join( '' );
const withSyncEvent = interactivity[ SYNC_EVENT ] || ( ( action ) => action );

const NAMESPACE = 'rooster-lms/org';

/**
 * The store configuration (REST root, nonce, language).
 *
 * @return {{restUrl: string, nonce: string, lang: string}} Configuration.
 */
function config() {
	return getConfig( NAMESPACE ) || {};
}

/**
 * A rooster-lms/v1 request with the cookie and the REST nonce.
 *
 * @param {string}               method HTTP method.
 * @param {string}               path   Route path relative to the namespace.
 * @param {Object|FormData|null} body   JSON body, a multipart form, or null.
 * @return {Promise<{ok: boolean, status: number, data: Object|null}>} The answer.
 */
async function api( method, path, body = null ) {
	const cfg = config();
	let url = ( cfg.restUrl || '' ) + path;
	const init = {
		method,
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': cfg.nonce || '' },
	};
	// SB-AR: the portal's apparent root travels with its calls (the server hides what lies above it).
	const ar = document.querySelector( '[data-rl-ar]' );
	if ( ar && ar.getAttribute( 'data-rl-ar' ) ) {
		init.headers[ 'X-Rooster-Apparent-Root' ] =
			ar.getAttribute( 'data-rl-ar' );
	}
	if ( method === 'GET' ) {
		url +=
			( url.includes( '?' ) ? '&' : '?' ) +
			'lang=' +
			encodeURIComponent( cfg.lang || '' );
	} else if ( body instanceof FormData ) {
		body.append( 'lang', cfg.lang || '' );
		init.body = body;
	} else {
		init.headers[ 'Content-Type' ] = 'application/json';
		// A body's own `lang` (the language of an e-mail preview) wins over the page's.
		init.body = JSON.stringify( { lang: cfg.lang, ...( body || {} ) } );
	}
	const response = await fetch( url, init );
	let data = null;
	try {
		data = await response.json();
	} catch ( e ) {
		data = null;
	}
	return { ok: response.ok, status: response.status, data };
}

/**
 * Waits.
 *
 * @param {number} ms Milliseconds.
 * @return {Promise<void>} Resolves later.
 */
function sleep( ms ) {
	return new Promise( ( resolve ) => setTimeout( resolve, ms ) );
}

/**
 * Reloads the page (the server renders the new state).
 */
function reload() {
	window.location.reload();
}

/**
 * The access matrix component (assets/ui/matrix.js), when loaded.
 *
 * @return {Object|null} window.roosterLmsMatrix.
 */
function matrix() {
	return ( typeof window !== 'undefined' && window.roosterLmsMatrix ) || null;
}

/**
 * Tells the access matrix grid of a saved rules request that its diff is stored (it keeps the page, clears the
 * save bar and shows a toast). The template ID comes from the R33 path.
 *
 * @param {string} path Request path ("access-templates/{id}/rules").
 */
function matrixSaved( path ) {
	const id = /^access-templates\/(\d+)\/rules$/.exec( String( path ) );
	const form = id
		? document.querySelector(
				`form.rooster-lms-org-matrix__grid[data-template="${ id[ 1 ] }"]`
		  )
		: null;
	if ( form && matrix() ) {
		matrix().saved( form );
	} else {
		reload();
	}
}

/**
 * Sends a request and handles the shared answers: errors (the server's translated message), an expired nonce,
 * a 409 confirmation (kept in the context until confirmYes / confirmNo) and a background run (polled until it
 * ends). Returns the answer's data when the change is done, else null.
 *
 * @param {Object} ctx     Block context.
 * @param {Object} request {method, path, body, after, reasons, errorKey}: after = 'reload' reloads when done;
 *                         'matrix' tells the access matrix grid its diff is saved; reasons (refusal reason =>
 *                         message) words an INVALID answer by its data.reason; errorKey names the context field that
 *                         shows the error (a form's own line; default 'error').
 * @yield {Promise} Requests.
 * @return {Object|null} Data.
 */
function* send( ctx, request ) {
	const errorKey = request.errorKey || 'error';
	ctx.busy = true;
	ctx.error = '';
	ctx[ errorKey ] = '';
	ctx.notice = '';
	ctx.confirm.open = false;
	let res;
	try {
		res = yield api( request.method, request.path, request.body );
	} catch ( e ) {
		ctx.busy = false;
		ctx[ errorKey ] = ctx.messages.error;
		return null;
	}
	const out = outcomeOf( res );
	if ( out.kind === 'confirm' ) {
		ctx.busy = false;
		ctx.pending = {
			method: request.method,
			path: request.path,
			body: request.body,
			after: request.after || '',
		};
		ctx.confirm.token = out.confirm;
		ctx.confirm.text = confirmText(
			ctx.messages.confirm,
			out,
			config().lang
		);
		ctx.confirm.open = true;
		return null;
	}
	if ( out.kind === 'expired' || out.kind === 'error' ) {
		ctx.busy = false;
		ctx[ errorKey ] =
			out.kind === 'expired'
				? ctx.messages.expired
				: reasonMessage( res, request.reasons ) ||
				  out.message ||
				  ctx.messages.error;
		return null;
	}
	if ( out.kind === 'queued' && out.runId > 0 ) {
		ctx.notice = ctx.messages.queued;
		const run = yield* poll( ctx, out.runId );
		if ( run.state !== 'done' ) {
			ctx.busy = false;
			ctx.notice = '';
			ctx[ errorKey ] = ctx.messages.failed;
			return null;
		}
		ctx.notice = ctx.messages.done;
	}
	ctx.busy = false;
	if ( request.after === 'reload' ) {
		ctx.notice = ctx.messages.saved;
		reload();
	} else if ( request.after === 'matrix' ) {
		matrixSaved( request.path );
	}
	return res.data || {};
}

/**
 * Polls a run (R41) every two seconds until it ends.
 *
 * @param {Object}        ctx        Block context.
 * @param {number}        runId      Run.
 * @param {Function|null} onProgress Called with the run's data while it runs.
 * @yield {Promise} Requests.
 * @return {{state: string, data: Object|null}} The end.
 */
function* poll( ctx, runId, onProgress = null ) {
	for ( let i = 0; i < 1800; i++ ) {
		yield sleep( 2000 );
		let res;
		try {
			res = yield api( 'GET', `runs/${ runId }` );
		} catch ( e ) {
			continue;
		}
		if ( ! res.ok ) {
			return { state: 'failed', data: res.data };
		}
		const state = runState( res.data && res.data.status );
		if ( state !== 'running' ) {
			return { state, data: res.data };
		}
		if ( onProgress ) {
			onProgress( res.data );
		}
	}
	return { state: 'failed', data: null };
}

/**
 * Draws an e-mail (the preview's full HTML document) in a shadow root of $host: its body's content and style, its
 * own <style> elements, without scripts, frames, forms or event handler attributes (the HTML comes from our own
 * renderer; this keeps the page safe whatever a footer holds). Links open in a new tab. No iframe: lazy-load plugins
 * and some browsers leave srcdoc frames empty.
 *
 * @param {HTMLElement} host Element that receives the shadow root.
 * @param {string}      html The e-mail.
 */
function renderMail( host, html ) {
	const doc = new window.DOMParser().parseFromString( html, 'text/html' );
	doc.querySelectorAll(
		'script, iframe, frame, object, embed, link, meta, base, form, noscript'
	).forEach( ( node ) => node.remove() );
	doc.querySelectorAll( '*' ).forEach( ( el ) => {
		Array.from( el.attributes ).forEach( ( attr ) => {
			const unsafeUrl =
				/^(href|src|srcset|action|formaction|xlink:href)$/i.test(
					attr.name
				) && /^\s*(javascript|vbscript|data:text)/i.test( attr.value );
			if ( /^on/i.test( attr.name ) || unsafeUrl ) {
				el.removeAttribute( attr.name );
			}
		} );
	} );
	doc.querySelectorAll( 'a[href]' ).forEach( ( a ) => {
		a.setAttribute( 'target', '_blank' );
		a.setAttribute( 'rel', 'noopener noreferrer' );
	} );
	const page = doc.createElement( 'div' );
	page.setAttribute( 'style', doc.body.getAttribute( 'style' ) || '' );
	page.setAttribute(
		'lang',
		doc.documentElement.getAttribute( 'lang' ) || ''
	);
	page.innerHTML = doc.body.innerHTML;
	const styles = Array.from( doc.querySelectorAll( 'style' ) )
		.map( ( s ) => s.outerHTML )
		.join( '' );
	const shadow = host.shadowRoot || host.attachShadow( { mode: 'open' } );
	shadow.innerHTML =
		'<style>:host{display:block}</style>' + styles + page.outerHTML;
}

/**
 * The block's root element (the one with data-wp-interactive).
 *
 * @return {HTMLElement|null} Root.
 */
function root() {
	const { ref } = getElement();
	return ref ? ref.closest( '[data-wp-interactive]' ) : null;
}

/**
 * The first element matching selector inside the element's interactive region or an enclosing one. A data table's
 * rows sit in their own region (UI\DataTable's live wrapper carries data-wp-interactive for the router), so a row's
 * button looks past that region for the block's dialogs (HC-1.1 integration: the members' Edit dialog).
 *
 * @param {string} selector CSS selector.
 * @return {HTMLElement|null} The element, or null.
 */
function inRegions( selector ) {
	const { ref } = getElement();
	for (
		let host = ref ? ref.closest( '[data-wp-interactive]' ) : null;
		host;
		host = host.parentElement
			? host.parentElement.closest( '[data-wp-interactive]' )
			: null
	) {
		const found = host.querySelector( selector );
		if ( found ) {
			return found;
		}
	}
	return null;
}

/**
 * The checked values of the checkboxes named $name inside $scope.
 *
 * @param {HTMLElement} scope Element.
 * @param {string}      name  Field name.
 * @return {Array<number>} IDs.
 */
function checkedIds( scope, name ) {
	return ids(
		Array.from(
			scope.querySelectorAll(
				`input[name="${ name }"]:checked, select[name="${ name }"] option:checked`
			)
		).map( ( input ) => input.value )
	);
}

/**
 * A field value of a form ('' when absent).
 *
 * @param {HTMLFormElement} form Form.
 * @param {string}          name Field.
 * @return {string} Value.
 */
function field( form, name ) {
	const element =
		form && form.elements ? form.elements.namedItem( name ) : null;
	return element && 'value' in element ? String( element.value ) : '';
}

/**
 * Whether a checkbox of a form is ticked.
 *
 * @param {HTMLFormElement} form Form.
 * @param {string}          name Field.
 * @return {boolean} Ticked.
 */
function ticked( form, name ) {
	const element =
		form && form.elements ? form.elements.namedItem( name ) : null;
	return Boolean( element && element.checked );
}

/**
 * The bulk selection of the enroller's form (job roles, locations, courses, categories).
 *
 * @param {HTMLFormElement} form Form.
 * @return {Object} Selection.
 */
function selection( form ) {
	const chosen = {
		job_role_ids: checkedIds( form, 'job_role_ids' ),
		location_ids: checkedIds( form, 'location_ids' ),
		course_ids: checkedIds( form, 'course_ids' ),
		category_ids: checkedIds( form, 'category_ids' ),
		subcategories: ticked( form, 'subcategories' ),
	};
	// A2-PLAN G-36: the learners ticked in the learner picker (R40 user_ids).
	const users = checkedIds( form, 'user_ids' );
	if ( users.length ) {
		chosen.user_ids = users;
	}
	return chosen;
}

/**
 * Moves the focus once the store's changes are on the page (FB6: never dropped to the page): a frame later, to the
 * element of scope that matches selector (scope itself without one); a text element takes tabindex="-1" first.
 *
 * @param {HTMLElement|null} scope    Element.
 * @param {string}           selector Selector ('' = scope).
 * @yield {Promise} The frame.
 */
function* focusSoon( scope, selector = '' ) {
	yield new Promise( ( resolve ) => window.requestAnimationFrame( resolve ) );
	const el = scope && selector ? scope.querySelector( selector ) : scope;
	if ( ! el || typeof el.focus !== 'function' ) {
		return;
	}
	if (
		! el.matches( 'a[href], button, input, select, textarea, [tabindex]' )
	) {
		el.setAttribute( 'tabindex', '-1' );
	}
	el.focus();
}

/**
 * The value of the checked radio of a group inside an element ('' when none).
 *
 * @param {HTMLElement} scope Element.
 * @param {string}      name  Group name.
 * @return {string} Value.
 */
function radio( scope, name ) {
	const input = scope
		? scope.querySelector( `input[name="${ name }"]:checked` )
		: null;
	return input ? String( input.value ) : '';
}

/**
 * Opens a modal dialog of the block by ID (native <dialog>; Escape closes it, the browser returns the focus).
 *
 * @param {string} id Element ID.
 * @return {HTMLDialogElement|null} Dialog.
 */
function openModal( id ) {
	const dialog = document.getElementById( id );
	if ( dialog && 'function' === typeof dialog.showModal && ! dialog.open ) {
		dialog.showModal();
	}
	return dialog;
}

/**
 * Closes a modal dialog by ID.
 *
 * @param {string} id Element ID.
 */
function closeModal( id ) {
	const dialog = document.getElementById( id );
	if ( dialog && dialog.open ) {
		dialog.close();
	}
}

/**
 * HC-1.1 a2: the labels of the scope's units that take members (options.locations: path labels), by ID.
 *
 * @param {Object} ctx Block context.
 * @return {Object<string, string>} Unit ID => label.
 */
function unitNames( ctx ) {
	const names = {};
	for ( const option of ( ctx.options && ctx.options.locations ) || [] ) {
		names[ option.id ] = String( option.name || '' );
	}
	return names;
}

/**
 * HC-1.1 a2: selects exactly $ids in a multiple select (the edit dialog's units) and redraws its combobox.
 *
 * @param {HTMLSelectElement|null} select Select.
 * @param {Array<number>}          held   Units.
 */
function selectUnits( select, held ) {
	if ( ! select || ! select.options ) {
		return;
	}
	for ( const option of Array.from( select.options ) ) {
		option.selected = held.includes( Number( option.value ) );
	}
	const combo = select.roosterLmsCombo;
	if ( combo && 'function' === typeof combo.refresh ) {
		combo.refresh();
	}
}

// ---- REGF (RF-7b, plan §3.9): the edit dialog's registration fields.

/**
 * The control values of the edit dialog's registration fields: x{id} => value.
 *
 * @param {HTMLFormElement|null} form The edit form.
 * @return {Object<string, string>} Values.
 */
function fieldControls( form ) {
	const out = {};
	for ( const el of form ? Array.from( form.elements || [] ) : [] ) {
		const id = Number( el.dataset && el.dataset.rlField );
		if ( id > 0 ) {
			out[ 'x' + id ] = String( el.value || '' );
		}
	}
	return out;
}

/**
 * Sets a registration field's control (a select's combobox follows).
 *
 * @param {HTMLFormElement} form  The edit form.
 * @param {Object}          def   Field row.
 * @param {string}          value Control value.
 */
function setFieldControl( form, def, value ) {
	const el = form.elements.namedItem( 'x' + Number( def.id ) );
	if ( ! el ) {
		return;
	}
	el.value = value;
	const combo = el.roosterLmsCombo;
	if ( combo && 'function' === typeof combo.refresh ) {
		combo.refresh();
	}
}

/**
 * Shows or hides a field's kept-aside value and its Restore button.
 *
 * @param {HTMLFormElement} form The edit form.
 * @param {Object}          def  Field row.
 * @param {string|null}     text The kept-aside value as it reads (null = none).
 */
function showParked( form, def, text ) {
	const box = form.querySelector(
		`[data-rl-parked="${ Number( def.id ) }"]`
	);
	if ( ! box ) {
		return;
	}
	box.hidden = null === text;
	const value = box.querySelector( '[data-rl-parked-value]' );
	if ( value ) {
		value.textContent = null === text ? '' : text;
	}
}

/**
 * Fills the edit dialog's registration fields from R8 GET fields=1 (RF-7a): the current values in their controls, a
 * value kept aside by a unique clash beside its Restore button. Remembers the values shown, so Save sends only what
 * changed; nothing is sent for the fields while they did not load.
 *
 * @param {Object}               ctx  Block context.
 * @param {HTMLFormElement|null} form The edit form.
 * @yield {Promise} The request.
 */
function* loadMemberFields( ctx, form ) {
	const defs = fieldsOf( ctx.options && ctx.options.fields );
	ctx.edit.fieldValues = {};
	ctx.edit.fieldsLoaded = false;
	if ( ! form || ! defs.length ) {
		return;
	}
	const userId = ctx.edit.userId;
	for ( const def of defs ) {
		setFieldControl( form, def, '' );
		showParked( form, def, null );
	}
	let res = null;
	try {
		res = yield api(
			'GET',
			`orgs/${ ctx.orgId }/members/${ userId }?fields=1`
		);
	} catch ( e ) {
		res = null;
	}
	if ( userId !== ctx.edit.userId ) {
		return;
	}
	if ( ! res || ! res.ok ) {
		ctx.error =
			( res && res.data && res.data.message ) || ctx.messages.error;
		return;
	}
	const { values, parked } = memberFields( res.data );
	const shown = {};
	for ( const def of defs ) {
		const key = 'x' + Number( def.id );
		const kept = Object.prototype.hasOwnProperty.call( parked, key );
		shown[ key ] = kept ? '' : controlValue( def, values[ key ] ?? '' );
		setFieldControl( form, def, shown[ key ] );
		showParked(
			form,
			def,
			kept ? shownValue( def, parked[ key ], ctx.labels ) : null
		);
	}
	ctx.edit.fieldValues = shown;
	ctx.edit.fieldsLoaded = true;
}

const { actions } = store( NAMESPACE, {
	actions: {
		/**
		 * Sends the pending request again with the confirmation token.
		 */
		*confirmYes() {
			const ctx = getContext();
			const pending = ctx.pending;
			if ( ! pending || ctx.busy ) {
				return;
			}
			ctx.pending = null;
			yield* send( ctx, {
				method: pending.method,
				path: pending.path,
				body: withConfirm( pending.body, ctx.confirm.token ),
				after: pending.after,
			} );
		},
		confirmNo() {
			const ctx = getContext();
			ctx.pending = null;
			ctx.confirm.open = false;
			ctx.confirm.token = '';
		},

		// Members (the edit form lives in a dialog since A2: A2-PLAN G-30, G-33).
		*editMember() {
			const ctx = getContext();
			const { ref } = getElement();
			const data = ref.dataset;
			const form = inRegions( '.rooster-lms-org-members__edit' );
			ctx.edit.userId = Number( data.user || 0 );
			ctx.edit.name = data.name || '';
			ctx.edit.roles = data.roles || '';
			ctx.edit.open = true;
			if ( form ) {
				const roles = String( data.roles || '' ).split( ',' );
				form.elements.namedItem( 'job_role_id' ).value =
					data.jobRole || '0';
				// The unit select (the scope's tree; none for an organisation without levels below it).
				const unit = form.elements.namedItem( 'location_id' );
				if ( unit ) {
					unit.value = data.location || '0';
				}
				form.elements.namedItem( 'status' ).value =
					data.status || 'active';
				form.elements.namedItem( 'active_until' ).value =
					data.activeUntil || '';
				for ( const role of [ 'instructor', 'manager' ] ) {
					const box = form.elements.namedItem( 'is_' + role );
					if ( box ) {
						box.checked = roles.includes( role );
					}
				}
				// HC-1.1 a2 (HC11-PLAN §3.6, DR-1): the member's units in the viewer's scope and the main unit.
				if ( ctx.options && ctx.options.multiUnit ) {
					const held = unitIdList( data.units );
					ctx.edit.before = held;
					ctx.edit.primary = Number( data.primary || 0 );
					ctx.edit.units = editUnits(
						held,
						ctx.edit.primary,
						unitNames( ctx )
					);
					ctx.edit.noneAllowed = noneAllowed(
						held,
						ctx.options.whole
					);
					selectUnits( form.elements.namedItem( 'unit_ids' ), held );
				}
			}
			const dialog = form ? form.closest( 'dialog' ) : null;
			if ( dialog && 'function' === typeof dialog.showModal ) {
				if ( ! dialog.open ) {
					dialog.showModal();
				}
				const focus = form.elements.namedItem(
					'status' === data.focus ? 'status' : 'job_role_id'
				);
				if ( focus ) {
					focus.focus();
				}
			} else if ( form ) {
				form.scrollIntoView( { block: 'nearest' } );
			}
			// REGF (RF-7b, §3.9): the asked fields of the organisation's own, read when the dialog opens (R8 GET
			// fields=1: one request, never on page load).
			yield* loadMemberFields( ctx, form );
		},
		cancelEdit() {
			getContext().edit.open = false;
			closeModal( 'rooster-lms-member-edit' );
		},
		saveMember: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const form = event.target;
			if ( ctx.busy || ! ctx.edit.userId ) {
				return;
			}
			const body = {
				job_role_id: Number( field( form, 'job_role_id' ) ),
				status: field( form, 'status' ),
				active_until: field( form, 'active_until' ),
			};
			// The unit only when the tree offers the member's one ('' = no option matched it, or no unit select):
			// an unknown value never clears the member's unit (HC-PLAN 6).
			const unit = field( form, 'location_id' );
			if ( '' !== unit ) {
				body.location_id = Number( unit );
			}
			// HC-1.1 a2: several units go through R129 (per unit for a unit manager, the full set otherwise), first.
			let placements = [];
			if ( ctx.options && ctx.options.multiUnit && ctx.edit.units ) {
				const chosen = Array.from( ctx.edit.units );
				if ( ! chosen.length && ! ctx.edit.noneAllowed ) {
					ctx.error = ctx.labels.pickUnit || ctx.messages.error;
					return;
				}
				const main = chosen.find( ( u ) => u.primary );
				placements = placementRequests(
					ctx.orgId,
					ctx.edit.userId,
					{ ids: ctx.edit.before, primary: ctx.edit.primary },
					{
						ids: chosen.map( ( u ) => u.id ),
						primary: main ? main.id : 0,
					},
					ctx.options.whole
				);
			}
			// Roles change only when a role box changed (managers never give the manager role, M1-D51).
			const before = String( ctx.edit.roles || '' )
				.split( ',' )
				.filter( Boolean );
			const after = before.filter(
				( role ) => role !== 'instructor' && role !== 'manager'
			);
			for ( const role of [ 'instructor', 'manager' ] ) {
				const box = form.elements.namedItem( 'is_' + role );
				if ( box ? box.checked : before.includes( role ) ) {
					after.push( role );
				}
			}
			if ( ! after.includes( 'learner' ) && ! after.length ) {
				after.push( 'learner' );
			}
			if (
				after.slice().sort().join( ',' ) !==
				before.slice().sort().join( ',' )
			) {
				body.roles = after;
			}
			// REGF (RF-7b): the fields whose control changed (null = emptied); required ones are not enforced here.
			const changed = fieldsPatch(
				ctx.options && ctx.options.fields,
				ctx.edit.fieldValues || {},
				fieldControls( form )
			);
			if ( changed && ctx.edit.fieldsLoaded ) {
				body.fields = changed;
			}
			closeModal( 'rooster-lms-member-edit' );
			for ( const request of placements ) {
				const done = yield* send( ctx, request );
				if ( ! done ) {
					return;
				}
			}
			yield* send( ctx, {
				method: 'PATCH',
				path: `orgs/${ ctx.orgId }/members/${ ctx.edit.userId }`,
				body,
				after: 'reload',
			} );
		} ),
		// REGF (RF-7b, §3.9; RF-D16): Restore a value kept aside by a unique clash (R8 PATCH restore: [field ID]).
		*restoreField() {
			const ctx = getContext();
			const { ref } = getElement();
			const id = Number( ref && ref.dataset.fieldId );
			if ( ctx.busy || ! ctx.edit.userId || ! ( id > 0 ) ) {
				return;
			}
			closeModal( 'rooster-lms-member-edit' );
			yield* send( ctx, {
				method: 'PATCH',
				path: `orgs/${ ctx.orgId }/members/${ ctx.edit.userId }`,
				body: { restore: [ id ] },
				after: 'reload',
			} );
		},
		// ---- HC-1.1 a2 (HC11-PLAN §3.6): the units of the edit dialog, Q3's dialog, the Structure settings panel.
		pickUnits( event ) {
			const ctx = getContext();
			const chosen = unitIdList(
				Array.from( event.target.selectedOptions || [], ( o ) =>
					Number( o.value )
				)
			);
			const main = ( ctx.edit.units || [] ).find( ( u ) => u.primary );
			ctx.edit.units = editUnits(
				chosen,
				main ? main.id : ctx.edit.primary,
				unitNames( ctx )
			);
		},
		pickPrimary( event ) {
			const ctx = getContext();
			ctx.edit.units = editUnits(
				( ctx.edit.units || [] ).map( ( u ) => u.id ),
				Number( event.target.value ),
				unitNames( ctx )
			);
		},
		openBranch() {
			const ctx = getContext();
			ctx.branch.result = '';
			ctx.branch.good = false;
			ctx.branch.state = null;
			openModal( 'rooster-lms-member-branch' );
		},
		closeBranch() {
			closeModal( 'rooster-lms-member-branch' );
		},
		addFromBranch: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const form = event.target;
			if ( ctx.busy || ! form.reportValidity() ) {
				return;
			}
			const body = branchBody(
				field( form, 'identifier' ),
				field( form, 'unit_id' )
			);
			if ( ! body ) {
				return;
			}
			ctx.busy = true;
			ctx.branch.result = '';
			ctx.branch.good = false;
			ctx.branch.state = null;
			let res = null;
			try {
				res = yield api(
					'POST',
					`orgs/${ ctx.orgId }/placements`,
					body
				);
			} catch ( e ) {
				res = null;
			}
			ctx.busy = false;
			// What happened (the vocabulary of states, rule 2): done, refused, or failed when no answer came.
			if ( ! res ) {
				ctx.branch.state = 'failed';
			} else {
				ctx.branch.state = res.ok ? 'done' : 'refused';
			}
			if ( res && res.ok ) {
				ctx.branch.good = true;
				ctx.branch.result = fill( ctx.labels.branchAdded, [
					unitNames( ctx )[ body.unit_id ] || '',
				] );
				yield sleep( 1500 );
				reload();
				return;
			}
			// R133 answers 404 alike for an unknown account, a non-member and a refused member (HC11S-1).
			ctx.branch.result =
				res && 404 === res.status
					? ctx.labels.branchNone
					: ( res && res.data && res.data.message ) ||
					  ctx.messages.error;
		} ),
		*saveSwitch( event ) {
			const ctx = getContext();
			const input = event.target;
			const panel = ctx.levels && ctx.levels.settings;
			const key = 'multi_unit' === input.name ? 'multiUnit' : 'multiOrg';
			const body = switchBody( input.name, input.checked );
			if ( ! panel || ! body || ctx.busy ) {
				if ( panel ) {
					input.checked = Boolean( panel[ key ] );
				}
				return;
			}
			ctx.busy = true;
			panel.error = '';
			panel.showExtras = false;
			let res = null;
			try {
				res = yield api( 'PUT', `orgs/${ ctx.orgId }/levels`, body );
			} catch ( e ) {
				res = null;
			}
			ctx.busy = false;
			if ( res && res.ok ) {
				// The server's state, and whether multi_org may be switched now (R122 multi_org_switch, FO-5).
				Object.assign( panel, switchState( res.data ) );
				ctx.notice = ctx.messages.saved;
				return;
			}
			input.checked = Boolean( panel[ key ] );
			const words = res
				? switchRefusal( res, panel.labels, config().lang )
				: { message: '', extras: false };
			panel.error = words.message || ctx.messages.error;
			panel.showExtras = words.extras;
		},
		// ---- end a2
		resetImport() {
			const ctx = getContext();
			ctx.import.rows = [];
			ctx.import.summary = '';
			ctx.import.hash = '';
			ctx.import.ready = false;
			ctx.import.manages = false;
			ctx.import.teaches = false;
			ctx.import.missing = '';
			ctx.import.confirm = false;
			ctx.import.mode = '';
		},
		previewImport: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const input = event.target.elements.namedItem( 'file' );
			if ( ! input || ! input.files || ! input.files.length ) {
				ctx.error = ctx.messages.noFile;
				return;
			}
			const body = new FormData();
			body.append( 'file', input.files[ 0 ] );
			body.append( 'mode', 'preview' );
			body.append(
				'on_existing',
				radio( event.target, 'rl_import_existing' ) || 'skip'
			);
			const data = yield* send( ctx, {
				method: 'POST',
				path: `orgs/${ ctx.orgId }/staff-imports`,
				body,
			} );
			if ( ! data ) {
				return;
			}
			const lang = config().lang;
			const lines = totalsLines(
				data.totals || {},
				ctx.labels.outcomes,
				ctx.labels.total,
				lang
			);
			const examples = Number(
				( data.totals || {} ).examples_skipped || 0
			);
			if ( examples > 0 ) {
				lines.push(
					fill( ctx.labels.examples, [
						formatNumber( examples, lang ),
					] )
				);
			}
			// HC-1 review H-B78 / H-B60: the columns of the file that were not read; Manages / Teaches shown only for a
			// file that has those columns.
			const columns = data.columns || {};
			const ignored = Array.isArray( columns.ignored )
				? columns.ignored.filter( Boolean )
				: [];
			if ( ignored.length && ctx.labels.ignored ) {
				lines.push(
					fill( ctx.labels.ignored, [ ignored.join( ', ' ) ] )
				);
			}
			ctx.import.manages = Boolean( columns.manages );
			ctx.import.teaches = Boolean( columns.teaches );
			// REGF (RF-5): the asked fields the file has no column for; Import then needs the confirmation box.
			ctx.import.missing = Array.isArray( data.missing_labels )
				? data.missing_labels.filter( Boolean ).join( ', ' )
				: '';
			ctx.import.confirm = Boolean( data.confirm_columns );
			ctx.import.mode = String( data.mode || '' );
			ctx.import.rows = previewRows(
				data.rows,
				ctx.labels.outcomes,
				ctx.labels.problems,
				ctx.labels.roles,
				// HC-1.1 a2: a row's other units after its unit ("+ Hotel Red").
				ctx.options && ctx.options.multiUnit
					? { names: unitNames( ctx ), template: ctx.labels.alsoAt }
					: null
			);
			ctx.import.summary = lines.join( ' · ' );
			ctx.import.hash = String( data.hash || '' );
			ctx.import.ready = ctx.import.rows.some(
				( row ) =>
					row.outcome === 'created' ||
					row.outcome === 'updated' ||
					row.outcome === 'moved' ||
					// HC-1.1 b1 (FO-9): an add of an account of another organisation.
					row.outcome === 'added'
			);
			// The sheet's values, for "Correct in the grid" (A2-PLAN G-22).
			ctx.import.raw = Array.isArray( data.rows ) ? data.rows : [];
			ctx.import.values = ctx.import.raw.some( ( row ) => row.values );
		} ),
		*applyImport() {
			const ctx = getContext();
			const form = root().querySelector(
				'.rooster-lms-org-members__import'
			);
			const input = form ? form.elements.namedItem( 'file' ) : null;
			if (
				ctx.busy ||
				! ctx.import.hash ||
				! input ||
				! input.files.length
			) {
				return;
			}
			const body = new FormData();
			body.append( 'file', input.files[ 0 ] );
			body.append( 'mode', 'apply' );
			body.append( 'preview_hash', ctx.import.hash );
			// REGF (RF-5): the manager's confirmation of the missing columns (the server refuses without it).
			const confirm = form.elements.namedItem( 'confirm_columns' );
			if ( ctx.import.confirm && confirm && confirm.checked ) {
				body.append( 'confirm_columns', 'true' );
			}
			body.append(
				'on_existing',
				radio( form, 'rl_import_existing' ) || 'skip'
			);
			const data = yield* send( ctx, {
				method: 'POST',
				path: `orgs/${ ctx.orgId }/staff-imports`,
				body,
			} );
			if ( ! data ) {
				return;
			}
			const lines = totalsLines(
				data.outcomes || {},
				ctx.labels.outcomes,
				ctx.labels.total,
				config().lang
			);
			ctx.import.ready = false;
			ctx.notice = fill( ctx.labels.imported, [ lines.join( ' · ' ) ] );
			yield sleep( 1500 );
			reload();
		},

		// Programme (access matrix).
		saveMatrix: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const form = event.target;
			if ( ctx.busy ) {
				return;
			}
			// The grid keeps the diff of every page (unsaved ticks survive paging); without it, the boxes shown.
			const diff =
				( matrix() && matrix().diffOf( form ) ) ||
				ruleDiff(
					Array.from(
						form.querySelectorAll( 'input[data-rule]' )
					).map( ( input ) => ( {
						key: input.dataset.rule,
						initial: input.dataset.initial === '1',
						checked: input.checked,
					} ) )
				);
			if ( isEmptyDiff( diff ) ) {
				ctx.notice = ctx.messages.noChange;
				return;
			}
			yield* send( ctx, {
				method: 'PATCH',
				path: `access-templates/${ Number(
					form.dataset.template || ctx.templateId
				) }/rules`,
				body: diff,
				after: 'matrix',
			} );
		} ),
		activateTemplate: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const id = Number( field( event.target, 'template_id' ) );
			yield* send( ctx, {
				method: 'PUT',
				path: `orgs/${ ctx.orgId }/access-template`,
				body: { template_id: id > 0 ? id : null },
				after: 'reload',
			} );
		} ),
		*resyncTemplate() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			yield* send( ctx, {
				method: 'POST',
				path: `orgs/${ ctx.orgId }/access-template/resync`,
				body: {},
				after: 'reload',
			} );
		},
		createTemplate: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const form = event.target;
			if ( ctx.busy || ! form.reportValidity() ) {
				return;
			}
			const master = Number( field( form, 'master_id' ) );
			// The page's language: created in another language than the default, the name stays its text there.
			const body = {
				org: ctx.orgId,
				name: field( form, 'name' ).trim(),
				text_lang: config().lang || '',
			};
			if ( master > 0 ) {
				body.master_id = master;
			}
			const data = yield* send( ctx, {
				method: 'POST',
				path: 'access-templates',
				body,
			} );
			if ( ! data ) {
				return;
			}
			const url = new URL( window.location.href );
			if ( Number( data.id || 0 ) > 0 ) {
				url.searchParams.set( 'rl_tpl', String( data.id ) );
			}
			url.searchParams.delete( 'rl_after' );
			window.location.assign( url.toString() );
		} ),

		// Job roles.
		saveJobRoles: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const chosen = checkedIds( event.target, 'job_role_ids' );
			yield* send( ctx, {
				method: 'PUT',
				path: `orgs/${ ctx.orgId }/job-roles`,
				body: { ids: chosen, job_role_ids: chosen },
				after: 'reload',
			} );
		} ),

		// Structure: the org-structure block is read-only on the portal since SB (STRUCTURE-BUILDER-PLAN SB-D13); its
		// editing moved to the structure builder (src/admin/org-builder, R134-R136).

		// Branding.
		uploadLogo: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const input = event.target.elements.namedItem( 'file' );
			if ( ! input || ! input.files || ! input.files.length ) {
				ctx.error = ctx.messages.noFile;
				return;
			}
			const body = new FormData();
			body.append( 'file', input.files[ 0 ] );
			// The logo's language travels on its own form (the per-language logo cards); else the context's.
			const brandLang =
				field( event.target, 'brand_lang' ) || ctx.brandLang;
			if ( brandLang ) {
				body.append( 'brand_lang', brandLang );
			}
			yield* send( ctx, {
				method: 'POST',
				path: `orgs/${ ctx.orgId }/logo`,
				body,
				after: 'reload',
			} );
		} ),
		// C3b (the certificate designer): a certificate signature's image, uploaded as the logo is. The slot is on its
		// form; the image is one for every language, so no language travels.
		uploadSignature: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const form = event.target;
			const input = form.elements.namedItem( 'file' );
			if ( ! input || ! input.files || ! input.files.length ) {
				ctx.error = ctx.messages.noFile;
				return;
			}
			const body = new FormData();
			body.append( 'file', input.files[ 0 ] );
			yield* send( ctx, {
				method: 'POST',
				path: `orgs/${ ctx.orgId }/signatures/${
					Number( form.dataset.slot ) || 1
				}/image`,
				body,
				after: 'reload',
			} );
		} ),
		// C3b: Remove image on a signature (its name and role stay; the file stays in the media library).
		*removeSignatureImage() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const { ref } = getElement();
			const slot = String( Number( ref && ref.dataset.slot ) || 1 );
			yield* send( ctx, {
				method: 'PATCH',
				path: `orgs/${ ctx.orgId }/signatures`,
				body: { signatures: { [ slot ]: { image: 0 } } },
				after: 'reload',
			} );
		},
		// C3b: the signatures' names and roles (their inputs belong to this form by their form attribute), in the
		// form's language; the page stays and says so.
		saveSignatures: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const form = event.target;
			const signatures = {};
			for ( const slot of [ '1', '2' ] ) {
				signatures[ slot ] = {
					name: field( form, `signature_${ slot }_name` ).trim(),
					role: field( form, `signature_${ slot }_role` ).trim(),
				};
			}
			const body = { signatures };
			const lang = field( form, 'brand_lang' );
			if ( lang ) {
				body.brand_lang = lang;
			}
			yield* send( ctx, {
				method: 'PATCH',
				path: `orgs/${ ctx.orgId }/signatures`,
				body,
			} );
			if ( ! ctx.error && ! ctx.confirm.open ) {
				ctx.notice = ctx.messages.saved;
			}
			// FB6: the busy state disabled the button that had the focus; it gets it back (a confirmation takes it).
			if ( ! ctx.confirm.open ) {
				yield* focusSoon( form, 'button[type="submit"]' );
			}
		} ),
		saveBranding: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const form = event.target;
			if ( ctx.busy ) {
				return;
			}
			const colorInput = form.elements.namedItem( 'color' );
			const unchanged =
				colorInput &&
				colorInput.dataset.empty === '1' &&
				colorInput.value === colorInput.defaultValue;
			const footer = field( form, 'footer' );
			const sender = field( form, 'sender_name' ).trim();
			const lang = field( form, 'brand_lang' );
			const body = {
				display_name: field( form, 'display_name' ).trim(),
				email_footer: footer,
				sender_name: sender,
				branding: {
					logo_id: Number( field( form, 'logo_id' ) ) || null,
					color: unchanged ? '' : field( form, 'color' ),
					footer,
					sender_name: sender,
				},
			};
			if ( lang ) {
				// The texts and logo of this language (the colour is one for all).
				body.brand_lang = lang;
			}
			// The organisation's name in this language; read-only when the viewer may not rename it.
			const orgName = form.elements.namedItem( 'org_name' );
			if ( lang && orgName && ! orgName.readOnly ) {
				const name = orgName.value.trim();
				if ( name || orgName.defaultValue ) {
					body.names = { [ lang ]: name };
				}
			}
			yield* send( ctx, {
				method: 'PATCH',
				path: `orgs/${ ctx.orgId }/settings`,
				body,
			} );
			if ( ! ctx.error && ! ctx.confirm.open ) {
				ctx.notice = ctx.messages.saved;
			}
			// FB6: the busy state disabled the button that had the focus; it gets it back (a confirmation takes it).
			if ( ! ctx.confirm.open ) {
				yield* focusSoon( form, 'button[type="submit"]' );
			}
		} ),
		*previewBranding() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const data = yield* send( ctx, {
				method: 'POST',
				path: 'notifications/preview',
				body: {
					key: 'welcome',
					recipient_id: ctx.userId,
					org_id: ctx.orgId,
					// The language chosen in the tab, so the preview carries its branding.
					lang: ctx.brandLang || ctx.lang,
				},
			} );
			if ( ! data ) {
				return;
			}
			const html = String( data.html || '' );
			const block = root();
			const dialog = block
				? block.querySelector( '[data-rl-mail-dialog]' )
				: null;
			const host = dialog
				? dialog.querySelector( '[data-rl-mail]' )
				: null;
			if ( ! html || ! host ) {
				// An answer without the e-mail (an unreadable body, e.g. text another plugin printed before the
				// JSON): say so instead of opening an empty preview.
				ctx.error = ctx.labels.previewEmpty || ctx.messages.error;
				return;
			}
			ctx.preview.subject = String( data.subject || '' );
			renderMail( host, html );
			if ( typeof dialog.showModal === 'function' ) {
				if ( ! dialog.open ) {
					dialog.showModal();
				}
			} else {
				dialog.setAttribute( 'open', '' );
			}
		},

		// Registration fields (REGF §3.8, RF-4): R35 PATCH `registration` built from the tab's rows (the visible list in
		// order; an apparent root's hidden levels are never rendered, so never sent), with the rev the tab read. A
		// refusal names its reasons (and fields); a 409 says the list changed elsewhere. The answer updates the rows.
		saveRegistration: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			// The tab's own module (org-registration-fields/editor.js) mounts the editor and lends its two calls.
			const editor = event.target.closest( '[data-rl-regf]' );
			const regf = editor && editor.rlRegfApi;
			if ( ctx.busy || ! regf ) {
				return;
			}
			const data = yield* send( ctx, {
				method: 'PATCH',
				path: `orgs/${ ctx.orgId }/settings`,
				body: { registration: regf.collect() },
				reasons: ctx.regfReasons || {},
			} );
			if ( data && data.registration ) {
				regf.applySaved( data.registration );
				ctx.notice = ctx.messages.saved;
			}
		} ),

		// Bulk enrolment. A change of the selection clears the preview (FB11); the e-mail choice is not part of it.
		resetBulk: withSyncEvent( ( event ) => {
			if ( event && event.target && event.target.name === 'notify' ) {
				return;
			}
			const ctx = getContext();
			ctx.bulk.ready = false;
			ctx.bulk.token = '';
			ctx.bulk.lines = [];
		} ),
		*previewBulk() {
			const ctx = getContext();
			const { ref } = getElement();
			const form = ref.closest( 'form' );
			const mode = ref.dataset.mode === 'unenrol' ? 'unenrol' : 'enrol';
			if ( ctx.busy || ! form ) {
				return;
			}
			const chosen = selection( form );
			if ( ! chosen.course_ids.length && ! chosen.category_ids.length ) {
				ctx.error = ctx.labels.nothing;
				return;
			}
			const data = yield* send( ctx, {
				method: 'POST',
				path: `orgs/${ ctx.orgId }/bulk-${
					mode === 'enrol' ? 'enrolments' : 'unenrolments'
				}`,
				body: { mode: 'preview', ...chosen },
			} );
			if ( ! data ) {
				yield* focusSoon( ref ); // Disabled while it waited: the focus back on it (FB6).
				return;
			}
			const lang = config().lang;
			const keys = [
				'learners',
				'courses',
				'changes',
				'unchanged',
				'excluded_catalogue',
				'excluded_protected',
			];
			if ( mode === 'unenrol' ) {
				keys.push( 'programme_sourced' );
			}
			ctx.bulk.lines = keys
				.filter(
					( key ) =>
						key === 'learners' ||
						key === 'changes' ||
						Number( data[ key ] || 0 ) > 0
				)
				.map( ( key ) => ( {
					key,
					text: fill(
						ctx.labels[
							key === 'changes' && mode === 'unenrol'
								? 'removals'
								: key
						],
						[ formatNumber( data[ key ], lang ) ]
					),
				} ) );
			const changes = Number( data.changes || 0 );
			ctx.bulk.mode = mode;
			ctx.bulk.token = String( data.token || '' );
			// FB11: the button names what it does, with the preview's count.
			ctx.bulk.applyLabel = fill(
				ctx.labels[ mode + ( changes === 1 ? 'One' : 'Many' ) ],
				[ formatNumber( changes, lang ) ]
			);
			ctx.bulk.run = '';
			ctx.bulk.ready = changes > 0;
			// FB6: the focus to the result, the button that acts on the preview (or the preview, with nothing to do).
			yield* focusSoon(
				ref.closest( '[data-wp-interactive]' ),
				changes > 0
					? '.rooster-lms-org-enroller__apply'
					: '.rooster-lms-org-enroller__preview'
			);
		},
		*applyBulk() {
			const ctx = getContext();
			const host = root();
			const form = host.querySelector(
				'.rooster-lms-org-enroller__form'
			);
			if ( ctx.busy || ! ctx.bulk.ready || ! form ) {
				return;
			}
			const { ref } = getElement();
			const mode = ctx.bulk.mode;
			ctx.busy = true;
			ctx.error = '';
			ctx.notice = '';
			let res;
			try {
				res = yield api(
					'POST',
					`orgs/${ ctx.orgId }/bulk-${
						mode === 'enrol' ? 'enrolments' : 'unenrolments'
					}`,
					{
						mode: 'apply',
						token: ctx.bulk.token,
						notify: ticked( form, 'notify' ),
						...selection( form ),
					}
				);
			} catch ( e ) {
				res = { ok: false, status: 0, data: null };
			}
			const out = outcomeOf( res );
			if ( out.kind !== 'ok' && out.kind !== 'queued' ) {
				ctx.busy = false;
				ctx.error =
					out.kind === 'expired'
						? ctx.messages.expired
						: out.message || ctx.messages.error;
				yield* focusSoon( ref ); // Disabled while it waited (FB6).
				return;
			}
			ctx.bulk.ready = false;
			const lang = config().lang;
			let changed = -1;
			if ( out.runId > 0 ) {
				const run = yield* poll( ctx, out.runId, ( data ) => {
					const totals = ( data && data.totals ) || {};
					changed = Number( totals.changed || 0 );
					ctx.bulk.run = fill( ctx.labels.progress, [
						formatNumber( totals.learners || 0, lang ),
						formatNumber( totals.changed || 0, lang ),
					] );
				} );
				ctx.bulk.run = '';
				if ( run.state !== 'done' ) {
					ctx.busy = false;
					ctx.error = ctx.messages.failed;
					yield* focusSoon( host, '.rooster-lms-org__error' );
					return;
				}
			}
			ctx.busy = false;
			// FB1: the word says what was done, with its count; the button is gone, so the focus goes to it (FB6).
			ctx.notice =
				changed < 0
					? ctx.messages.done
					: fill( ctx.labels[ mode + 'Done' ], [
							formatNumber( changed, lang ),
					  ] );
			yield* focusSoon( host, '.rooster-lms-org__notice' );
		},

		// Progress report export.
		*exportReport() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const ref = getElement().ref;
			const format = ref.dataset.format === 'csv' ? 'csv' : 'xlsx';
			// The filters as last applied in place (table.js swaps the report's head part with its query).
			let query = ctx.query;
			const live = ref.closest( '[data-rl-live-host]' );
			const part = live && live.querySelector( '[data-rl-report-query]' );
			if ( part ) {
				try {
					query = JSON.parse(
						part.getAttribute( 'data-rl-report-query' )
					);
				} catch ( e ) {
					query = ctx.query;
				}
			}
			ctx.busy = true;
			ctx.error = '';
			let res;
			try {
				res = yield api( 'POST', `orgs/${ ctx.orgId }/exports`, {
					...query,
					format,
				} );
			} catch ( e ) {
				res = { ok: false, status: 0, data: null };
			}
			ctx.busy = false;
			const out = outcomeOf( res );
			if ( out.kind === 'ok' && res.data && res.data.url ) {
				window.location.assign( res.data.url );
				return;
			}
			ctx.error =
				out.kind === 'expired'
					? ctx.messages.expired
					: out.message || ctx.messages.error;
		},

		// ---- HC-1.1 e (HC11-PLAN §6.4; HC11-D29): the portal's archive / restore / delete (units, offerings; the
		// cohorts' through assessments-store). The button carries data-kind, data-op, data-id and, for a destructive
		// step, data-confirm (DEL's sentence); an in-use refusal adds context.lifecycle.keepArchived.
		*lifecycle() {
			const ctx = getContext();
			const { ref } = getElement();
			yield* lifecycleRun( ctx, ref, {
				api,
				reload,
				// FB10: the site's dialog before an archive or a delete.
				confirm: ( question ) =>
					askAbout( question, ref, ctx.messages.cancel ),
			} );
		},
		// ---- end e
	},
} );

export {
	actions,
	api,
	send,
	poll,
	config,
	root,
	field,
	sleep,
	reload,
	radio,
	openModal,
	closeModal,
	withSyncEvent,
	NAMESPACE,
};
