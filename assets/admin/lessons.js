/**
 * Rooster LMS → Lessons (W2 cl2, design/CONTENT-LISTS-PLAN.md §3.3): the glue between the tree table
 * (assets/ui/tree-table.js) and the page's own parts.
 *
 * - Drag and drop (Pointer Events, no library): a lesson's "Add to course" button (its grip) onto a course of the side
 *   panel, or onto any course chip, adds the lesson there; a chip dragged onto another course moves the lesson; a chip
 *   released outside its lesson's row removes it. Escape cancels. While something is dragged every course of the panel
 *   says what a drop there does (W2 ed 6: "Drop to add" / "Drop to move", "Already in this course", the lock's reason).
 *   Dragging is never required: a plain click (or Enter) on "Add to course" opens a small searchable course picker
 *   under it (the panel's courses; W2 ed 6), the chip's × removes, the row menu adds, moves and removes.
 * - A remove or a move first asks, naming the learners with progress and what happens to it (R310), and keeps an
 *   Undo in the dialog until it closes, then a short toast names the course. An add shows a toast with Undo.
 * - The panel's three-step hint can be dismissed for good (ui_prefs `hints`, R-ui-prefs; W2 ed 6).
 * - The row menu (rl-tree:action): add / move / remove a course, a material (R111), the lesson's media (R220 and
 *   R225), a live activity, duplicate (R313, then "Add the copy to …"), trash; on a placement: move, remove; on a
 *   component: remove it.
 * - Bulk (the tree table's selection): add to / remove from a course, publish, back to draft, trash, restore (R314).
 * - The components row loads its rows from R308 (the tree table's loadChildren).
 *
 * Plain script, one global `window.roosterLmsLessons` (module.exports under Jest: the pure helpers and mount()).
 */

/* global FormData */

( function ( root, factory ) {
	const api = factory( root );
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}
	root.roosterLmsLessons = api;
	if ( root.document ) {
		const go = () => api.mount( root.document );
		// Before the tree table's own DOMContentLoaded wiring, so the table is created with our loader.
		go();
		if ( root.document.readyState === 'loading' ) {
			root.document.addEventListener( 'DOMContentLoaded', go );
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	/** Pixels a pointer moves before a drag starts. */
	const SLOP = 4;

	/**
	 * Fills %s / %1$s placeholders.
	 *
	 * @param {string}        text   Text.
	 * @param {Array<string>} values Values.
	 * @return {string} Text.
	 */
	function fill( text, values ) {
		let i = 0;
		return String( text || '' ).replace( /%(?:(\d+)\$)?s/g, ( m, n ) => {
			const v = n ? values[ Number( n ) - 1 ] : values[ i++ ];
			return v === undefined ? '' : String( v );
		} );
	}

	/**
	 * The drop target under an element: a course of the panel or a course chip.
	 *
	 * @param {Element|null} el Element under the pointer.
	 * @return {Object|null} {type: 'course'|'chip', course, title, locked, unit?, item?, el}.
	 */
	function dropTarget( el ) {
		if ( ! el || ! el.closest ) {
			return null;
		}
		const course = el.closest( '[data-rl-course-drop]' );
		if ( course ) {
			return {
				type: 'course',
				course: Number( course.getAttribute( 'data-course' ) ),
				title: course.getAttribute( 'data-title' ) || '',
				locked: course.getAttribute( 'data-locked' ) === '1',
				el: course,
			};
		}
		const chip = el.closest( '[data-rl-chip]' );
		if ( chip ) {
			return {
				type: 'chip',
				course: Number( chip.getAttribute( 'data-course' ) ),
				title: chip.getAttribute( 'data-course-title' ) || '',
				locked: false,
				unit: Number( chip.getAttribute( 'data-unit' ) ),
				item: Number( chip.getAttribute( 'data-item' ) ),
				el: chip,
			};
		}
		return null;
	}

	/**
	 * What a drop does.
	 *
	 * @param {Object}      source {type: 'lesson'|'chip', unit, courses: number[], item?, course?, row?: Element}.
	 * @param {Object|null} target dropTarget().
	 * @param {boolean}     inRow  Whether the pointer is over the source's own lesson row.
	 * @return {Object} {op: 'add'|'move'|'remove'|'none', course?, item?, reason?}.
	 */
	function decide( source, target, inRow ) {
		const courses = ( source.courses || [] ).map( Number );
		if ( source.type === 'lesson' ) {
			if ( ! target ) {
				return { op: 'none', reason: 'nowhere' };
			}
			if ( courses.indexOf( target.course ) !== -1 ) {
				return { op: 'none', reason: 'already', course: target.course };
			}
			if ( target.locked ) {
				return { op: 'none', reason: 'locked', course: target.course };
			}
			return { op: 'add', course: target.course };
		}
		if ( ! target ) {
			return inRow
				? { op: 'none', reason: 'same' }
				: { op: 'remove', item: source.item };
		}
		if ( target.course === source.course ) {
			return { op: 'none', reason: 'same' };
		}
		if ( courses.indexOf( target.course ) !== -1 ) {
			return { op: 'none', reason: 'already', course: target.course };
		}
		if ( target.locked ) {
			return { op: 'none', reason: 'locked', course: target.course };
		}
		return { op: 'move', item: source.item, course: target.course };
	}

	/**
	 * W2 ed 6: what a course of the panel shows while a lesson or a chip is dragged: "ok" (a drop adds or moves the
	 * lesson there), "already" (the lesson is in it, or it is the chip's own course) or "locked" (the user may not
	 * change its lessons).
	 *
	 * @param {Object} source decide()'s source.
	 * @param {Object} target {course, locked}.
	 * @return {string} ok | already | locked.
	 */
	function panelState( source, target ) {
		const what = decide( source, target, false );
		if ( what.op !== 'none' ) {
			return 'ok';
		}
		return what.reason === 'locked' ? 'locked' : 'already';
	}

	/**
	 * The unit of a tree row ID: "k3-l12" → 12; "k3-l12-parts" → 12; "k3-l12-i40" → 12.
	 *
	 * @param {string} id Row ID.
	 * @return {number} Unit (0 = none).
	 */
	function unitOfRow( id ) {
		const m = /(?:^|-)l(\d+)(?:-|$)/.exec( String( id ) );
		return m ? Number( m[ 1 ] ) : 0;
	}

	/**
	 * Distinct units of selected row IDs (a lesson shown under two categories counts once).
	 *
	 * @param {Array<string>} ids Row IDs.
	 * @return {Array<number>} Units.
	 */
	function unitsOf( ids ) {
		const out = [];
		( ids || [] ).forEach( ( id ) => {
			if ( /-l\d+$/.test( String( id ) ) ) {
				const u = unitOfRow( id );
				if ( u && out.indexOf( u ) === -1 ) {
					out.push( u );
				}
			}
		} );
		return out;
	}

	/**
	 * The media source of a link.
	 *
	 * @param {string} url URL.
	 * @return {string} youtube | vimeo | external.
	 */
	function sourceOf( url ) {
		if (
			/(^|\.)(youtube\.com|youtu\.be|youtube-nocookie\.com)$/i.test(
				hostOf( url )
			)
		) {
			return 'youtube';
		}
		if ( /(^|\.)vimeo\.com$/i.test( hostOf( url ) ) ) {
			return 'vimeo';
		}
		return 'external';
	}

	function hostOf( url ) {
		const m = /^https?:\/\/([^/?#:]+)/i.exec( String( url || '' ) );
		return m ? m[ 1 ] : '';
	}

	/**
	 * A route's URL under the REST root, plain permalinks included (`index.php?rest_route=/…/`): the route's own query
	 * (`impact?course=7`) and `lang` join the root's query with "&".
	 *
	 * @param {string} rest Root ending in "/" (rest_url( 'rooster-lms/v1/' )).
	 * @param {string} path Route below it, maybe with a query.
	 * @param {string} lang Content language ('' = none).
	 * @return {string} URL.
	 */
	function restUrl( rest, path, lang ) {
		const parts = String( path || '' ).split( '?' );
		const query = [];
		if ( parts[ 1 ] ) {
			query.push( parts[ 1 ] );
		}
		if ( lang ) {
			query.push( 'lang=' + encodeURIComponent( lang ) );
		}
		// The answer (rows, messages) in the user's own language, not the site's (owner 2026-10-20).
		query.push( '_locale=user' );
		const base = String( rest || '' ) + parts[ 0 ];
		return (
			base +
			( base.indexOf( '?' ) === -1 ? '?' : '&' ) +
			query.join( '&' )
		);
	}

	/**
	 * Case- and accent-insensitive text for the panel's filter and the course picker, as the tree table's search folds
	 * it (W2 ed 8): accents and the Greek tonos and dialytika dropped, lower case, final sigma as sigma, white space
	 * collapsed ("Θορύβου" → "θορυβου").
	 *
	 * @param {string} text Text.
	 * @return {string} Folded.
	 */
	function fold( text ) {
		return String( text || '' )
			.normalize( 'NFD' )
			.replace( /[̀-ͯ]/g, '' )
			.toLowerCase()
			.replace( /ς/g, 'σ' )
			.replace( /\s+/g, ' ' )
			.trim();
	}

	/**
	 * Whether every word of a search occurs in a text, both folded (the tree table's rule; W2 ed 8).
	 *
	 * @param {string} text  Text.
	 * @param {string} query Search ('' matches everything).
	 * @return {boolean} Match.
	 */
	function matches( text, query ) {
		const q = fold( query );
		const t = fold( text );
		return (
			! q || q.split( ' ' ).every( ( word ) => t.indexOf( word ) !== -1 )
		);
	}

	/**
	 * Wires the page in a document (once).
	 *
	 * @param {Document} doc Document.
	 * @return {Object|null} Page controller (tests), or null without the page.
	 */
	function mount( doc ) {
		const page = doc.querySelector( '[data-rl-lessons]' );
		if ( ! page ) {
			return null;
		}
		if ( page.rlLessons ) {
			return page.rlLessons;
		}
		const win = doc.defaultView || root;
		let cfg = {};
		try {
			cfg = JSON.parse( page.getAttribute( 'data-rl-lessons' ) || '{}' );
		} catch ( e ) {
			cfg = {};
		}
		const t = cfg.l10n || {};
		const treeEl = page.querySelector( '[data-rl-tree]' );
		const lib = win.roosterLmsTreeTable;
		const tree =
			treeEl && lib
				? lib.of( treeEl, { loadChildren: loadParts } )
				: null;

		// ── Network ──────────────────────────────────────────────────────────

		function api( path, options ) {
			const o = options || {};
			const init = {
				method: o.method || 'GET',
				credentials: 'same-origin',
				headers: {
					Accept: 'application/json',
					'X-WP-Nonce': cfg.nonce || '',
				},
			};
			if ( o.form ) {
				init.body = o.form;
			} else if ( o.body ) {
				init.headers[ 'Content-Type' ] = 'application/json';
				init.body = JSON.stringify( o.body );
			}
			const url = restUrl( cfg.rest, path, cfg.lang );
			return win
				.fetch( url, init )
				.catch( () => {
					throw new Error( t.noAnswer || '' );
				} )
				.then( ( res ) =>
					res
						.json()
						.catch( () => ( {} ) )
						.then( ( body ) => {
							if ( ! res.ok ) {
								const error = new Error(
									( body && body.message ) || t.noAnswer || ''
								);
								error.code = body && body.code;
								error.data = body && body.data;
								throw error;
							}
							return body;
						} )
				);
		}

		function toast( text, more ) {
			if ( tree ) {
				return tree.toast( text, more );
			}
			return null;
		}

		function say( text ) {
			if ( tree ) {
				tree.announce( text );
			}
		}

		function failed( error ) {
			toast( fill( t.notSaved, [ error && error.message ] ), {
				tone: 'error',
			} );
		}

		// ── Rows ─────────────────────────────────────────────────────────────

		/**
		 * Every row element of a lesson (one per category it is filed in).
		 * @param unit
		 */
		function lessonRows( unit ) {
			return Array.from(
				page.querySelectorAll(
					'tr[data-kind="lesson"][data-x-unit="' +
						Number( unit ) +
						'"]'
				)
			);
		}

		/**
		 * The courses a lesson is in, read from its chips.
		 * @param unit
		 */
		function coursesOf( unit ) {
			const row = lessonRows( unit )[ 0 ];
			return row
				? Array.from( row.querySelectorAll( '[data-rl-chip]' ) ).map(
						( c ) => Number( c.getAttribute( 'data-course' ) )
				  )
				: [];
		}

		function chipsOf( unit ) {
			const row = lessonRows( unit )[ 0 ];
			return row
				? Array.from( row.querySelectorAll( '[data-rl-chip]' ) )
				: [];
		}

		function titleOf( unit ) {
			const row = lessonRows( unit )[ 0 ];
			const box = row && row.querySelector( '[data-rl-chips]' );
			return ( box && box.getAttribute( 'data-title' ) ) || '';
		}

		/**
		 * Redraws a lesson after a change: the chips and learners cells and its placement rows, in every row of it.
		 *
		 * @param {Object} lesson R309–R312's lesson payload.
		 */
		function patch( lesson ) {
			if ( ! lesson || ! lesson.unit ) {
				return;
			}
			lessonRows( lesson.unit ).forEach( ( tr ) => {
				const id = tr.getAttribute( 'data-id' );
				const chips = tr.querySelector( 'td[data-col="courses"]' );
				if ( chips && typeof lesson.chips === 'string' ) {
					chips.innerHTML = lesson.chips; // Markup the server passed through wp_kses (Kses::admin()).
				}
				const learners = tr.querySelector( 'td[data-col="learners"]' );
				if ( learners && typeof lesson.learners === 'string' ) {
					learners.innerHTML = lesson.learners; // Escaped by the server (LessonRows::learners_html()).
				}
				if ( ! tree ) {
					return;
				}
				tree.tree
					.children( id )
					.filter( ( c ) => /-i\d+$/.test( c ) )
					.forEach( ( c ) => tree.removeRow( c ) );
				const rows = ( lesson.placements || [] ).map( ( r ) =>
					Object.assign( {}, r, {
						id: String( r.id ).replace( '{parent}', id ),
						parent: id,
					} )
				);
				if ( rows.length ) {
					tree.addRows( rows, id );
				}
			} );
		}

		// The admin chrome kit's markup for scripts (rooster-admin 0.54.0) on a chrome screen; absent elsewhere. Asked
		// when needed: the chrome's script may run after this one.
		function kitUi() {
			return ( win.roosterAdmin && win.roosterAdmin.ui ) || null;
		}

		// The tip's attribute: the chrome's (data-ra-tip) on a chrome screen, tip.js's elsewhere (LessonsPage::panel_item()).
		function tipAttr() {
			return kitUi() ? 'data-ra-tip' : 'data-rl-tip';
		}

		// ── Dialogs ──────────────────────────────────────────────────────────

		function dialog( id ) {
			return doc.getElementById( id );
		}

		function show( d ) {
			if ( ! d ) {
				return;
			}
			const err = d.querySelector( '[data-rl-dialog-error]' );
			if ( err ) {
				err.hidden = true;
				err.textContent = '';
			}
			if ( typeof d.showModal === 'function' ) {
				if ( ! d.open ) {
					d.showModal();
				}
			} else {
				d.setAttribute( 'open', '' );
			}
		}

		function hide( d ) {
			if ( ! d ) {
				return;
			}
			if ( typeof d.close === 'function' && d.open ) {
				d.close();
			} else {
				d.removeAttribute( 'open' );
			}
		}

		function dialogError( d, error ) {
			const err = d && d.querySelector( '[data-rl-dialog-error]' );
			if ( err ) {
				err.textContent =
					( error && error.message ) || t.noAnswer || '';
				err.hidden = false;
			} else {
				failed( error );
			}
		}

		/**
		 * The course picker: resolves {course, from} or null (cancelled).
		 *
		 * @param {Object} o {title, from?: [{item, title}], exclude?: number[], label?, note?: boolean}.
		 * @return {Promise<Object|null>} Choice.
		 */
		function pick( o ) {
			const d = dialog( 'rooster-lms-lessons-pick' );
			if ( ! d ) {
				return Promise.resolve( null );
			}
			d.querySelector( '[data-rl-dialog-title]' ).textContent =
				o.title || '';
			const fromRow = d.querySelector( '[data-rl-pick-from-row]' );
			const from = d.querySelector( '[data-rl-pick-from]' );
			const courseRow = d.querySelector( '[data-rl-pick-course-row]' );
			const select = d.querySelector( '[data-rl-pick-course]' );
			const note = d.querySelector( '[data-rl-pick-note]' );
			from.textContent = '';
			( o.from || [] ).forEach( ( f ) => {
				const opt = doc.createElement( 'option' );
				opt.value = String( f.item );
				opt.textContent = f.title;
				from.appendChild( opt );
			} );
			fromRow.hidden = ! ( o.from && o.from.length > 1 );
			courseRow.hidden = o.course === false;
			if ( note ) {
				note.hidden = o.note === false;
			}
			Array.from( select.options ).forEach( ( opt ) => {
				opt.hidden =
					opt.value !== '0' &&
					( o.exclude || [] ).indexOf( Number( opt.value ) ) !== -1;
				opt.disabled = opt.hidden;
			} );
			select.value = '0';
			show( d );
			return new Promise( ( resolve ) => {
				const done = () => {
					d.removeEventListener( 'close', done );
					if ( d.returnValue !== 'confirm' ) {
						resolve( null );
						return;
					}
					const course = Number( select.value );
					if ( o.course !== false && ! course ) {
						toast( t.pickCourse, { tone: 'error' } );
						resolve( null );
						return;
					}
					resolve( {
						course,
						from:
							Number( from.value ) ||
							( o.from && o.from[ 0 ] ? o.from[ 0 ].item : 0 ),
					} );
				};
				d.returnValue = '';
				d.addEventListener( 'close', done );
			} );
		}

		/**
		 * The confirmation: shows the text (or loads it), runs `act` on OK, then shows its message with Undo until
		 * the dialog closes.
		 *
		 * @param {Object} o {title, text?, load?: () => Promise<string>, ok, act: () => Promise<{message, undo?}>, tone?}.
		 * @return {Promise<boolean>} Whether `act` ran.
		 */
		function confirmStep( o ) {
			const d = dialog( 'rooster-lms-lessons-confirm' );
			if ( ! d ) {
				return Promise.resolve( false );
			}
			const title = d.querySelector( '[data-rl-dialog-title]' );
			const text = d.querySelector( '[data-rl-confirm-text]' );
			const doneEl = d.querySelector( '[data-rl-confirm-done]' );
			const ok = d.querySelector( '[data-rl-dialog-ok]' );
			const undo = d.querySelector( '[data-rl-dialog-undo]' );
			const cancel = d.querySelector( '[data-rl-dialog-cancel]' );
			title.textContent = o.title || '';
			text.textContent = o.text || t.checking || '';
			doneEl.hidden = true;
			doneEl.textContent = '';
			undo.hidden = true;
			ok.hidden = false;
			ok.disabled = Boolean( o.load );
			ok.textContent = o.ok || t.confirm || '';
			cancel.textContent = t.cancel || '';
			show( d );
			let ran = false;
			let undoFn = null;
			if ( o.load ) {
				o.load()
					.then( ( s ) => {
						text.textContent = s;
						ok.disabled = false;
					} )
					.catch( ( error ) => {
						dialogError( d, error );
					} );
			}
			return new Promise( ( resolve ) => {
				const onOk = () => {
					ok.disabled = true;
					o.act()
						.then( ( result ) => {
							ran = true;
							ok.hidden = true;
							doneEl.textContent =
								( result && result.message ) || '';
							doneEl.hidden = false;
							say( doneEl.textContent );
							cancel.textContent = t.close || '';
							undoFn =
								result && typeof result.undo === 'function'
									? result.undo
									: null;
							undo.hidden = ! undoFn;
							( undoFn ? undo : cancel ).focus();
						} )
						.catch( ( error ) => {
							ok.disabled = false;
							dialogError( d, error );
						} );
				};
				const onUndo = () => {
					if ( ! undoFn ) {
						return;
					}
					const fn = undoFn;
					undoFn = null;
					undo.disabled = true;
					fn()
						.then( ( message ) => {
							doneEl.textContent = message || t.undone || '';
							say( doneEl.textContent );
							undo.hidden = true;
							cancel.focus();
						} )
						.catch( ( error ) => dialogError( d, error ) )
						.then( () => {
							undo.disabled = false;
						} );
				};
				const onClose = () => {
					ok.removeEventListener( 'click', onOk );
					undo.removeEventListener( 'click', onUndo );
					d.removeEventListener( 'close', onClose );
					resolve( ran );
				};
				ok.addEventListener( 'click', onOk );
				undo.addEventListener( 'click', onUndo );
				d.addEventListener( 'close', onClose );
			} );
		}

		// ── The operations ───────────────────────────────────────────────────

		function addTo( unit, course ) {
			return api( 'lessons/' + unit + '/placements', {
				method: 'POST',
				body: { course },
			} )
				.then( ( body ) => {
					patch( body );
					toast( body.message, {
						tone: 'success',
						undo: body.added
							? () =>
									api(
										'lessons/' +
											unit +
											'/placements/' +
											body.item,
										{
											method: 'DELETE',
											body: { confirmed: true },
										}
									)
										.then( ( b ) => {
											patch( b );
											say(
												fill( t.undone, [ b.title ] )
											);
										} )
										.catch( failed )
							: undefined,
					} );
					return body;
				} )
				.catch( failed );
		}

		function restore( unit, from ) {
			return api( 'lessons/' + unit + '/placements', {
				method: 'POST',
				body: {
					course: from.course,
					section: from.section,
					position: Math.max( 1, from.position ),
				},
			} ).then( ( b ) => {
				patch( b );
				return fill( t.undone, [ b.title ] );
			} );
		}

		function removeFrom( unit, item ) {
			const chip = chipsOf( unit ).find(
				( c ) =>
					Number( c.getAttribute( 'data-item' ) ) === Number( item )
			);
			const course = chip ? chip.getAttribute( 'data-course-title' ) : '';
			return confirmStep( {
				title: fill( t.removeTitle, [ titleOf( unit ), course ] ),
				ok: t.confirm,
				load: () =>
					api(
						'lessons/' + unit + '/placements/' + item + '/impact'
					).then( ( b ) => b.message ),
				act: () =>
					api( 'lessons/' + unit + '/placements/' + item, {
						method: 'DELETE',
						body: { confirmed: true },
					} ).then( ( body ) => {
						patch( body );
						// W2 ed 6: a short toast names the course (the dialog keeps the full message and Undo).
						toast( fill( t.removedFrom, [ course ] ), {
							tone: 'success',
						} );
						return {
							message: body.message,
							undo: () => restore( unit, body.from ),
						};
					} ),
			} );
		}

		function moveTo( unit, item, course, courseTitle ) {
			const chip = chipsOf( unit ).find(
				( c ) =>
					Number( c.getAttribute( 'data-item' ) ) === Number( item )
			);
			const from = chip ? chip.getAttribute( 'data-course-title' ) : '';
			return confirmStep( {
				title: fill( t.moveConfirm, [
					titleOf( unit ),
					from,
					courseTitle,
				] ),
				ok: t.confirmMove,
				load: () =>
					api(
						'lessons/' +
							unit +
							'/placements/' +
							item +
							'/impact?course=' +
							course
					).then( ( b ) => b.message ),
				act: () =>
					api( 'lessons/' + unit + '/placements/' + item + '/move', {
						method: 'POST',
						body: { course, confirmed: true },
					} ).then( ( body ) => {
						patch( body );
						toast( fill( t.movedTo, [ courseTitle ] ), {
							tone: 'success',
						} ); // W2 ed 6.
						return {
							message: body.message,
							undo: () =>
								( body.added
									? api(
											'lessons/' +
												unit +
												'/placements/' +
												body.item,
											{
												method: 'DELETE',
												body: { confirmed: true },
											}
									  )
									: Promise.resolve( null )
								).then( () => restore( unit, body.from ) ),
						};
					} ),
			} );
		}

		function courseTitle( course ) {
			const li = page.querySelector(
				'[data-rl-course-drop][data-course="' + Number( course ) + '"]'
			);
			if ( li ) {
				return li.getAttribute( 'data-title' ) || '';
			}
			const opt = page.querySelector(
				'[data-rl-pick-course] option[value="' + Number( course ) + '"]'
			);
			return opt ? opt.textContent : '';
		}

		function placementsOf( unit ) {
			return chipsOf( unit )
				.filter( ( c ) => c.getAttribute( 'data-editable' ) === '1' )
				.map( ( c ) => ( {
					item: Number( c.getAttribute( 'data-item' ) ),
					course: Number( c.getAttribute( 'data-course' ) ),
					title: c.getAttribute( 'data-course-title' ) || '',
				} ) );
		}

		function askAdd( unit ) {
			return pick( {
				title: fill( t.addTitle, [ titleOf( unit ) ] ),
				exclude: coursesOf( unit ),
			} ).then( ( choice ) =>
				choice ? addTo( unit, choice.course ) : null
			);
		}

		function askMove( unit, item ) {
			const from = placementsOf( unit );
			const chosen = item
				? from.filter( ( f ) => f.item === Number( item ) )
				: from;
			return pick( {
				title: fill( t.moveTitle, [ titleOf( unit ) ] ),
				from: chosen,
				exclude: coursesOf( unit ),
			} ).then( ( choice ) =>
				choice
					? moveTo(
							unit,
							choice.from,
							choice.course,
							courseTitle( choice.course )
					  )
					: null
			);
		}

		function askRemove( unit ) {
			const from = placementsOf( unit );
			if ( from.length === 1 ) {
				return removeFrom( unit, from[ 0 ].item );
			}
			return pick( {
				title: fill( t.removePick, [ titleOf( unit ) ] ),
				from,
				course: false,
				note: false,
			} ).then( ( choice ) =>
				choice ? removeFrom( unit, choice.from ) : null
			);
		}

		// ── Components (R308, R111, R220) ─────────────────────────────────────

		/**
		 * The components of a lesson for its "Materials, media and live sessions" row; their IDs get the row's ID in
		 * front (a lesson filed in two categories has two such rows).
		 *
		 * @param {Object} node The components row.
		 * @return {Promise<Array<Object>>} Rows.
		 */
		function loadParts( node ) {
			const id = String( ( node && node.id ) || '' );
			return api( 'lessons/' + unitOfRow( id ) + '/parts' ).then( ( b ) =>
				( b.rows || [] ).map( ( r ) =>
					Object.assign( {}, r, { id: id + '-' + r.id, parent: id } )
				)
			);
		}

		function reloadParts( unit ) {
			if ( ! tree ) {
				return;
			}
			lessonRows( unit ).forEach( ( tr ) => {
				const id = tr.getAttribute( 'data-id' ) + '-parts';
				const node = tree.tree.get( id );
				if ( ! node || ! node.loaded ) {
					return;
				}
				loadParts( node )
					.then( ( rows ) => {
						tree.tree
							.children( id )
							.forEach( ( c ) => tree.removeRow( c ) );
						tree.addRows( rows, id );
					} )
					.catch( failed );
			} );
		}

		function addMaterial( unit ) {
			const d = dialog( 'rooster-lms-lessons-material' );
			if ( ! d ) {
				return;
			}
			const form = d.querySelector( 'form' );
			if ( form ) {
				form.reset();
			}
			show( d );
			const ok = d.querySelector( '[data-rl-dialog-ok]' );
			const onOk = () => {
				const file = d.querySelector( 'input[type="file"]' );
				const url = d.querySelector( '[data-rl-material-url]' );
				const title = d.querySelector( '[data-rl-material-title]' );
				const data = new FormData();
				if ( file && file.files && file.files[ 0 ] ) {
					data.append( 'file', file.files[ 0 ] );
				} else if ( url && url.value ) {
					data.append( 'url', url.value );
				} else {
					dialogError( d, new Error( t.pickFile ) );
					return;
				}
				data.append( 'title', title ? title.value : '' );
				ok.disabled = true;
				api( 'lessons/' + unit + '/materials', {
					method: 'POST',
					form: data,
				} )
					.then( ( b ) => {
						hide( d );
						toast(
							fill( t.materialDone, [ ( b && b.title ) || '' ] ),
							{
								tone: 'success',
							}
						);
						reloadParts( unit );
					} )
					.catch( ( error ) => dialogError( d, error ) )
					.then( () => {
						ok.disabled = false;
					} );
			};
			const onClose = () => {
				ok.removeEventListener( 'click', onOk );
				d.removeEventListener( 'close', onClose );
			};
			ok.addEventListener( 'click', onOk );
			d.addEventListener( 'close', onClose );
		}

		function setMedia( unit ) {
			const d = dialog( 'rooster-lms-lessons-media' );
			if ( ! d ) {
				return;
			}
			const form = d.querySelector( 'form' );
			if ( form ) {
				form.reset();
			}
			let attachment = 0;
			const chosen = d.querySelector( '[data-rl-media-chosen]' );
			if ( chosen ) {
				chosen.textContent = '';
			}
			show( d );
			const ok = d.querySelector( '[data-rl-dialog-ok]' );
			const libBtn = d.querySelector( '[data-rl-media-library]' );
			const kind = () => {
				const c = d.querySelector( '[data-rl-media-kind]:checked' );
				return c ? c.value : 'video';
			};
			const onLib = () => {
				if ( ! win.wp || ! win.wp.media ) {
					return;
				}
				const types = {
					video: 'video',
					audio: 'audio',
					pdf: 'application/pdf',
				};
				const frame = win.wp.media( {
					title: t.mediaFrame,
					button: { text: t.mediaUse },
					library: { type: types[ kind() ] },
					multiple: false,
				} );
				frame.on( 'select', () => {
					const a = frame.state().get( 'selection' ).first().toJSON();
					attachment = Number( a.id ) || 0;
					if ( chosen ) {
						chosen.textContent = fill( t.chosen, [
							a.title || a.filename || '',
						] );
					}
				} );
				frame.open();
			};
			const onOk = () => {
				const url = d.querySelector( '[data-rl-media-url]' );
				const body = { kind: kind() };
				if ( attachment ) {
					body.source = 'file';
					body.attachment_id = attachment;
				} else if ( url && url.value ) {
					body.source = sourceOf( url.value );
					body.url = url.value;
				} else {
					dialogError( d, new Error( t.pickFile ) );
					return;
				}
				ok.disabled = true;
				api( 'lessons/' + unit + '/media', { method: 'PUT', body } )
					.then( () =>
						api( 'lessons/' + unit + '/details', {
							method: 'PATCH',
							body: { lesson_kind: body.kind },
						} )
					)
					.then( () => {
						hide( d );
						toast( t.mediaDone, { tone: 'success' } );
						const label = ( cfg.types || {} )[ body.kind ];
						if ( label ) {
							lessonRows( unit ).forEach( ( tr ) => {
								const cell = tr.querySelector(
									'td[data-col="type"]'
								);
								if ( cell ) {
									cell.textContent = label;
								}
							} );
						}
						reloadParts( unit );
					} )
					.catch( ( error ) => dialogError( d, error ) )
					.then( () => {
						ok.disabled = false;
					} );
			};
			const onClose = () => {
				ok.removeEventListener( 'click', onOk );
				if ( libBtn ) {
					libBtn.removeEventListener( 'click', onLib );
				}
				d.removeEventListener( 'close', onClose );
			};
			ok.addEventListener( 'click', onOk );
			if ( libBtn ) {
				libBtn.addEventListener( 'click', onLib );
			}
			d.addEventListener( 'close', onClose );
		}

		function removePart( unit, path, question ) {
			return confirmStep( {
				title: question,
				text: question,
				ok: t.confirm,
				act: () =>
					api( 'lessons/' + unit + '/' + path, {
						method: 'DELETE',
					} ).then( () => {
						reloadParts( unit );
						return { message: t.removedPart };
					} ),
			} );
		}

		// ── Duplicate, trash, bulk ───────────────────────────────────────────

		function duplicate( unit, rowId ) {
			return api( 'lessons/' + unit + '/duplicate', { method: 'POST' } )
				.then( ( body ) => {
					toast( body.message, { tone: 'success' } );
					if ( tree && body.rows ) {
						const parent = tree.tree.get( rowId )
							? tree.tree.get( rowId ).parent
							: '';
						tree.addRows(
							body.rows.map( ( r ) =>
								Object.assign( {}, r, {
									id: String( r.id ).replace(
										'{parent}',
										parent
									),
									parent: r.parent
										? String( r.parent ).replace(
												'{parent}',
												parent
										  )
										: parent,
								} )
							),
							parent
						);
					}
					return pick( {
						title: fill( t.copyAdd, [ body.title ] ),
						exclude: [],
					} ).then( ( choice ) =>
						choice ? addTo( body.unit, choice.course ) : null
					);
				} )
				.catch( failed );
		}

		function bulk( op, units, extra ) {
			return api( 'lessons/bulk', {
				method: 'POST',
				body: Object.assign( { op, units }, extra || {} ),
			} );
		}

		function dropRows( units ) {
			if ( ! tree ) {
				return;
			}
			units.forEach( ( u ) =>
				lessonRows( u ).forEach( ( tr ) =>
					tree.removeRow( tr.getAttribute( 'data-id' ) )
				)
			);
		}

		function trash( units, title ) {
			return confirmStep( {
				title:
					units.length === 1
						? fill( t.trashAsk, [ title ] )
						: t.bulkTrashAsk,
				text:
					units.length === 1
						? fill( t.trashAsk, [ title ] )
						: t.bulkTrashAsk,
				ok: t.confirm,
				act: () =>
					bulk( 'trash', units ).then( ( b ) => {
						dropRows( b.done || [] );
						return {
							message:
								units.length === 1 &&
								( b.done || [] ).length === 1
									? fill( t.trashed, [ title ] )
									: b.message,
							undo: () =>
								bulk( 'restore', b.undo || [] ).then( ( r ) => {
									win.setTimeout(
										() => win.location.reload(),
										600
									);
									return r.message;
								} ),
						};
					} ),
			} );
		}

		function runBulk( op ) {
			const units = unitsOf( tree ? tree.selected() : [] );
			if ( ! units.length ) {
				return null;
			}
			if ( op === 'add' ) {
				return pick( { title: t.add, exclude: [] } ).then(
					( choice ) =>
						choice
							? bulk( 'add', units, { course: choice.course } )
									.then( ( b ) => {
										Object.keys( b.lessons || {} ).forEach(
											( k ) => patch( b.lessons[ k ] )
										);
										toast( b.message, {
											tone: ( b.failed || [] ).length
												? 'warning'
												: 'success',
											undo: ( b.undo || [] ).length
												? () =>
														bulk(
															'remove',
															b.undo,
															{
																course: choice.course,
																confirmed: true,
															}
														)
															.then( ( r ) =>
																Object.keys(
																	r.lessons ||
																		{}
																).forEach(
																	( k ) =>
																		patch(
																			r
																				.lessons[
																				k
																			]
																		)
																)
															)
															.catch( failed )
												: undefined,
										} );
									} )
									.catch( failed )
							: null
				);
			}
			if ( op === 'remove' ) {
				return pick( { title: t.remove, exclude: [] } ).then(
					( choice ) =>
						choice
							? confirmStep( {
									title: fill( t.bulkRemove, [
										courseTitle( choice.course ),
									] ),
									ok: t.confirm,
									load: () =>
										bulk( 'remove', units, {
											course: choice.course,
											preview: true,
										} ).then( ( b ) => b.message ),
									act: () =>
										bulk( 'remove', units, {
											course: choice.course,
											confirmed: true,
										} ).then( ( b ) => {
											Object.keys(
												b.lessons || {}
											).forEach( ( k ) =>
												patch( b.lessons[ k ] )
											);
											return {
												message: b.message,
												undo: ( b.undo || [] ).length
													? () =>
															( b.undo || [] )
																.reduce(
																	( p, u ) =>
																		p.then(
																			() =>
																				restore(
																					u.unit,
																					u
																				)
																		),
																	Promise.resolve()
																)
																.then(
																	() =>
																		t.undone &&
																		fill(
																			t.undone,
																			[
																				'',
																			]
																		)
																)
													: null,
											};
										} ),
							  } )
							: null
				);
			}
			if ( op === 'trash' ) {
				return trash( units, '' );
			}
			if ( op === 'archive' || op === 'unarchive' ) {
				return archive( units, op );
			}
			return bulk( op, units )
				.then( ( b ) => {
					toast( b.message, {
						tone: ( b.failed || [] ).length ? 'warning' : 'success',
					} );
					win.setTimeout( () => win.location.reload(), 800 );
				} )
				.catch( failed );
		}

		/**
		 * L2 (8 Nov 2026): archive or unarchive at once (reversible, so no question first: FB11), the rows leave the
		 * view, and the toast offers the Undo.
		 * @param units
		 * @param op    'archive' | 'unarchive'
		 */
		function archive( units, op ) {
			return bulk( op, units )
				.then( ( b ) => {
					dropRows( b.done || [] );
					toast( b.message, {
						tone: ( b.failed || [] ).length ? 'warning' : 'success',
						undo: ( b.undo || [] ).length
							? () =>
									bulk(
										op === 'archive' ? 'unarchive' : 'archive',
										b.undo
									)
										.then( () =>
											win.setTimeout(
												() => win.location.reload(),
												600
											)
										)
										.catch( failed )
							: undefined,
					} );
				} )
				.catch( failed );
		}

		// ── The row menu ─────────────────────────────────────────────────────

		function onAction( event ) {
			const d = event.detail || {};
			const row = d.element;
			const unit = row
				? Number( row.getAttribute( 'data-x-unit' ) ) ||
				  unitOfRow( d.id )
				: unitOfRow( d.id );
			const item = row ? Number( row.getAttribute( 'data-x-item' ) ) : 0;
			switch ( d.action ) {
				case 'add-course':
					askAdd( unit );
					break;
				case 'move-course':
					askMove( unit, 0 );
					break;
				case 'move-placement':
					askMove( unit, item );
					break;
				case 'remove-course':
					askRemove( unit );
					break;
				case 'remove-placement':
					removeFrom( unit, item );
					break;
				case 'add-material':
					addMaterial( unit );
					break;
				case 'add-media':
					setMedia( unit );
					break;
				case 'remove-media':
					removePart( unit, 'media', t.removeMedia );
					break;
				case 'remove-material':
					removePart(
						unit,
						'materials/' +
							Number(
								row && row.getAttribute( 'data-x-material' )
							),
						t.removeFile
					);
					break;
				case 'add-live':
					pick( {
						title: d.row ? d.row.title : '',
						from: placementsOf( unit ),
						course: false,
						note: false,
					} ).then( ( choice ) => {
						const p = placementsOf( unit ).find(
							( x ) => x.item === ( choice && choice.from )
						);
						if ( p && cfg.live ) {
							win.location.href =
								cfg.live +
								'&course=' +
								p.course +
								'&unit=' +
								unit;
						}
					} );
					break;
				case 'duplicate':
					duplicate( unit, d.id );
					break;
				case 'trash':
					trash( [ unit ], titleOf( unit ) );
					break;
				case 'archive':
				case 'unarchive':
					archive( [ unit ], d.action );
					break;
				case 'restore':
					bulk( 'restore', [ unit ] )
						.then( ( b ) => {
							dropRows( b.done || [] );
							toast( b.message, { tone: 'success' } );
						} )
						.catch( failed );
					break;
			}
		}

		// ── Drag and drop ────────────────────────────────────────────────────

		let drag = null;
		let swallowClick = false;

		function sourceFrom( el ) {
			const handle = el.closest( '[data-rl-lesson-add]' );
			if ( handle ) {
				const unit = Number( handle.getAttribute( 'data-unit' ) );
				return {
					type: 'lesson',
					unit,
					courses: coursesOf( unit ),
					el: handle,
					row: handle.closest( 'tr' ),
					label: titleOf( unit ),
				};
			}
			const chip = el.closest( '[data-rl-chip][data-editable="1"]' );
			if ( chip && ! el.closest( '[data-rl-chip-remove]' ) ) {
				const unit = Number( chip.getAttribute( 'data-unit' ) );
				return {
					type: 'chip',
					unit,
					item: Number( chip.getAttribute( 'data-item' ) ),
					course: Number( chip.getAttribute( 'data-course' ) ),
					courses: coursesOf( unit ),
					el: chip,
					row: chip.closest( 'tr' ),
					label: titleOf( unit ),
				};
			}
			return null;
		}

		function clearMarks() {
			page.querySelectorAll(
				'.is-drop-target, .is-drop-refused'
			).forEach( ( n ) =>
				n.classList.remove( 'is-drop-target', 'is-drop-refused' )
			);
		}

		/**
		 * W2 ed 6: every course of the panel says what a drop there does while something is dragged.
		 *
		 * @param {Object} source The drag's source.
		 */
		function markPanel( source ) {
			const labels = {
				ok: source.type === 'chip' ? t.dropToMove : t.dropToAdd,
				already: t.alreadyIn,
				locked: t.lockedCourse,
			};
			page.querySelectorAll( '[data-rl-course-drop]' ).forEach(
				( li ) => {
					const state = panelState( source, {
						course: Number( li.getAttribute( 'data-course' ) ),
						locked: li.getAttribute( 'data-locked' ) === '1',
					} );
					li.classList.add( 'is-drop-' + state );
					const label = li.querySelector( '[data-rl-course-state]' );
					if ( label ) {
						label.textContent = labels[ state ] || '';
					}
				}
			);
		}

		function clearPanel() {
			page.querySelectorAll( '[data-rl-course-drop]' ).forEach(
				( li ) => {
					li.classList.remove(
						'is-drop-ok',
						'is-drop-already',
						'is-drop-locked'
					);
					const label = li.querySelector( '[data-rl-course-state]' );
					if ( label ) {
						label.textContent = '';
					}
				}
			);
		}

		function endDrag( drop ) {
			const d = drag;
			drag = null;
			doc.removeEventListener( 'pointermove', onMove );
			doc.removeEventListener( 'pointerup', onUp );
			doc.removeEventListener( 'pointercancel', onCancel );
			doc.removeEventListener( 'keydown', onKey, true );
			if ( ! d ) {
				return;
			}
			clearMarks();
			clearPanel();
			page.classList.remove( 'is-dragging-lesson' );
			if ( d.ghost ) {
				d.ghost.remove();
			}
			if ( ! d.started ) {
				return;
			}
			swallowClick = true;
			win.setTimeout( () => {
				swallowClick = false;
			}, 0 );
			if ( ! drop ) {
				return;
			}
			const what = d.decision || { op: 'none' };
			if ( what.op === 'add' ) {
				addTo( d.source.unit, what.course );
			} else if ( what.op === 'move' ) {
				moveTo(
					d.source.unit,
					d.source.item,
					what.course,
					courseTitle( what.course ) || ( d.target && d.target.title )
				);
			} else if ( what.op === 'remove' ) {
				removeFrom( d.source.unit, d.source.item );
			} else if ( what.reason === 'already' ) {
				say(
					fill( t.already, [
						d.source.label,
						courseTitle( what.course ),
					] )
				);
			} else if ( what.reason === 'locked' ) {
				say( fill( t.notAllowed, [ courseTitle( what.course ) ] ) );
			}
		}

		function onMove( event ) {
			const d = drag;
			if ( ! d ) {
				return;
			}
			if ( ! d.started ) {
				if (
					Math.abs( event.clientX - d.x ) < SLOP &&
					Math.abs( event.clientY - d.y ) < SLOP
				) {
					return;
				}
				d.started = true;
				closePicker( false );
				// The courses panel folded to the right (the admin chrome's side panel): it opens for the drop.
				const panels = window.roosterAdmin && window.roosterAdmin.panels;
				if ( panels && panels[ 'lessons-courses' ] ) {
					panels[ 'lessons-courses' ].open();
				}
				page.classList.add( 'is-dragging-lesson' );
				markPanel( d.source );
				d.ghost = doc.createElement( 'div' );
				d.ghost.className = 'rooster-lms-lessons__ghost';
				d.ghost.setAttribute( 'aria-hidden', 'true' );
				d.ghost.textContent =
					d.source.type === 'chip'
						? d.source.el.textContent.replace( '×', '' ).trim()
						: d.source.label;
				doc.body.appendChild( d.ghost );
				say(
					d.source.type === 'chip'
						? fill( t.dropOff, [ d.source.label ] )
						: fill( t.dropHere, [ d.source.label ] )
				);
			}
			event.preventDefault();
			d.ghost.style.transform =
				'translate(' +
				( event.clientX + 12 ) +
				'px,' +
				( event.clientY + 12 ) +
				'px)';
			const under = doc.elementFromPoint
				? doc.elementFromPoint( event.clientX, event.clientY )
				: null;
			const target = dropTarget( under );
			const inRow = Boolean(
				under && d.source.row && d.source.row.contains( under )
			);
			clearMarks();
			d.target = target;
			d.decision = decide( d.source, target, inRow );
			if ( target ) {
				target.el.classList.add(
					d.decision.op === 'none'
						? 'is-drop-refused'
						: 'is-drop-target'
				);
			}
		}

		function onUp() {
			endDrag( true );
		}

		function onCancel() {
			endDrag( false );
		}

		function onKey( event ) {
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				event.stopPropagation();
				endDrag( false );
			}
		}

		function onDown( event ) {
			if (
				drag ||
				( event.button !== undefined && event.button > 0 ) ||
				! event.target.closest
			) {
				return;
			}
			const source = sourceFrom( event.target );
			if ( ! source ) {
				return;
			}
			drag = {
				source,
				x: event.clientX,
				y: event.clientY,
				started: false,
				ghost: null,
				target: null,
				decision: null,
			};
			doc.addEventListener( 'pointermove', onMove );
			doc.addEventListener( 'pointerup', onUp );
			doc.addEventListener( 'pointercancel', onCancel );
			doc.addEventListener( 'keydown', onKey, true );
		}

		// ── "Add to course": the course picker (W2 ed 6) ─────────────────────

		let picker = null;

		/** The courses of the panel: {id, title, locked}. */
		function panelCourses() {
			return Array.from(
				page.querySelectorAll( '[data-rl-panel] [data-rl-course-drop]' )
			).map( ( li ) => ( {
				id: Number( li.getAttribute( 'data-course' ) ),
				title: li.getAttribute( 'data-title' ) || '',
				locked: li.getAttribute( 'data-locked' ) === '1',
			} ) );
		}

		/**
		 * Closes the picker.
		 *
		 * @param {boolean} focusBack Whether the focus goes back to its button.
		 */
		function closePicker( focusBack ) {
			if ( ! picker ) {
				return;
			}
			const p = picker;
			picker = null;
			win.clearTimeout( p.timer );
			doc.removeEventListener( 'pointerdown', p.outside, true );
			p.box.remove();
			p.button.setAttribute( 'aria-expanded', 'false' );
			if ( focusBack && p.button.isConnected ) {
				p.button.focus();
			}
		}

		/**
		 * Opens the picker under a lesson's "Add to course" button (a second click closes it): a search field and the
		 * panel's courses, those the lesson is in or the user may not change shown but disabled, with why. ↑ / ↓ move
		 * between the courses, Enter in the field takes the first match, Escape closes. Choosing one adds the lesson
		 * there (R309, its toast with Undo). Without a panel: the course dialog.
		 *
		 * @param {Element} button The button.
		 * @return {Object|Promise|null} The picker's parts (tests), the dialog's promise, or null when closed.
		 */
		function openPicker( button ) {
			if ( picker && picker.button === button ) {
				closePicker( true );
				return null;
			}
			closePicker( false );
			const unit = Number( button.getAttribute( 'data-unit' ) );
			if ( ! panelCourses().length ) {
				return askAdd( unit );
			}
			const already = coursesOf( unit );
			const box = doc.createElement( 'div' );
			box.className = 'rooster-lms-lessons__picker';
			box.setAttribute( 'role', 'dialog' );
			box.setAttribute(
				'aria-label',
				fill( t.addTitle, [ titleOf( unit ) ] )
			);
			box.setAttribute( 'data-rl-lesson-picker', '' );
			const search = doc.createElement( 'input' );
			search.type = 'search';
			const kit = kitUi();
			search.className = `${
				kit ? kit.classes.input() : 'rooster-lms-input'
			} rooster-lms-lessons__picker-search`;
			search.setAttribute( 'aria-label', t.findCourse || '' );
			search.setAttribute( 'placeholder', t.findCourse || '' );
			search.setAttribute( 'autocomplete', 'off' );
			const list = doc.createElement( 'ul' );
			list.className = 'rooster-lms-lessons__picker-list';
			const empty = doc.createElement( 'p' );
			empty.className =
				'rooster-lms-muted rooster-lms-lessons__picker-empty';
			empty.textContent = t.noMatch || '';
			empty.hidden = true;
			box.appendChild( search );
			box.appendChild( list );
			box.appendChild( empty );
			const state = {
				box,
				button,
				unit,
				search,
				list,
				timer: 0,
				outside: ( e ) => {
					if (
						! box.contains( e.target ) &&
						! button.contains( e.target )
					) {
						closePicker( false );
					}
				},
			};
			const draw = () => {
				list.textContent = '';
				const q = fold( search.value );
				let shown = 0;
				panelCourses().forEach( ( c ) => {
					if ( ! matches( c.title, q ) ) {
						return;
					}
					shown++;
					const li = doc.createElement( 'li' );
					const b = doc.createElement( 'button' );
					b.type = 'button';
					b.className = 'rooster-lms-lessons__picker-course';
					b.setAttribute( 'data-course', String( c.id ) );
					const name = doc.createElement( 'span' );
					name.textContent = c.title;
					b.appendChild( name );
					const inIt = already.indexOf( c.id ) !== -1;
					if ( inIt || c.locked ) {
						b.disabled = true;
						b.classList.add( inIt ? 'is-already' : 'is-locked' );
						const note = doc.createElement( 'span' );
						note.className = 'rooster-lms-lessons__picker-note';
						note.textContent = inIt ? t.alreadyIn : t.lockedCourse;
						b.appendChild( note );
					}
					li.appendChild( b );
					list.appendChild( li );
				} );
				empty.hidden = shown > 0;
				win.clearTimeout( state.timer );
				if ( q.length >= 2 && ! shown ) {
					state.timer = win.setTimeout( () => {
						searchCourses( search.value ).then( ( added ) => {
							if ( added && picker === state ) {
								draw();
							}
						} );
					}, 300 );
				}
			};
			search.addEventListener( 'input', draw );
			list.addEventListener( 'click', ( e ) => {
				const b =
					e.target.closest &&
					e.target.closest( 'button[data-course]' );
				if ( ! b || b.disabled ) {
					return;
				}
				closePicker( false );
				Promise.resolve(
					addTo( unit, Number( b.getAttribute( 'data-course' ) ) )
				).then( () => {
					// The chips were redrawn: the focus goes to the lesson's new "Add to course".
					const row = lessonRows( unit )[ 0 ];
					const again =
						row && row.querySelector( '[data-rl-lesson-add]' );
					if ( again ) {
						again.focus();
					}
				} );
			} );
			box.addEventListener( 'keydown', ( e ) => {
				if ( e.key === 'Escape' ) {
					e.preventDefault();
					e.stopPropagation();
					closePicker( true );
					return;
				}
				const items = Array.from(
					list.querySelectorAll( 'button:not([disabled])' )
				);
				if ( e.key === 'Enter' && e.target === search ) {
					e.preventDefault();
					if ( items[ 0 ] ) {
						items[ 0 ].click();
					}
					return;
				}
				if (
					( e.key === 'ArrowDown' || e.key === 'ArrowUp' ) &&
					items.length
				) {
					e.preventDefault();
					const at = items.indexOf( doc.activeElement );
					let next = 0;
					if ( e.key === 'ArrowDown' ) {
						next = at + 1 < items.length ? at + 1 : 0;
					} else {
						next = at > 0 ? at - 1 : items.length - 1;
					}
					items[ next ].focus();
				}
			} );
			box.addEventListener( 'focusout', ( e ) => {
				if (
					e.relatedTarget &&
					! box.contains( e.relatedTarget ) &&
					e.relatedTarget !== button
				) {
					closePicker( false );
				}
			} );
			draw();
			page.appendChild( box );
			const pr = page.getBoundingClientRect();
			const br = button.getBoundingClientRect();
			// Above the button when the picker does not fit below it (owner 2026-10-24; the kit menu's rule,
			// src/admin/kit/menu.js placeMenu() with flipY): the side with the room, scrolling inside when neither has it.
			const vh = root.innerHeight || 768;
			let top = br.bottom + 4;
			box.style.maxHeight = '';
			box.style.overflowY = '';
			if ( top + box.offsetHeight > vh - 8 ) {
				const below = vh - 8 - top;
				const above = br.top - 4 - 8;
				if ( box.offsetHeight <= above || above > below ) {
					const fit = Math.min( box.offsetHeight, above );
					top = br.top - 4 - fit;
					if ( fit < box.offsetHeight ) {
						box.style.maxHeight = fit + 'px';
						box.style.overflowY = 'auto';
					}
				} else {
					box.style.maxHeight = below + 'px';
					box.style.overflowY = 'auto';
				}
			}
			box.style.top = Math.round( top - pr.top ) + 'px';
			box.style.left =
				Math.round(
					Math.max(
						0,
						Math.min(
							br.left - pr.left,
							pr.width - box.offsetWidth
						)
					)
				) + 'px';
			button.setAttribute( 'aria-expanded', 'true' );
			doc.addEventListener( 'pointerdown', state.outside, true );
			picker = state;
			search.focus();
			return state;
		}

		// ── The panel's hint (W2 ed 6) ───────────────────────────────────────

		/**
		 * Dismisses the panel's three-step hint for good: the one-line description takes its place at once and the
		 * hint's key joins the user's dismissed hints (ui_prefs `hints`).
		 *
		 * @param {Element} hint The hint.
		 * @return {Promise} The save.
		 */
		function dismissHint( hint ) {
			const id = hint.getAttribute( 'data-rl-hint' ) || '';
			const line = doc.createElement( 'p' );
			line.className = 'description';
			line.id = hint.id;
			line.textContent = t.panelHelp || '';
			hint.replaceWith( line );
			const search = page.querySelector( '[data-rl-panel-search]' );
			if ( search ) {
				search.focus();
			}
			const hints = ( cfg.hints || [] )
				.filter( ( h ) => h !== id )
				.concat( [ id ] );
			cfg.hints = hints;
			return api( 'admin/ui-prefs', {
				method: 'POST',
				body: { key: 'hints', value: hints },
			} ).catch( failed );
		}

		// ── Clicks and keys ──────────────────────────────────────────────────

		function onClick( event ) {
			if ( swallowClick ) {
				event.preventDefault();
				event.stopPropagation();
				swallowClick = false;
				return;
			}
			const target = event.target;
			if ( ! target.closest ) {
				return;
			}
			const remove = target.closest( '[data-rl-chip-remove]' );
			if ( remove ) {
				event.preventDefault();
				const chip = remove.closest( '[data-rl-chip]' );
				removeFrom(
					Number( chip.getAttribute( 'data-unit' ) ),
					Number( chip.getAttribute( 'data-item' ) )
				);
				return;
			}
			const add = target.closest( '[data-rl-lesson-add]' );
			if ( add ) {
				event.preventDefault();
				openPicker( add ); // W2 ed 6: a plain click picks a course; dragging is never required.
				return;
			}
			const dismiss = target.closest( '[data-rl-hint-dismiss]' );
			if ( dismiss && dismiss.closest( '[data-rl-hint]' ) ) {
				event.preventDefault();
				dismissHint( dismiss.closest( '[data-rl-hint]' ) );
				return;
			}
			const bulkBtn = target.closest( '[data-rl-bulk]' );
			if ( bulkBtn ) {
				event.preventDefault();
				runBulk( bulkBtn.getAttribute( 'data-rl-bulk' ) );
				return;
			}
			const course = target.closest( '[data-rl-course-pick]' );
			if ( course ) {
				event.preventDefault();
				const li = course.closest( '[data-rl-course-drop]' );
				const units = unitsOf( tree ? tree.selected() : [] );
				if ( li && units.length ) {
					const id = Number( li.getAttribute( 'data-course' ) );
					bulk( 'add', units, { course: id } )
						.then( ( b ) => {
							Object.keys( b.lessons || {} ).forEach( ( k ) =>
								patch( b.lessons[ k ] )
							);
							toast( b.message, { tone: 'success' } );
						} )
						.catch( failed );
				} else {
					say( t.dropHere ? fill( t.dropHere, [ '' ] ) : '' );
				}
			}
		}

		function onKeyDown( event ) {
			const chip =
				event.target.closest &&
				event.target.closest( '[data-rl-chip][data-editable="1"]' );
			if (
				chip &&
				( event.key === 'Delete' || event.key === 'Backspace' )
			) {
				event.preventDefault();
				removeFrom(
					Number( chip.getAttribute( 'data-unit' ) ),
					Number( chip.getAttribute( 'data-item' ) )
				);
			}
		}

		// ── The panel's search ───────────────────────────────────────────────

		const panel = page.querySelector( '[data-rl-panel]' );
		const panelSearch = page.querySelector( '[data-rl-panel-search]' );
		const panelEmpty = page.querySelector( '[data-rl-panel-empty]' );
		let searchTimer = 0;

		/**
		 * A copy of one of the page's icons (LessonsPage prints the ones the script needs), or null.
		 *
		 * @param {string} name Lucide name.
		 * @return {Element|null} The svg.
		 */
		function icon( name ) {
			const source = page.querySelector(
				'svg[data-rl-icon="' + name + '"]'
			);
			return source ? source.cloneNode( true ) : null;
		}

		/**
		 * A course of the panel, as LessonsPage::panel_item() prints it (R315 answers: {id, title, editable, url}).
		 *
		 * @param {Object} c Course.
		 * @return {Element} The item.
		 */
		function panelItem( c ) {
			const li = doc.createElement( 'li' );
			li.className =
				'rooster-lms-lessons__course' +
				( c.editable ? '' : ' is-locked' );
			li.setAttribute( 'data-rl-course-drop', '' );
			li.setAttribute( 'data-course', String( c.id ) );
			li.setAttribute( 'data-title', c.title );
			if ( ! c.editable ) {
				li.setAttribute( 'data-locked', '1' );
			}
			const b = doc.createElement( 'button' );
			b.type = 'button';
			b.className = 'rooster-lms-lessons__course-button';
			b.setAttribute( 'data-rl-course-pick', '' );
			b.disabled = ! c.editable;
			b.textContent = c.title;
			li.appendChild( b );
			if ( ! c.editable ) {
				const lock = doc.createElement( 'span' );
				lock.className = 'rooster-lms-lessons__course-lock';
				lock.setAttribute( 'role', 'img' );
				lock.setAttribute( 'aria-label', t.lockedCourse || '' );
				lock.setAttribute( tipAttr(), t.lockedCourse || '' );
				const svg = icon( 'lock' );
				if ( svg ) {
					lock.appendChild( svg );
				}
				li.appendChild( lock );
			}
			const state = doc.createElement( 'span' );
			state.className = 'rooster-lms-lessons__course-state';
			state.setAttribute( 'data-rl-course-state', '' );
			state.setAttribute( 'aria-hidden', 'true' );
			li.appendChild( state );
			if ( c.url ) {
				const a = doc.createElement( 'a' );
				a.className = 'rooster-lms-lessons__course-open';
				a.href = c.url;
				a.setAttribute( tipAttr(), t.openCourse || '' );
				a.setAttribute(
					'aria-label',
					fill( t.openTitle, [ c.title ] )
				);
				const svg = icon( 'external-link' );
				if ( svg ) {
					a.appendChild( svg );
				} else {
					a.textContent = '↗';
				}
				li.appendChild( a );
			}
			return li;
		}

		/**
		 * Asks R315 for courses matching a search and adds the new ones to the panel.
		 *
		 * @param {string} q Search.
		 * @return {Promise<number>} How many were added.
		 */
		function searchCourses( q ) {
			return api( 'lessons/courses?search=' + encodeURIComponent( q ) )
				.then( ( b ) => {
					let added = 0;
					( b.courses || [] ).forEach( ( c ) => {
						if (
							panel &&
							! panel.querySelector(
								'[data-course="' + Number( c.id ) + '"]'
							)
						) {
							panel.appendChild( panelItem( c ) );
							added++;
						}
					} );
					return added;
				} )
				.catch( () => 0 );
		}

		function filterPanel() {
			if ( ! panel ) {
				return;
			}
			const q = fold( panelSearch ? panelSearch.value : '' );
			let shown = 0;
			panel
				.querySelectorAll( '[data-rl-course-drop]' )
				.forEach( ( li ) => {
					const hit = matches( li.getAttribute( 'data-title' ), q );
					li.hidden = ! hit;
					shown += hit ? 1 : 0;
				} );
			if ( panelEmpty ) {
				panelEmpty.hidden = shown > 0;
			}
			win.clearTimeout( searchTimer );
			if ( q.length >= 2 && shown === 0 ) {
				searchTimer = win.setTimeout( () => {
					searchCourses( panelSearch.value ).then( ( added ) => {
						if ( added ) {
							filterPanel();
						}
					} );
				}, 300 );
			}
		}

		// ── Wiring ───────────────────────────────────────────────────────────

		page.addEventListener( 'pointerdown', onDown );
		page.addEventListener( 'click', onClick, true );
		page.addEventListener( 'keydown', onKeyDown );
		page.addEventListener( 'rl-tree:action', onAction );
		if ( panelSearch ) {
			panelSearch.addEventListener( 'input', filterPanel );
		}

		const ctl = {
			tree,
			api,
			patch,
			addTo,
			removeFrom,
			moveTo,
			askAdd,
			askMove,
			askRemove,
			runBulk,
			duplicate,
			decide,
			dropTarget,
			endDrag,
			openPicker,
			closePicker,
			dismissHint,
			state: () => drag,
		};
		page.rlLessons = ctl;
		return ctl;
	}

	return {
		mount,
		decide,
		panelState,
		matches,
		dropTarget,
		unitOfRow,
		unitsOf,
		sourceOf,
		restUrl,
		fill,
		fold,
	};
} );
