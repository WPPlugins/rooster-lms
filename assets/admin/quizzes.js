/**
 * Rooster LMS → Quizzes (W2 cl3; CONTENT-LISTS-PLAN §3.4): the client side of Admin\Quizzes\QuizzesPage, on top of
 * the shared tree table (assets/ui/tree-table.js, window.roosterLmsTreeTable). Plain script, no library, one global
 * (`window.roosterLmsQuizzes`) and CommonJS for the tests.
 *
 * - Drag a quiz row (not a bank: a bank is never in a course) onto a course of the "Courses" panel, or onto another
 *   quiz's chip, to add it at the end of that course (R316); the row menu's "Add to course…" is the keyboard path.
 * - Remove a placement by its chip's ×, by dragging the chip off its quiz (onto the panel's drop-off zone or anywhere
 *   outside its row), or from the placement row's menu: what it touches is read first (R317 GET) and, when learners
 *   have progress or attempts in it, a confirmation names the counts; then R317 DELETE. Undo puts it back where it
 *   was (its section).
 * - Duplicate (R318) adds the draft copy's row; Trash and Restore remove the row; Publish and Move to draft change
 *   the status cell; bulk actions (R319) act on the selected quizzes, a bulk removal counting first (dry run).
 * - The filter selects apply as soon as they change; the panel's field filters its courses. Choosing a course loads
 *   the page with it (client brief 2026-10-27): the server lists that course's quizzes in the course's order.
 * - QD (owner 2026-10-20): a quiz's "Questions" row loads its questions (the designer's rows route). A question
 *   dragged inside its quiz, or by Alt+↑ / Alt+↓, saves the order (PATCH quizzes/{unit}/questions/order); dropped on
 *   another quiz's open Questions row it moves there at that place (POST …/copy with move), and the two quizzes'
 *   type counts follow. The tree keeps the Undo (the reverse step through the same saver). Enter or a double-click
 *   on a question opens the questions designer on it.
 * - Owner 2026-10-20: a question row's menu adds a question above or below it, the Questions row's menu one at the
 *   end, and a round "+" on the gap above each question row (hover, focus) one there: the types' menu, then POST
 *   quizzes/{unit}/questions with the place and `list: quizzes` (the designer's route: its versions, QuizSync); the
 *   answer's row goes in place, the quiz's counts follow, and the questions designer opens at the new question
 *   (`&added=`: its "Question added" with Undo there).
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}
	root.roosterLmsQuizzes = api;
	if ( root.document ) {
		if ( root.document.readyState === 'loading' ) {
			root.document.addEventListener( 'DOMContentLoaded', () =>
				api.init( root.document )
			);
		} else {
			api.init( root.document );
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	'use strict';

	const QUIZ_TYPE = 'application/x-rooster-quiz';
	const CHIP_TYPE = 'application/x-rooster-chip';

	/**
	 * Fills %s / %1$s placeholders.
	 *
	 * @param {string}        text Text.
	 * @param {Array<string>} args Values.
	 * @return {string} Text.
	 */
	function fill( text, args ) {
		let i = 0;
		return String( text || '' ).replace( /%(?:(\d+)\$)?s/g, ( m, n ) => {
			const v = n ? args[ Number( n ) - 1 ] : args[ i++ ];
			return v === undefined ? '' : String( v );
		} );
	}

	/**
	 * Whether a removal must be confirmed: learners have progress, or attempts were made.
	 *
	 * @param {Object} impact {learners, attempts}.
	 * @return {boolean} Confirm first.
	 */
	function needsConfirm( impact ) {
		return (
			Boolean( impact ) &&
			( Number( impact.learners ) > 0 || Number( impact.attempts ) > 0 )
		);
	}

	/**
	 * The units of selected tree rows (quiz and bank rows only: "q12" → 12).
	 *
	 * @param {Array<string>} ids Row IDs.
	 * @return {Array<number>} Units.
	 */
	function unitsOf( ids ) {
		return ( ids || [] )
			.map( ( id ) => /^q(\d+)$/.exec( String( id ) ) )
			.filter( Boolean )
			.map( ( m ) => Number( m[ 1 ] ) );
	}

	/**
	 * A REST request of the page.
	 *
	 * @param {Object} cfg    Config {rest, nonce, l10n}.
	 * @param {string} method Method.
	 * @param {string} path   Path under quiz-list/.
	 * @param {Object} [body] JSON body.
	 * @return {Promise<Object>} The answer; rejects with an Error carrying the server's message.
	 */
	function request( cfg, method, path, body ) {
		const options = {
			method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce, Accept: 'application/json' },
		};
		if ( body ) {
			options.headers[ 'Content-Type' ] = 'application/json';
			options.body = JSON.stringify( body );
		}
		// QD: an absolute URL (the questions designer's routes) is taken as it is.
		let url = /^https?:\/\//.test( path ) ? path : cfg.rest + path;
		// The answer (rows, messages) in the user's own language, not the site's (owner 2026-10-20).
		url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + '_locale=user';
		return root.fetch( url, options ).then(
			( res ) =>
				res
					.json()
					.catch( () => ( {} ) )
					.then( ( data ) => {
						if ( ! res.ok ) {
							const error = new Error(
								( data && data.message ) ||
									( cfg.l10n && cfg.l10n.noAnswer ) ||
									'Error'
							);
							error.code = data && data.code;
							error.reason =
								data && data.data
									? data.data.reason
									: undefined;
							throw error;
						}
						return data;
					} ),
			() => {
				throw new Error( ( cfg.l10n && cfg.l10n.noAnswer ) || 'Error' );
			}
		);
	}

	/**
	 * Wires one Quizzes page.
	 *
	 * @param {Element} host  The page body ([data-rl-quizzes]).
	 * @param {Object}  [opt] {tree: a controller (tests), confirm: fn(text) => Promise<boolean>, pick: fn(text) => Promise<number>,
	 *                        navigate: fn(url) (tests; default location.assign)}.
	 * @return {Object|null} The page's API.
	 */
	function mount( host, opt ) {
		const o = opt || {};
		let cfg;
		try {
			cfg = JSON.parse( host.getAttribute( 'data-rl-quizzes' ) || '{}' );
		} catch ( e ) {
			return null;
		}
		const l10n = cfg.l10n || {};
		const doc = host.ownerDocument;
		const treeEl = host.querySelector( '[data-rl-tree]' );
		const tt = root.roosterLmsTreeTable;
		const tree = o.tree || ( treeEl && tt ? tt.of( treeEl ) : null );
		if ( ! tree ) {
			return null;
		}
		const addDialog = doc.getElementById( 'rooster-lms-quiz-add' );
		const removeDialog = doc.getElementById( 'rooster-lms-quiz-remove' );
		let dragging = null; // {type: 'quiz'|'chip', unit, item}.

		const toast = ( text, more ) => tree.toast( text, more || {} );
		const fail = ( error ) =>
			toast( fill( l10n.failed, [ error && error.message ] ), {
				tone: 'error',
			} );
		const rowOf = ( unit ) => tree.row( 'q' + unit );
		const quizTitle = ( unit ) => {
			const tr = rowOf( unit );
			const label = tr && tr.querySelector( '[data-rl-tree-label]' );
			return label ? label.textContent.trim() : '';
		};
		const courseTitle = ( course ) => {
			const li = host.querySelector(
				'[data-rl-quiz-course="' + Number( course ) + '"]'
			);
			return li ? li.textContent.trim() : '';
		};

		/**
		 * Opens a dialog; resolves true when its confirm button closed it.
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

		function confirmRemoval( text ) {
			if ( typeof o.confirm === 'function' ) {
				return o.confirm( text );
			}
			const p =
				removeDialog &&
				removeDialog.querySelector( '[data-rl-quiz-remove-text]' );
			if ( p ) {
				p.textContent = text;
			}
			return ask( removeDialog );
		}

		/**
		 * Asks for a course ("Add to course…", bulk add and remove); resolves its ID or 0.
		 *
		 * @param {string} text Lead text.
		 * @return {Promise<number>} Course.
		 */
		function pickCourse( text ) {
			if ( typeof o.pick === 'function' ) {
				return o.pick( text );
			}
			const p =
				addDialog &&
				addDialog.querySelector( '[data-rl-quiz-add-text]' );
			const select =
				addDialog &&
				addDialog.querySelector( '[data-rl-quiz-add-course]' );
			if ( p ) {
				p.textContent = text;
			}
			return ask( addDialog ).then( ( ok ) =>
				ok && select ? Number( select.value ) || 0 : 0
			);
		}

		/**
		 * Puts a quiz's chips and placement rows as the server sent them.
		 *
		 * @param {Object} answer {unit, chips, rows}.
		 */
		function applyChips( answer ) {
			if ( ! answer || ! answer.unit ) {
				return;
			}
			const id = 'q' + answer.unit;
			const tr = tree.row( id );
			if ( ! tr ) {
				return;
			}
			const cell = tr.querySelector( 'td[data-col="courses"]' );
			if ( cell && typeof answer.chips === 'string' ) {
				cell.innerHTML = answer.chips; // Escaped by the server (QuizList::chips_html()).
				wireChips( cell );
			}
			// Only the placement rows (QD: the quiz's "Questions" row stays).
			const kids =
				tree.tree && tree.tree.children
					? tree.tree
							.children( id )
							.filter(
								( kid ) =>
									! tree.tree.get ||
									! tree.tree.get( kid ) ||
									tree.tree.get( kid ).kind === 'placement'
							)
					: [];
			kids.forEach( ( kid ) => tree.removeRow( kid ) );
			if ( Array.isArray( answer.rows ) && answer.rows.length ) {
				tree.addRows( answer.rows, id );
			}
		}

		/**
		 * Adds a quiz to a course (R316); Undo removes it again.
		 *
		 * @param {number}  unit      Quiz unit.
		 * @param {number}  course    Course.
		 * @param {number}  [section] Section (Undo of a removal).
		 * @param {boolean} [quiet]   No toast (Undo).
		 * @return {Promise<Object|null>} The answer.
		 */
		function add( unit, course, section, quiet ) {
			return request( cfg, 'POST', 'placements', {
				unit,
				course,
				section: section || 0,
			} ).then(
				( answer ) => {
					applyChips( answer );
					if ( ! quiet ) {
						toast(
							fill( l10n.added, [
								quizTitle( unit ),
								courseTitle( course ),
							] ),
							{
								tone: 'success',
								undo: () => removeNow( answer.item, true ),
							}
						);
					}
					return answer;
				},
				( error ) => {
					fail(
						error.reason === 'bank'
							? new Error( l10n.bankNoCourse )
							: error
					);
					return null;
				}
			);
		}

		/**
		 * Removes a placement without asking (R317 DELETE); Undo adds it back to its section.
		 *
		 * @param {number}  item  Item.
		 * @param {boolean} quiet No toast with Undo (an Undo itself).
		 * @return {Promise<Object|null>} The answer.
		 */
		function removeNow( item, quiet ) {
			return request( cfg, 'DELETE', 'placements/' + item ).then(
				( answer ) => {
					applyChips( answer );
					if ( ! quiet ) {
						toast(
							fill( l10n.removed, [
								quizTitle( answer.unit ),
								courseTitle( answer.course ),
							] ),
							{
								tone: 'success',
								undo: () =>
									add(
										answer.unit,
										answer.course,
										answer.section,
										true
									),
							}
						);
					}
					return answer;
				},
				( error ) => {
					fail( error );
					return null;
				}
			);
		}

		/**
		 * Removes a placement: reads what it touches (R317 GET), asks when learners have progress, then removes.
		 *
		 * @param {number} item Item.
		 * @return {Promise<Object|null>} The answer, or null (cancelled or failed).
		 */
		function remove( item ) {
			return request( cfg, 'GET', 'placements/' + item ).then(
				( impact ) => {
					if ( ! needsConfirm( impact ) ) {
						return removeNow( item, false );
					}
					const text = fill( l10n.impact, [
						impact.learners,
						impact.attempts,
						quizTitle( impact.unit ),
						courseTitle( impact.course ),
					] );
					return confirmRemoval( text ).then( ( ok ) =>
						ok ? removeNow( item, false ) : null
					);
				},
				( error ) => {
					fail( error );
					return null;
				}
			);
		}

		function duplicate( unit ) {
			return request( cfg, 'POST', unit + '/duplicate' ).then(
				( answer ) => {
					if ( Array.isArray( answer.rows ) && answer.rows.length ) {
						tree.addRows( answer.rows, '' );
						tree.focusRow( 'q' + answer.unit );
					}
					toast( fill( l10n.copied, [ answer.title ] ), {
						tone: 'success',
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
		 * A bulk action (R319) over units; add and remove ask for the course (and a removal counts first).
		 *
		 * @param {string}        action Action.
		 * @param {Array<number>} units  Units.
		 * @return {Promise<Object|null>} The answer.
		 */
		function bulk( action, units ) {
			if ( ! units.length ) {
				return Promise.resolve( null );
			}
			const run = ( course ) =>
				request( cfg, 'POST', 'bulk', {
					action,
					units,
					course: course || 0,
				} ).then( ( answer ) => {
					( answer.quizzes || [] ).forEach( applyChips );
					if ( action === 'trash' || action === 'restore' ) {
						units.forEach( ( u ) => {
							if (
								! ( answer.failed || [] ).some(
									( f ) => f.unit === u
								)
							) {
								tree.removeRow( 'q' + u );
							}
						} );
					}
					if ( action === 'publish' || action === 'draft' ) {
						units.forEach( ( u ) => {
							const tr = rowOf( u );
							const cell =
								tr &&
								tr.querySelector( 'td[data-col="status"]' );
							if (
								cell &&
								! ( answer.failed || [] ).some(
									( f ) => f.unit === u
								)
							) {
								cell.textContent =
									action === 'publish'
										? l10n.published
										: l10n.draft;
							}
						} );
					}
					const failed = ( answer.failed || [] ).length;
					toast(
						failed
							? fill( l10n.bulkPartly, [ answer.done, failed ] )
							: fill( l10n.bulkDone, [ answer.done ] ),
						{ tone: failed ? 'error' : 'success' }
					);
					return answer;
				}, fail );
			if ( action !== 'add' && action !== 'remove' ) {
				return run( 0 );
			}
			return pickCourse(
				fill( l10n.addText, [ String( units.length ) ] )
			).then( ( course ) => {
				if ( ! course ) {
					return null;
				}
				if ( action === 'add' ) {
					return run( course );
				}
				return request( cfg, 'POST', 'bulk', {
					action,
					units,
					course,
					dry_run: true,
				} ).then( ( count ) => {
					if ( ! needsConfirm( count ) ) {
						return run( course );
					}
					return confirmRemoval(
						fill( l10n.impactBulk, [
							count.learners,
							count.attempts,
							count.placements,
						] )
					).then( ( ok ) => ( ok ? run( course ) : null ) );
				}, fail );
			} );
		}

		// ── QD: questions inside the quizzes ──────────────────────────────────────

		/**
		 * The quiz unit of a "Questions" row ("g12" → 12).
		 *
		 * @param {string} id Row id.
		 * @return {number} Unit.
		 */
		const groupUnit = ( id ) => {
			const m = /^g(\d+)$/.exec( String( id || '' ) );
			return m ? Number( m[ 1 ] ) : 0;
		};
		const uuidOfRow = ( id ) => {
			const tr = tree.row( id );
			return tr ? tr.getAttribute( 'data-x-uuid' ) || '' : '';
		};

		/**
		 * Puts the type counts of quizzes into their rows (an answer's `counts`).
		 *
		 * @param {Array<Object>} counts [{unit, questions, types, points}].
		 */
		function applyCounts( counts ) {
			( counts || [] ).forEach( ( c ) => {
				const tr = rowOf( c.unit );
				if ( ! tr ) {
					return;
				}
				const types = tr.querySelector( 'td[data-col="types"]' );
				if ( types ) {
					types.innerHTML = c.types; // Escaped by the server (QuestionRows::types_html()).
					types.setAttribute(
						'data-sort',
						String( c.questions ).padStart( 6, '0' )
					);
				}
				const points = tr.querySelector( 'td[data-col="points"]' );
				if ( points ) {
					points.textContent = c.points;
				}
				const count = tr.querySelector( 'td[data-col="questions"]' );
				if ( count ) {
					count.textContent = String( c.questions );
				}
			} );
		}

		/**
		 * Saves a question's move (the tree's step): the order inside its quiz, or a move to another quiz at that
		 * place. One request per step.
		 *
		 * @param {Object} op The tree's move {id, kind, parent, from}.
		 * @return {Promise<Object>} The answer.
		 */
		function saveQuestionMove( op ) {
			const to = groupUnit( op.parent );
			const from = groupUnit( op.from && op.from.parent );
			const uuid = uuidOfRow( op.id );
			if ( ! to || ! from || ! uuid ) {
				return Promise.resolve( {} );
			}
			const sibs = tree.tree.children( op.parent ).map( uuidOfRow );
			const at = sibs.indexOf( uuid );
			const after = at > 0 ? sibs[ at - 1 ] : '';
			const before =
				at >= 0 && at < sibs.length - 1 ? sibs[ at + 1 ] : '';
			const base = String( cfg.questions || '' );
			if ( to === from ) {
				return request(
					cfg,
					'PATCH',
					base + from + '/questions/order',
					{ uuid, after, before }
				);
			}
			return request(
				cfg,
				'POST',
				base + from + '/questions/' + uuid + '/copy',
				{ to, move: true, after, before }
			).then( ( answer ) => {
				applyCounts( answer.counts );
				const tr = tree.row( op.id );
				if ( tr ) {
					tr.setAttribute( 'data-x-unit', String( to ) );
					const link = tr.querySelector( '[data-rl-tree-label] a' );
					const url = String(
						tr.getAttribute( 'data-x-designer' ) || ''
					).replace( /([?&]quiz=)\d+/, '$1' + to );
					if ( url ) {
						tr.setAttribute( 'data-x-designer', url );
						if ( link ) {
							link.setAttribute( 'href', url );
						}
					}
				}
				return answer;
			} );
		}

		if ( typeof tree.setSave === 'function' ) {
			tree.setSave( ( op ) =>
				op && op.op === 'move' && op.kind === 'question'
					? saveQuestionMove( op )
					: Promise.resolve( {} )
			);
		}

		// A double-click on a question opens the designer on it (Enter follows the title's link already).
		host.addEventListener( 'dblclick', ( e ) => {
			const tr =
				e.target.closest &&
				e.target.closest(
					'tr[data-rl-tree-row][data-kind="question"]'
				);
			const url = tr && tr.getAttribute( 'data-x-designer' );
			if ( url ) {
				e.preventDefault();
				root.location.assign( url );
			}
		} );

		// ── Drag and drop ────────────────────────────────────────────────────────

		function wireChips( scope ) {
			scope
				.querySelectorAll( '[data-rl-quiz-chip]' )
				.forEach( ( chip ) => {
					chip.setAttribute( 'draggable', 'true' );
				} );
		}

		function wireRows() {
			host.querySelectorAll(
				'tr[data-rl-tree-row][data-kind="quiz"]'
			).forEach( ( tr ) => {
				if ( tr.getAttribute( 'data-x-trash' ) !== '1' ) {
					tr.setAttribute( 'draggable', 'true' );
				}
			} );
			wireChips( host );
		}

		const dropoff = host.querySelector( '[data-rl-quiz-dropoff]' );

		host.addEventListener( 'dragstart', ( e ) => {
			const chip =
				e.target.closest && e.target.closest( '[data-rl-quiz-chip]' );
			if ( chip ) {
				dragging = {
					type: 'chip',
					item: Number( chip.getAttribute( 'data-rl-quiz-chip' ) ),
					unit: Number( chip.getAttribute( 'data-unit' ) ),
				};
				if ( e.dataTransfer ) {
					e.dataTransfer.setData(
						CHIP_TYPE,
						String( dragging.item )
					);
					e.dataTransfer.effectAllowed = 'move';
				}
				if ( dropoff ) {
					dropoff.hidden = false;
				}
				return;
			}
			const tr =
				e.target.closest &&
				e.target.closest( 'tr[data-rl-tree-row][data-kind="quiz"]' );
			if ( tr ) {
				dragging = {
					type: 'quiz',
					unit: Number( tr.getAttribute( 'data-x-unit' ) ),
				};
				if ( e.dataTransfer ) {
					e.dataTransfer.setData(
						QUIZ_TYPE,
						String( dragging.unit )
					);
					e.dataTransfer.effectAllowed = 'copy';
				}
				host.classList.add( 'is-dragging-quiz' );
				// The courses panel folded to the right (the admin chrome's side panel): it opens for the drop.
				const panels = root.roosterAdmin && root.roosterAdmin.panels;
				if ( panels && panels[ 'quizzes-courses' ] ) {
					panels[ 'quizzes-courses' ].open();
				}
			}
		} );

		const courseTarget = ( el ) =>
			el && el.closest
				? el.closest( '[data-rl-quiz-course], [data-rl-quiz-chip]' )
				: null;

		const onOver = ( e ) => {
			if ( ! dragging ) {
				return;
			}
			if ( dragging.type === 'quiz' && courseTarget( e.target ) ) {
				e.preventDefault();
				if ( e.dataTransfer ) {
					e.dataTransfer.dropEffect = 'copy';
				}
				courseTarget( e.target ).classList.add( 'is-drop-target' );
			} else if ( dragging.type === 'chip' ) {
				e.preventDefault(); // Anywhere off its own quiz removes it.
				if ( e.dataTransfer ) {
					e.dataTransfer.dropEffect = 'move';
				}
			}
		};
		const onLeave = ( e ) => {
			const t = courseTarget( e.target );
			if ( t ) {
				t.classList.remove( 'is-drop-target' );
			}
		};
		const onDrop = ( e ) => {
			if ( ! dragging ) {
				return;
			}
			const d = dragging;
			const target = courseTarget( e.target );
			if ( target ) {
				target.classList.remove( 'is-drop-target' );
			}
			if ( d.type === 'quiz' && target ) {
				e.preventDefault();
				const course = Number(
					target.getAttribute( 'data-rl-quiz-course' ) ||
						target.getAttribute( 'data-course' )
				);
				if ( course ) {
					add( d.unit, course );
				}
			} else if ( d.type === 'chip' ) {
				e.preventDefault();
				const own =
					e.target.closest &&
					e.target.closest( 'tr[data-rl-tree-row]' );
				const ownUnit =
					own && Number( own.getAttribute( 'data-x-unit' ) );
				if ( ownUnit !== d.unit ) {
					remove( d.item );
				}
			}
			dragging = null;
		};
		const onEnd = () => {
			dragging = null;
			host.classList.remove( 'is-dragging-quiz' );
			if ( dropoff ) {
				dropoff.hidden = true;
			}
			host.querySelectorAll( '.is-drop-target' ).forEach( ( el ) =>
				el.classList.remove( 'is-drop-target' )
			);
		};
		doc.addEventListener( 'dragover', onOver );
		doc.addEventListener( 'dragleave', onLeave );
		doc.addEventListener( 'drop', onDrop );
		doc.addEventListener( 'dragend', onEnd );

		// ── Clicks, the row menu, bulk, filters ───────────────────────────────────

		host.addEventListener( 'click', ( e ) => {
			const x =
				e.target.closest &&
				e.target.closest( '[data-rl-quiz-chip-remove]' );
			if ( x ) {
				e.preventDefault();
				e.stopPropagation();
				remove(
					Number( x.getAttribute( 'data-rl-quiz-chip-remove' ) )
				);
				return;
			}
			const b =
				e.target.closest && e.target.closest( '[data-rl-quiz-bulk]' );
			if ( b ) {
				e.preventDefault();
				bulk(
					b.getAttribute( 'data-rl-quiz-bulk' ),
					unitsOf( tree.selected() )
				);
			}
		} );

		// A quiz row's "Add to course" button (owner 2026-10-26): the picker the row menu's item opens.
		host.addEventListener( 'click', ( e ) => {
			const button =
				e.target.closest && e.target.closest( '[data-rl-quiz-add]' );
			if ( ! button ) {
				return;
			}
			e.preventDefault();
			const unit = Number( button.getAttribute( 'data-rl-quiz-add' ) );
			pickCourse( fill( l10n.addText, [ quizTitle( unit ) ] ) ).then(
				( course ) => ( course ? add( unit, course ) : null )
			);
		} );

		const target = treeEl || host;
		target.addEventListener( 'rl-tree:action', ( e ) => {
			const d = e.detail || {};
			const el = d.element || tree.row( d.id );
			const unit = Number( el && el.getAttribute( 'data-x-unit' ) );
			switch ( d.action ) {
				case 'add-to-course':
					pickCourse(
						fill( l10n.addText, [ quizTitle( unit ) ] )
					).then( ( course ) =>
						course ? add( unit, course ) : null
					);
					break;
				case 'duplicate':
					duplicate( unit );
					break;
				case 'trash':
				case 'restore':
					bulk( d.action, [ unit ] );
					break;
				case 'remove-placement':
					remove( Number( el && el.getAttribute( 'data-x-item' ) ) );
					break;
				// Owner 2026-10-20: one question's preview (R396, the question-preview script).
				case 'preview': {
					const preview =
						root.roosterLms && root.roosterLms.questionPreview;
					if ( preview ) {
						preview.open( {
							unit,
							uuid: String(
								( el && el.getAttribute( 'data-x-uuid' ) ) || ''
							),
							title: (
								( el &&
									el.querySelector(
										'[data-rl-tree-label]'
									) ) || {
									textContent: '',
								}
							).textContent.trim(),
						} );
					}
					break;
				}
				// Owner 2026-10-20: a question above / below this one, or at the end of the quiz.
				case 'add-above':
				case 'add-below':
				case 'add-question':
					openTypes(
						( el && el.querySelector( '[data-rl-tree-menu]' ) ) ||
							el,
						placeOf(
							d.id,
							{
								'add-above': 'above',
								'add-below': 'below',
								'add-question': 'end',
							}[ d.action ]
						)
					);
					break;
			}
		} );
		target.addEventListener( 'rl-tree:children', () => {
			wireRows();
			decorate();
		} );

		host.querySelectorAll( '[data-rl-quiz-autosubmit]' ).forEach(
			( select ) =>
				select.addEventListener( 'change', () => {
					if ( select.form ) {
						select.form.submit();
					}
				} )
		);
		const courseFilter = host.querySelector(
			'[data-rl-quiz-course-filter]'
		);
		if ( courseFilter && tt && tt.matches && tt.fold ) {
			courseFilter.addEventListener( 'input', () => {
				const q = courseFilter.value;
				host.querySelectorAll( '[data-rl-quiz-course]' ).forEach(
					( li ) => {
						li.hidden =
							q !== '' &&
							! tt.matches(
								tt.fold( q ),
								tt.fold( li.textContent )
							);
					}
				);
			} );
		}

		// ── Questions added above, below or at the end (owner 2026-10-20) ─────────

		const navigate =
			typeof o.navigate === 'function'
				? o.navigate
				: ( url ) => root.location.assign( url );

		// Client brief 2026-10-27 (item 3): with the view loaded whole the bar answers in the browser, but a course's
		// order is the server's (QuizList::in_course_order()): choosing a course loads the page with it.
		const courseSelect = host.querySelector(
			'form[data-rl-quiz-filters][data-rl-local="1"] select[name="course"]'
		);
		if ( courseSelect ) {
			courseSelect.addEventListener( 'change', () => {
				const url = new URL( root.location.href );
				url.searchParams.delete( 'paged' );
				if ( courseSelect.value ) {
					url.searchParams.set( 'course', courseSelect.value );
				} else {
					url.searchParams.delete( 'course' );
				}
				navigate( url.toString() );
			} );
		}
		const typesMenu = doc.querySelector( '[data-rl-qd-types]' );
		let typesFor = null; // {unit, where, survey, button}.

		/**
		 * Where "+" above a question row or the row menu's entries add: {after: uuid} | {position: 1} | {} (the end).
		 *
		 * @param {string} id    A question row ('n<unit>-<uuid>') or a Questions row ('g<unit>').
		 * @param {string} which 'above' | 'below' | 'end'.
		 * @return {Object|null} {unit, where, survey}.
		 */
		function placeOf( id, which ) {
			const tr = tree.row( id );
			const unit =
				groupUnit( id ) ||
				Number( tr && tr.getAttribute( 'data-x-unit' ) );
			if ( ! unit ) {
				return null;
			}
			const quiz = rowOf( unit );
			const survey = !! (
				quiz && '1' === quiz.getAttribute( 'data-x-survey' )
			);
			if ( 'end' === which ) {
				return { unit, where: {}, survey };
			}
			const uuid = uuidOfRow( id );
			if ( 'below' === which ) {
				return { unit, where: { after: uuid }, survey };
			}
			const sibs =
				tree.tree && tree.tree.children
					? tree.tree.children( 'g' + unit )
					: [];
			const at = sibs.indexOf( id );
			return {
				unit,
				where:
					at > 0
						? { after: uuidOfRow( sibs[ at - 1 ] ) }
						: { position: 1 },
				survey,
			};
		}

		function closeTypes( focusBack ) {
			if ( typesMenu && ! typesMenu.hidden ) {
				typesMenu.hidden = true;
				if ( typesFor && typesFor.button ) {
					typesFor.button.setAttribute( 'aria-expanded', 'false' );
					if ( focusBack && typesFor.button.focus ) {
						typesFor.button.focus();
					}
				}
			}
			typesFor = null;
		}

		/**
		 * Opens the types' menu under a button for a place (the rating only in a survey).
		 *
		 * @param {Element} button The "+" or the row's ⋯.
		 * @param {Object}  place  placeOf().
		 */
		function openTypes( button, place ) {
			if ( ! typesMenu || ! place ) {
				return;
			}
			if ( typesMenu.parentNode !== doc.body ) {
				doc.body.appendChild( typesMenu ); // Fixed in the viewport, above every card.
			}
			typesFor = Object.assign( {}, place, { button } );
			typesMenu
				.querySelectorAll( '[data-rl-qd-type]' )
				.forEach( ( b ) => {
					b.hidden =
						'rating' === b.getAttribute( 'data-rl-qd-type' ) &&
						! place.survey;
				} );
			typesMenu.hidden = false;
			const rect = button.getBoundingClientRect();
			typesMenu.style.position = 'fixed';
			// Above the button when the menu does not fit below it (owner 2026-10-24; the kit menu's rule,
			// src/admin/kit/menu.js placeMenu() with flipY): the side with the room, scrolling inside when neither has it.
			const vh = root.innerHeight || 768;
			const height = typesMenu.offsetHeight || 280;
			let top = rect.bottom + 4;
			typesMenu.style.maxHeight = '';
			typesMenu.style.overflowY = '';
			if ( top + height > vh - 8 ) {
				const below = vh - 8 - top;
				const above = rect.top - 4 - 8;
				if ( height <= above || above > below ) {
					const fit = Math.min( height, above );
					top = rect.top - 4 - fit;
					if ( fit < height ) {
						typesMenu.style.maxHeight = fit + 'px';
						typesMenu.style.overflowY = 'auto';
					}
				} else {
					typesMenu.style.maxHeight = below + 'px';
					typesMenu.style.overflowY = 'auto';
				}
			}
			typesMenu.style.top = Math.round( top ) + 'px';
			typesMenu.style.left =
				Math.round(
					Math.max(
						8,
						Math.min(
							rect.left,
							( root.innerWidth || 1024 ) -
								( typesMenu.offsetWidth || 280 ) -
								8
						)
					)
				) + 'px';
			button.setAttribute( 'aria-expanded', 'true' );
			const first = typesMenu.querySelector(
				'[data-rl-qd-type]:not([hidden])'
			);
			if ( first ) {
				first.focus();
			}
		}

		/**
		 * Adds a question of a type at a place; its row goes in place (when the quiz's questions are open), the
		 * quiz's counts follow, then the designer opens at it.
		 *
		 * @param {Object} place placeOf().
		 * @param {string} type  Type slug.
		 * @return {Promise<Object|null>} The answer.
		 */
		function addQuestion( place, type ) {
			const base = String( cfg.questions || '' );
			return request(
				cfg,
				'POST',
				base + place.unit + '/questions',
				Object.assign( { type, list: 'quizzes' }, place.where )
			).then(
				( answer ) => {
					applyCounts( answer.counts );
					const row = answer.list_row;
					const group = 'g' + place.unit;
					const node =
						tree.tree && tree.tree.get
							? tree.tree.get( group )
							: null;
					if ( row && node && node.loaded ) {
						tree.addRows( [ row ], group );
						const order = Array.isArray( answer.order )
							? answer.order
							: [];
						const uuid = String( ( row.data || {} ).uuid || '' );
						const index = order.indexOf( uuid );
						if (
							index >= 0 &&
							tree.tree.children( group )[ index ] !== row.id
						) {
							tree.tree.move( row.id, group, index );
							tree.sync();
						}
						decorate();
					}
					toast( l10n.questionNew || '', { tone: 'success' } );
					const url = String( ( row && row.href ) || '' );
					if ( url && answer.question ) {
						navigate(
							url +
								( url.indexOf( '?' ) === -1 ? '?' : '&' ) +
								'added=' +
								encodeURIComponent( answer.question.uuid )
						);
					}
					return answer;
				},
				( error ) => {
					fail( error );
					return null;
				}
			);
		}

		/**
		 * The round "+" on the gap above each question row (shown on hover and focus; the row menu is the keyboard
		 * path).
		 */
		function decorate() {
			host.querySelectorAll(
				'tr[data-rl-tree-row][data-kind="question"]'
			).forEach( ( tr ) => {
				if ( tr.querySelector( '[data-rl-qd-insert]' ) ) {
					return;
				}
				const label = tr.querySelector( '[data-rl-tree-label]' );
				const cell = label && label.closest( 'td' );
				if ( ! cell ) {
					return;
				}
				const plus = doc.createElement( 'button' );
				plus.type = 'button';
				plus.className = 'rooster-lms-qd-insert';
				plus.setAttribute( 'data-rl-qd-insert', 'above' );
				plus.setAttribute( 'aria-haspopup', 'menu' );
				plus.setAttribute( 'aria-expanded', 'false' );
				plus.setAttribute(
					'aria-label',
					fill( l10n.insertAbove || '%s', [
						label.textContent.trim(),
					] )
				);
				plus.tabIndex = -1;
				plus.textContent = '+';
				cell.classList.add( 'has-qd-insert' );
				cell.appendChild( plus );
			} );
		}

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
				placeOf( tr ? tr.getAttribute( 'data-id' ) : '', 'above' )
			);
		} );
		const onTypesClick = ( e ) => {
			const type =
				e.target.closest && e.target.closest( '[data-rl-qd-type]' );
			if ( type && typesFor && typesMenu && typesMenu.contains( type ) ) {
				e.preventDefault();
				const place = typesFor;
				closeTypes( false );
				addQuestion( place, type.getAttribute( 'data-rl-qd-type' ) );
				return;
			}
			if (
				typesMenu &&
				! typesMenu.hidden &&
				! typesMenu.contains( e.target ) &&
				! ( typesFor && typesFor.button === e.target )
			) {
				closeTypes( false );
			}
		};
		doc.addEventListener( 'click', onTypesClick );
		if ( typesMenu ) {
			typesMenu.addEventListener( 'keydown', ( e ) => {
				const items = Array.from(
					typesMenu.querySelectorAll(
						'[data-rl-qd-type]:not([hidden])'
					)
				);
				const at = items.indexOf( doc.activeElement );
				if ( 'Escape' === e.key ) {
					e.preventDefault();
					closeTypes( true );
				} else if ( 'ArrowDown' === e.key && items.length ) {
					e.preventDefault();
					items[ ( at + 1 ) % items.length ].focus();
				} else if ( 'ArrowUp' === e.key && items.length ) {
					e.preventDefault();
					items[ ( at - 1 + items.length ) % items.length ].focus();
				}
			} );
		}
		const onResize = () => closeTypes( false );
		root.addEventListener( 'resize', onResize );

		wireRows();
		decorate();

		return {
			add,
			addQuestion,
			placeOf,
			openTypes,
			decorate,
			remove,
			removeNow,
			duplicate,
			bulk,
			applyChips,
			applyCounts,
			saveQuestionMove,
			destroy() {
				doc.removeEventListener( 'click', onTypesClick );
				root.removeEventListener( 'resize', onResize );
				doc.removeEventListener( 'dragover', onOver );
				doc.removeEventListener( 'dragleave', onLeave );
				doc.removeEventListener( 'drop', onDrop );
				doc.removeEventListener( 'dragend', onEnd );
			},
		};
	}

	function init( doc ) {
		const host = doc.querySelector( '[data-rl-quizzes]' );
		return host ? mount( host ) : null;
	}

	return { init, mount, fill, needsConfirm, unitsOf, request };
} );
