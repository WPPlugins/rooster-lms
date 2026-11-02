/**
 * The questions designer's table glue (design/QUESTIONS-DESIGNER.md QD-D03, QD-D04, QD-D07): what sits between the
 * shared tree table (assets/ui/tree-table.js, window.roosterLmsTreeTable) and the page's own parts.
 *
 * - Reorder and category changes: the tree's drag, Alt+↑/↓ and "Move to…" save through the order route (one request
 *   per step: the moved question, its new category and its neighbours); the tree keeps the Undo toast and Ctrl+Z.
 * - The row menu (rl-tree:action): Edit (the editor beside the table), Duplicate (Undo deletes the copy), Copy to /
 *   Move to another quiz… (a dialog; Undo reverses it in one request), Delete (Undo adds it back where it was).
 * - "Add question": a menu of the types; the new question opens in the editor; Undo deletes it.
 * - Bulk (the tree's selection): Set category…, Set points…, Set difficulty… and Set skill… (AQ T1), Copy to quiz…,
 *   Delete (a confirmation, then Undo).
 * - Drag a question's title onto a quiz or bank of the Quizzes card to copy it there (QD-D04); the card's buttons are
 *   the keyboard path (Enter copies the open question there); its field filters the list.
 * - Keyboard: Enter on a row opens it; a click on the row's text too.
 *
 * The answers of every write carry the question, its row and the order: the glue redraws the row in place, moves it
 * under another head when its category changed, and refreshes every # cell.
 */
import { __, _x, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import {
	categoryOf,
	headId,
	isStale,
	moveBody,
	positionsOf,
	rowId,
	uuidOf,
} from './helpers';

/** The drag type of a question (HTML5 drag onto the Quizzes card). */
export const DRAG_TYPE = 'application/x-rooster-question';

/**
 * Fills %s / %1$s placeholders.
 *
 * @param {string}        text   Text.
 * @param {Array<string>} values Values.
 * @return {string} Text.
 */
function fill( text, values ) {
	let i = 0;
	return String( text || '' ).replace( /%(?:(\d+)\$)?[sd]/g, ( m, n ) => {
		const v = n ? values[ Number( n ) - 1 ] : values[ i++ ];
		return v === undefined ? '' : String( v );
	} );
}

/**
 * Opens a <dialog>; resolves true when its confirm button closed it.
 *
 * @param {Element} dialog Dialog.
 * @return {Promise<boolean>} Confirmed.
 */
function ask( dialog ) {
	if ( ! dialog || typeof dialog.showModal !== 'function' ) {
		return Promise.resolve( true );
	}
	return new Promise( ( resolve ) => {
		dialog.returnValue = '';
		dialog.addEventListener(
			'close',
			() => resolve( dialog.returnValue === 'confirm' ),
			{ once: true }
		);
		dialog.showModal();
	} );
}

/**
 * Wires the page.
 *
 * @param {Element} host  The page ([data-rl-qd]).
 * @param {Object}  model The model.
 * @param {Object}  api   The REST calls.
 * @param {Object}  [opt] {tree (tests), confirm( dialog ) → Promise<boolean>}.
 * @return {Object|null} The glue API (also the bridge the editor uses).
 */
export function wireTree( host, model, api, opt = {} ) {
	const doc = host.ownerDocument;
	const win = doc.defaultView || window;
	const treeEl = host.querySelector( '[data-rl-tree]' );
	const tt = win.roosterLmsTreeTable;
	const tree = opt.tree || ( treeEl && tt ? tt.of( treeEl ) : null );
	if ( ! tree ) {
		return null;
	}
	// The Add buttons work from here on (questions.scss shows them inactive before: a slow first load).
	doc.documentElement.setAttribute( 'data-rl-qd-ready', '' );
	const confirm = opt.confirm || ask;
	let app = null; // The editor's API once mounted: {open( uuid ), close(), current()}.
	const toast = ( text, more ) => tree.toast( text, more || {} );
	const fail = ( error ) =>
		toast(
			sprintf(
				/* translators: %s: the reason the server gave. */
				__( 'Not saved: %s', 'rooster-lms' ),
				( error && error.message ) ||
					__( 'The site did not answer.', 'rooster-lms' )
			),
			{ tone: 'error' }
		);
	const titleOf = ( uuid ) => {
		const q = model.get( uuid );
		return q ? q.excerpt || __( '(no text yet)', 'rooster-lms' ) : '';
	};

	// ── Rows ──────────────────────────────────────────────────────────────────

	/**
	 * The head row of a category (added when missing).
	 *
	 * @param {number} category Category (0 = none).
	 * @return {string} Its row id.
	 */
	function ensureHead( category ) {
		const id = headId( category );
		if ( ! tree.row( id ) ) {
			tree.addRows(
				[
					{
						id,
						kind: 'qcat',
						title:
							category > 0
								? model.categoryName( category ) ||
								  __( '(no name)', 'rooster-lms' )
								: __( 'No category', 'rooster-lms' ),
						open: true,
						selectable: false,
						edit: false,
						class: category > 0 ? '' : 'is-uncategorised',
						data: { category: String( category ) },
					},
				],
				''
			);
		}
		return id;
	}

	/**
	 * Drops a head left without questions.
	 *
	 * @param {string} id Head row id.
	 */
	function trimHead( id ) {
		if ( id && tree.row( id ) && 0 === tree.tree.children( id ).length ) {
			tree.removeRow( id );
		}
	}

	/**
	 * Redraws a row's cells, label and data from its JSON (TreeTable::rows_json()).
	 *
	 * @param {Element} tr  Row.
	 * @param {Object}  row Row JSON.
	 */
	function paintRow( tr, row ) {
		const label = tr.querySelector( '[data-rl-tree-label]' );
		if ( label ) {
			label.textContent = row.title || '';
		}
		Object.keys( row.cells || {} ).forEach( ( key ) => {
			const td = tr.querySelector( 'td[data-col="' + key + '"]' );
			const cell = row.cells[ key ];
			if ( ! td ) {
				return;
			}
			if ( cell && typeof cell === 'object' ) {
				td.innerHTML = cell.html || ''; // Escaped by the server (rows_json()).
				if ( cell.sort !== undefined && cell.sort !== null ) {
					td.setAttribute( 'data-sort', String( cell.sort ) );
				}
			} else {
				td.textContent = String( cell ?? '' );
			}
		} );
		Object.keys( row.data || {} ).forEach( ( key ) =>
			tr.setAttribute( 'data-x-' + key, String( row.data[ key ] ) )
		);
		if ( row.search !== undefined ) {
			tr.setAttribute( 'data-search', String( row.search || '' ) );
		}
		if ( Array.isArray( row.actions ) ) {
			tr.setAttribute( 'data-actions', JSON.stringify( row.actions ) );
		}
		tr.classList.toggle(
			'is-empty-text',
			/\bis-empty-text\b/.test( row.class || '' )
		);
	}

	/**
	 * Puts the children of a head in quiz order (the server's order after a write).
	 *
	 * @param {string} parent Head row id.
	 */
	function sortHead( parent ) {
		if ( ! tree.row( parent ) ) {
			return;
		}
		const at = positionsOf( model.order() );
		const kids = tree.tree.children( parent ).slice();
		const sorted = kids
			.slice()
			.sort(
				( a, b ) =>
					( at[ uuidOf( a ) ] || 0 ) - ( at[ uuidOf( b ) ] || 0 )
			);
		let moved = false;
		sorted.forEach( ( id, index ) => {
			if ( tree.tree.children( parent )[ index ] !== id ) {
				tree.tree.move( id, parent, index );
				moved = true;
			}
		} );
		if ( moved ) {
			tree.sync();
		}
	}

	/**
	 * Puts a question's row as the server sent it: in place when its head is the same, else under its new head.
	 *
	 * @param {Object} row Row JSON.
	 */
	function putRow( row ) {
		const uuid = uuidOf( row.id );
		if ( ! uuid ) {
			return;
		}
		const parent = row.parent || headId( ( row.data || {} ).category || 0 );
		const tr = tree.row( row.id );
		if ( tr && tree.tree.parentOf( row.id ) === parent ) {
			paintRow( tr, row );
			return;
		}
		const was = tr ? tree.tree.parentOf( row.id ) : '';
		const selected = tree.selected().includes( row.id );
		if ( tr ) {
			tree.removeRow( row.id );
		}
		ensureHead( categoryOf( parent ) );
		tree.addRows( [ { ...row, parent } ], parent );
		sortHead( parent );
		if ( selected ) {
			tree.select( [ row.id ] );
		}
		trimHead( was );
		wireRows();
	}

	/**
	 * The # cells follow the order.
	 *
	 * @param {Array<string>} order UUIDs in quiz order.
	 */
	function paintOrder( order ) {
		const at = positionsOf( order );
		host.querySelectorAll(
			'tr[data-rl-tree-row][data-kind="question"]'
		).forEach( ( tr ) => {
			const uuid = uuidOf( tr.getAttribute( 'data-id' ) );
			const n = at[ uuid ];
			if ( ! n ) {
				return;
			}
			const td = tr.querySelector( 'td[data-col="position"]' );
			if ( td ) {
				td.textContent = String( n );
				td.setAttribute( 'data-sort', String( n ) );
			}
			tr.setAttribute( 'data-x-position', String( n ) );
		} );
	}

	/**
	 * Applies a write's answer: the question, its rows, the order.
	 *
	 * @param {Object} answer Answer.
	 */
	function applyAnswer( answer ) {
		if ( ! answer ) {
			return;
		}
		if ( answer.question && answer.question.uuid ) {
			model.set( answer.question );
		}
		( answer.questions || [] ).forEach( ( q ) => model.set( q ) );
		if ( Array.isArray( answer.order ) ) {
			model.setOrder( answer.order );
		}
		( answer.rows || [] ).forEach( putRow );
		if ( Array.isArray( answer.order ) ) {
			paintOrder( answer.order );
			model.order().forEach( () => {} );
		}
		if ( answer.rev && model.quiz() ) {
			model.setQuiz( { rev: answer.rev } );
		}
	}

	/**
	 * Removes a question's row (and its head when empty).
	 *
	 * @param {string} uuid UUID.
	 */
	function dropRow( uuid ) {
		const id = rowId( uuid );
		const parent = tree.row( id ) ? tree.tree.parentOf( id ) : '';
		if ( app && app.current() === uuid ) {
			app.close();
		}
		tree.removeRow( id );
		model.remove( uuid );
		trimHead( parent );
	}

	/**
	 * Owner 2026-10-20: the table follows a write of the page's saver (the list's and the editor's, their Undo): a
	 * question no longer in the answer's order (a delete, the Undo of an add) drops its row, else applyAnswer().
	 *
	 * @param {Object} answer Answer.
	 */
	function sync( answer ) {
		if ( ! answer ) {
			return;
		}
		const q = answer.question;
		if (
			q &&
			q.uuid &&
			Array.isArray( answer.order ) &&
			! answer.order.includes( q.uuid )
		) {
			if ( tree.row( rowId( q.uuid ) ) ) {
				dropRow( q.uuid );
			} else {
				model.remove( q.uuid );
			}
			model.setOrder( answer.order );
			paintOrder( answer.order );
			return;
		}
		applyAnswer( answer );
	}

	// ── Writes ────────────────────────────────────────────────────────────────

	// The tree's steps (a move, by drag, keys or "Move to…"): the order route (QD-D03).
	tree.setSave( ( op ) => {
		if ( op.op !== 'move' || op.kind !== 'question' ) {
			return Promise.resolve( {} );
		}
		const body = moveBody( op, tree.tree.children( op.parent ) );
		return api.order( body ).then( ( answer ) => {
			if ( answer.question ) {
				model.set( answer.question );
			}
			if ( Array.isArray( answer.order ) ) {
				model.setOrder( answer.order );
				paintOrder( answer.order );
			}
			( answer.rows || [] ).forEach( ( row ) => {
				const tr = tree.row( row.id );
				if ( tr ) {
					paintRow( tr, row );
				}
			} );
			trimHead( op.from && op.from.parent );
			return answer;
		} );
	} );

	/**
	 * Adds a question of a type (after the open one, else at the end) and opens it; Undo deletes it.
	 *
	 * @param {string} type       Type slug.
	 * @param {number} [category] Category.
	 * @param {Object} [where]    A row's place: {after: uuid} | {position: n} (owner 2026-10-20).
	 * @param {Object} [attrs]    Its attributes (an interactive question's content, QT S11).
	 * @return {Promise<Object|null>} The answer.
	 */
	function add( type, category, where, attrs ) {
		// Owner 2026-10-20: a place asked by a row ({after} | {position}, with the row's category), else after the open
		// question.
		const body = where
			? { type, ...where }
			: { type, after: app && app.current() ? app.current() : '' };
		if ( category > 0 ) {
			body.category = category;
		}
		if ( attrs ) {
			// With attributes the server takes the category from them (QuestionsController).
			body.attrs = category > 0 ? { ...attrs, category } : attrs;
		}
		return api.add( body ).then(
			( answer ) => {
				applyAnswer( answer );
				const uuid = answer.question.uuid;
				if ( app ) {
					app.open( uuid, true );
				}
				toast( __( 'Question added.', 'rooster-lms' ), {
					tone: 'success',
					undo: () => remove( uuid, true ),
				} );
				return answer;
			},
			( error ) => {
				fail( error );
				return null;
			}
		);
	}

	/**
	 * Deletes a question; Undo adds it back where it was.
	 *
	 * @param {string}  uuid  UUID.
	 * @param {boolean} quiet No Undo toast (an Undo itself).
	 * @return {Promise<Object|null>} The answer.
	 */
	function remove( uuid, quiet ) {
		const rev = model.rev( uuid );
		return api.remove( uuid, rev ).then(
			( answer ) => {
				dropRow( uuid );
				if ( Array.isArray( answer.order ) ) {
					model.setOrder( answer.order );
					paintOrder( answer.order );
				}
				if ( ! quiet ) {
					toast(
						answer.message ||
							__( 'Question deleted.', 'rooster-lms' ),
						{
							tone: 'success',
							undo: () =>
								restore( answer.question, answer.position ),
						}
					);
				}
				return answer;
			},
			( error ) => {
				if ( isStale( error ) ) {
					toast(
						__(
							'Someone else changed this question since you opened it. Reload to see it.',
							'rooster-lms'
						),
						{ tone: 'error' }
					);
					return null;
				}
				fail( error );
				return null;
			}
		);
	}

	/**
	 * Puts a deleted question back (the Undo of a delete).
	 *
	 * @param {Object} attrs    The question as it was.
	 * @param {number} position Its 1-based position.
	 * @return {Promise<Object|null>} The answer.
	 */
	function restore( attrs, position ) {
		return api.add( { attrs, position: Number( position ) || 0 } ).then(
			( answer ) => {
				applyAnswer( answer );
				toast( __( 'Undone.', 'rooster-lms' ), { tone: 'success' } );
				return answer;
			},
			( error ) => {
				fail( error );
				return null;
			}
		);
	}

	function duplicate( uuid ) {
		return api.duplicate( uuid ).then(
			( answer ) => {
				applyAnswer( answer );
				tree.focusRow( rowId( answer.question.uuid ) );
				toast(
					answer.message ||
						__( 'Question duplicated.', 'rooster-lms' ),
					{
						tone: 'success',
						undo: () => remove( answer.question.uuid, true ),
					}
				);
				return answer;
			},
			( error ) => {
				fail( error );
				return null;
			}
		);
	}

	/**
	 * Copies (or moves) a question into another quiz (QD-D04); Undo reverses it in one request.
	 *
	 * @param {string}  uuid UUID.
	 * @param {number}  to   Quiz unit.
	 * @param {boolean} move Whether it leaves this quiz.
	 * @return {Promise<Object|null>} The answer.
	 */
	function copyTo( uuid, to, move ) {
		return api.copy( uuid, to, move ).then(
			( answer ) => {
				if ( move ) {
					dropRow( uuid );
					if ( Array.isArray( answer.order ) ) {
						model.setOrder( answer.order );
						paintOrder( answer.order );
					}
				}
				const copy = answer.question ? answer.question.uuid : '';
				toast( answer.message || '', {
					tone: 'success',
					action: answer.to
						? {
								label: _x( 'Open', 'action', 'rooster-lms' ),
								href: answer.to.url,
						  }
						: null,
					undo: () =>
						( move
							? api.moveBack( to, copy )
							: api.removeIn( to, copy )
						).then(
							( back ) => {
								if ( move ) {
									applyAnswer(
										back.question
											? {
													question: back.question,
													order: back.order,
													rows: [],
											  }
											: back
									);
									// The row of the question back here: ask the server's row through the order answer.
									return api
										.order( { uuid: back.question.uuid } )
										.then( applyAnswer );
								}
								toast( __( 'Undone.', 'rooster-lms' ), {
									tone: 'success',
								} );
								return back;
							},
							( error ) => fail( error )
						),
				} );
				return answer;
			},
			( error ) => {
				fail( error );
				return null;
			}
		);
	}

	// ── Dialogs ───────────────────────────────────────────────────────────────

	const pickDialog = doc.getElementById( 'rooster-lms-qd-pick' );
	const categoryDialog = doc.getElementById( 'rooster-lms-qd-category' );
	const pointsDialog = doc.getElementById( 'rooster-lms-qd-points' );
	// AQ T1 (plan §4.3): the bulk edit of the authored metadata.
	const difficultyDialog = doc.getElementById( 'rooster-lms-qd-difficulty' );
	const skillDialog = doc.getElementById( 'rooster-lms-qd-skill' );
	const deleteDialog = doc.getElementById( 'rooster-lms-qd-delete' );

	/**
	 * Asks for a quiz (and whether to move); resolves {to, move} or null.
	 *
	 * @param {string}  text Lead text.
	 * @param {boolean} move Preset of the move switch.
	 * @return {Promise<Object|null>} Choice.
	 */
	function pickQuiz( text, move ) {
		if ( ! pickDialog ) {
			return Promise.resolve( null );
		}
		const p = pickDialog.querySelector( '[data-rl-qd-pick-text]' );
		const select = pickDialog.querySelector( '[data-rl-qd-pick-quiz]' );
		const box = pickDialog.querySelector( '[data-rl-qd-pick-move]' );
		if ( p ) {
			p.textContent = text;
		}
		if ( box ) {
			box.checked = Boolean( move );
		}
		return confirm( pickDialog ).then( ( ok ) => {
			const to = ok && select ? Number( select.value ) || 0 : 0;
			if ( ! to ) {
				if ( ok ) {
					toast( __( 'Choose a quiz first.', 'rooster-lms' ), {
						tone: 'error',
					} );
				}
				return null;
			}
			return { to, move: Boolean( box && box.checked ) };
		} );
	}

	/**
	 * The UUIDs of the selected question rows.
	 *
	 * @return {Array<string>} UUIDs.
	 */
	function selectedUuids() {
		return tree.selected().map( uuidOf ).filter( Boolean );
	}

	/**
	 * A bulk action on the selected questions.
	 *
	 * @param {string} op What to do.
	 * @return {Promise<Object|null>} The answer.
	 */
	function bulk( op ) {
		const uuids = selectedUuids();
		if ( ! uuids.length ) {
			toast( __( 'Select some questions first.', 'rooster-lms' ), {
				tone: 'error',
			} );
			return Promise.resolve( null );
		}
		const count = String( uuids.length );
		const texts = {
			/* translators: %s: number of questions. */
			category: __(
				'Set the category of %s selected questions:',
				'rooster-lms'
			),
			/* translators: %s: number of questions. */
			points: __(
				'Set the points of %s selected questions:',
				'rooster-lms'
			),
			/* translators: %s: number of questions. */
			difficulty: __(
				'Set the difficulty of %s selected questions:',
				'rooster-lms'
			),
			/* translators: %s: number of questions. */
			skill: __(
				'Set the skill of %s selected questions:',
				'rooster-lms'
			),
			/* translators: %s: number of questions. */
			copy: __( 'Copy %s selected questions to:', 'rooster-lms' ),
			/* translators: %s: number of questions. */
			delete: __( 'Delete %s selected questions?', 'rooster-lms' ),
		};
		const run = ( body ) =>
			api.bulk( { op, uuids, ...body } ).then(
				( answer ) => {
					if ( 'delete' === op ) {
						uuids.forEach( ( u ) => dropRow( u ) );
						const gone = answer.deleted || [];
						toast( answer.message || '', {
							tone: 'success',
							undo: gone.length
								? () =>
										gone
											.slice()
											.sort(
												( a, b ) =>
													a.position - b.position
											)
											.reduce(
												( chain, g ) =>
													chain.then( () =>
														api
															.add( {
																attrs: g.attrs,
																position:
																	g.position,
															} )
															.then( applyAnswer )
													),
												Promise.resolve()
											)
											.then(
												() =>
													toast(
														__(
															'Undone.',
															'rooster-lms'
														),
														{
															tone: 'success',
														}
													),
												fail
											)
								: undefined,
						} );
					} else if ( 'copy' === op && body.move ) {
						uuids.forEach( ( u ) => dropRow( u ) );
						toast( answer.message || '', {
							tone: 'success',
							action: answer.to
								? {
										label: _x(
											'Open',
											'action',
											'rooster-lms'
										),
										href: answer.to.url,
								  }
								: null,
						} );
					} else {
						toast( answer.message || '', {
							tone: 'success',
							action:
								'copy' === op && answer.to
									? {
											label: _x(
												'Open',
												'action',
												'rooster-lms'
											),
											href: answer.to.url,
									  }
									: null,
						} );
					}
					applyAnswer( answer );
					tree.clearSelection();
					return answer;
				},
				( error ) => {
					fail( error );
					return null;
				}
			);
		switch ( op ) {
			case 'category': {
				const p =
					categoryDialog &&
					categoryDialog.querySelector(
						'[data-rl-qd-category-text]'
					);
				const select =
					categoryDialog &&
					categoryDialog.querySelector(
						'[data-rl-qd-category-select]'
					);
				if ( p ) {
					p.textContent = fill( texts.category, [ count ] );
				}
				return confirm( categoryDialog ).then( ( ok ) =>
					ok
						? run( {
								category: select
									? Number( select.value ) || 0
									: 0,
						  } )
						: null
				);
			}
			case 'points': {
				const p =
					pointsDialog &&
					pointsDialog.querySelector( '[data-rl-qd-points-text]' );
				const input =
					pointsDialog &&
					pointsDialog.querySelector( '[data-rl-qd-points-input]' );
				if ( p ) {
					p.textContent = fill( texts.points, [ count ] );
				}
				return confirm( pointsDialog ).then( ( ok ) =>
					ok
						? run( {
								points: input
									? Number(
											String( input.value ).replace(
												',',
												'.'
											)
									  ) || 0
									: 1,
						  } )
						: null
				);
			}
			case 'difficulty':
			case 'skill': {
				// AQ T1: one select in its dialog (the difficulty 0–5, or the skill, 0 = the category's).
				const dialog = 'skill' === op ? skillDialog : difficultyDialog;
				const p =
					dialog && dialog.querySelector( '[data-rl-qd-meta-text]' );
				const select =
					dialog &&
					dialog.querySelector( '[data-rl-qd-meta-select]' );
				if ( p ) {
					p.textContent = fill( texts[ op ], [ count ] );
				}
				return confirm( dialog ).then( ( ok ) =>
					ok
						? run( {
								[ op ]: select
									? Number( select.value ) || 0
									: 0,
						  } )
						: null
				);
			}
			case 'copy':
				return pickQuiz( fill( texts.copy, [ count ] ), false ).then(
					( choice ) =>
						choice
							? run( { to: choice.to, move: choice.move } )
							: null
				);
			default: {
				const p =
					deleteDialog &&
					deleteDialog.querySelector( '[data-rl-qd-delete-text]' );
				if ( p ) {
					p.textContent = fill( texts.delete, [ count ] );
				}
				return confirm( deleteDialog ).then( ( ok ) =>
					ok ? run( {} ) : null
				);
			}
		}
	}

	// ── The Add menu ──────────────────────────────────────────────────────────

	const typesMenu = doc.querySelector( '[data-rl-qd-types]' );
	let menuOwner = null;
	let menuPlace = null; // Owner 2026-10-20: {where, category} of a row's "+" / Add above / below.

	const typesHtml = typesMenu ? typesMenu.innerHTML : '';

	function closeTypes() {
		if ( typesMenu && ! typesMenu.hidden ) {
			typesMenu.hidden = true;
			typesMenu.innerHTML = typesHtml; // The H5P step's list goes.
			if ( menuOwner ) {
				menuOwner.setAttribute( 'aria-expanded', 'false' );
				menuOwner.focus();
			}
		}
		menuOwner = null;
		menuPlace = null;
	}

	/**
	 * Where a row's "+" (above) or menu entries add: in the row's category, before or after it.
	 *
	 * @param {string} uuid  The row's question.
	 * @param {string} which 'above' | 'below'.
	 * @return {Object|null} {where, category}.
	 */
	function placeOf( uuid, which ) {
		const q = model.get( uuid );
		if ( ! q ) {
			return null;
		}
		const at = model.order().indexOf( uuid );
		let where = { after: uuid };
		if ( 'above' === which ) {
			where =
				at > 0 ? { after: model.order()[ at - 1 ] } : { position: 1 };
		}
		return { where, category: Number( q.category ) || 0 };
	}

	function openTypes( button, place ) {
		if ( ! typesMenu ) {
			return;
		}
		menuPlace = place || null;
		typesMenu.innerHTML = typesHtml;
		typesMenu.hidden = false;
		h5pCatalogue().catch( () => {} ); // Owner 2026-10-22: ahead of "Interactive (H5P)".
		placeTypes( button );
		button.setAttribute( 'aria-expanded', 'true' );
		menuOwner = button;
		const first = typesMenu.querySelector( '[data-rl-qd-type]' );
		if ( first ) {
			first.focus( { preventScroll: true } );
		}
	}

	/**
	 * Places the menu under its button, fixed to the viewport (owner 2026-10-22: it widened the page when it reached
	 * past the right edge): inside the visible width (the scroll bar excluded), above the button when the room below
	 * is short, scrolling inside itself when taller than the room.
	 *
	 * @param {Element} button The button that opened it.
	 */
	function placeTypes( button ) {
		const rect = button.getBoundingClientRect();
		const width = doc.documentElement.clientWidth;
		const height = doc.documentElement.clientHeight;
		typesMenu.style.position = 'fixed';
		typesMenu.style.maxHeight = '';
		typesMenu.style.overflowY = '';
		const below = height - rect.bottom - 12;
		const above = rect.top - 12;
		const tall = typesMenu.offsetHeight;
		const up = tall > below && above > below;
		const room = up ? above : below;
		if ( tall > room ) {
			typesMenu.style.maxHeight =
				Math.max( 160, Math.round( room ) ) + 'px';
			typesMenu.style.overflowY = 'auto';
		}
		const shown = Math.min( tall, Math.max( 160, room ) );
		typesMenu.style.top =
			Math.round( up ? rect.top - 4 - shown : rect.bottom + 4 ) + 'px';
		// Right-aligned with the button when it sits at the right, else left-aligned; never past either edge.
		const menuWidth = typesMenu.offsetWidth;
		const start =
			rect.left + menuWidth > width - 8
				? rect.right - menuWidth
				: rect.left;
		typesMenu.style.left =
			Math.round(
				Math.max( 8, Math.min( start, width - menuWidth - 8 ) )
			) + 'px';
	}

	/**
	 * QT S11: "Interactive (H5P)" shows the interactive question types in the same menu (as the Designer's second
	 * menu does); a type makes its content, then the question holding it (the editor opens on it).
	 */
	let catalogue = null; // The interactive types (R419), fetched once: when the Add menu first opens.

	function h5pCatalogue() {
		if ( ! catalogue ) {
			catalogue = api.h5pCatalogue().catch( ( error ) => {
				catalogue = null;
				throw error;
			} );
		}
		return catalogue;
	}

	function showH5PTypes() {
		const owner = menuOwner;
		// Owner 2026-10-22: the new menu shows at once, with the loader, while the types arrive.
		typesMenu.innerHTML =
			'<p class="rooster-lms-qd__types-loading" role="status"><span class="rl-ob-menu__spinner" aria-hidden="true"></span>' +
			__(
				'Loading the interactive (H5P) question types…',
				'rooster-lms'
			) +
			'</p>' +
			[ '72%', '58%', '66%' ]
				.map(
					( width ) =>
						'<span class="rooster-lms-qd__types-skeleton" aria-hidden="true"><span class="rl-kit-skeleton__line" style="width:' +
						width +
						'"></span></span>'
				)
				.join( '' );
		if ( menuOwner ) {
			placeTypes( menuOwner );
		}
		h5pCatalogue().then(
			( answer ) => {
				if ( typesMenu.hidden || owner !== menuOwner ) {
					return;
				}
				const list = ( answer && answer.a ) || [];
				typesMenu.innerHTML = '';
				const back = doc.createElement( 'button' );
				back.type = 'button';
				back.className = 'rooster-lms-qd__type';
				back.setAttribute( 'role', 'menuitem' );
				back.setAttribute( 'data-rl-qd-back', '' );
				back.textContent = '← ' + __( 'Question types', 'rooster-lms' );
				typesMenu.appendChild( back );
				// Owner 2026-10-22: the installed types first; a missing one links to where it is installed
				// (Settings → Integrations, its field marked) with a line saying so.
				const sorted = [
					...list.filter( ( entry ) => entry.installed ),
					...list.filter( ( entry ) => ! entry.installed ),
				];
				sorted.forEach( ( entry ) => {
					const ready = entry.installed && entry.library;
					const item = doc.createElement(
						! ready && entry.get ? 'a' : 'button'
					);
					item.className = 'rooster-lms-qd__type';
					item.setAttribute( 'role', 'menuitem' );
					if ( ready ) {
						item.type = 'button';
						item.setAttribute( 'data-rl-qd-h5p', entry.library );
						item.setAttribute(
							'data-rl-qd-h5p-title',
							entry.title || ''
						);
						item.textContent = entry.title;
						typesMenu.appendChild( item );
						return;
					}
					item.classList.add( 'is-missing' );
					const title = doc.createElement( 'strong' );
					title.textContent = entry.title;
					const note = doc.createElement( 'span' );
					note.textContent = entry.get
						? __(
								'Not installed yet: see how to add it',
								'rooster-lms'
						  )
						: __(
								'Not installed yet: an administrator adds it in Settings → Integrations',
								'rooster-lms'
						  );
					item.append( title, note );
					if ( entry.get ) {
						item.href = entry.get;
					} else {
						item.type = 'button';
						item.disabled = true;
					}
					typesMenu.appendChild( item );
				} );
				if ( ! list.length ) {
					const none = doc.createElement( 'p' );
					none.className = 'rooster-lms-qd__types-note';
					none.textContent = __(
						'No interactive question type is installed.',
						'rooster-lms'
					);
					typesMenu.appendChild( none );
				}
				if ( owner ) {
					placeTypes( owner );
				}
				const first = typesMenu.querySelector(
					'[data-rl-qd-h5p]:not([disabled])'
				);
				( first || back ).focus( { preventScroll: true } );
			},
			( error ) => {
				closeTypes();
				fail( error );
			}
		);
	}

	/**
	 * Makes a content of an interactive type, then the question holding it.
	 *
	 * @param {string}      library "H5P.X 1.2".
	 * @param {string}      title   The type's name.
	 * @param {Object|null} place   {where, category} of a row's "+", or null.
	 */
	function addH5P( library, title, place ) {
		api.h5pContent( library, title ).then(
			( content ) => {
				const id = content && content.id ? Number( content.id ) : 0;
				if ( ! id ) {
					return;
				}
				const attrs = { h5pContent: id, h5pLibrary: library };
				if ( place ) {
					add( 'h5p', place.category, place.where, attrs );
				} else {
					add( 'h5p', 0, null, attrs );
				}
			},
			( error ) => fail( error )
		);
	}

	doc.addEventListener( 'click', ( e ) => {
		const addButton =
			e.target.closest && e.target.closest( '[data-rl-qd-add]' );
		if ( addButton ) {
			e.preventDefault();
			if ( typesMenu && ! typesMenu.hidden && menuOwner === addButton ) {
				closeTypes();
			} else {
				openTypes( addButton );
			}
			return;
		}
		const back =
			e.target.closest && e.target.closest( '[data-rl-qd-back]' );
		if ( back && typesMenu && typesMenu.contains( back ) ) {
			e.preventDefault();
			typesMenu.innerHTML = typesHtml;
			if ( menuOwner ) {
				placeTypes( menuOwner );
			}
			const h5p = typesMenu.querySelector( '[data-rl-qd-type="h5p"]' );
			if ( h5p ) {
				h5p.focus( { preventScroll: true } );
			}
			return;
		}
		const interactive =
			e.target.closest && e.target.closest( '[data-rl-qd-h5p]' );
		if ( interactive && typesMenu && typesMenu.contains( interactive ) ) {
			e.preventDefault();
			const place = menuPlace;
			const library = interactive.getAttribute( 'data-rl-qd-h5p' );
			const title = interactive.getAttribute( 'data-rl-qd-h5p-title' );
			closeTypes();
			addH5P( library, title, place );
			return;
		}
		const type =
			e.target.closest && e.target.closest( '[data-rl-qd-type]' );
		if ( type && 'h5p' === type.getAttribute( 'data-rl-qd-type' ) ) {
			e.preventDefault();
			showH5PTypes();
			return;
		}
		if ( type ) {
			e.preventDefault();
			const slug = type.getAttribute( 'data-rl-qd-type' );
			const place = menuPlace;
			closeTypes();
			if ( place ) {
				add( slug, place.category, place.where );
			} else {
				add( slug );
			}
			return;
		}
		if (
			typesMenu &&
			! typesMenu.hidden &&
			! typesMenu.contains( e.target )
		) {
			closeTypes();
		}
	} );
	if ( typesMenu ) {
		typesMenu.addEventListener( 'keydown', ( e ) => {
			const items = Array.from(
				typesMenu.querySelectorAll(
					'[data-rl-qd-type], [data-rl-qd-back], [data-rl-qd-h5p]:not([disabled])'
				)
			);
			const at = items.indexOf( doc.activeElement );
			if ( 'Escape' === e.key ) {
				e.preventDefault();
				closeTypes();
			} else if ( 'ArrowDown' === e.key && items.length ) {
				e.preventDefault();
				items[ ( at + 1 ) % items.length ].focus();
			} else if ( 'ArrowUp' === e.key && items.length ) {
				e.preventDefault();
				items[ ( at - 1 + items.length ) % items.length ].focus();
			}
		} );
	}

	// ── Rows: open, menu, keys, bulk ──────────────────────────────────────────

	host.addEventListener( 'click', ( e ) => {
		const bulkButton =
			e.target.closest && e.target.closest( '[data-rl-qd-bulk]' );
		if ( bulkButton ) {
			e.preventDefault();
			bulk( bulkButton.getAttribute( 'data-rl-qd-bulk' ) );
			return;
		}
		const pick =
			e.target.closest && e.target.closest( '[data-rl-qd-target-pick]' );
		if ( pick ) {
			e.preventDefault();
			const li = pick.closest( '[data-rl-qd-target]' );
			const current = app ? app.current() : '';
			if ( ! current ) {
				toast(
					__(
						'Open a question first, then press a quiz here to copy it there.',
						'rooster-lms'
					),
					{ tone: 'info' }
				);
				return;
			}
			copyTo( current, Number( li.getAttribute( 'data-unit' ) ), false );
			return;
		}
		const tr =
			e.target.closest &&
			e.target.closest( 'tr[data-rl-tree-row][data-kind="question"]' );
		if (
			tr &&
			! e.target.closest(
				'button, a, input, [data-rl-tree-grip], [data-rl-tree-menu]'
			)
		) {
			const uuid = uuidOf( tr.getAttribute( 'data-id' ) );
			if ( uuid && app ) {
				app.open( uuid, false );
			}
		}
	} );

	host.addEventListener( 'keydown', ( e ) => {
		if (
			'Enter' !== e.key ||
			e.target.closest( 'input, button, a, select, textarea' )
		) {
			return;
		}
		const tr =
			e.target.closest &&
			e.target.closest( 'tr[data-rl-tree-row][data-kind="question"]' );
		if ( tr ) {
			e.preventDefault();
			const uuid = uuidOf( tr.getAttribute( 'data-id' ) );
			if ( uuid && app ) {
				app.open( uuid, true );
			}
		}
	} );

	const target = treeEl || host;
	target.addEventListener( 'rl-tree:action', ( e ) => {
		const d = e.detail || {};
		const uuid = uuidOf( d.id );
		if ( ! uuid ) {
			return;
		}
		switch ( d.action ) {
			case 'edit':
				if ( app ) {
					app.open( uuid, true );
				}
				break;
			// Owner 2026-10-20: one question's preview (R396).
			case 'preview':
				if ( app && app.preview ) {
					app.preview( uuid );
				}
				break;
			case 'duplicate':
				duplicate( uuid );
				break;
			case 'copy-to':
			case 'move-to-quiz': {
				const move = 'move-to-quiz' === d.action;
				pickQuiz(
					fill(
						move
							? /* translators: %s: question text. */
							  __( 'Move “%s” to:', 'rooster-lms' )
							: /* translators: %s: question text. */
							  __( 'Copy “%s” to:', 'rooster-lms' ),
						[ titleOf( uuid ) ]
					),
					move
				).then( ( choice ) =>
					choice ? copyTo( uuid, choice.to, choice.move ) : null
				);
				break;
			}
			case 'delete':
				remove( uuid, false );
				break;
			// Owner 2026-10-20: a new question right above or below this one.
			case 'add-above':
			case 'add-below': {
				const el = d.element || tree.row( d.id );
				openTypes(
					( el && el.querySelector( '[data-rl-tree-menu]' ) ) || el,
					placeOf(
						uuid,
						'add-above' === d.action ? 'above' : 'below'
					)
				);
				break;
			}
		}
	} );
	target.addEventListener( 'rl-tree:children', () => wireRows() );

	// ── Drag a question onto the Quizzes card (QD-D04) ────────────────────────

	let dragging = '';

	function wireRows() {
		host.querySelectorAll(
			'tr[data-rl-tree-row][data-kind="question"] [data-rl-tree-label]'
		).forEach( ( label ) => {
			label.setAttribute( 'draggable', 'true' );
			// Owner 2026-10-20: the round "+" on the gap above the row (hover, focus; the row menu is the keyboard path).
			const cell = label.closest( 'td' );
			if ( cell && ! cell.querySelector( '[data-rl-qd-insert]' ) ) {
				const plus = doc.createElement( 'button' );
				plus.type = 'button';
				plus.className = 'rooster-lms-qd-insert';
				plus.setAttribute( 'data-rl-qd-insert', 'above' );
				plus.setAttribute( 'aria-haspopup', 'menu' );
				plus.setAttribute( 'aria-expanded', 'false' );
				plus.setAttribute(
					'aria-label',
					fill(
						/* translators: %s: the question's text. */
						__( 'Add a question above “%s”', 'rooster-lms' ),
						[ label.textContent.trim() ]
					)
				);
				plus.tabIndex = -1;
				plus.textContent = '+';
				cell.classList.add( 'has-qd-insert' );
				cell.appendChild( plus );
			}
		} );
	}

	// Owner 2026-10-20: P on a focused question row previews it.
	host.addEventListener( 'keydown', ( e ) => {
		if (
			( 'p' !== e.key && 'P' !== e.key ) ||
			e.ctrlKey ||
			e.metaKey ||
			e.altKey ||
			/^(INPUT|TEXTAREA|SELECT)$/.test( e.target.tagName ) ||
			e.target.isContentEditable
		) {
			return;
		}
		const tr =
			e.target.closest &&
			e.target.closest( 'tr[data-rl-tree-row][data-kind="question"]' );
		if ( tr && app && app.preview ) {
			e.preventDefault();
			app.preview( uuidOf( tr.getAttribute( 'data-id' ) ) );
		}
	} );

	host.addEventListener( 'click', ( e ) => {
		const plus =
			e.target.closest && e.target.closest( '[data-rl-qd-insert]' );
		if ( ! plus ) {
			return;
		}
		e.preventDefault();
		e.stopPropagation();
		const tr = plus.closest( 'tr[data-rl-tree-row]' );
		openTypes(
			plus,
			placeOf( uuidOf( tr ? tr.getAttribute( 'data-id' ) : '' ), 'above' )
		);
	} );

	host.addEventListener( 'dragstart', ( e ) => {
		const label =
			e.target.closest && e.target.closest( '[data-rl-tree-label]' );
		const tr =
			label &&
			label.closest( 'tr[data-rl-tree-row][data-kind="question"]' );
		if ( ! tr ) {
			return;
		}
		dragging = uuidOf( tr.getAttribute( 'data-id' ) );
		if ( e.dataTransfer ) {
			e.dataTransfer.setData( DRAG_TYPE, dragging );
			e.dataTransfer.effectAllowed = 'copy';
		}
		host.classList.add( 'is-dragging-question' );
		host.querySelectorAll( '[data-rl-qd-target-state]' ).forEach(
			( el ) => {
				el.textContent = __( 'Drop to copy', 'rooster-lms' );
			}
		);
	} );
	const targetOf = ( el ) =>
		el && el.closest ? el.closest( '[data-rl-qd-target]' ) : null;
	const onOver = ( e ) => {
		const li = dragging ? targetOf( e.target ) : null;
		if ( li ) {
			e.preventDefault();
			if ( e.dataTransfer ) {
				e.dataTransfer.dropEffect = 'copy';
			}
			li.classList.add( 'is-drop-target' );
		}
	};
	const onLeave = ( e ) => {
		const li = targetOf( e.target );
		if ( li ) {
			li.classList.remove( 'is-drop-target' );
		}
	};
	const onDrop = ( e ) => {
		const li = dragging ? targetOf( e.target ) : null;
		if ( li ) {
			e.preventDefault();
			li.classList.remove( 'is-drop-target' );
			copyTo( dragging, Number( li.getAttribute( 'data-unit' ) ), false );
		}
		dragging = '';
	};
	const onEnd = () => {
		dragging = '';
		host.classList.remove( 'is-dragging-question' );
		host.querySelectorAll( '.is-drop-target' ).forEach( ( el ) =>
			el.classList.remove( 'is-drop-target' )
		);
		host.querySelectorAll( '[data-rl-qd-target-state]' ).forEach(
			( el ) => {
				el.textContent = '';
			}
		);
	};
	doc.addEventListener( 'dragover', onOver );
	doc.addEventListener( 'dragleave', onLeave );
	doc.addEventListener( 'drop', onDrop );
	doc.addEventListener( 'dragend', onEnd );

	// Owner 2026-10-20: the Type filter narrows the rows to one type, with the search field's words (each row's search
	// carries the token qtype-<slug>; the tree's own search runs first, then this one adds the token).
	const typeFilter = host.querySelector( '[data-rl-qd-type-filter]' );
	const treeSearch =
		treeEl && treeEl.querySelector( '[data-rl-tree-search]' );
	const applyType = () => {
		const slug = typeFilter ? typeFilter.value : '';
		if ( ! slug && ! ( treeSearch && treeSearch.value ) ) {
			tree.filter( '' );
			return;
		}
		tree.filter(
			(
				( treeSearch ? treeSearch.value : '' ) +
				( slug ? ' qtype-' + slug : '' )
			).trim()
		);
	};
	if ( typeFilter ) {
		typeFilter.addEventListener( 'change', applyType );
		if ( treeSearch ) {
			treeSearch.addEventListener( 'input', () => {
				if ( typeFilter.value ) {
					applyType();
				}
			} );
			treeSearch.addEventListener( 'keydown', ( e ) => {
				if ( 'Escape' === e.key && typeFilter.value ) {
					setTimeout( applyType, 0 );
				}
			} );
		}
	}

	const search = host.querySelector( '[data-rl-qd-targets-search]' );
	const emptyNote = host.querySelector( '[data-rl-qd-targets-empty]' );
	if ( search && tt && tt.fold && tt.matches ) {
		search.addEventListener( 'input', () => {
			const q = tt.fold( search.value );
			let shown = 0;
			host.querySelectorAll( '[data-rl-qd-target]' ).forEach( ( li ) => {
				const hit =
					! q ||
					tt.matches(
						q,
						tt.fold(
							li.getAttribute( 'data-title' ) || li.textContent
						)
					);
				li.hidden = ! hit;
				shown += hit ? 1 : 0;
			} );
			if ( emptyNote ) {
				emptyNote.hidden = shown > 0;
			}
		} );
	}

	wireRows();

	return {
		tree,
		add,
		remove,
		duplicate,
		copyTo,
		bulk,
		applyAnswer,
		sync,
		applyType,
		paintOrder,
		putRow,
		dropRow,
		toast,
		say: ( text ) => speak( text, 'polite' ),
		focusRow: ( uuid ) => tree.focusRow( rowId( uuid ) ),
		setApp( next ) {
			app = next;
		},
		destroy() {
			doc.removeEventListener( 'dragover', onOver );
			doc.removeEventListener( 'dragleave', onLeave );
			doc.removeEventListener( 'drop', onDrop );
			doc.removeEventListener( 'dragend', onEnd );
		},
	};
}
