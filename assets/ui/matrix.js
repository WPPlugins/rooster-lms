/**
 * Rooster LMS access matrix, one component for wp-admin (Rooster LMS → Access templates) and the organisation portal
 * (org-matrix block, tab "Access matrix"). AccessMatrix::render() prints the first page and the grid's data; this
 * script makes it work: search, paging and rows per page in place (the choice kept in a cookie the server reads),
 * expand and collapse of the lesson rows, "All" / "None" per job role, the save bar with the count of unsaved
 * changes (they survive paging and searching), Discard, and a toast after a save.
 *
 * Meaning of the ticks (AccessRule, ProgrammeGate; unchanged): a whole-course rule (item 0) gives the job role the
 * whole course; lesson rules without a whole-course rule give only those lessons (the others are hidden and leave
 * the completion denominator); no rule, nothing. So a course box is tri-state per job role: checked = whole course,
 * indeterminate (dimmed) = some lessons, empty = none. Ticking the course clears that role's lesson ticks of the
 * course and shows every lesson ticked, its rows open or not; unticking one lesson of a whole course keeps the other
 * lessons as lesson rules; ticking the last lesson missing makes it the whole course again (owner, 2026-10-13).
 *
 * Saving: wp-admin posts the diff in two hidden fields (rules_add, rules_remove); the portal store asks diffOf() and
 * sends it to REST, then calls saved(). Only rows inside the table body are rebuilt (the Interactivity API never
 * renders them).
 *
 * A user of the shared tree table (W2 cl0, assets/ui/tree-table.js, loaded first): the search folding, word matching,
 * placeholders, JSON attributes and the chevron are its; the paged grid of tri-state boxes is the matrix's own.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const cjs = typeof module === 'object' && module.exports;
	// The shared tree table's core (search folding, placeholders, the chevron): its script loads first (dependency).
	const core = cjs ? require( './tree-table.js' ) : root.roosterLmsTreeTable;
	const api = factory( root, core );
	if ( cjs ) {
		module.exports = api;
		return;
	}
	root.roosterLmsMatrix = api;
	if ( root.document ) {
		if ( root.document.readyState === 'loading' ) {
			root.document.addEventListener( 'DOMContentLoaded', () =>
				api.init( root.document )
			);
		} else {
			api.init( root.document );
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root, core ) {
	const COOKIE = 'rooster_lms_matrix_pp';
	const instances = new WeakMap();
	const CHEVRON = core.chevron( 'rooster-lms-matrix__chevron' );

	/**
	 * The key of a rule.
	 *
	 * @param {number} role   Job role.
	 * @param {number} course Course.
	 * @param {number} item   Item (0 = the whole course).
	 * @return {string} "role:course:item".
	 */
	function keyOf( role, course, item ) {
		return `${ Number( role ) }:${ Number( course ) }:${ Number( item ) }`;
	}

	/**
	 * A rule from its key; null for anything else.
	 *
	 * @param {string} key "role:course:item".
	 * @return {{job_role_id: number, course_id: number, item_id: number}|null} Rule.
	 */
	function parseKey( key ) {
		const m = /^(\d+):(\d+):(\d+)$/.exec( String( key ) );
		if ( ! m || ! ( Number( m[ 1 ] ) > 0 ) || ! ( Number( m[ 2 ] ) > 0 ) ) {
			return null;
		}
		return {
			job_role_id: Number( m[ 1 ] ),
			course_id: Number( m[ 2 ] ),
			item_id: Number( m[ 3 ] ),
		};
	}

	// Search folding (Greek tonos, final sigma), word matching and placeholders: the tree table's (W2 cl0).
	const { fold, matches, fill } = core;

	/**
	 * The pages a pager shows: 1, the neighbours of the current one, the last; 0 marks a gap.
	 *
	 * @param {number} page  Current page.
	 * @param {number} pages Pages.
	 * @return {Array<number>} Page numbers and gaps.
	 */
	function pageList( page, pages ) {
		const shown = Array.from(
			new Set( [ 1, page - 1, page, page + 1, pages ] )
		)
			.filter( ( p ) => p >= 1 && p <= pages )
			.sort( ( a, b ) => a - b );
		const out = [];
		let last = 0;
		shown.forEach( ( p ) => {
			if ( p - last > 1 ) {
				out.push( 0 );
			}
			out.push( p );
			last = p;
		} );
		return out;
	}

	/**
	 * The rule state of a grid: the keys on at load (initial) and now, indexed by (role, course), and the keys that
	 * differ from the load (the unsaved changes). Pure: no DOM.
	 *
	 * @param {Iterable<string>}               initialKeys Rule keys stored.
	 * @param {Object<string, Array<number>>=} lessons     Course => lesson item IDs (for counts).
	 * @return {Object} Model.
	 */
	function createModel( initialKeys, lessons ) {
		let initial = new Set();
		const whole = new Set(); // "role:course" with a whole-course rule now.
		const items = new Map(); // "role:course" => Set of item IDs on now.
		const changed = new Set();
		const lessonIds = lessons || {};

		const pair = ( role, course ) =>
			`${ Number( role ) }:${ Number( course ) }`;

		function isOn( key ) {
			const rule = parseKey( key );
			if ( ! rule ) {
				return false;
			}
			const p = pair( rule.job_role_id, rule.course_id );
			return rule.item_id === 0
				? whole.has( p )
				: Boolean(
						items.get( p ) && items.get( p ).has( rule.item_id )
				  );
		}

		function raw( rule, on ) {
			const p = pair( rule.job_role_id, rule.course_id );
			if ( rule.item_id === 0 ) {
				if ( on ) {
					whole.add( p );
				} else {
					whole.delete( p );
				}
				return;
			}
			if ( ! items.has( p ) ) {
				items.set( p, new Set() );
			}
			if ( on ) {
				items.get( p ).add( rule.item_id );
			} else {
				items.get( p ).delete( rule.item_id );
			}
		}

		// Sets one key, tracks it against the load; true when it changed.
		function put( key, on ) {
			const rule = parseKey( key );
			if ( ! rule || isOn( key ) === Boolean( on ) ) {
				return false;
			}
			raw( rule, on );
			if ( initial.has( key ) === Boolean( on ) ) {
				changed.delete( key );
			} else {
				changed.add( key );
			}
			return true;
		}

		function load() {
			whole.clear();
			items.clear();
			changed.clear();
			initial.forEach( ( key ) => raw( parseKey( key ), true ) );
		}

		function current() {
			const out = [];
			whole.forEach( ( p ) => out.push( `${ p }:0` ) );
			items.forEach( ( set, p ) =>
				set.forEach( ( item ) => out.push( `${ p }:${ item }` ) )
			);
			return out;
		}

		for ( const key of initialKeys || [] ) {
			if ( parseKey( key ) ) {
				initial.add( String( key ) );
			}
		}
		load();

		return {
			isOn,

			/**
			 * The tri-state of a course for a job role: all (whole-course rule), some (lesson rules only), none.
			 *
			 * @param {number} role   Job role.
			 * @param {number} course Course.
			 * @return {{state: string, count: number, total: number}} State, lessons ticked, lessons of the course.
			 */
			courseState( role, course ) {
				const p = pair( role, course );
				const total = ( lessonIds[ course ] || [] ).length;
				const count = items.has( p ) ? items.get( p ).size : 0;
				let state = 'none';
				if ( whole.has( p ) ) {
					state = 'all';
				} else if ( count > 0 ) {
					state = 'some';
				}
				return { state, count, total };
			},

			/**
			 * Ticks or clears a whole course for a job role; either way the role's lesson ticks of the course go
			 * (whole course: they would add nothing; none: nothing is left).
			 *
			 * @param {number}  role   Job role.
			 * @param {number}  course Course.
			 * @param {boolean} on     Whole course.
			 * @return {Array<string>} Keys changed.
			 */
			setCourse( role, course, on ) {
				const out = [];
				Array.from( items.get( pair( role, course ) ) || [] ).forEach(
					( item ) => {
						const key = keyOf( role, course, item );
						if ( put( key, false ) ) {
							out.push( key );
						}
					}
				);
				const key = keyOf( role, course, 0 );
				if ( put( key, on ) ) {
					out.push( key );
				}
				return out;
			},

			/**
			 * Whether a lesson shows ticked for a job role: its own rule or the whole course.
			 *
			 * @param {number} role   Job role.
			 * @param {number} course Course.
			 * @param {number} item   Lesson item.
			 * @return {boolean} Ticked.
			 */
			lessonOn( role, course, item ) {
				return (
					whole.has( pair( role, course ) ) ||
					isOn( keyOf( role, course, item ) )
				);
			},

			/**
			 * Ticks or clears one lesson for a job role. Unticking a lesson of a whole course turns the course into
			 * rules for its other lessons (only those stay assigned); ticking the last lesson missing turns the
			 * lesson rules into the whole course.
			 *
			 * @param {number}  role   Job role.
			 * @param {number}  course Course.
			 * @param {number}  item   Lesson item.
			 * @param {boolean} on     Ticked.
			 * @return {Array<string>} Keys changed.
			 */
			setLesson( role, course, item, on ) {
				const out = [];
				const add = ( key, value ) => {
					if ( put( key, value ) ) {
						out.push( key );
					}
				};
				const all = lessonIds[ course ] || [];
				const p = pair( role, course );
				if ( ! on && whole.has( p ) ) {
					add( keyOf( role, course, 0 ), false );
					all.forEach(
						( other ) =>
							Number( other ) !== Number( item ) &&
							add( keyOf( role, course, other ), true )
					);
					add( keyOf( role, course, item ), false );
					return out;
				}
				if ( on && whole.has( p ) ) {
					return out;
				}
				add( keyOf( role, course, item ), on );
				const set = items.get( p );
				if (
					on &&
					all.length > 0 &&
					set &&
					all.every( ( other ) => set.has( Number( other ) ) )
				) {
					return out.concat( this.setCourse( role, course, true ) );
				}
				return out;
			},

			/**
			 * Rules to add and to remove, sorted by job role, course, item (the same change sends the same body).
			 *
			 * @return {{add: Array<Object>, remove: Array<Object>}} Diff.
			 */
			diff() {
				const add = [];
				const remove = [];
				changed.forEach( ( key ) => {
					( isOn( key ) ? add : remove ).push( parseKey( key ) );
				} );
				const by = ( a, b ) =>
					a.job_role_id - b.job_role_id ||
					a.course_id - b.course_id ||
					a.item_id - b.item_id;
				add.sort( by );
				remove.sort( by );
				return { add, remove };
			},

			/**
			 * Whether a key differs from the load.
			 *
			 * @param {string} key Rule key.
			 * @return {boolean} Changed.
			 */
			isChanged( key ) {
				return changed.has( key );
			},

			/**
			 * Unsaved rule changes.
			 *
			 * @return {number} Count.
			 */
			dirtyCount() {
				return changed.size;
			},

			/**
			 * Back to the load.
			 */
			reset() {
				load();
			},

			/**
			 * The current state becomes the load (after a save).
			 */
			commit() {
				initial = new Set( current() );
				changed.clear();
			},
		};
	}

	const json = core.json;

	/**
	 * Wires one grid.
	 *
	 * @param {Element} el The [data-rl-matrix] root.
	 * @return {Object} Controller.
	 */
	function create( el ) {
		const doc = el.ownerDocument;
		const win = doc.defaultView || root;
		const data = json( el, 'data-rl-matrix-data' );
		const l10n = json( el, 'data-rl-matrix-l10n' );
		const lang =
			( doc.documentElement && doc.documentElement.lang ) || undefined;
		const table = el.querySelector( '.rooster-lms-matrix__table' );
		const tbody = table ? table.tBodies[ 0 ] : null;
		const $ = ( selector ) => el.querySelector( selector );
		const search = $( '[data-rl-matrix-search]' );
		const count = $( '[data-rl-matrix-count]' );
		const empty = $( '[data-rl-matrix-empty]' );
		const summary = $( '[data-rl-matrix-summary]' );
		const pager = $( '[data-rl-matrix-pager]' );
		const perPage = $( '[data-rl-matrix-per-page]' );
		const live = $( '[data-rl-matrix-live]' );
		const toast = $( '[data-rl-matrix-toast]' );
		const form = el.closest( 'form' );
		// Without a save bar of its own (AccessMatrix's bar => false), the bar is the card's sticky footer (the admin
		// library's long-form footer: [data-ra-dirty-footer], its words [data-ra-dirty-text]), its Discard handled here.
		const host =
			! $( '[data-rl-matrix-savebar]' ) && form
				? form.closest( '.rooster-admin-card' )
				: null;
		const foot = host
			? host.querySelector( ':scope > [data-ra-dirty-footer]' )
			: null;
		const dirty =
			$( '[data-rl-matrix-dirty]' ) ||
			( foot ? foot.querySelector( '[data-ra-dirty-text]' ) : null );
		const bar = $( '[data-rl-matrix-savebar]' ) || foot;
		const num = ( n ) => Number( n ).toLocaleString( lang );
		const roles = Array.from(
			el.querySelectorAll( 'thead th[data-role]' )
		).map( ( th ) => ( {
			id: Number( th.getAttribute( 'data-role' ) ),
			name: th.getAttribute( 'data-name' ) || th.textContent.trim(),
		} ) );
		const courses = ( data.courses || [] ).map( ( c ) => {
			const lessons = ( c[ 4 ] || [] ).map( ( l ) => ( {
				id: Number( l[ 0 ] ),
				title: String( l[ 1 ] ),
			} ) );
			return {
				id: Number( c[ 0 ] ),
				title: String( c[ 1 ] ),
				top: String( c[ 2 ] || '' ),
				sub: String( c[ 3 ] || '' ),
				lessons,
				hay: fold(
					[ c[ 1 ], c[ 2 ], c[ 3 ] ]
						.concat( lessons.map( ( l ) => l.title ) )
						.join( ' ' )
				),
			};
		} );
		const lessonIds = {};
		courses.forEach( ( c ) => {
			lessonIds[ c.id ] = c.lessons.map( ( l ) => l.id );
		} );
		const model = createModel( data.rules || [], lessonIds );
		const open = new Set( ( data.open || [] ).map( Number ) );
		let size = Number( data.perPage ) || 0;
		let page = 1;
		let found = courses;
		let submitting = false;
		let toastTimer = null;

		const pages = () =>
			size > 0 ? Math.max( 1, Math.ceil( found.length / size ) ) : 1;
		const pageCourses = () =>
			size > 0 ? found.slice( ( page - 1 ) * size, page * size ) : found;

		function stateTitle( st ) {
			if ( st.state === 'all' ) {
				return l10n.all || '';
			}
			if ( st.state === 'some' ) {
				return fill( l10n.some || '', [ st.count, st.total ] );
			}
			return l10n.none || '';
		}

		function changedCourse( role, course ) {
			return (
				model.isChanged( keyOf( role, course, 0 ) ) ||
				( lessonIds[ course ] || [] ).some( ( item ) =>
					model.isChanged( keyOf( role, course, item ) )
				)
			);
		}

		// A cell edited and not saved yet: its class, and the vocabulary's word beside it (rule 2, data-state=changed).
		function changed( td, on ) {
			td.classList.toggle( 'is-changed', on );
			if ( on ) {
				td.setAttribute( 'data-state', 'changed' );
			} else {
				td.removeAttribute( 'data-state' );
			}
		}

		// The checkboxes in the table follow the model.
		function syncBox( input ) {
			const rule = parseKey( input.getAttribute( 'data-rule' ) );
			if ( ! rule ) {
				return;
			}
			const td = input.parentNode;
			if ( rule.item_id === 0 ) {
				const st = model.courseState(
					rule.job_role_id,
					rule.course_id
				);
				input.checked = st.state === 'all';
				input.indeterminate = st.state === 'some';
				input.setAttribute( 'data-state', st.state );
				input.setAttribute( 'data-view', st.state );
				input.title = stateTitle( st );
				changed(
					td,
					changedCourse( rule.job_role_id, rule.course_id )
				);
				return;
			}
			const key = keyOf( rule.job_role_id, rule.course_id, rule.item_id );
			input.checked = model.lessonOn(
				rule.job_role_id,
				rule.course_id,
				rule.item_id
			);
			changed( td, model.isChanged( key ) );
		}

		function syncBoxes( course ) {
			if ( ! tbody ) {
				return;
			}
			const scope = course
				? tbody.querySelectorAll(
						`tr[data-course="${ Number(
							course
						) }"] input[data-rule]`
				  )
				: tbody.querySelectorAll( 'input[data-rule]' );
			scope.forEach( syncBox );
		}

		function showToast( text ) {
			if ( ! toast || ! text ) {
				return;
			}
			toast.textContent = text;
			toast.hidden = false;
			win.clearTimeout( toastTimer );
			toastTimer = win.setTimeout( () => {
				toast.hidden = true;
			}, 4000 );
		}

		function syncDirty() {
			const n = model.dirtyCount();
			if ( dirty ) {
				dirty.textContent =
					n === 0
						? ''
						: fill( n === 1 ? l10n.dirtyOne : l10n.dirtyMany, [
								num( n ),
						  ] );
			}
			if ( bar ) {
				bar.hidden = n === 0;
			}
		}

		function cell( tag, cls, text, clip ) {
			const node = doc.createElement( tag );
			node.className = cls;
			if ( clip && text ) {
				const span = doc.createElement( 'span' );
				span.className = 'rooster-lms-matrix__clip';
				span.title = text;
				span.textContent = text;
				node.appendChild( span );
			} else {
				node.textContent = text;
			}
			return node;
		}

		function box( role, course, item, label ) {
			const td = doc.createElement( 'td' );
			td.className = 'rooster-lms-matrix__cell';
			const input = doc.createElement( 'input' );
			input.type = 'checkbox';
			input.className =
				'rooster-lms-matrix__box' +
				( item > 0 ? ' rooster-lms-matrix__box--lesson' : '' );
			input.setAttribute( 'data-rule', keyOf( role.id, course, item ) );
			input.setAttribute( 'aria-label', label );
			td.appendChild( input );
			syncBox( input );
			return td;
		}

		function courseRow( c, repeat ) {
			const tr = doc.createElement( 'tr' );
			tr.className =
				'rooster-lms-matrix__row is-course' +
				( open.has( c.id ) ? ' is-open' : '' );
			tr.setAttribute( 'data-course', String( c.id ) );
			tr.setAttribute( 'data-item', '0' );
			tr.appendChild(
				cell(
					'td',
					'rooster-lms-matrix__cat' +
						( repeat[ 0 ] ? ' is-repeat' : '' ),
					c.top,
					true
				)
			);
			tr.appendChild(
				cell(
					'td',
					'rooster-lms-matrix__sub' +
						( repeat[ 1 ] ? ' is-repeat' : '' ),
					c.sub,
					true
				)
			);
			const th = cell(
				'th',
				'rooster-lms-matrix__course',
				c.title,
				false
			);
			th.scope = 'row';
			tr.appendChild( th );
			const lesson = cell(
				'td',
				'rooster-lms-matrix__lesson',
				'',
				false
			);
			if ( c.lessons.length > 1 ) {
				const button = doc.createElement( 'button' );
				button.type = 'button';
				button.className = 'rooster-lms-matrix__toggle';
				button.setAttribute( 'data-rl-matrix-toggle', '' );
				button.setAttribute(
					'aria-expanded',
					open.has( c.id ) ? 'true' : 'false'
				);
				button.setAttribute(
					'aria-label',
					fill( l10n.lessonsOf, [ c.title ] )
				);
				button.innerHTML = CHEVRON;
				// The admin chrome kit's badge under the chrome (AccessMatrix::render() prints the same), ours elsewhere.
				const kit = win.roosterAdmin && win.roosterAdmin.ui;
				const badge = doc.createElement( 'span' );
				badge.className = kit
					? kit.classes.badge( 'mono', { sm: true } )
					: 'rooster-lms-badge rooster-lms-badge--sm';
				badge.textContent = fill( l10n.lessons, [
					num( c.lessons.length ),
				] );
				button.appendChild( badge );
				lesson.appendChild( button );
			}
			tr.appendChild( lesson );
			roles.forEach( ( role ) =>
				tr.appendChild(
					box(
						role,
						c.id,
						0,
						fill( l10n.courseLabel, [ role.name, c.title ] )
					)
				)
			);
			return tr;
		}

		function lessonRow( c, l ) {
			const tr = doc.createElement( 'tr' );
			tr.className = 'rooster-lms-matrix__row is-item';
			tr.setAttribute( 'data-course', String( c.id ) );
			tr.setAttribute( 'data-item', String( l.id ) );
			tr.appendChild(
				cell( 'td', 'rooster-lms-matrix__cat is-repeat', c.top, true )
			);
			tr.appendChild(
				cell( 'td', 'rooster-lms-matrix__sub is-repeat', c.sub, true )
			);
			tr.appendChild(
				cell(
					'td',
					'rooster-lms-matrix__course is-repeat',
					c.title,
					true
				)
			);
			const th = cell(
				'th',
				'rooster-lms-matrix__lesson',
				l.title,
				false
			);
			th.scope = 'row';
			tr.appendChild( th );
			roles.forEach( ( role ) =>
				tr.appendChild(
					box(
						role,
						c.id,
						l.id,
						fill( l10n.lessonLabel, [ role.name, l.title ] )
					)
				)
			);
			return tr;
		}

		function renderPager() {
			if ( ! pager ) {
				return;
			}
			const total = pages();
			pager.textContent = '';
			if ( total <= 1 ) {
				return;
			}
			const ul = doc.createElement( 'ul' );
			const step = ( glyph, label, target, on ) => {
				const li = doc.createElement( 'li' );
				const node = doc.createElement( on ? 'button' : 'span' );
				node.className = 'rooster-lms-table__page';
				node.setAttribute( 'aria-label', label );
				node.textContent = glyph;
				if ( on ) {
					node.type = 'button';
					node.setAttribute(
						'data-rl-matrix-page',
						String( target )
					);
				} else {
					node.setAttribute( 'aria-disabled', 'true' );
				}
				li.appendChild( node );
				ul.appendChild( li );
			};
			step( '«', l10n.first, 1, page > 1 );
			step( '‹', l10n.previous, page - 1, page > 1 );
			pageList( page, total ).forEach( ( p ) => {
				const li = doc.createElement( 'li' );
				if ( p === 0 ) {
					const gap = doc.createElement( 'span' );
					gap.className =
						'rooster-lms-table__page rooster-lms-table__page--gap';
					gap.setAttribute( 'aria-hidden', 'true' );
					gap.textContent = '…';
					li.appendChild( gap );
				} else {
					const b = doc.createElement( 'button' );
					b.type = 'button';
					b.className = 'rooster-lms-table__page';
					b.setAttribute( 'data-rl-matrix-page', String( p ) );
					b.setAttribute(
						'aria-label',
						fill( l10n.page, [ num( p ) ] )
					);
					if ( p === page ) {
						b.setAttribute( 'aria-current', 'page' );
					}
					b.textContent = num( p );
					li.appendChild( b );
				}
				ul.appendChild( li );
			} );
			step( '›', l10n.next, page + 1, page < total );
			step( '»', l10n.last, total, page < total );
			pager.appendChild( ul );
		}

		function renderMeta() {
			const total = courses.length;
			if ( count ) {
				count.textContent =
					found.length === total
						? fill( total === 1 ? l10n.countOne : l10n.countMany, [
								num( total ),
						  ] )
						: fill( l10n.countSome, [
								num( found.length ),
								num( total ),
						  ] );
			}
			if ( summary ) {
				const from =
					found.length === 0
						? 0
						: ( page - 1 ) * ( size || found.length ) + 1;
				const to =
					size > 0
						? Math.min( found.length, page * size )
						: found.length;
				summary.textContent =
					found.length === 0
						? ''
						: fill( l10n.showing, [
								num( from ),
								num( to ),
								num( found.length ),
						  ] );
			}
			if ( empty ) {
				empty.hidden = found.length > 0;
			}
			renderPager();
		}

		// Rebuilds the table body for the current page (and its open lesson rows).
		function render() {
			if ( ! tbody ) {
				return;
			}
			page = Math.max( 1, Math.min( page, pages() ) );
			const frag = doc.createDocumentFragment();
			let last = [ null, null ];
			pageCourses().forEach( ( c ) => {
				const repeat = [
					c.top === last[ 0 ],
					c.top === last[ 0 ] && c.sub === last[ 1 ],
				];
				last = [ c.top, c.sub ];
				frag.appendChild( courseRow( c, repeat ) );
				if ( open.has( c.id ) && c.lessons.length > 1 ) {
					c.lessons.forEach( ( l ) =>
						frag.appendChild( lessonRow( c, l ) )
					);
				}
			} );
			tbody.textContent = '';
			tbody.appendChild( frag );
			renderMeta();
		}

		function focusAfter( selector ) {
			const target = selector ? el.querySelector( selector ) : null;
			if ( target ) {
				target.focus();
			}
		}

		function filter( text ) {
			const query = fold( text );
			found = query
				? courses.filter( ( c ) => matches( query, c.hay ) )
				: courses;
			page = 1;
			render();
			if ( live ) {
				live.textContent = count ? count.textContent : '';
			}
			return found.length;
		}

		function goTo( target ) {
			page = target;
			render();
			const scroll = $( '.rooster-lms-matrix__scroll' );
			if ( scroll ) {
				scroll.scrollTop = 0;
			}
			if ( summary && live ) {
				live.textContent = summary.textContent;
			}
		}

		function setSize( value ) {
			const first = ( page - 1 ) * ( size || found.length );
			size = Math.max( 0, Number( value ) || 0 );
			page = size > 0 ? Math.floor( first / size ) + 1 : 1;
			doc.cookie = `${ COOKIE }=${ size }; path=/; max-age=31536000; SameSite=Lax`;
			render();
		}

		function onChange( event ) {
			const target = event.target;
			if ( target === perPage ) {
				setSize( perPage.value );
				return;
			}
			if (
				! target ||
				! target.matches ||
				! target.matches( 'input[data-rule]' )
			) {
				return;
			}
			const rule = parseKey( target.getAttribute( 'data-rule' ) );
			if ( ! rule ) {
				return;
			}
			submitting = false;
			if ( rule.item_id === 0 ) {
				model.setCourse(
					rule.job_role_id,
					rule.course_id,
					target.checked
				);
			} else {
				model.setLesson(
					rule.job_role_id,
					rule.course_id,
					rule.item_id,
					target.checked
				);
			}
			syncBoxes( rule.course_id );
			syncDirty();
		}

		function onClick( event ) {
			const target = event.target.closest
				? event.target.closest( 'button' )
				: null;
			if ( ! target || ! el.contains( target ) ) {
				return;
			}
			if ( target.hasAttribute( 'data-rl-matrix-toggle' ) ) {
				const course = Number(
					target.closest( 'tr' ).getAttribute( 'data-course' )
				);
				if ( open.has( course ) ) {
					open.delete( course );
				} else {
					open.add( course );
				}
				render();
				focusAfter(
					`tr[data-course="${ course }"][data-item="0"] [data-rl-matrix-toggle]`
				);
			} else if ( target.hasAttribute( 'data-rl-matrix-expand' ) ) {
				if ( target.getAttribute( 'data-rl-matrix-expand' ) === '1' ) {
					found.forEach(
						( c ) => c.lessons.length > 1 && open.add( c.id )
					);
				} else {
					open.clear();
				}
				render();
			} else if ( target.hasAttribute( 'data-rl-matrix-column' ) ) {
				const role = Number( target.getAttribute( 'data-role' ) );
				const on =
					target.getAttribute( 'data-rl-matrix-column' ) === '1';
				submitting = false;
				pageCourses().forEach( ( c ) =>
					model.setCourse( role, c.id, on )
				);
				syncBoxes();
				syncDirty();
			} else if ( target.hasAttribute( 'data-rl-matrix-page' ) ) {
				goTo( Number( target.getAttribute( 'data-rl-matrix-page' ) ) );
				focusAfter( '[data-rl-matrix-pager] [aria-current="page"]' );
			} else if ( target.hasAttribute( 'data-rl-matrix-discard' ) ) {
				model.reset();
				syncBoxes();
				syncDirty();
				showToast( l10n.discarded );
			}
		}

		el.addEventListener( 'change', onChange );
		el.addEventListener( 'click', onClick );
		if ( foot ) {
			foot.addEventListener( 'click', ( event ) => {
				const target = event.target.closest
					? event.target.closest( '[data-rl-matrix-discard]' )
					: null;
				if ( target ) {
					model.reset();
					syncBoxes();
					syncDirty();
					showToast( l10n.discarded );
				}
			} );
		}
		if ( search ) {
			search.addEventListener( 'input', () => filter( search.value ) );
			search.addEventListener( 'keydown', ( event ) => {
				if ( event.key === 'Escape' && search.value !== '' ) {
					event.preventDefault();
					search.value = '';
					filter( '' );
				}
				if ( event.key === 'Enter' ) {
					// Enter must not submit the grid's form.
					event.preventDefault();
				}
			} );
		}
		if ( form ) {
			form.addEventListener( 'submit', ( event ) => {
				if ( el.hasAttribute( 'data-rl-matrix-post' ) ) {
					if ( model.dirtyCount() === 0 ) {
						event.preventDefault();
						return;
					}
					const diff = model.diff();
					const write = ( name, list ) => {
						const field = form.querySelector(
							`input[name="${ name }"]`
						);
						if ( field ) {
							field.value = list
								.map( ( r ) =>
									keyOf(
										r.job_role_id,
										r.course_id,
										r.item_id
									)
								)
								.join( ',' );
						}
					};
					write( 'rules_add', diff.add );
					write( 'rules_remove', diff.remove );
					const submit =
						event.submitter ||
						( bar && bar.querySelector( '[type="submit"]' ) );
					if ( submit ) {
						win.setTimeout( () => {
							submit.disabled = true;
						}, 0 );
					}
				}
				submitting = true;
			} );
		}
		if ( win && win.addEventListener ) {
			win.addEventListener( 'beforeunload', ( event ) => {
				if (
					! submitting &&
					model.dirtyCount() > 0 &&
					doc.contains( el )
				) {
					event.preventDefault();
					event.returnValue = '';
				}
			} );
		}

		// The server rendered the first page: only the states it cannot print (indeterminate) are set.
		syncBoxes();
		syncDirty();
		if ( search && search.value ) {
			filter( search.value );
		}
		el.classList.add( 'is-ready' );
		el.setAttribute( 'data-ready', '' );

		return {
			model,
			filter,
			goTo,
			setSize,
			render,
			diff: () => model.diff(),
			dirtyCount: () => model.dirtyCount(),
			pageCourses: () => pageCourses().map( ( c ) => c.id ),

			/**
			 * After a save: the current ticks become the stored ones; the bar hides; a toast confirms.
			 */
			saved() {
				submitting = false;
				model.commit();
				syncBoxes();
				syncDirty();
				showToast( l10n.saved );
			},
		};
	}

	/**
	 * Wires every grid under a node (once each).
	 *
	 * @param {Document|Element} scope Scope.
	 */
	function init( scope ) {
		if ( ! scope || ! scope.querySelectorAll ) {
			return;
		}
		scope.querySelectorAll( '[data-rl-matrix]' ).forEach( ( el ) => {
			if ( ! instances.has( el ) ) {
				instances.set( el, create( el ) );
			}
		} );
	}

	/**
	 * The controller of the grid in (or around) an element.
	 *
	 * @param {Element} el A form, the grid, or anything inside it.
	 * @return {Object|null} Controller.
	 */
	function of( el ) {
		if ( ! el ) {
			return null;
		}
		const grid =
			( el.matches && el.matches( '[data-rl-matrix]' ) && el ) ||
			( el.querySelector && el.querySelector( '[data-rl-matrix]' ) ) ||
			( el.closest && el.closest( '[data-rl-matrix]' ) );
		if ( ! grid ) {
			return null;
		}
		if ( ! instances.has( grid ) ) {
			instances.set( grid, create( grid ) );
		}
		return instances.get( grid );
	}

	/**
	 * The unsaved diff of the grid in a form (portal store), or null when the form holds no grid.
	 *
	 * @param {Element} el Form.
	 * @return {{add: Array<Object>, remove: Array<Object>}|null} Diff.
	 */
	function diffOf( el ) {
		const ctl = of( el );
		return ctl ? ctl.diff() : null;
	}

	/**
	 * Tells the grid in a form that its diff was saved.
	 *
	 * @param {Element} el Form.
	 */
	function saved( el ) {
		const ctl = of( el );
		if ( ctl ) {
			ctl.saved();
		}
	}

	return {
		init,
		of,
		diffOf,
		saved,
		createModel,
		keyOf,
		parseKey,
		fold,
		matches,
		fill,
		pageList,
	};
} );
