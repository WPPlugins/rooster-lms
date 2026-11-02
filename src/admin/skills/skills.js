/**
 * AQ T3 (Adaptive Quiz plan §4.9): the Skills page's behaviour (Admin\Skills\SkillsPage prints the markup; this script
 * only attaches behaviour, so the first paint is the final one).
 *
 * - The tree (UI\TreeTable, assets/ui/tree-table.js): every step it saves is answered here (`rl-tree:save`): a move →
 *   POST /skills/{id}/move {parent_id, position}; an edit in place → PATCH /skills/{id} {field}; the tree shows the
 *   step at once, offers Undo, and puts the row back with the server's message when a step is refused (a cycle).
 * - The row menu (`rl-tree:action`): Edit and Prerequisites open their dialogs (filled from the row's data-x-*
 *   attributes); Delete asks, then follows the row's admin-post link (DEL: refused while in use, the notice says why).
 * - "Add skill" opens the skill dialog empty (with the parent picker); its Save POSTs /skills, the edit PATCHes, then
 *   the page reloads; a refusal stays in the dialog, on its error line.
 * - Question categories: a category's default skill saves on change (PUT /skills/categories/{id}), with Undo; "Create
 *   skills from my question categories" POSTs /skills/from-categories and offers Undo (POST …/undo with the pairs made).
 * - Import: the CSV upload (POST /skills/import, multipart) and its report.
 */
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';

/** The routes' root. */
export const ROOT = '/rooster-lms/v1/skills';

/** The tree's editable columns → the REST fields. */
export const FIELDS = {
	name: 'name',
	code: 'code',
	framework: 'framework',
	level: 'level_label',
};

/**
 * A skill's ID from a tree row ID ("s12" → 12).
 *
 * @param {string|number} rowId Row ID.
 * @return {number} Skill ID (0 = none: the top level).
 */
export function idOf( rowId ) {
	return Number( String( rowId || '' ).replace( /^s/, '' ) ) || 0;
}

/**
 * The REST request of a tree step, or null for a step this page does not save.
 *
 * @param {Object} op The step ({op: move|edit, id, parent, position, field, value}).
 * @return {Object|null} {path, method, data}.
 */
export function stepRequest( op ) {
	const id = idOf( op && op.id );
	if ( ! id ) {
		return null;
	}
	if ( 'move' === op.op ) {
		return {
			path: ROOT + '/' + id + '/move',
			method: 'POST',
			data: {
				parent_id: idOf( op.parent ),
				position: ( Number( op.position ) || 0 ) + 1,
			},
		};
	}
	if ( 'edit' === op.op && FIELDS[ op.field ] ) {
		return {
			path: ROOT + '/' + id,
			method: 'PATCH',
			data: { [ FIELDS[ op.field ] ]: String( op.value ?? '' ) },
		};
	}
	return null;
}

/**
 * The tree's answer of a saved edit: the server's normalised value.
 *
 * @param {Object} op    The step.
 * @param {Object} skill The skill the server answered.
 * @return {Object} {value} for an edit, the skill otherwise.
 */
export function answerOf( op, skill ) {
	if ( 'edit' === op.op && skill && FIELDS[ op.field ] ) {
		return { value: String( skill[ FIELDS[ op.field ] ] ?? '' ) };
	}
	return skill || {};
}

/**
 * A refusal as an Error the tree shows ("Not saved: …").
 *
 * @param {*} error apiFetch's rejection.
 * @return {Error} Error.
 */
function failure( error ) {
	return new Error(
		( error && error.message ) ||
			__(
				'The change was refused or the connection failed.',
				'rooster-lms'
			)
	);
}

/**
 * The skill dialog's body as the REST takes it: every field (empty numbers are null); the parent only for a new skill.
 *
 * @param {HTMLFormElement} form  The dialog's form.
 * @param {boolean}         isNew A new skill.
 * @return {Object} Body.
 */
export function skillBody( form, isNew ) {
	const value = ( name ) => {
		const field = form.elements.namedItem( name );
		return field ? String( field.value || '' ).trim() : '';
	};
	const body = {
		name: value( 'name' ),
		slug: value( 'slug' ),
		code: value( 'code' ),
		framework: value( 'framework' ),
		level_label: value( 'level_label' ),
		default_time_sec:
			'' === value( 'default_time_sec' )
				? null
				: Number( value( 'default_time_sec' ) ),
		mastery_theta:
			'' === value( 'mastery_theta' )
				? null
				: Number( value( 'mastery_theta' ) ),
	};
	if ( isNew ) {
		body.parent_id = Number( value( 'parent_id' ) ) || 0;
	}
	return body;
}

/**
 * The page's behaviour.
 *
 * @param {Document} doc   Document.
 * @param {Function} fetch ( request ) → Promise (apiFetch).
 * @return {Object|null} Handles for tests: {save, openSkill, openPrereqs}.
 */
export function boot( doc, fetch = apiFetch ) {
	const host = doc.querySelector( '[data-rl-skills]' );
	if ( ! host ) {
		return null;
	}
	let config = {};
	try {
		config = JSON.parse( host.getAttribute( 'data-rl-skills' ) || '{}' );
	} catch ( e ) {
		config = {};
	}
	const view = doc.defaultView || window;
	const reload = () => view.location.reload();
	const treeEl = config.tree ? doc.getElementById( config.tree ) : null;
	const inTree = ( event ) =>
		treeEl && event.target && treeEl.contains( event.target );

	// ---- The tree's steps.
	const save = ( op ) => {
		const request = stepRequest( op );
		if ( ! request ) {
			return Promise.resolve( {} );
		}
		return Promise.resolve( fetch( request ) ).then(
			( skill ) => answerOf( op, skill ),
			( error ) => {
				throw failure( error );
			}
		);
	};
	doc.addEventListener( 'rl-tree:save', ( event ) => {
		if ( inTree( event ) && event.detail && event.detail.respondWith ) {
			event.detail.respondWith( save( event.detail.op ) );
		}
	} );

	// ---- The dialogs.
	const dialog = config.dialog ? doc.getElementById( config.dialog ) : null;
	const prereqs = config.prereqs
		? doc.getElementById( config.prereqs )
		: null;
	let editing = { id: 0, isNew: true };
	const errorLine = ( box, text ) => {
		const line = box && box.querySelector( '[data-rl-skills-error]' );
		if ( line ) {
			line.textContent = text || '';
			line.hidden = ! text;
		}
	};
	const show = ( box ) => {
		if ( box && box.showModal && ! box.open ) {
			box.showModal();
		} else if ( box ) {
			box.setAttribute( 'open', '' );
		}
	};
	const rowOf = ( id ) =>
		treeEl &&
		treeEl.querySelector(
			'[data-rl-tree-row][data-id="' +
				String( id ).replace( /"/g, '' ) +
				'"]'
		);
	const data = ( row, key ) =>
		( row && row.getAttribute( 'data-x-' + key ) ) || '';

	const openSkill = ( row ) => {
		if ( ! dialog ) {
			return;
		}
		const form = dialog.querySelector( 'form' );
		form.reset();
		editing = {
			id: row ? Number( data( row, 'skill' ) ) : 0,
			isNew: ! row,
		};
		const set = ( name, value ) => {
			const field = form.elements.namedItem( name );
			if ( field ) {
				field.value = value;
			}
		};
		if ( row ) {
			set( 'name', data( row, 'name' ) );
			set( 'slug', data( row, 'slug' ) );
			set( 'code', data( row, 'code' ) );
			set( 'framework', data( row, 'framework' ) );
			set( 'level_label', data( row, 'level' ) );
			set( 'default_time_sec', data( row, 'time' ) );
			set( 'mastery_theta', data( row, 'theta' ) );
		}
		doc.querySelectorAll( '[data-rl-skills-new-only]' ).forEach( ( el ) => {
			el.hidden = ! editing.isNew;
		} );
		errorLine( dialog, '' );
		show( dialog );
	};

	const openPrereqs = ( row ) => {
		if ( ! prereqs || ! row ) {
			return;
		}
		const id = Number( data( row, 'skill' ) );
		const chosen = data( row, 'prereqs' ).split( ',' ).filter( Boolean );
		editing = { id, isNew: false };
		prereqs
			.querySelectorAll( '[data-rl-skills-prereq]' )
			.forEach( ( label ) => {
				const own = label.getAttribute( 'data-rl-skills-prereq' );
				const box = label.querySelector( 'input' );
				label.hidden = String( id ) === own;
				if ( box ) {
					box.checked = chosen.includes( own );
				}
			} );
		errorLine( prereqs, '' );
		show( prereqs );
	};

	const submitTo = ( box, request ) => {
		const form = box.querySelector( 'form' );
		form.setAttribute( 'aria-busy', 'true' );
		return Promise.resolve( fetch( request ) ).then(
			() => {
				form.removeAttribute( 'aria-busy' );
				if ( box.close ) {
					box.close();
				}
				reload();
			},
			( error ) => {
				form.removeAttribute( 'aria-busy' );
				errorLine( box, failure( error ).message );
			}
		);
	};

	doc.addEventListener(
		'submit',
		( event ) => {
			const form = event.target;
			const box = form && form.closest && form.closest( 'dialog' );
			if ( ! box || ( box !== dialog && box !== prereqs ) ) {
				return;
			}
			const submitter = event.submitter;
			if ( submitter && 'cancel' === submitter.value ) {
				return;
			}
			event.preventDefault();
			if ( box === dialog ) {
				const body = skillBody( form, editing.isNew );
				submitTo(
					dialog,
					editing.isNew
						? { path: ROOT, method: 'POST', data: body }
						: {
								path: ROOT + '/' + editing.id,
								method: 'PATCH',
								data: body,
						  }
				);
				return;
			}
			const ids = Array.from(
				form.querySelectorAll( 'input[name="prereq_ids[]"]:checked' )
			).map( ( box2 ) => Number( box2.value ) );
			submitTo( prereqs, {
				path: ROOT + '/' + editing.id + '/prerequisites',
				method: 'PUT',
				data: { prereq_ids: ids },
			} );
		},
		true
	);

	doc.addEventListener( 'rl-tree:action', ( event ) => {
		if ( ! inTree( event ) || ! event.detail ) {
			return;
		}
		const row = rowOf( event.detail.id );
		const action = event.detail.action;
		const name = data( row, 'name' );
		if ( 'edit' === action ) {
			openSkill( row );
		} else if ( 'prereqs' === action ) {
			openPrereqs( row );
		} else if (
			'delete' === action &&
			data( row, 'delete' ) &&
			view.confirm(
				sprintf(
					/* translators: %s: skill name. */
					__(
						'Delete “%s”? This cannot be undone. A skill in use is not deleted.',
						'rooster-lms'
					),
					name
				)
			)
		) {
			view.location.href = data( row, 'delete' );
		}
	} );

	doc.addEventListener( 'click', ( event ) => {
		const add =
			event.target.closest &&
			event.target.closest( '[data-rl-skills-add]' );
		if ( add ) {
			event.preventDefault();
			openSkill( null );
		}
	} );

	// ---- Question categories.
	const status = ( region, text, undo ) => {
		if ( ! region ) {
			return;
		}
		region.textContent = '';
		const line = doc.createElement( 'span' );
		line.textContent = text;
		region.appendChild( line );
		if ( undo ) {
			const button = doc.createElement( 'button' );
			button.type = 'button';
			button.className = 'button-link';
			button.textContent = __( 'Undo', 'rooster-lms' );
			button.addEventListener( 'click', () => {
				button.disabled = true;
				undo();
			} );
			region.append( ' ', button );
		}
	};
	const categoryStatus = doc.querySelector( '[data-rl-skills-seed-result]' );
	const setCategory = ( select, value, undoing ) => {
		const old = select.getAttribute( 'data-rl-value' ) || '0';
		select.setAttribute( 'aria-busy', 'true' );
		return Promise.resolve(
			fetch( {
				path:
					ROOT +
					'/categories/' +
					select.getAttribute( 'data-rl-skills-category' ),
				method: 'PUT',
				data: { skill_id: Number( value ) || 0 },
			} )
		).then(
			() => {
				select.removeAttribute( 'aria-busy' );
				select.setAttribute( 'data-rl-value', String( value ) );
				select.value = String( value );
				status(
					categoryStatus,
					undoing
						? __( 'Undone.', 'rooster-lms' )
						: __( 'Saved.', 'rooster-lms' ),
					undoing ? null : () => setCategory( select, old, true )
				);
			},
			( error ) => {
				select.removeAttribute( 'aria-busy' );
				select.value = old;
				status( categoryStatus, failure( error ).message );
			}
		);
	};
	doc.addEventListener( 'change', ( event ) => {
		const select =
			event.target.closest &&
			event.target.closest( 'select[data-rl-skills-category]' );
		if ( select ) {
			setCategory( select, select.value, false );
		}
	} );

	const seed = doc.querySelector( '[data-rl-skills-seed]' );
	if ( seed ) {
		seed.addEventListener( 'click', () => {
			const question = seed.getAttribute( 'data-rl-skills-confirm' );
			if ( question && ! view.confirm( question ) ) {
				return;
			}
			seed.setAttribute( 'aria-busy', 'true' );
			seed.disabled = true;
			Promise.resolve(
				fetch( { path: ROOT + '/from-categories', method: 'POST' } )
			).then(
				( answer ) => {
					seed.removeAttribute( 'aria-busy' );
					seed.disabled = false;
					const made = ( answer && answer.made ) || [];
					status(
						categoryStatus,
						made.length
							? sprintf(
									/* translators: %d: number of skills made. */
									_n(
										'%d skill made.',
										'%d skills made.',
										made.length,
										'rooster-lms'
									),
									made.length
							  )
							: __(
									'Every active question category has a skill already: nothing was made.',
									'rooster-lms'
							  ),
						made.length
							? () =>
									Promise.resolve(
										fetch( {
											path:
												ROOT + '/from-categories/undo',
											method: 'POST',
											data: { pairs: made },
										} )
									).then( reload, ( error ) =>
										status(
											categoryStatus,
											failure( error ).message
										)
									)
							: null
					);
					made.forEach( ( pair ) => {
						const select = doc.querySelector(
							'select[data-rl-skills-category="' +
								Number( pair.category_id ) +
								'"]'
						);
						if ( select ) {
							const option = doc.createElement( 'option' );
							option.value = String( pair.skill_id );
							option.textContent =
								select.closest( 'tr' ).querySelector( 'th' )
									.textContent || '#' + pair.skill_id;
							select.appendChild( option );
							select.value = String( pair.skill_id );
							select.setAttribute(
								'data-rl-value',
								String( pair.skill_id )
							);
						}
					} );
				},
				( error ) => {
					seed.removeAttribute( 'aria-busy' );
					seed.disabled = false;
					status( categoryStatus, failure( error ).message );
				}
			);
		} );
	}

	// ---- Import.
	const importForm = doc.querySelector( '[data-rl-skills-import]' );
	const importResult = doc.querySelector( '[data-rl-skills-import-result]' );
	if ( importForm ) {
		importForm.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			const file = importForm.querySelector( 'input[type="file"]' );
			if ( ! file || ! file.files || ! file.files.length ) {
				return;
			}
			const body = new view.FormData();
			body.append( 'file', file.files[ 0 ] );
			importForm.setAttribute( 'aria-busy', 'true' );
			Promise.resolve(
				fetch( { path: ROOT + '/import', method: 'POST', body } )
			).then(
				( report ) => {
					importForm.removeAttribute( 'aria-busy' );
					importResult.textContent = '';
					const summary = doc.createElement( 'p' );
					summary.textContent = sprintf(
						/* translators: 1: skills added, 2: skills updated, 3: skills unchanged, 4: rows refused. */
						__(
							'%1$d added, %2$d updated, %3$d unchanged, %4$d rows refused.',
							'rooster-lms'
						),
						Number( report.created ) || 0,
						Number( report.updated ) || 0,
						Number( report.unchanged ) || 0,
						( report.errors || [] ).length
					);
					importResult.appendChild( summary );
					if ( ( report.errors || [] ).length ) {
						const list = doc.createElement( 'ul' );
						report.errors.forEach( ( row ) => {
							const item = doc.createElement( 'li' );
							item.textContent = sprintf(
								/* translators: 1: line number of the file, 2: why the row was refused. */
								__( 'Line %1$d: %2$s', 'rooster-lms' ),
								Number( row.line ) || 0,
								String( row.message || row.reason || '' )
							);
							list.appendChild( item );
						} );
						importResult.appendChild( list );
					}
				},
				( error ) => {
					importForm.removeAttribute( 'aria-busy' );
					importResult.textContent = failure( error ).message;
				}
			);
		} );
	}

	return { save, openSkill, openPrereqs };
}
