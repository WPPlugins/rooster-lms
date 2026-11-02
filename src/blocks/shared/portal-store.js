/**
 * The portal store's A2 actions (A2-PLAN 2: G-10, G-12, G-16, G-22–G-24, G-31, G-34, G-36, G-39, G-04, G-17),
 * merged into rooster-lms/org: the organisation picker and its memory, creating an organisation (with its structure
 * template since HC), the danger zone, the member dialogs, the registration grid (one column per level of units since
 * HC), the catalogue tree, the learner picker, the programme's bulk bar and removing the logo. Every change goes
 * through REST (rooster-lms/v1) with the shared send() of org-store.
 */
import * as interactivity from '@wordpress/interactivity';
import {
	api,
	closeModal,
	config,
	field,
	NAMESPACE,
	openModal,
	radio,
	reload,
	root,
	send,
	sleep,
	withSyncEvent,
} from './org-store';
import { fill, formatNumber, previewRows } from './org-helpers';
import {
	badOf,
	catalogueDiff,
	chooseUnit,
	dissolveLines,
	gridFromPreview,
	gridRow,
	isBlankRow,
	leftOut,
	memoryStep,
	rowCodes,
	rowPayload,
	triState,
	unitIdList,
} from './portal-helpers';
import { keepCombo } from './combo-keeper';

const { store, getContext, getElement, useLayoutEffect } = interactivity;

const MEMORY_ORG = 'rooster-lms-portal-org';
const MEMORY_TAB = 'rooster-lms-portal-tab';

/**
 * The portal memory (A2-PLAN G-10): per browser tab (sessionStorage), the organisation and tab a site-wide manager
 * last opened; forwarded to when the portal opens without an organisation, forgotten when it no longer opens.
 */
function portalMemory() {
	const host = document.querySelector( '[data-rl-memory]' );
	if ( ! host ) {
		return;
	}
	let memory = null;
	try {
		const org = window.sessionStorage.getItem( MEMORY_ORG );
		memory = org
			? { org, tab: window.sessionStorage.getItem( MEMORY_TAB ) || '' }
			: null;
	} catch ( e ) {
		return;
	}
	const step = memoryStep(
		host.getAttribute( 'data-rl-memory' ),
		window.location.href,
		memory,
		{
			org: host.getAttribute( 'data-rl-memory-org' ),
			tab: host.getAttribute( 'data-rl-memory-tab' ),
		}
	);
	try {
		if ( step.store ) {
			window.sessionStorage.setItem(
				MEMORY_ORG,
				String( step.store.org )
			);
			window.sessionStorage.setItem( MEMORY_TAB, step.store.tab );
		}
		if ( step.clear ) {
			window.sessionStorage.removeItem( MEMORY_ORG );
			window.sessionStorage.removeItem( MEMORY_TAB );
		}
	} catch ( e ) {
		// Storage refused: the portal works without the memory.
	}
	if ( step.go ) {
		window.location.replace( step.go );
	}
}

if ( 'undefined' !== typeof document ) {
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', portalMemory );
	} else {
		portalMemory();
	}
}

/**
 * Recomputes the tri-state category boxes of the catalogue tree from their courses (checked / indeterminate) and
 * keeps the boxes of a course filed in several categories in step.
 *
 * @param {HTMLElement} tree   The tree's list.
 * @param {number}      course A course whose boxes follow the changed one (0 = none).
 * @param {boolean}     on     Its new state.
 */
function syncTree( tree, course, on ) {
	if ( ! tree ) {
		return;
	}
	if ( course > 0 ) {
		tree.querySelectorAll( `input[data-course="${ course }"]` ).forEach(
			( box ) => {
				box.checked = on;
			}
		);
	}
	const nodes = Array.from(
		tree.querySelectorAll( '.rooster-lms-org-catalogue__node' )
	).reverse();
	for ( const node of nodes ) {
		const box = node.querySelector( ':scope > input[data-node]' );
		const states = Array.from(
			node.querySelectorAll( 'input[data-course]' )
		).map( ( input ) => input.checked );
		const state = triState( states );
		if ( box ) {
			box.checked = 'all' === state;
			box.indeterminate = 'some' === state;
		}
	}
}

/**
 * The tree list of the current block.
 *
 * @return {HTMLElement|null} Tree.
 */
function treeOf() {
	const host = root();
	return host
		? host.querySelector( '.rooster-lms-org-catalogue__tree' )
		: null;
}

store( NAMESPACE, {
	state: {
		/**
		 * Whether the typed name equals the name to type (type-to-confirm dialogs).
		 *
		 * @return {boolean} Matches.
		 */
		get typedMatches() {
			const ctx = getContext();
			return (
				String( ctx.typed || '' )
					.trim()
					.toLowerCase() ===
					String( ctx.typeName || '' )
						.trim()
						.toLowerCase() &&
				'' !== String( ctx.typeName || '' ).trim()
			);
		},
	},
	actions: {
		// Dialogs.
		openDialog() {
			const { ref } = getElement();
			if ( ref && ref.dataset.dialog ) {
				openModal( ref.dataset.dialog );
			}
		},
		typeConfirm( event ) {
			getContext().typed = String( event.target.value || '' );
		},

		// Organisation picker (G-08, G-12).
		pickOrg( event ) {
			const form = event.target.form;
			if ( form && Number( event.target.value ) > 0 ) {
				form.submit();
			}
		},
		createOrg: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const form = event.target;
			const name = field( form, 'name' ).trim();
			if ( ctx.busy || ! name ) {
				return;
			}
			// The structure template (HC-PLAN 6): one other than the default levels is applied after the creation.
			const select = form.elements.namedItem( 'template' );
			const option =
				select && select.selectedIndex >= 0
					? select.options[ select.selectedIndex ]
					: null;
			const template =
				option && '1' !== option.dataset.defaults
					? String( option.value || '' )
					: '';
			const data = yield* send( ctx, {
				method: 'POST',
				path: 'orgs',
				// The page's language: created in another language than the default, the name stays its text there.
				body: { name, text_lang: config().lang || '' },
			} );
			if ( data && Number( data.id ) > 0 ) {
				if ( template ) {
					// R122; a refusal stays on the page (send() shows the error) instead of opening the organisation.
					const applied = yield* send( ctx, {
						method: 'PUT',
						path: `orgs/${ Number( data.id ) }/levels`,
						body: { template },
					} );
					if ( ! applied ) {
						return;
					}
				}
				const url = new URL( window.location.href );
				url.searchParams.set( 'rl_org', String( data.id ) );
				url.searchParams.set( 'rl_tab', 'dashboard' );
				window.location.assign( url.toString() );
			}
		} ),

		// Danger zone and settings (G-16, G-04).
		*setOrgStatus() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const { ref } = getElement();
			yield* send( ctx, {
				method: 'PATCH',
				path: `orgs/${ ctx.orgId }`,
				body: {
					status:
						'active' === ref.dataset.status ? 'active' : 'archived',
				},
				after: 'reload',
			} );
		},
		*askDissolve() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			ctx.busy = true;
			ctx.error = '';
			let res;
			try {
				res = yield api( 'GET', `orgs/${ ctx.orgId }/dissolution` );
			} catch ( e ) {
				res = { ok: false, data: null };
			}
			ctx.busy = false;
			if ( ! res.ok || ! res.data ) {
				ctx.error =
					( res.data && res.data.message ) || ctx.messages.error;
				return;
			}
			const lang = config().lang;
			ctx.dissolve.lines = dissolveLines( res.data, ctx.labels, ( n ) =>
				formatNumber( n, lang )
			);
			ctx.typeName = String( res.data.name || ctx.typeName || '' );
			ctx.typed = '';
			openModal( 'rooster-lms-org-dissolve' );
		},
		toggleDeleteAccounts( event ) {
			getContext().dissolve.deleteAccounts = Boolean(
				event.target.checked
			);
		},
		*dissolveOrg() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			const data = yield* send( ctx, {
				method: 'POST',
				path: `orgs/${ ctx.orgId }/dissolution`,
				body: {
					confirm_name: ctx.typed,
					delete_accounts: Boolean( ctx.dissolve.deleteAccounts ),
				},
			} );
			// send() followed the run (R41) until it ended.
			if ( ! data ) {
				return;
			}
			ctx.notice = ctx.labels.dissolved;
			const url = new URL( window.location.href );
			url.searchParams.delete( 'rl_org' );
			url.searchParams.delete( 'rl_tab' );
			try {
				window.sessionStorage.removeItem( MEMORY_ORG );
				window.sessionStorage.removeItem( MEMORY_TAB );
			} catch ( e ) {
				// No memory to clear.
			}
			yield sleep( 800 );
			window.location.assign( url.toString() );
		},
		*saveInstructorReports( event ) {
			const ctx = getContext();
			const on = Boolean( event.target.checked );
			yield* send( ctx, {
				method: 'PATCH',
				path: `orgs/${ ctx.orgId }/settings`,
				body: { details: { instructor_reports: on } },
			} );
			if ( ! ctx.error ) {
				ctx.notice = ctx.messages.saved;
			}
		},

		// Members: remove and delete (G-31).
		askRemove() {
			const ctx = getContext();
			const { ref } = getElement();
			ctx.remove.userId = Number( ref.dataset.user || 0 );
			ctx.remove.name = ref.dataset.name || '';
			ctx.remove.mode =
				'delete' === ref.dataset.dialog ? 'delete' : 'remove';
			openModal(
				'delete' === ctx.remove.mode
					? 'rooster-lms-member-delete'
					: 'rooster-lms-member-remove'
			);
		},
		*removeMember() {
			const ctx = getContext();
			if ( ctx.busy || ! ctx.remove.userId ) {
				return;
			}
			const path =
				`orgs/${ ctx.orgId }/members/${ ctx.remove.userId }` +
				( 'delete' === ctx.remove.mode ? '?delete_account=1' : '' );
			yield* send( ctx, {
				method: 'DELETE',
				path,
				body: {},
				after: 'reload',
			} );
		},

		// Registration grid (G-22, G-24, G-25); one column per level of units since HC (HC-PLAN 6).
		addGridRow() {
			const ctx = getContext();
			if ( ctx.grid.rows.length >= ctx.options.max ) {
				ctx.error = ctx.labels.gridFull;
				return;
			}
			ctx.grid.rows.push(
				gridRow(
					ctx.grid.next,
					ctx.options.depths,
					ctx.options.multiUnit,
					ctx.options.fields
				)
			);
			ctx.grid.next += 1;
		},
		removeGridRow() {
			const ctx = getContext();
			const key = ctx.row.key;
			ctx.grid.rows = ctx.grid.rows.filter( ( row ) => row.key !== key );
			if ( ! ctx.grid.rows.length ) {
				ctx.grid.rows.push(
					gridRow(
						ctx.grid.next,
						ctx.options.depths,
						ctx.options.multiUnit,
						ctx.options.fields
					)
				);
				ctx.grid.next += 1;
			}
		},
		gridInput( event ) {
			const ctx = getContext();
			const name = event.target.dataset.field;
			if ( ! name || ! ctx.row ) {
				return;
			}
			const level = /^unit_(\d+)$/.exec( name );
			if ( level ) {
				// A level's unit: its ancestors fill the columns above, the columns below keep its descendants only,
				// location_id is the deepest unit chosen.
				Object.assign(
					ctx.row,
					chooseUnit(
						ctx.row,
						Number( level[ 1 ] ),
						event.target.value,
						ctx.options.units
					)
				);
			} else if ( event.target.multiple ) {
				// HC-1.1 a2: the "Also at" cell (several units: extra_ids).
				ctx.row[ name ] = unitIdList(
					Array.from( event.target.selectedOptions || [], ( o ) =>
						Number( o.value )
					)
				).map( String );
			} else {
				ctx.row[ name ] =
					'checkbox' === event.target.type
						? event.target.checked
						: event.target.value;
			}
			const key = level
				? 'location'
				: {
						job_role_id: 'job_role',
						location_id: 'location',
						extra_ids: 'location',
				  }[ name ] || name;
			if ( ctx.row.bad && ctx.row.bad[ key ] ) {
				ctx.row.bad = { ...ctx.row.bad, [ key ]: false };
			}
		},
		registerBatch: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const form = event.target;
			if ( ctx.busy ) {
				return;
			}
			const rows = ctx.grid.rows.filter( ( row ) => ! isBlankRow( row ) );
			if ( ! rows.length ) {
				ctx.error = ctx.labels.gridEmpty;
				return;
			}
			// REGF (RF-7b): the organisation's list (options.fields): kinds, modes and the branch rule of required
			// levels; each row says what is missing (the problem labels), the server decides.
			const spec = ctx.options.fields || ctx.options.required || [];
			let invalid = false;
			for ( const row of rows ) {
				const codes = rowCodes( row, spec, ctx.options.units );
				row.bad = badOf( codes );
				row.message = codes
					.map( ( code ) => ctx.labels.problems[ code ] || code )
					.join( ', ' );
				if ( codes.length ) {
					invalid = true;
				}
			}
			if ( invalid ) {
				ctx.error = ctx.labels.fixFields;
				return;
			}
			ctx.grid.report.lines = [];
			ctx.grid.report.rows = [];
			const data = yield* send( ctx, {
				method: 'POST',
				path: `orgs/${ ctx.orgId }/registrations/batch`,
				body: {
					rows: rows.map( ( row ) =>
						rowPayload( row, ctx.options.fields )
					),
					on_existing: radio( form, 'rl_grid_existing' ) || 'skip',
				},
			} );
			if ( ! data ) {
				return;
			}
			if ( Number( data.run_id ) > 0 ) {
				ctx.notice = ctx.messages.done;
				yield sleep( 1500 );
				reload();
				return;
			}
			const lang = config().lang;
			const totals = data.totals || {};
			ctx.grid.report.lines = Object.keys( totals )
				.filter( ( key ) => Number( totals[ key ] ) > 0 )
				.map( ( key ) => ( {
					key,
					// HC-1.1 b1 (FO-9): an account of another organisation added here is a good outcome too.
					good: [ 'created', 'updated', 'moved', 'added' ].includes(
						key
					),
					text: fill( ctx.labels.total, [
						ctx.labels.outcomes[ key ] || key,
						formatNumber( totals[ key ], lang ),
					] ),
				} ) );
			const failed = ( data.rows || [] ).filter(
				( row ) =>
					! [ 'created', 'updated', 'moved', 'added' ].includes(
						row.outcome
					)
			);
			ctx.grid.report.rows = previewRows(
				failed.map( ( row ) => ( {
					...row,
					sheet_row: Number( row.index ) + 1,
				} ) ),
				ctx.labels.outcomes,
				ctx.labels.problems,
				null,
				alsoOf( ctx )
			).map( ( row ) => ( {
				...row,
				number: fill( ctx.labels.rowNumber, [
					String( row.sheet_row ),
				] ),
			} ) );
			if ( ! failed.length ) {
				ctx.notice = ctx.messages.saved;
				yield sleep( 1200 );
				reload();
				return;
			}
			// Keep the rows that were not registered, with their problems marked.
			const keep = new Set(
				failed.map( ( row ) => Number( row.index ) )
			);
			ctx.grid.rows = rows
				.filter( ( row, index ) => keep.has( index ) )
				.map( ( row, index ) => {
					const problem = failed[ index ] || {};
					// The unit's codes (level_{d}, unit, scope) mark the row's unit columns.
					const bad = { ...badOf( problem.problems ) };
					for ( const code of problem.problems || [] ) {
						bad[ code ] = true;
					}
					return { ...row, bad };
				} );
		} ),
		importToGrid() {
			const ctx = getContext();
			const rows = gridFromPreview(
				ctx.import.raw || [],
				ctx.options,
				ctx.options.max,
				ctx.labels.problems
			);
			if ( ! rows.length ) {
				return;
			}
			ctx.grid.rows = rows;
			ctx.grid.next = rows.length + 1;
			// HC-1 review H-B80: say which Manages / Teaches entries naming no unit stay behind.
			const lost = leftOut(
				( ctx.import.raw || [] ).slice( 0, ctx.options.max ),
				ctx.labels.problems,
				ctx.labels.rowNumber
			);
			ctx.error =
				lost.length && ctx.labels.leftOut
					? fill( ctx.labels.leftOut, [ lost.join( ' · ' ) ] )
					: '';
			const grid = root().querySelector(
				'.rooster-lms-org-members__register'
			);
			if ( grid ) {
				grid.scrollIntoView( { block: 'start' } );
			}
		},

		// Catalogue tree (G-34).
		treeToggle( event ) {
			const input = event.target;
			const tree = treeOf();
			if ( 'category' === input.dataset.node ) {
				const node = input.closest(
					'.rooster-lms-org-catalogue__node'
				);
				if ( node ) {
					node.querySelectorAll( 'input[data-course]' ).forEach(
						( box ) => {
							syncTree(
								tree,
								Number( box.dataset.course ),
								input.checked
							);
						}
					);
				}
			}
			syncTree(
				tree,
				Number( input.dataset.course || 0 ),
				input.checked
			);
		},
		treeAll() {
			const tree = treeOf();
			if ( ! tree ) {
				return;
			}
			const { ref } = getElement();
			const on = '1' === ref.dataset.value;
			tree.querySelectorAll( 'input[data-course]' ).forEach( ( box ) => {
				box.checked = on;
			} );
			syncTree( tree, 0, on );
		},
		treeOpen() {
			const { ref } = getElement();
			const tree = treeOf();
			if ( tree ) {
				tree.querySelectorAll( 'details' ).forEach( ( d ) => {
					d.open = '1' === ref.dataset.value;
				} );
			}
		},
		*saveCatalogue() {
			const ctx = getContext();
			const tree = treeOf();
			if ( ctx.busy || ! tree ) {
				return;
			}
			const diff = catalogueDiff(
				Array.from( tree.querySelectorAll( 'input[data-course]' ) ).map(
					( box ) => ( {
						course: box.dataset.course,
						initial: '1' === box.dataset.initial,
						checked: box.checked,
					} )
				)
			);
			if ( ! diff.add.length && ! diff.remove.length ) {
				ctx.notice = ctx.messages.noChange;
				return;
			}
			ctx.catalogue.add = diff.add;
			ctx.catalogue.remove = diff.remove;
			if ( diff.remove.length ) {
				const data = yield* send( ctx, {
					method: 'PUT',
					path: `orgs/${ ctx.orgId }/catalogue`,
					body: { ...diff, dry_run: true },
				} );
				if ( ! data ) {
					return;
				}
				const lang = config().lang;
				ctx.catalogue.confirmText = fill( ctx.labels.confirm, [
					formatNumber( data.remove || 0, lang ),
					formatNumber( data.learners || 0, lang ),
				] );
				openModal( 'rooster-lms-catalogue-remove' );
				return;
			}
			yield* applyCatalogue( ctx );
		},
		*applyCatalogue() {
			yield* applyCatalogue( getContext() );
		},

		// Learner picker of the enroller (G-36).
		*findLearners( event ) {
			const ctx = getContext();
			const input = event.target;
			ctx.learners.seq += 1;
			const seq = ctx.learners.seq;
			yield sleep( 350 );
			if ( seq !== ctx.learners.seq ) {
				return;
			}
			const term = String( input.value || '' ).trim();
			const chosen = ctx.learners.list.filter( ( l ) => l.on );
			if ( term.length < 2 ) {
				ctx.learners.list = chosen;
				return;
			}
			let res;
			try {
				res = yield api(
					'GET',
					`orgs/${
						ctx.orgId
					}/members?per_page=20&role=learner&search=${ encodeURIComponent(
						term
					) }`
				);
			} catch ( e ) {
				return;
			}
			if ( seq !== ctx.learners.seq || ! res.ok ) {
				return;
			}
			const seen = new Set( chosen.map( ( l ) => l.id ) );
			const found = ( ( res.data && res.data.items ) || [] )
				.map( ( m ) => ( {
					id: Number( m.user_id || 0 ),
					label: [
						m.name || m.display_name || '',
						m.email ? `<${ m.email }>` : '',
					]
						.join( ' ' )
						.trim(),
					on: false,
				} ) )
				.filter( ( l ) => l.id > 0 && ! seen.has( l.id ) );
			ctx.learners.list = [ ...chosen, ...found ];
		},
		pickLearner( event ) {
			const ctx = getContext();
			ctx.learner.on = Boolean( event.target.checked );
			ctx.bulk.ready = false;
		},

		// Programme bulk bar (G-39).
		bulkCategory( event ) {
			const bar = event.target.closest( '.rooster-lms-org-matrix__bulk' );
			const sub = bar
				? bar.querySelector( 'select[name="bulk_sub"]' )
				: null;
			if ( ! sub ) {
				return;
			}
			const parent = String( event.target.value );
			Array.from( sub.options ).forEach( ( option ) => {
				option.hidden =
					'0' !== option.value &&
					'0' !== parent &&
					option.dataset.parent !== parent;
			} );
			sub.value = '0';
		},
		*bulkRules() {
			const ctx = getContext();
			const { ref } = getElement();
			const bar = ref.closest( '.rooster-lms-org-matrix__bulk' );
			if ( ctx.busy || ! bar ) {
				return;
			}
			const pick = ( name ) => {
				const select = bar.querySelector( `select[name="${ name }"]` );
				return select ? Number( select.value ) : 0;
			};
			const sub = pick( 'bulk_sub' );
			yield* send( ctx, {
				method: 'PATCH',
				path: `access-templates/${ Number(
					bar.dataset.template || ctx.templateId
				) }/rules`,
				body: {
					bulk: {
						job_role_id: pick( 'bulk_job_role' ),
						category_id: sub > 0 ? sub : pick( 'bulk_category' ),
						subtree: true,
						grant: '1' === ref.dataset.grant,
					},
				},
				after: 'reload',
			} );
		},

		// Branding (G-17).
		*removeLogo() {
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			// The button says its logo's language (data-lang; '' = the organisation's logo).
			const { ref } = getElement();
			const brandLang = ( ref && ref.dataset.lang ) || ctx.brandLang;
			yield* send( ctx, {
				method: 'PATCH',
				path: `orgs/${ ctx.orgId }/settings`,
				// In another language than the default this removes that language's own logo only.
				body: brandLang
					? { branding: { logo_id: null }, brand_lang: brandLang }
					: { branding: { logo_id: null } },
				after: 'reload',
			} );
		},
	},
	callbacks: {
		/**
		 * HC-1.1 a2: data-wp-watch on the grid's "Also at" select (a multiple select: no value binding): its options
		 * follow the row's extra_ids, and the combobox shows them.
		 */
		syncExtras() {
			const ctx = getContext();
			const { ref } = getElement();
			if ( ! ref || ! ctx.row ) {
				return;
			}
			const want = ( ctx.row.extra_ids || [] ).map( String );
			let changed = false;
			for ( const option of Array.from( ref.options || [] ) ) {
				const on = want.includes( option.value );
				if ( option.selected !== on ) {
					option.selected = on;
					changed = true;
				}
			}
			const combo = ref.roosterLmsCombo;
			if ( changed && combo && 'function' === typeof combo.refresh ) {
				combo.refresh();
			}
		},
		/**
		 * data-wp-run on a select inside a data-wp-each template (the registration grid): after every render, before
		 * paint, the select keeps its searchable combobox (hydration drops it; see combo-keeper.js). A kept combobox
		 * shows the select's value again: the store sets it without a change event when a choice in another level's
		 * column fills or clears this one (HC-PLAN 6).
		 */
		keepCombo() {
			// data-wp-run renders its callback as a hook (Interactivity API).
			// eslint-disable-next-line react-hooks/rules-of-hooks
			useLayoutEffect( () => {
				const { ref } = getElement();
				const kept = keepCombo( ref, window.roosterLmsSelect );
				const combo = ref ? ref.roosterLmsCombo : null;
				if (
					'kept' === kept &&
					combo &&
					'function' === typeof combo.refresh
				) {
					combo.refresh();
				}
			} );
		},
	},
} );

/**
 * HC-1.1 a2: the other units of a result row (previewRows()' $also) while the organisation places members at several
 * units: the scope's unit labels and "+ %s"; null otherwise.
 *
 * @param {Object} ctx Block context.
 * @return {Object|null} {names, template}.
 */
function alsoOf( ctx ) {
	if ( ! ctx.options || ! ctx.options.multiUnit ) {
		return null;
	}
	const names = {};
	for ( const option of ctx.options.locations || [] ) {
		names[ option.id ] = option.name;
	}
	return { names, template: ctx.labels.alsoAt };
}

/**
 * Sends the catalogue change (R70) and reloads.
 *
 * @param {Object} ctx Block context.
 * @yield {Promise} Requests.
 */
function* applyCatalogue( ctx ) {
	closeModal( 'rooster-lms-catalogue-remove' );
	const data = yield* send( ctx, {
		method: 'PUT',
		path: `orgs/${ ctx.orgId }/catalogue`,
		body: { add: ctx.catalogue.add, remove: ctx.catalogue.remove },
	} );
	if ( ! data ) {
		return;
	}
	const lang = config().lang;
	ctx.notice = fill( ctx.labels.saved, [
		formatNumber( data.added || 0, lang ),
		formatNumber( data.removed || 0, lang ),
	] );
	yield sleep( 1200 );
	reload();
}
