/**
 * Rooster LMS → All courses (W2 cl1; CONTENT-LISTS-PLAN §3.2): the page's glue around the shared tree table
 * (assets/ui/tree-table.js, which saves moves and title edits itself through R301 and loads a course's curriculum
 * through R300). Here: the page's own drop rules (courses after the subcategories, sections after the lessons outside
 * a section, an item stays in its course), the row-menu actions ("Add a lesson…" through the Designer's type picker
 * (W2 lt), quick add of a section, "Add an existing lesson…", quick edit, required / preview flags, duplicate, delete
 * permanently), their dialogs (native <dialog>, labelled fields, focus back on the row) and the status line. Plain
 * script, no library (the type picker is its own build, read when the action runs); one global
 * (`window.roosterLmsCoursesPage`) and CommonJS for the tests (src/admin/courses-page.test.js).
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
	root.roosterLmsCoursesPage = api;
	if ( root.document ) {
		const start = () => api.init( root.document );
		if ( root.document.readyState === 'loading' ) {
			root.document.addEventListener( 'DOMContentLoaded', start );
		} else {
			start();
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const B = 'rooster-lms-courses';

	/**
	 * Fills %s / %1$s placeholders.
	 *
	 * @param {string} text   Template.
	 * @param {Array}  values Values.
	 * @return {string} Text.
	 */
	function fill( text, values ) {
		let next = 0;
		return String( text || '' ).replace( /%(?:(\d+)\$)?[sd]/g, ( m, n ) => {
			const v = n ? values[ Number( n ) - 1 ] : values[ next++ ];
			return v === undefined ? m : String( v );
		} );
	}

	/**
	 * Parses a row ID: { kind, category, course, id } or null (CoursesTree::parse()).
	 *
	 * @param {string} id Row ID.
	 * @return {Object|null} Parts.
	 */
	function parse( id ) {
		let m = /^k(\d+)$/.exec( String( id ) );
		if ( m ) {
			return {
				kind: 'category',
				category: Number( m[ 1 ] ),
				course: 0,
				id: Number( m[ 1 ] ),
			};
		}
		m = /^k(\d+)-c(\d+)(?:-([si])(\d+))?$/.exec( String( id ) );
		if ( ! m ) {
			return null;
		}
		let kind = 'course';
		if ( m[ 3 ] ) {
			kind = m[ 3 ] === 's' ? 'section' : 'item';
		}
		return {
			kind,
			category: Number( m[ 1 ] ),
			course: Number( m[ 2 ] ),
			id: kind === 'course' ? Number( m[ 2 ] ) : Number( m[ 4 ] ),
		};
	}

	/**
	 * The page's own drop rule (after the tree table's kind rules): '' when the place is allowed, else the reason
	 * code: 'below' (a course above a subcategory, a section above the lessons outside a section, an item below the
	 * sections), 'course' (an item into another course).
	 *
	 * @param {Object} model The tree model (get, children).
	 * @param {Object} op    {id, kind, parent, position}.
	 * @return {string} '' or a reason code.
	 */
	function dropRule( model, op ) {
		const kindOf = ( id ) => {
			const n = model.get( id );
			return n ? n.kind : '';
		};
		const sibs = model
			.children( op.parent )
			.filter( ( s ) => s !== String( op.id ) );
		const count = ( kind ) =>
			sibs.filter( ( s ) => kindOf( s ) === kind ).length;
		if ( op.kind === 'course' ) {
			return op.position < count( 'category' ) ? 'below' : '';
		}
		if ( op.kind === 'category' ) {
			// Owner 2026-10-20: a category goes among the categories (before the courses and "Uncategorised").
			if ( String( op.parent ) === 'k0' ) {
				return 'uncategorised';
			}
			const real = sibs.filter(
				( s ) => kindOf( s ) === 'category' && s !== 'k0'
			).length;
			return op.position > real ? 'below' : '';
		}
		if ( op.kind === 'section' ) {
			return op.position < count( 'item' ) ? 'below' : '';
		}
		if ( op.kind === 'item' ) {
			const from = parse( op.id );
			const to = parse( op.parent );
			if ( ! from || ! to || to.course !== from.course ) {
				return 'course';
			}
			if ( to.kind === 'course' && op.position > count( 'item' ) ) {
				return 'below';
			}
		}
		return '';
	}

	/**
	 * A REST call of the page (R302–R307): JSON in and out, the REST nonce; rejects with an Error whose message the
	 * user may read.
	 *
	 * @param {Object} config Page config (rest, nonce, lang, l10n).
	 * @param {string} method GET or POST.
	 * @param {string} path   Path under admin/course-list/.
	 * @param {Object} body   Body (POST) or query (GET).
	 * @return {Promise<Object>} Answer.
	 */
	function request( config, method, path, body ) {
		const win = root;
		let url = config.rest + path;
		// `_locale=user`: the answer (rows, messages) in the user's own language, not the site's (owner 2026-10-20).
		const query = Object.assign(
			{ lang: config.lang || '' },
			method === 'GET' ? body || {} : {},
			{ _locale: 'user' }
		);
		const parts = Object.keys( query )
			.filter( ( k ) => query[ k ] !== '' && query[ k ] !== undefined )
			.map(
				( k ) =>
					encodeURIComponent( k ) +
					'=' +
					encodeURIComponent( query[ k ] )
			);
		if ( parts.length ) {
			url +=
				( url.indexOf( '?' ) === -1 ? '?' : '&' ) + parts.join( '&' );
		}
		return win
			.fetch( url, {
				method,
				credentials: 'same-origin',
				headers: Object.assign(
					{
						Accept: 'application/json',
						'X-WP-Nonce': config.nonce || '',
					},
					method === 'GET'
						? {}
						: { 'Content-Type': 'application/json' }
				),
				body:
					method === 'GET' ? undefined : JSON.stringify( body || {} ),
			} )
			.then(
				( res ) =>
					res
						.json()
						.catch( () => ( {} ) )
						.then( ( json ) => {
							if ( ! res.ok ) {
								throw new Error(
									( json && json.message ) ||
										( config.l10n || {} ).noAnswer ||
										''
								);
							}
							if ( typeof config.onAnswer === 'function' ) {
								config.onAnswer( json ); // W2 review C-11: the curriculum rev of R302.
							}
							return json;
						} ),
				() => {
					throw new Error( ( config.l10n || {} ).noAnswer || '' );
				}
			);
	}

	/**
	 * The admin chrome kit's markup for scripts (rooster-admin 0.54.0) on a chrome screen, null elsewhere (where the
	 * page's own markup stays). Asked when a dialog opens: the chrome's script may run after this one.
	 *
	 * @param {Document} doc Document.
	 * @return {Object|null} window.roosterAdmin.ui.
	 */
	function kitOf( doc ) {
		const win = ( doc && doc.defaultView ) || null;
		return ( win && win.roosterAdmin && win.roosterAdmin.ui ) || null;
	}

	/**
	 * Builds an element.
	 *
	 * @param {Document} doc   Document.
	 * @param {string}   tag   Tag.
	 * @param {Object}   attrs Attributes (text: textContent).
	 * @param {Array}    kids  Children.
	 * @return {Element} Element.
	 */
	function h( doc, tag, attrs, kids ) {
		const el = doc.createElement( tag );
		Object.keys( attrs || {} ).forEach( ( k ) => {
			const v = attrs[ k ];
			if ( v === null || v === undefined || v === false ) {
				return;
			}
			if ( k === 'text' ) {
				el.textContent = String( v );
			} else if ( k === 'checked' || k === 'selected' || k === 'value' ) {
				el[ k ] = v;
			} else {
				el.setAttribute( k, v === true ? '' : String( v ) );
			}
		} );
		( kids || [] ).forEach( ( k ) => k && el.appendChild( k ) );
		return el;
	}

	let seq = 0;

	/**
	 * Opens a modal form: a native <dialog> (modal where supported) with a title, the fields, the error line and
	 * Cancel / submit; Escape cancels; the focus goes back to `back` when it closes.
	 *
	 * @param {Document} doc     Document.
	 * @param {Object}   options {title, fields: Element[], submit, onSubmit(form) => Promise, back: Element, l10n}.
	 * @return {Element} The dialog.
	 */
	function openDialog( doc, options ) {
		const id = `${ B }-dialog-${ ++seq }`;
		const kit = kitOf( doc );
		const error = h( doc, 'p', {
			class: `${ B }__error`,
			role: 'alert',
			hidden: true,
		} );
		const submit = kit
			? kit.button( options.submit, {
					variant: 'primary',
					size: 'sm',
					type: 'submit',
					doc,
			  } )
			: h( doc, 'button', {
					type: 'submit',
					class: 'rooster-lms-button rooster-lms-button--primary rooster-lms-button--sm',
					text: options.submit,
			  } );
		const cancel = kit
			? kit.button( options.l10n.cancel, {
					variant: 'ghost',
					size: 'sm',
					doc,
			  } )
			: h( doc, 'button', {
					type: 'button',
					class: 'rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm',
					text: options.l10n.cancel,
			  } );
		const title = h( doc, 'h2', {
			class: kit ? null : `${ B }__dialog-title`,
			id: id + '-title',
			text: options.title,
		} );
		let form;
		let dialog;
		if ( kit ) {
			// The admin chrome kit's dialog (Ui::dialog()'s header with its close, body and footer), in the chrome's
			// scope (`rooster-admin`, as the library's own dialogs at the page's end): its controls are the kit's.
			const x = h( doc, 'button', {
				type: 'button',
				class: 'rooster-admin-dialog__x',
				'aria-label': options.l10n.close || options.l10n.cancel,
			} );
			x.appendChild(
				kit.icon(
					'x',
					16,
					'rooster-admin-icon rooster-admin-icon--close',
					{
						doc,
					}
				)
			);
			x.addEventListener( 'click', () => dialog.closeDialog() );
			form = h(
				doc,
				'form',
				{ class: `${ B }__form`, method: 'dialog', novalidate: true },
				[
					h( doc, 'div', { class: 'rooster-admin-dialog__header' }, [
						title,
						x,
					] ),
					h(
						doc,
						'div',
						{ class: 'rooster-admin-dialog__body' },
						options.fields.concat( [ error ] )
					),
					h( doc, 'div', { class: 'rooster-admin-dialog__footer' }, [
						cancel,
						submit,
					] ),
				]
			);
			dialog = h(
				doc,
				'dialog',
				{
					class: 'rooster-admin-dialog rooster-admin-dialog--kit rooster-admin',
					'aria-labelledby': id + '-title',
					id,
				},
				[ form ]
			);
		} else {
			form = h(
				doc,
				'form',
				{ class: `${ B }__form`, method: 'dialog', novalidate: true },
				[ title ].concat( options.fields, [
					error,
					h( doc, 'p', { class: `${ B }__buttons` }, [
						cancel,
						submit,
					] ),
				] )
			);
			dialog = h(
				doc,
				'dialog',
				{
					class: `${ B }__dialog`,
					'aria-labelledby': id + '-title',
					id,
				},
				[ form ]
			);
		}
		const close = () => {
			if ( typeof dialog.close === 'function' && dialog.open ) {
				dialog.close();
			} else {
				dialog.removeAttribute( 'open' );
			}
			dialog.remove();
			if ( options.back && typeof options.back.focus === 'function' ) {
				options.back.focus();
			}
		};
		cancel.addEventListener( 'click', close );
		dialog.addEventListener( 'cancel', ( event ) => {
			event.preventDefault();
			close();
		} );
		dialog.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				close();
			}
		} );
		form.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			error.hidden = true;
			submit.disabled = true;
			Promise.resolve()
				.then( () => options.onSubmit( form ) )
				.then(
					() => close(),
					( e ) => {
						submit.disabled = false;
						error.textContent = fill( options.l10n.failed, [
							( e && e.message ) || options.l10n.noAnswer,
						] );
						error.hidden = false;
					}
				);
		} );
		doc.body.appendChild( dialog );
		if ( typeof dialog.showModal === 'function' ) {
			dialog.showModal();
		} else {
			dialog.setAttribute( 'open', '' );
		}
		const first = form.querySelector( 'input, select, textarea, button' );
		if ( first ) {
			first.focus();
		}
		dialog.closeDialog = close;
		return dialog;
	}

	/**
	 * A labelled text field.
	 *
	 * @param {Document} doc   Document.
	 * @param {string}   name  Name.
	 * @param {string}   label Label.
	 * @param {string}   value Value.
	 * @return {Element} Field.
	 */
	function textField( doc, name, label, value ) {
		const id = `${ B }-f-${ ++seq }`;
		return h( doc, 'p', { class: `${ B }__field` }, [
			h( doc, 'label', { for: id, text: label } ),
			h( doc, 'input', {
				type: 'text',
				class: kitOf( doc )
					? kitOf( doc ).classes.input()
					: 'rooster-lms-input',
				id,
				name,
				value: value || '',
				maxlength: 255,
			} ),
		] );
	}

	/**
	 * A labelled check box.
	 *
	 * @param {Document} doc     Document.
	 * @param {string}   name    Name.
	 * @param {string}   label   Label.
	 * @param {boolean}  checked Checked.
	 * @param {string}   value   Value.
	 * @return {Element} Field.
	 */
	function checkField( doc, name, label, checked, value ) {
		return h( doc, 'label', { class: `${ B }__check` }, [
			h( doc, 'input', {
				type: 'checkbox',
				name,
				checked: Boolean( checked ),
				value: value || '1',
			} ),
			h( doc, 'span', { text: label } ),
		] );
	}

	/**
	 * The page controller: wires a tree to its config.
	 *
	 * @param {Element} el     The page's [data-rl-courses] element.
	 * @param {Object}  tree   The tree table's controller.
	 * @param {Object}  config Page config.
	 * @return {Object} Page API (for the tests).
	 */
	function create( el, tree, config ) {
		const doc = el.ownerDocument;
		const l10n = config.l10n || {};
		const note = doc.querySelector( '[data-rl-courses-note]' );
		const table = el.querySelector( '[data-rl-tree]' ) || el;

		/**
		 * The status line: a message and links (built as elements, never HTML).
		 *
		 * @param {string} text  Message.
		 * @param {Array}  links [{label, href}].
		 */
		function status( text, links ) {
			if ( ! note ) {
				return;
			}
			note.textContent = text;
			( links || [] ).forEach( ( link ) => {
				note.appendChild( doc.createTextNode( ' ' ) );
				note.appendChild(
					h( doc, 'a', { href: link.href, text: link.label } )
				);
			} );
		}

		const rowEl = ( id ) => tree.row( id );
		const dataOf = ( id ) => {
			const tr = rowEl( id );
			return tr ? tr.dataset : {};
		};

		/**
		 * Puts new rows under their parent: opens a lazy course first (its answer holds them), else adds them.
		 *
		 * @param {string} courseRow Course row ID.
		 * @param {Array}  rows      rows_json() rows.
		 * @return {Promise} Done.
		 */
		function place( courseRow, rows ) {
			const node = tree.tree.get( courseRow );
			if ( node && node.lazy && ! node.loaded ) {
				return Promise.resolve( tree.load( courseRow ) ).then( () =>
					tree.open( courseRow )
				);
			}
			tree.addRows( rows, courseRow );
			tree.open( courseRow );
			return Promise.resolve();
		}

		/**
		 * Quick add of a section (a title, then the section in place).
		 *
		 * @param {string} kind section.
		 * @param {string} id   The row the menu was opened on (a course).
		 */
		function quickAdd( kind, id ) {
			const at = parse( id );
			const courseRow = `k${ at.category }-c${ at.course }`;
			const section = at.kind === 'section' ? at.id : 0;
			openDialog( doc, {
				title: l10n.newSection,
				fields: [ textField( doc, 'title', l10n.title, '' ) ],
				submit: l10n.add,
				back: rowEl( id ),
				l10n,
				onSubmit: ( form ) => {
					const title = form.elements.title.value.trim();
					if ( ! title ) {
						return Promise.reject(
							new Error( l10n.titleRequired )
						);
					}
					return request(
						config,
						'POST',
						`courses/${ at.course }/items`,
						{
							kind,
							title,
							section_id: section,
							row: courseRow,
						}
					).then( ( answer ) => {
						status( fill( l10n.created, [ title ] ) );
						tree.announce( fill( l10n.created, [ title ] ) );
						return place( courseRow, answer.rows || [] );
					} );
				},
			} );
		}

		/**
		 * The lesson type picker (W2 lt: the Designer's, build/admin/lesson-picker.js), or null without its build.
		 *
		 * @return {Object|null} { open }.
		 */
		function picker() {
			const lib = root.roosterLms && root.roosterLms.lessonPicker;
			return config.picker && lib && typeof lib.open === 'function'
				? lib
				: null;
		}

		/**
		 * "Add a lesson…" (W2 lt): the Designer's type picker, then R302 creates the lesson of that kind through the
		 * Designer's UnitFactory (a draft named after its kind, at the end of the course or the section); the row is
		 * placed and its title opens for editing; the status line links the editors. Without the picker's build: a
		 * text lesson.
		 *
		 * @param {string} id The row the menu was opened on (a course or a section).
		 * @return {Promise|undefined} The creation when no picker is shown.
		 */
		function addLesson( id ) {
			const at = parse( id );
			const courseRow = `k${ at.category }-c${ at.course }`;
			const section = at.kind === 'section' ? at.id : 0;
			const make = ( kind ) => {
				status( l10n.saving );
				return request(
					config,
					'POST',
					`courses/${ at.course }/items`,
					{
						kind,
						title: '',
						section_id: section,
						row: courseRow,
					}
				).then(
					( answer ) => {
						const made = answer.created || {};
						const links = [];
						if ( made.edit_url ) {
							links.push( {
								label: l10n.openEditor,
								href: made.edit_url,
							} );
						}
						if ( made.designer_url ) {
							// W2 ed: the user's default editor first (R302 `primary`).
							links[
								made.primary === 'designer' ? 'unshift' : 'push'
							]( {
								label: l10n.openDesigner,
								href: made.designer_url,
							} );
						}
						( made.translate || [] ).forEach( ( t ) =>
							links.push( {
								label: fill( l10n.translate, [ t.label ] ),
								href: t.url,
							} )
						);
						const text = fill( l10n.created, [ made.title || '' ] );
						status( text, links );
						tree.announce( text );
						const row = ( answer.rows || [] )[ 0 ];
						return place( courseRow, answer.rows || [] ).then(
							() => {
								if ( row && tree.row( row.id ) ) {
									tree.startEdit( row.id, 'title' );
								}
							}
						);
					},
					( e ) => status( fill( l10n.failed, [ e.message ] ) )
				);
			};
			const lib = picker();
			if ( ! lib ) {
				return make( 'text' );
			}
			lib.open( {
				courseId: at.course,
				facts: config.picker,
				onPick: ( kind ) => make( kind ),
			} );
			return undefined;
		}

		/**
		 * "Add an existing lesson…": search (R307), pick, add (R302 existing).
		 *
		 * @param {string} id The course or section row.
		 */
		function addExisting( id ) {
			const at = parse( id );
			const courseRow = `k${ at.category }-c${ at.course }`;
			const section = at.kind === 'section' ? at.id : 0;
			const searchId = `${ B }-s-${ ++seq }`;
			const input = h( doc, 'input', {
				type: 'search',
				class: kitOf( doc )
					? kitOf( doc ).classes.input()
					: 'rooster-lms-input',
				id: searchId,
				autocomplete: 'off',
			} );
			const list = h( doc, 'div', {
				class: `${ B }__picks`,
				role: 'group',
				'aria-label': l10n.addExisting,
				'aria-live': 'polite',
			} );
			let timer = null;
			const search = () => {
				list.textContent = l10n.searching;
				request( config, 'GET', `courses/${ at.course }/candidates`, {
					search: input.value.trim(),
				} ).then(
					( answer ) => {
						list.textContent = '';
						const items = answer.items || [];
						if ( ! items.length ) {
							list.textContent = l10n.noneFound;
						}
						items.forEach( ( item ) =>
							list.appendChild(
								checkField(
									doc,
									'unit',
									`${ item.title } (${ item.type } · ${ item.status })`,
									false,
									String( item.unit )
								)
							)
						);
					},
					( e ) => {
						list.textContent = e.message;
					}
				);
			};
			input.addEventListener( 'input', () => {
				root.clearTimeout( timer );
				timer = root.setTimeout( search, 250 );
			} );
			openDialog( doc, {
				title: l10n.addExisting,
				fields: [
					h( doc, 'p', { class: `${ B }__field` }, [
						h( doc, 'label', { for: searchId, text: l10n.search } ),
						input,
					] ),
					list,
				],
				submit: l10n.add,
				back: rowEl( id ),
				l10n,
				onSubmit: ( form ) => {
					const units = Array.from(
						form.querySelectorAll( 'input[name="unit"]:checked' )
					).map( ( c ) => Number( c.value ) );
					if ( ! units.length ) {
						return Promise.reject( new Error( l10n.noneFound ) );
					}
					return request(
						config,
						'POST',
						`courses/${ at.course }/items`,
						{
							kind: 'existing',
							unit_ids: units,
							section_id: section,
							row: courseRow,
						}
					).then( ( answer ) => {
						status( fill( l10n.added, [ units.length ] ) );
						return place( courseRow, answer.rows || [] );
					} );
				},
			} );
			search();
		}

		/**
		 * Quick edit of a course: title, slug, status, categories (R303 / R304).
		 *
		 * @param {string} id Course row.
		 */
		function quickEdit( id ) {
			const at = parse( id );
			return request( config, 'GET', `courses/${ at.course }` ).then(
				( values ) => {
					const statusId = `${ B }-f-${ ++seq }`;
					const select = h( doc, 'select', {
						class: kitOf( doc )
							? kitOf( doc ).classes.select()
							: 'rooster-lms-select',
						id: statusId,
						name: 'status',
					} );
					( config.statuses || [] ).forEach( ( s ) => {
						const allowed =
							s.value === values.status ||
							values.can_publish ||
							( s.value !== 'publish' && s.value !== 'private' );
						if ( allowed ) {
							select.appendChild(
								h( doc, 'option', {
									value: s.value,
									text: s.label,
									selected: s.value === values.status,
								} )
							);
						}
					} );
					const filed = ( values.categories || [] ).map( Number );
					const cats = h(
						doc,
						'fieldset',
						{ class: `${ B }__cats` },
						[ h( doc, 'legend', { text: l10n.categories } ) ]
					);
					( config.categories || [] ).forEach( ( c ) => {
						const field = checkField(
							doc,
							'category',
							c.name,
							filed.indexOf( Number( c.id ) ) !== -1,
							String( c.id )
						);
						field.style.paddingInlineStart =
							Math.min( 6, Number( c.depth ) || 0 ) * 16 + 'px';
						cats.appendChild( field );
					} );
					openDialog( doc, {
						title: l10n.quickEdit,
						fields: [
							textField( doc, 'title', l10n.title, values.title ),
							textField( doc, 'slug', l10n.slug, values.slug ),
							h( doc, 'p', { class: `${ B }__field` }, [
								h( doc, 'label', {
									for: statusId,
									text: l10n.status,
								} ),
								select,
							] ),
							cats,
						],
						submit: l10n.save,
						back: rowEl( id ),
						l10n,
						onSubmit: ( form ) => {
							const title = form.elements.title.value.trim();
							if ( ! title ) {
								return Promise.reject(
									new Error( l10n.titleRequired )
								);
							}
							const categories = Array.from(
								form.querySelectorAll(
									'input[name="category"]:checked'
								)
							).map( ( c ) => Number( c.value ) );
							const body = {
								post: values.post,
								title,
								slug: form.elements.slug.value.trim(),
							};
							if (
								form.elements.status.value !== values.status
							) {
								body.status = form.elements.status.value;
							}
							const same =
								categories.length === filed.length &&
								categories.every(
									( c ) => filed.indexOf( c ) !== -1
								);
							if ( ! same ) {
								body.categories = categories;
							}
							return request(
								config,
								'POST',
								`courses/${ at.course }`,
								body
							).then( ( answer ) => {
								if ( answer.reload ) {
									status( l10n.reloading );
									root.location.reload();
									return;
								}
								// Every row of this course (one per category) shows the new title.
								tree.tree.order().forEach( ( rid ) => {
									const p = parse( rid );
									if (
										p &&
										p.kind === 'course' &&
										p.course === at.course
									) {
										tree.setText(
											rid,
											'title',
											answer.title
										);
									}
								} );
								status( l10n.saved );
							} );
						},
					} );
				},
				( e ) => status( fill( l10n.failed, [ e.message ] ) )
			);
		}

		/**
		 * Required and free preview of an item (R305).
		 *
		 * @param {string} id Item row.
		 */
		function flags( id ) {
			const at = parse( id );
			const d = dataOf( id );
			openDialog( doc, {
				title: l10n.flags,
				fields: [
					checkField(
						doc,
						'required',
						l10n.required,
						d.xRequired === '1'
					),
					checkField(
						doc,
						'preview',
						l10n.preview,
						d.xPreview === '1'
					),
				],
				submit: l10n.save,
				back: rowEl( id ),
				l10n,
				onSubmit: ( form ) =>
					request( config, 'POST', `items/${ at.id }`, {
						required: form.elements.required.checked,
						preview: form.elements.preview.checked,
					} ).then( ( answer ) => {
						const tr = rowEl( id );
						if ( tr ) {
							tr.setAttribute(
								'data-x-required',
								answer.required ? '1' : '0'
							);
							tr.setAttribute(
								'data-x-preview',
								answer.preview ? '1' : '0'
							);
							// The status cell: the post's status, then the flags.
							const cell = tr.querySelector(
								'[data-col="status"]'
							);
							if ( cell ) {
								const parts = [
									cell.textContent.split( ' · ' )[ 0 ],
								];
								if ( ! answer.required ) {
									parts.push( l10n.optional );
								}
								if ( answer.preview ) {
									parts.push( l10n.freePreview );
								}
								cell.textContent = parts.join( ' · ' );
							}
						}
						status( l10n.saved );
					} ),
			} );
		}

		/**
		 * Duplicate a course (R306), then the Drafts view with the copy.
		 *
		 * @param {string} id Course row.
		 */
		function duplicate( id ) {
			const at = parse( id );
			status( l10n.saving );
			return request(
				config,
				'POST',
				`courses/${ at.course }/duplicate`,
				{}
			).then(
				( answer ) => {
					status( fill( l10n.duplicated, [ answer.title ] ), [
						{ label: l10n.openCopy, href: answer.edit_url },
					] );
					tree.announce( fill( l10n.duplicated, [ answer.title ] ) );
				},
				( e ) => status( fill( l10n.failed, [ e.message ] ) )
			);
		}

		/**
		 * Delete permanently (Trash view): asks, then core's link.
		 *
		 * @param {string} id Course row.
		 */
		function remove( id ) {
			const url = dataOf( id ).xDelete;
			if ( url && root.confirm( l10n.confirmDelete ) ) {
				root.location.assign( url );
			}
		}

		/**
		 * Owner 2026-10-20: a category's order of courses (R301 `order`): the Category tree's choices in a dialog; the
		 * category's course rows take the new order, its status cell says it, and Undo puts the order before back.
		 *
		 * @param {string} id Category row.
		 */
		function courseOrder( id ) {
			const node = tree.tree.get( id );
			const current = dataOf( id ).xOrder || 'manual';
			const selectId = `${ B }-order-${ id }`;
			const select = h( doc, 'select', {
				name: 'sorting',
				id: selectId,
				class: kitOf( doc )
					? kitOf( doc ).classes.select()
					: 'rooster-lms-select',
			} );
			( config.orders || [] ).forEach( ( o ) => {
				select.appendChild(
					h( doc, 'option', {
						value: o.value,
						text: o.label,
						selected: o.value === current,
					} )
				);
			} );
			openDialog( doc, {
				title: `${ l10n.courseOrder }: ${ node ? node.title : '' }`,
				fields: [
					h( doc, 'p', { class: `${ B }__field` }, [
						h( doc, 'label', {
							for: selectId,
							text: l10n.courseOrder,
						} ),
						select,
					] ),
				],
				submit: l10n.save,
				back: rowEl( id ),
				l10n,
				onSubmit: () => setOrder( id, select.value, true ),
			} );
		}

		/**
		 * Saves a category's order of courses (R301 `order`) and applies the answer: the category's course rows in the
		 * new order, its status cell, a toast (with Undo the first time).
		 *
		 * @param {string}  id       Category row.
		 * @param {string}  value    Order slug.
		 * @param {boolean} undoable Whether the toast offers Undo.
		 * @return {Promise} Done (rejects with the server's reason).
		 */
		function setOrder( id, value, undoable ) {
			return request( config, 'POST', 'save', {
				op: 'order',
				id,
				kind: 'category',
				sorting: value,
			} ).then( ( answer ) => {
				const tr = rowEl( id );
				if ( tr ) {
					tr.setAttribute( 'data-x-order', answer.course_order );
					const cell = tr.querySelector( '[data-col="status"]' );
					if ( cell ) {
						cell.textContent = answer.status || '';
					}
				}
				const kids = tree.tree.children( id );
				const first = kids.filter( ( k ) => {
					const n = tree.tree.get( k );
					return n && n.kind === 'category';
				} ).length;
				( answer.rows || [] )
					.filter( ( r ) => kids.indexOf( r ) !== -1 )
					.forEach( ( r, i ) => tree.tree.move( r, id, first + i ) );
				tree.sync();
				const node = tree.tree.get( id );
				const was = answer.course_order_was;
				tree.toast(
					fill( l10n.orderSaved, [ node ? node.title : '' ] ),
					{
						tone: 'success',
						undo:
							undoable && was && was !== answer.course_order
								? () =>
										setOrder( id, was, false ).catch(
											( e ) =>
												status(
													fill( l10n.failed, [
														e.message,
													] )
												)
										)
								: undefined,
					}
				);
			} );
		}

		const handlers = {
			'course-order': courseOrder,
			'new-lesson': addLesson,
			'new-section': ( id ) => quickAdd( 'section', id ),
			'add-existing': addExisting,
			'quick-edit': quickEdit,
			flags,
			duplicate,
			delete: remove,
		};

		table.addEventListener( 'rl-tree:action', ( event ) => {
			const run = handlers[ event.detail.action ];
			if ( run ) {
				run( String( event.detail.id ) );
			}
		} );
		// L2 (8 Nov 2026): the selected courses' Archive / Unarchive, one POST to admin-post (CoursesPage::bulk()). A
		// course filed in several categories has a row in each: it is sent once.
		el.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '[data-rl-courses-bulk]' );
			const bulk = config.bulk;
			if ( ! button || ! bulk ) {
				return;
			}
			const ids = [];
			( tree.selected() || [] ).forEach( ( id ) => {
				const match = /-c(\d+)$/.exec( String( id ) );
				if ( match && ids.indexOf( match[ 1 ] ) < 0 ) {
					ids.push( match[ 1 ] );
				}
			} );
			if ( ! ids.length ) {
				return;
			}
			button.setAttribute( 'aria-busy', 'true' );
			button.disabled = true;
			const form = doc.createElement( 'form' );
			form.method = 'post';
			form.action = bulk.url;
			form.hidden = true;
			const field = ( name, value ) => {
				const input = doc.createElement( 'input' );
				input.type = 'hidden';
				input.name = name;
				input.value = value;
				form.appendChild( input );
			};
			field( 'action', bulk.action );
			field( '_wpnonce', bulk.nonce );
			field( 'op', button.getAttribute( 'data-rl-courses-bulk' ) );
			ids.forEach( ( id ) => field( 'courses[]', id ) );
			doc.body.appendChild( form );
			form.submit();
		} );
		table.addEventListener( 'rl-tree:beforemove', ( event ) => {
			const code = dropRule( tree.tree, event.detail.op );
			if ( code ) {
				event.preventDefault();
				const reasons = {
					course: l10n.otherCourse,
					uncategorised: l10n.noCategory,
				};
				event.detail.reason = reasons[ code ] || l10n.kindBelow;
			}
		} );

		// W2 review C-11: the curriculum rev of each course whose rows the page shows (R300, R301, R302 answer it) goes
		// with every move of a section or an item (R301 `rev`); a stale one (409) changed nothing: the course's rows are
		// read again as they are now, and the page says so.
		const revs = new Map();
		const keepRev = ( answer ) => {
			const c = answer && answer.curriculum;
			if ( c && c.course && c.rev ) {
				revs.set( String( c.course ), String( c.rev ) );
			}
		};
		config.onAnswer = keepRev;
		[ 'rl-tree:children', 'rl-tree:move', 'rl-tree:edit' ].forEach(
			( name ) =>
				table.addEventListener( name, ( event ) =>
					keepRev( event.detail.answer )
				)
		);
		table.addEventListener( 'rl-tree:save', ( event ) => {
			const op = event.detail.op;
			const at = op && op.op === 'move' ? parse( op.id ) : null;
			if (
				at &&
				( op.kind === 'section' || op.kind === 'item' ) &&
				revs.has( String( at.course ) )
			) {
				op.rev = revs.get( String( at.course ) );
			}
		} );

		/**
		 * Reads a course's rows again (its curriculum changed elsewhere).
		 *
		 * @param {string} courseRow Course row ID.
		 * @return {Promise} Done.
		 */
		function reloadCourse( courseRow ) {
			const node = tree.tree.get( courseRow );
			if ( ! node ) {
				return Promise.resolve();
			}
			tree.tree
				.children( courseRow )
				.slice()
				.forEach( ( id ) => tree.removeRow( id ) );
			node.loaded = false;
			node.lazy = true;
			return Promise.resolve( tree.load( courseRow ) ).then( () =>
				tree.open( courseRow )
			);
		}
		table.addEventListener( 'rl-tree:error', ( event ) => {
			const { op, error } = event.detail;
			const at = op ? parse( op.id ) : null;
			if (
				! at ||
				! error ||
				error.code !== 'rooster_lms_stale_curriculum'
			) {
				return;
			}
			const courseRow = `k${ at.category }-c${ at.course }`;
			revs.delete( String( at.course ) );
			reloadCourse( courseRow ).then( () => {
				const node = tree.tree.get( courseRow );
				const text = fill( l10n.stale || '', [
					node ? node.title : '',
				] );
				status( text );
				tree.announce( text );
			} );
		} );

		// W2 review C-10: the course move that switched its category to manual order answers the order before
		// (course_order_was); the Undo of that move sends it back (R301 `sorting`), so the category is sorted as before.
		const sortings = new WeakMap();
		const restoring = new Map();
		table.addEventListener( 'rl-tree:move', ( event ) => {
			const { op, answer } = event.detail;
			if (
				op &&
				op.kind === 'course' &&
				! op.undo &&
				answer &&
				answer.course_order_was
			) {
				sortings.set( op, String( answer.course_order_was ) );
			}
		} );
		table.addEventListener( 'rl-tree:undo', ( event ) => {
			const op = event.detail.op;
			if ( op && sortings.has( op ) ) {
				restoring.set( op.id, sortings.get( op ) );
			}
		} );
		table.addEventListener( 'rl-tree:save', ( event ) => {
			const op = event.detail.op;
			if ( op && op.op === 'move' && op.undo && restoring.has( op.id ) ) {
				op.sorting = restoring.get( op.id );
				restoring.delete( op.id );
			}
		} );
		if ( config.search ) {
			const input = el.querySelector( '[data-rl-tree-search]' );
			if ( input ) {
				input.value = config.search;
			}
			tree.filter( config.search );
		}
		return {
			quickAdd,
			addLesson,
			addExisting,
			quickEdit,
			flags,
			duplicate,
			remove,
			status,
			place,
		};
	}

	/**
	 * Wires the page in a document (after tree-table.js wired the tree).
	 *
	 * @param {Document} doc Document.
	 * @return {Object|null} Page API.
	 */
	function init( doc ) {
		const el = doc.querySelector( '[data-rl-courses]' );
		const lib = root.roosterLmsTreeTable;
		if ( ! el || ! lib ) {
			return null;
		}
		const table = el.querySelector( '[data-rl-tree]' );
		const tree = table ? lib.of( table ) || lib.create( table ) : null;
		if ( ! tree ) {
			return null;
		}
		let config = {};
		try {
			config = JSON.parse(
				el.getAttribute( 'data-rl-courses-config' ) || '{}'
			);
		} catch ( e ) {
			config = {};
		}
		return create( el, tree, config );
	}

	return { init, create, parse, dropRule, request, fill, openDialog };
} );
