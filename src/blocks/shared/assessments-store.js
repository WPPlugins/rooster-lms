/**
 * The Assessments tab's actions (M4C-PLAN 10), merged into the portal store rooster-lms/org: the override dialog of a
 * scope (the organisation's quizzes, one quiz, a cohort) read from R73/R75 and saved through R74/R75 with the change's
 * warnings; cohorts (R77, R78) and their members (R79) found through the members route; extra time (R82). Every
 * change goes through REST with the shared send() of org-store; the server renders the new state after a reload.
 * AQ T6r (T6's request 5): the dialog's extra policy fields (printed by the server for the organisation's levels) are
 * shown for the scope's level, filled, locked like free's and saved with them (R74/R75 keep what is not sent); a save
 * is always a PUT (the server deletes a row once nothing is left in it), "Inherit everything" sends every shown field
 * as null; a select set by script redraws its combobox's text. A quiz's answers (2 Nov 2026): their export.
 */
import * as interactivity from '@wordpress/interactivity';
import {
	api,
	closeModal,
	NAMESPACE,
	openModal,
	reload,
	send,
	withSyncEvent,
} from './org-store';
import {
	changeNotes,
	formFromPolicy,
	levelOf,
	ORG_FIELDS,
	policyFromForm,
	policyRoute,
} from './assessments-helpers';
import {
	appliesTo,
	inheritAll,
	inputsOf,
	scopeLevel,
	valueOf,
} from './assessments-extras'; // AQ T6r.
import { outcomeOf } from './org-helpers';
import { askAbout } from './ask'; // FB10: the site's dialog.
import { lifecycleRun } from './lifecycle-helpers'; // HC-1.1 e.

const { store, getContext, getElement } = interactivity;

const POLICY = 'rooster-lms-policy-edit';
const COHORT = 'rooster-lms-cohort-edit';
const MEMBERS = 'rooster-lms-cohort-members';

/**
 * The override dialog's form.
 *
 * @return {HTMLFormElement|null} Form.
 */
function policyForm() {
	const dialog = document.getElementById( POLICY );
	return dialog ? dialog.querySelector( 'form' ) : null;
}

/**
 * The named values of a form.
 *
 * @param {HTMLFormElement|null} form Form.
 * @return {Object<string, string>} Name => value.
 */
function valuesOf( form ) {
	const out = {};
	if ( ! form || ! form.elements ) {
		return out;
	}
	for ( const el of Array.from( form.elements ) ) {
		if ( el.name && ! el.disabled ) {
			out[ el.name ] = String( el.value );
		}
	}
	return out;
}

/**
 * Fills the override form and disables the fields the site locked (they keep "Inherit").
 *
 * @param {HTMLFormElement} form   Form.
 * @param {Object}          values formFromPolicy().
 * @param {string[]}        locks  Locked fields.
 */
function fillPolicy( form, values, locks ) {
	for ( const el of Array.from( form.elements ) ) {
		if ( ! el.name || ! ( el.name in values ) ) {
			continue;
		}
		setValue( el, values[ el.name ] );
	}
	for ( const field of ORG_FIELDS ) {
		const locked = locks.includes( field );
		const row = form.querySelector( `[data-field="${ field }"]` );
		if ( ! row ) {
			continue;
		}
		row.querySelectorAll( 'select, input' ).forEach( ( el ) => {
			el.disabled = locked;
		} );
		const note = row.querySelector( '.rooster-lms-org-assessments__lock' );
		if ( note ) {
			note.hidden = ! locked;
		}
	}
}

/**
 * AQ T6r: a control's value set by script, and a select's combobox text with it (FB2: one value on the page):
 * select.js's own once it upgraded the select, else the input of the combobox the server drew (UI\ComboShell), which
 * select.js adopts on its first intent.
 *
 * @param {HTMLInputElement|HTMLSelectElement} el    Control.
 * @param {string}                             value Value.
 */
function setValue( el, value ) {
	el.value = value;
	if ( el.tagName !== 'SELECT' ) {
		return;
	}
	const combo = el.roosterLmsCombo;
	if ( combo && 'function' === typeof combo.refresh ) {
		combo.refresh();
		return;
	}
	const shell = el.nextElementSibling;
	const input =
		shell && shell.matches && shell.matches( '[data-rl-shell]' )
			? shell.querySelector( '.rooster-lms-combo__input' )
			: null;
	const option = el.options[ el.selectedIndex ];
	if ( input && option ) {
		input.value = option.textContent;
	}
}

/**
 * AQ T6r (T6's request 5): the extra fields' rows of the override form (printed by the server, data-extra).
 *
 * @param {HTMLFormElement} form Form.
 * @return {HTMLElement[]} Rows.
 */
function extraRows( form ) {
	return Array.from( form.querySelectorAll( '[data-extra]' ) );
}

/**
 * The select or number of an extra field's row (a set's select).
 *
 * @param {HTMLElement} row Row.
 * @return {HTMLInputElement|HTMLSelectElement|null} Control.
 */
function extraControl( row ) {
	return row.querySelector( 'select, input:not([type="checkbox"])' );
}

/**
 * AQ T6r: shows the extra fields the scope's level may set (hidden and disabled otherwise, so nothing of them is
 * sent), fills them from the level's values, and disables those the site locked with their note. Runs before the
 * dialog opens.
 *
 * @param {HTMLFormElement} form   Form.
 * @param {string}          level  The level edited (scopeLevel()).
 * @param {Object}          values The level's values.
 * @param {string[]}        locks  Locked fields.
 */
function fillExtras( form, level, values, locks ) {
	for ( const group of form.querySelectorAll( '[data-extra-group]' ) ) {
		group.hidden = ! appliesTo( group.dataset.levels, level );
	}
	for ( const row of extraRows( form ) ) {
		const shown = appliesTo( row.dataset.levels, level );
		const locked = locks.includes( row.dataset.field );
		const state = inputsOf( row.dataset.type, values[ row.dataset.field ] );
		row.hidden = ! shown;
		const control = extraControl( row );
		if ( control ) {
			setValue( control, state.value );
		}
		row.querySelectorAll( 'select, input' ).forEach( ( el ) => {
			if ( el.type === 'checkbox' ) {
				el.checked = state.ticked.includes( el.value );
			}
			el.disabled = ! shown || locked;
		} );
		const note = row.querySelector( '.rooster-lms-org-assessments__lock' );
		if ( note ) {
			note.hidden = ! locked;
		}
	}
}

/**
 * AQ T6r: the extra fields' values of the form (the rows shown and not locked), by key; null = inherit.
 *
 * @param {HTMLFormElement} form Form.
 * @return {Object} Values.
 */
function extrasOf( form ) {
	const out = {};
	for ( const row of extraRows( form ) ) {
		const control = extraControl( row );
		if ( row.hidden || ! control || control.disabled ) {
			continue;
		}
		const ticked = Array.from(
			row.querySelectorAll( 'input[type="checkbox"]:checked' )
		).map( ( el ) => el.value );
		out[ row.dataset.field ] = valueOf(
			row.dataset.type,
			control.value,
			ticked
		);
	}
	return out;
}

store( NAMESPACE, {
	actions: {
		// The override dialog of a scope: data-item (0 = every quiz), data-cohort, data-title on the button.
		*openPolicy() {
			const ctx = getContext();
			const { ref } = getElement();
			if ( ! ref || ctx.busy ) {
				return;
			}
			const item = parseInt( ref.dataset.item, 10 ) || 0;
			const cohort = parseInt( ref.dataset.cohort, 10 ) || 0;
			ctx.policy.item = item;
			ctx.policy.cohort = cohort;
			ctx.policy.title = ref.dataset.title || '';
			ctx.error = '';
			ctx.busy = true;
			let res;
			try {
				res = yield api(
					'GET',
					policyRoute( ctx.orgId, item, cohort ).read
				);
			} catch ( e ) {
				res = null;
			}
			ctx.busy = false;
			if ( ! res || ! res.ok ) {
				ctx.error =
					( res && res.data && res.data.message ) ||
					ctx.messages.error;
				return;
			}
			const level = levelOf( res.data, item, cohort );
			ctx.policy.locks = level.locks;
			const form = policyForm();
			if ( form ) {
				fillPolicy(
					form,
					formFromPolicy( level.values, ctx.timezone ),
					level.locks
				);
				// AQ T6r: the extra fields of the scope's level, and why going back stays off (R73's adaptive).
				fillExtras(
					form,
					scopeLevel( item, cohort ),
					level.values,
					level.locks
				);
				const note = form.querySelector( '[data-note="adaptive"]' );
				if ( note ) {
					note.hidden = ! ( res.data && res.data.adaptive );
				}
			}
			openModal( POLICY );
		},
		closePolicy() {
			closeModal( POLICY );
		},
		savePolicy: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const route = policyRoute(
				ctx.orgId,
				ctx.policy.item,
				ctx.policy.cohort
			);
			// AQ T6r: free's fields and the extra fields shown (R74/R75 keep what is not sent: hidden fields, other
			// add-ons' values); always a PUT, which deletes the row once nothing is left in it.
			const policy = {
				...policyFromForm( valuesOf( event.target ), ctx.timezone ),
				...extrasOf( event.target ),
			};
			for ( const field of ctx.policy.locks || [] ) {
				delete policy[ field ];
			}
			const data = yield* send( ctx, {
				method: route.method,
				path: route.write,
				body: { ...route.body, policy },
			} );
			if ( data === null ) {
				return;
			}
			closeModal( POLICY );
			const notes = changeNotes( data, ctx.messages );
			if ( notes.length === 0 ) {
				reload();
				return;
			}
			// The change's warnings stay on screen; the table shows the new values after a reload.
			ctx.notice = [
				ctx.messages.saved,
				...notes,
				ctx.messages.reloadHint,
			].join( ' ' );
		} ),
		*resetPolicy() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const route = policyRoute(
				ctx.orgId,
				ctx.policy.item,
				ctx.policy.cohort
			);
			// AQ T6r: every field shown inherits, free's and the extra ones (a PUT keeps hidden fields and other
			// add-ons' values; the row goes once nothing is left).
			const form = policyForm();
			const shown = form
				? extraRows( form )
						.filter( ( row ) => ! row.hidden )
						.map( ( row ) => row.dataset.field )
				: [];
			const data = yield* send( ctx, {
				method: route.method,
				path: route.write,
				body: {
					...route.body,
					policy: inheritAll( [ ...ORG_FIELDS, ...shown ] ),
				},
				after: 'reload',
			} );
			if ( data !== null ) {
				closeModal( POLICY );
			}
		},

		// Cohorts.
		newCohort() {
			const ctx = getContext();
			ctx.cohort.id = 0;
			ctx.cohort.name = '';
			openCohort( ctx, false );
		},
		editCohort() {
			const { ref } = getElement();
			if ( ! ref ) {
				return;
			}
			const ctx = getContext();
			ctx.cohort.id = parseInt( ref.dataset.cohort, 10 ) || 0;
			ctx.cohort.name = ref.dataset.name || '';
			ctx.cohort.course = parseInt( ref.dataset.course, 10 ) || 0;
			ctx.cohort.starts = ref.dataset.starts || '';
			ctx.cohort.ends = ref.dataset.ends || '';
			openCohort( ctx, true );
		},
		closeCohort() {
			closeModal( COHORT );
		},
		saveCohort: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const v = valuesOf( event.target );
			const body = {
				name: v.name || '',
				starts_at: String( v.starts_at || '' ).replace( 'T', ' ' ),
				ends_at: String( v.ends_at || '' ).replace( 'T', ' ' ),
			};
			const editing = ctx.cohort.id > 0;
			if ( ! editing ) {
				body.course_id = parseInt( v.course_id, 10 ) || 0;
			}
			const data = yield* send( ctx, {
				method: editing ? 'PATCH' : 'POST',
				path: editing
					? `orgs/${ ctx.orgId }/cohorts/${ ctx.cohort.id }`
					: `orgs/${ ctx.orgId }/cohorts`,
				body,
				after: 'reload',
			} );
			if ( data !== null ) {
				closeModal( COHORT );
			}
		} ),
		*archiveCohort() {
			const ctx = getContext();
			const { ref } = getElement();
			const id = ref ? parseInt( ref.dataset.cohort, 10 ) || 0 : 0;
			if ( ! id || ctx.busy ) {
				return;
			}
			// FB10: the site's dialog.
			if (
				! ( yield askAbout(
					ctx.messages.archiveCohort,
					ref,
					ctx.messages.cancel
				) )
			) {
				return;
			}
			yield* send( ctx, {
				method: 'DELETE',
				path: `orgs/${ ctx.orgId }/cohorts/${ id }`,
				body: {},
				after: 'reload',
			} );
		},
		// ---- HC-1.1 e (HC11-PLAN §6.4; HC11-D29): an archived cohort's Restore and Delete (R78 PATCH state 'active',
		// DELETE permanent; CohortService decides; an in-use refusal names the uses and says to keep it archived).
		*restoreCohort() {
			const ctx = getContext();
			const { ref } = getElement();
			yield* lifecycleRun(
				ctx,
				ref,
				{
					api,
					reload,
					confirm: ( q ) => askAbout( q, ref, ctx.messages.cancel ),
				},
				{ kind: 'cohort', op: 'restore' }
			);
		},
		*deleteCohort() {
			const ctx = getContext();
			const { ref } = getElement();
			yield* lifecycleRun(
				ctx,
				ref,
				{
					api,
					reload,
					confirm: ( q ) => askAbout( q, ref, ctx.messages.cancel ),
				},
				{ kind: 'cohort', op: 'delete' }
			);
		},
		// ---- end e
		cohortMembers() {
			const { ref } = getElement();
			if ( ! ref ) {
				return;
			}
			const ctx = getContext();
			ctx.cohort.id = parseInt( ref.dataset.cohort, 10 ) || 0;
			ctx.cohort.name = ref.dataset.name || '';
			ctx.found = [];
			openModal( MEMBERS );
		},
		closeMembers() {
			closeModal( MEMBERS );
		},
		*assignCohort() {
			const ctx = getContext();
			const { ref } = getElement();
			const dialog = document.getElementById( MEMBERS );
			if ( ! ref || ! dialog || ctx.busy ) {
				return;
			}
			const ids = Array.from(
				dialog.querySelectorAll(
					'input[name="cohort_user_ids"]:checked'
				)
			)
				.map( ( el ) => parseInt( el.value, 10 ) || 0 )
				.filter( ( id ) => id > 0 );
			if ( ids.length === 0 ) {
				ctx.error = ctx.messages.pickSome;
				return;
			}
			const data = yield* send( ctx, {
				method: 'PUT',
				path: `orgs/${ ctx.orgId }/cohorts/${ ctx.cohort.id }/members`,
				body: {
					user_ids: ids,
					cohort: ref.dataset.assign === 'out' ? 0 : ctx.cohort.id,
				},
				after: 'reload',
			} );
			if ( data !== null ) {
				closeModal( MEMBERS );
			}
		},

		// Finding members (cohorts and extra time): the members route's search, learners only.
		findMembers: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const search = String(
				valuesOf( event.target ).search || ''
			).trim();
			if ( ctx.busy || search === '' ) {
				return;
			}
			ctx.busy = true;
			ctx.error = '';
			let res;
			try {
				res = yield api(
					'GET',
					`orgs/${
						ctx.orgId
					}/members?per_page=20&role=learner&search=${ encodeURIComponent(
						search
					) }`
				);
			} catch ( e ) {
				res = null;
			}
			ctx.busy = false;
			const items =
				res && res.ok && res.data && Array.isArray( res.data.items )
					? res.data.items
					: null;
			if ( items === null ) {
				ctx.error = ctx.messages.error;
				return;
			}
			ctx.found = items.map( ( m ) => ( {
				user_id: m.user_id,
				display_name: m.display_name,
				field: `rooster-lms-factor-new-${ m.user_id }`,
			} ) );
			if ( items.length === 0 ) {
				ctx.notice = ctx.messages.noneFound;
			}
		} ),

		// A quiz's answers (OrgAnswers, 2 Nov 2026): R87 signs the view's query (context.answers), then the browser
		// downloads the file (Excel: both views as sheets; CSV: the view on screen).
		*exportAnswers() {
			const ctx = getContext();
			const { ref } = getElement();
			if ( ! ref || ctx.busy || ! ctx.answers ) {
				return;
			}
			ctx.busy = true;
			ctx.error = '';
			let res;
			try {
				res = yield api( 'POST', 'reports/answers/exports', {
					...ctx.answers,
					format: ref.dataset.format === 'csv' ? 'csv' : 'xlsx',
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

		// Extra time (R82): the select named by data-field, for data-user.
		*saveFactor() {
			const ctx = getContext();
			const { ref } = getElement();
			if ( ! ref || ctx.busy ) {
				return;
			}
			const user = parseInt( ref.dataset.user, 10 ) || 0;
			const select = document.getElementById( ref.dataset.field || '' );
			if ( ! user || ! select ) {
				return;
			}
			yield* send( ctx, {
				method: 'PUT',
				path: `orgs/${ ctx.orgId }/members/${ user }/accommodation`,
				body: { time_factor: parseInt( select.value, 10 ) || 0 },
				after: 'reload',
			} );
		},
	},
} );

/**
 * Fills and opens the cohort dialog (the course choice from the page's template; fixed once created).
 *
 * @param {Object}  ctx     Block context.
 * @param {boolean} editing Whether an existing cohort is edited.
 */
function openCohort( ctx, editing ) {
	const dialog = document.getElementById( COHORT );
	if ( ! dialog ) {
		return;
	}
	const form = dialog.querySelector( 'form' );
	const course = form.elements.namedItem( 'course_id' );
	const template = document.getElementById( 'rooster-lms-cohort-courses' );
	if ( course && template && course.options.length === 0 ) {
		course.appendChild( template.content.cloneNode( true ) );
	}
	form.elements.namedItem( 'name' ).value = editing ? ctx.cohort.name : '';
	form.elements.namedItem( 'starts_at' ).value = editing
		? ctx.cohort.starts
		: '';
	form.elements.namedItem( 'ends_at' ).value = editing ? ctx.cohort.ends : '';
	if ( course ) {
		if ( editing ) {
			course.value = String( ctx.cohort.course );
		}
		course.disabled = editing;
	}
	openModal( COHORT );
}
