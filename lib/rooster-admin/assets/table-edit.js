/**
 * Editable cells of the local table (0.52.0; docs/FRONT-TABLES.md step 4, CONTRACT 8.2 "Editable cells"). The owner:
 * "applications where we want our datatable fields / cells to be editable … a solid superset that covers all
 * possible needs". A cell the viewer may edit holds the wrapper Ui::editable() prints: its type (text, number, date,
 * select, toggle), its row, its field, its value and an "Edit" button. edit( scope, { save } ) makes every such cell
 * of the scope editable:
 *
 * - The button opens the field in place, or (opts.open) a double click on the cell ('dblclick'), or a click or tap
 *   on it ('click': a stock take, one tap per cell); the button stays for the keyboard. Enter or leaving the cell (a
 *   click elsewhere, Tab to the next cell's button) saves, Escape cancels, the focus comes back to the button. A value
 *   left as it was saves nothing. A choice saves when it is picked; a toggle on change.
 * - A choice is the kit's combobox where select.js runs (the admin): upgraded when the field opens, its list (in
 *   <body>) part of the cell while it is open, removed with the field. Elsewhere (the front) the native select.
 * - The cost is KTUI's: one click and one change listener per scope, a field built only when a cell opens, and after a
 *   save one row read again by the engine (refresh()), not the list.
 * - save( { row, key, value } ) is the product's (its REST route checks the right and validates) and resolves with
 *   { html, value, f, s, text }, each optional: the cell's new markup (escaped by the server), the stored value, the
 *   row's new filter and sort values, its new search text. They go into the shown row and into the template's row of
 *   the same id (`data-ra-row`), so the local table's filters, search and order stay true without a reload.
 * - A refusal (a rejected promise; its message is said) keeps the field open with the typed value and the error under
 *   it; a refused toggle goes back and shows its reason. Saves of a scope run one at a time.
 * - "Saved" is said in the scope's `[data-ra-edit-live]` region, else the page's, else one the editor adds; a product
 *   with its own announcer passes announce( text ).
 *
 * Plain JavaScript like the engine (no build needed by a consumer): it adds edit() to window.roosterTable (and the
 * admin's roosterAdminTable, the same object), loaded after table.js, on the front through rooster_table_engine( …,
 * array( 'edit' => true ) ).
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	const engine = root.roosterTable || root.roosterAdminTable;
	if ( engine ) {
		engine.edit = api.edit;
	}
	root.roosterTableEdit = api;
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	// A table that declares its save (0.63.0, Ui::table()'s `edit`) is wired once the document is read.
	const doc = root && root.document;
	if ( doc && doc.querySelectorAll ) {
		if ( 'loading' === doc.readyState ) {
			doc.addEventListener( 'DOMContentLoaded', () => api.wire( doc ) );
		} else {
			api.wire( doc );
		}
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const TYPES = [ 'text', 'number', 'date', 'datetime', 'select' ];

	const lists = new WeakMap(); // a shared list's element => its pairs, read once

	// A select's options: data-ra-options, JSON (an object value => label, or a list of [value, label]); 0.62.1: or a
	// shared list named by data-ra-options-ref (Ui::choices(): a <template data-ra-choices> in the cell's table, else in
	// the page).
	function optionsOf( wrapper ) {
		const ref = wrapper.getAttribute( 'data-ra-options-ref' );
		let source = wrapper;
		if ( ref ) {
			const sel = 'template[data-ra-choices="' + ref.replace( /["\\]/g, '\\$&' ) + '"]';
			const frame = wrapper.closest( '.rooster-admin-table, [data-ra-table]' );
			source = ( frame && frame.querySelector( sel ) ) || wrapper.ownerDocument.querySelector( sel ) || wrapper;
			if ( lists.has( source ) ) {
				return lists.get( source );
			}
		}
		let raw = {};
		try {
			raw = JSON.parse( source.getAttribute( 'data-ra-options' ) || '{}' ) || {};
		} catch ( e ) {
			raw = {};
		}
		const pairs = Array.isArray( raw ) ? raw.map( ( pair ) => [ String( pair[ 0 ] ), String( pair[ 1 ] ) ] ) : Object.keys( raw ).map( ( k ) => [ k, String( raw[ k ] ) ] );
		if ( ref && source !== wrapper ) {
			lists.set( source, pairs );
		}
		return pairs;
	}

	// The text a value shows as, when the server sends no markup: a select's label, else the value.
	function shownText( wrapper, value ) {
		if ( wrapper.getAttribute( 'data-ra-edit' ) === 'select' ) {
			const hit = optionsOf( wrapper ).find( ( pair ) => pair[ 0 ] === String( value ) );
			return hit ? hit[ 1 ] : String( value );
		}
		return String( value );
	}

	// The first element of a list whose attribute is the value (no selector built from data: nothing to escape).
	function byAttr( list, name, value ) {
		return Array.prototype.find.call( list, ( el ) => el.getAttribute( name ) === value ) || null;
	}

	// A row's JSON attribute merged with new values (the filter values, the sort values).
	function merge( tr, name, next ) {
		if ( ! tr || ! next || typeof next !== 'object' ) {
			return;
		}
		let now = {};
		try {
			now = JSON.parse( tr.getAttribute( name ) || '{}' ) || {};
		} catch ( e ) {
			now = {};
		}
		tr.setAttribute( name, JSON.stringify( Object.assign( now, next ) ) );
	}

	/**
	 * Makes the editable cells of a scope (a table frame, a page) editable.
	 *
	 * @param {Element|Document} scope Where the cells are (and the table's template).
	 * @param {Object}           opts  {save( {row, key, value, wrapper} ): Promise<{html, value, f, s, text}>, open:
	 *                                 'button' (the default), 'dblclick' or 'click', labels: {failed, required,
	 *                                 invalid, saved}, announce( text )}.
	 * @return {{open: Function, destroy: Function}} Controller.
	 */
	function edit( scope, opts ) {
		const o = opts || {};
		// The words: English here, the site's language from the page (roosterTableEditLabels, printed before this
		// script by the loader and by rooster_table_engine()), a product's own over both.
		const labels = Object.assign( { failed: 'Not saved', required: 'A value is needed', invalid: 'Not a valid value', saved: 'Saved' }, root.roosterTableEditLabels || {}, o.labels || {} );
		const doc = scope.ownerDocument || scope;
		let chain = Promise.resolve();
		let live = null;
		const mode = [ 'click', 'dblclick' ].indexOf( o.open ) > -1 ? o.open : 'button';
		if ( mode !== 'button' && scope.classList ) {
			scope.classList.add( 'is-edit-' + mode ); // the stylesheet's hint: the cell is the target
		}
		const say = ( text ) => {
			if ( typeof o.announce === 'function' ) {
				o.announce( text );
				return;
			}
			live = live || scope.querySelector( '[data-ra-edit-live]' ) || doc.querySelector( '[data-ra-edit-live]' );
			if ( ! live ) {
				live = doc.createElement( 'p' );
				live.className = 'screen-reader-text';
				live.setAttribute( 'data-ra-edit-live', '' );
				live.setAttribute( 'role', 'status' );
				live.setAttribute( 'aria-live', 'polite' );
				doc.body.appendChild( live );
			}
			// Emptied first, so a second "Saved" is said again.
			live.textContent = '';
			( doc.defaultView || root ).setTimeout( () => {
				live.textContent = text;
			}, 30 );
		};
		// A cell's visible error (a field's, or a refused toggle's), an alert: it is said where it is shown.
		const errorOf = ( wrapper ) => {
			let error = wrapper.querySelector( '.rooster-admin-edit__error' );
			if ( ! error ) {
				error = doc.createElement( 'span' );
				error.className = 'rooster-admin-edit__error';
				error.setAttribute( 'role', 'alert' );
				error.hidden = true;
				wrapper.appendChild( error );
			}
			return error;
		};
		const queue = ( job ) => {
			chain = chain.then( job, job );
			return chain;
		};
		const save = ( wrapper, value ) =>
			Promise.resolve().then( () =>
				o.save( {
					row: wrapper.getAttribute( 'data-ra-row' ),
					key: wrapper.getAttribute( 'data-ra-key' ),
					value,
					wrapper,
				} )
			);

		// The shown row and the template's row of the same id take the saved value (the local table stays true).
		const settle = ( wrapper, value, res ) => {
			const r = res || {};
			const stored = r.value !== undefined ? String( r.value ) : String( value );
			const key = wrapper.getAttribute( 'data-ra-key' );
			const id = wrapper.getAttribute( 'data-ra-row' );
			const rows = [ wrapper.closest( 'tr' ) ];
			const frame = wrapper.closest( '[data-ra-table], .rooster-lms-table-frame, .rooster-admin-table' ) || scope;
			const template = frame.querySelector && frame.querySelector( 'template[data-ra-rows]' );
			if ( template && template.content && id !== null ) {
				rows.push( byAttr( template.content.querySelectorAll( 'tr[data-ra-row]' ), 'data-ra-row', id ) );
			}
			rows.forEach( ( tr ) => {
				if ( ! tr ) {
					return;
				}
				merge( tr, 'data-ra-f', r.f );
				merge( tr, 'data-ra-s', r.s );
				if ( typeof r.text === 'string' ) {
					tr.setAttribute( tr.hasAttribute( 'data-rl-text' ) && ! tr.hasAttribute( 'data-ra-text' ) ? 'data-rl-text' : 'data-ra-text', r.text );
				}
				const cell = tr === rows[ 0 ] ? wrapper : byAttr( tr.querySelectorAll( '[data-ra-edit]' ), 'data-ra-key', key );
				if ( ! cell ) {
					return;
				}
				cell.setAttribute( 'data-ra-value', stored );
				const shown = cell.querySelector( '.rooster-admin-edit__shown' );
				if ( shown ) {
					if ( typeof r.html === 'string' ) {
						shown.innerHTML = r.html; // the server's escaped markup
					} else {
						shown.textContent = shownText( cell, stored );
					}
				}
				const sw = cell.querySelector( '[data-ra-edit-toggle]' );
				if ( sw ) {
					sw.checked = stored === '1';
				}
			} );
			const engine = root.roosterTable || root.roosterAdminTable;
			if ( template && rows[ 1 ] && engine && engine.refresh ) {
				engine.refresh( template, rows[ 1 ] ); // that row's values read again; the rest stays in memory
			}
		};

		// Whether the focus is still the cell's (in it, or lost to the page): a save that answers after the user moved
		// on to another cell leaves the focus where the user put it.
		const holds = ( wrapper ) => {
			const at = doc.activeElement;
			return ! at || at === doc.body || wrapper.contains( at );
		};

		// The combobox's list, which select.js puts in <body>: part of the cell while the field is open.
		const listOf = ( form ) => {
			const input = form.querySelector( '.rooster-admin-combo__input' );
			const list = input && doc.getElementById( input.getAttribute( 'aria-controls' ) || '' );
			return list ? list.closest( '.rooster-admin-combo__pop' ) || list : null;
		};

		function close( wrapper, focus ) {
			const form = wrapper.querySelector( '.rooster-admin-edit__form' );
			const held = focus && holds( wrapper );
			if ( form ) {
				const list = listOf( form );
				if ( list ) {
					list.remove(); // the field's combobox goes with it, its list too
				}
				form.remove(); // the leave this may fire finds the form gone: nothing saved
			}
			wrapper.classList.remove( 'is-editing' );
			wrapper.removeAttribute( 'aria-busy' );
			wrapper.querySelectorAll( '.rooster-admin-edit__shown, [data-ra-edit-open]' ).forEach( ( el ) => {
				el.style.visibility = '';
			} );
			const button = wrapper.querySelector( '[data-ra-edit-open]' );
			if ( held && button ) {
				button.focus( { preventScroll: true } ); // in view already: no scroll, no forced layout
			}
		}

		// What takes the focus in an open field: the combobox's input when the select was upgraded, a date's calendar
		// button (0.92.0), else the field.
		const focusOf = ( wrapper, field ) => wrapper.querySelector( '.rooster-admin-combo__input, .rooster-admin-fc__button:not([hidden])' ) || field;

		function commit( wrapper, field, focus ) {
			if ( wrapper.getAttribute( 'aria-busy' ) === 'true' ) {
				return Promise.resolve( false );
			}
			const raw = field.type === 'checkbox' ? ( field.checked ? '1' : '0' ) : field.value;
			const value = 'datetime-local' === field.type ? raw.replace( 'T', ' ' ) : raw; // the browser's field, without the calendar
			if ( value === ( wrapper.getAttribute( 'data-ra-value' ) || '' ) ) {
				close( wrapper, focus );
				return Promise.resolve( true );
			}
			const error = wrapper.querySelector( '.rooster-admin-edit__error' );
			// Checked here, never sent: a required value left blank, then the browser's own rules (min, max, step,
			// maxlength, pattern, and what a number field cannot read, "x": its value is then empty).
			const blank = field.required && value.trim() === '';
			if ( blank || ( field.checkValidity && ! field.checkValidity() ) ) {
				error.textContent = blank ? labels.required : field.validationMessage || labels.invalid;
				error.hidden = false;
				field.setAttribute( 'aria-invalid', 'true' );
				focusOf( wrapper, field ).focus( { preventScroll: true } );
				return Promise.resolve( false );
			}
			wrapper.setAttribute( 'aria-busy', 'true' );
			field.readOnly = true;
			return queue( () =>
				save( wrapper, value ).then(
					( res ) => {
						settle( wrapper, value, res );
						close( wrapper, focus );
						say( labels.saved );
						return true;
					},
					( err ) => {
						wrapper.removeAttribute( 'aria-busy' );
						field.readOnly = false;
						error.textContent = ( err && err.message ) || labels.failed; // the alert says it
						error.hidden = false;
						field.setAttribute( 'aria-invalid', 'true' );
						if ( holds( wrapper ) ) {
							focusOf( wrapper, field ).focus( { preventScroll: true } );
						}
						return false;
					}
				)
			);
		}

		function open( wrapper ) {
			const type = wrapper.getAttribute( 'data-ra-edit' );
			if ( TYPES.indexOf( type ) < 0 ) {
				return null;
			}
			const existing = wrapper.querySelector( '.rooster-admin-edit__field' );
			if ( existing ) {
				focusOf( wrapper, existing ).focus( { preventScroll: true } );
				return existing;
			}
			const value = wrapper.getAttribute( 'data-ra-value' ) || '';
			let field;
			let calendar = null;
			// 0.92.0 (CONTRACT §8.7): a date, or a date and time, opens the calendar's popover on the cell's own field
			// (filters.js, loaded with the editor by Ui::editable()); without it the browser's own field.
			const dates = type === 'date' || type === 'datetime';
			const fc = dates && root.roosterTableFilters && root.roosterTableFilters.field;
			if ( fc ) {
				calendar = root.roosterTableFilters.field( doc, {
					value,
					time: type === 'datetime',
					label: wrapper.getAttribute( 'data-ra-label' ) || '',
					required: wrapper.hasAttribute( 'data-ra-required' ),
					defaultTime: wrapper.getAttribute( 'data-ra-default-time' ) || '',
				} );
				field = calendar.input;
				field.classList.add( 'rooster-admin-edit__field' );
			} else if ( type === 'select' ) {
				field = doc.createElement( 'select' );
				field.className = 'rooster-admin-select rooster-admin-edit__field';
				optionsOf( wrapper ).forEach( ( [ v, label ] ) => {
					const option = doc.createElement( 'option' );
					option.value = v;
					option.textContent = label;
					option.selected = v === value;
					field.appendChild( option );
				} );
			} else if ( ! fc ) {
				field = doc.createElement( 'input' );
				field.type = type === 'datetime' ? 'datetime-local' : type;
				field.className = 'rooster-admin-input rooster-admin-edit__field';
				field.value = type === 'datetime' ? value.replace( ' ', 'T' ) : value;
				[ 'min', 'max', 'step', 'maxlength', 'pattern' ].forEach( ( a ) => {
					if ( wrapper.hasAttribute( 'data-ra-' + a ) ) {
						field.setAttribute( a, wrapper.getAttribute( 'data-ra-' + a ) );
					}
				} );
			}
			field.required = wrapper.hasAttribute( 'data-ra-required' );
			if ( ! calendar ) {
				field.setAttribute( 'aria-label', wrapper.getAttribute( 'data-ra-label' ) || '' );
			}
			const error = doc.createElement( 'span' );
			error.className = 'rooster-admin-edit__error';
			error.setAttribute( 'role', 'alert' );
			error.hidden = true;
			const form = doc.createElement( 'span' );
			form.className = 'rooster-admin-edit__form';
			form.appendChild( calendar ? calendar.box : field );
			form.appendChild( error );
			// The open field lies over its cell (0.63.1, Rooster One's pilot): the value and its button keep their box,
			// unseen, so the table is not laid out again (a field that widened its column relaid every row: 130 to 190 ms
			// on a 12,000-node screen). Set here, not only in the stylesheet: a front-end page without it still holds.
			wrapper.querySelectorAll( '.rooster-admin-edit__shown, [data-ra-edit-open]' ).forEach( ( el ) => {
				el.style.visibility = 'hidden';
			} );
			wrapper.classList.add( 'is-editing' );
			wrapper.appendChild( form );
			// A choice becomes the kit's combobox now (where select.js runs), not at its observer's next turn: the focus
			// goes to it at once, and picking an option is the decision.
			const kit = type === 'select' && root.roosterAdmin && root.roosterAdmin.select;
			const combo = !! ( kit && kit.scan && kit.scan( form ) && form.querySelector( '.rooster-admin-combo__input' ) );
			if ( combo ) {
				field.addEventListener( 'change', () => commit( wrapper, field, true ) );
			}
			// A date saves when its day is picked; a date and time on Enter in its time field or when the cell is left; a
			// Clear saves '' at once (a cell that is not required).
			if ( calendar ) {
				root.roosterTableFilters.enhance( form );
				field.addEventListener( 'change', () => ( type === 'date' || '' === field.value ) && commit( wrapper, field, true ) );
				form.addEventListener( 'rooster-admin:date-enter', () => commit( wrapper, field, true ) );
			}
			// The keys reach the form from the field or the combobox; an Enter or an Escape the combobox used (a pick,
			// its list closed) is its own.
			form.addEventListener( 'keydown', ( event ) => {
				if ( event.defaultPrevented || ( event.key !== 'Enter' && event.key !== 'Escape' ) ) {
					return;
				}
				event.preventDefault();
				if ( wrapper.getAttribute( 'aria-busy' ) === 'true' ) {
					return; // the save decides; the field stays until it answers
				}
				if ( event.key === 'Enter' ) {
					commit( wrapper, field, true );
				} else {
					close( wrapper, true );
				}
			} );
			// Leaving the cell saves (a click elsewhere, Tab), judged once the focus has settled: a click into the
			// combobox's list keeps it in the cell; a field already closed (Escape, a save) is not left.
			form.addEventListener( 'focusout', () => {
				( doc.defaultView || root ).setTimeout( () => {
					const at = doc.activeElement;
					const list = listOf( form );
					const inside = at && ( form.contains( at ) || ( list && list.contains( at ) ) );
					if ( form.isConnected && ! inside && wrapper.getAttribute( 'aria-busy' ) !== 'true' ) {
						commit( wrapper, field, false );
					}
				}, 0 );
			} );
			const handle = calendar && root.roosterTableFilters.handle( calendar.box );
			if ( handle ) {
				handle.open(); // the popover at once: the focus on the cell's day
				return field;
			}
			focusOf( wrapper, field ).focus( { preventScroll: true } );
			if ( ! combo && field.select && type !== 'select' && ! dates ) {
				field.select();
			}
			return field;
		}

		// A click (or tap) and a double click on a cell, in those modes: its editable value, unless the click was on
		// a link, a control or the open field.
		const CONTROLS = 'a, button, input, select, textarea, label, [role="combobox"], .rooster-admin-edit__form';
		const cellAt = ( target ) => {
			const td = target.closest( 'td, th' );
			return td && scope.contains( td ) && ! target.closest( CONTROLS ) ? td.querySelector( '[data-ra-edit]:not(.is-toggle)' ) : null;
		};

		const onClick = ( event ) => {
			if ( ! event.target.closest ) {
				return;
			}
			const button = event.target.closest( '[data-ra-edit-open]' );
			if ( button && scope.contains( button ) ) {
				event.preventDefault();
				open( button.closest( '[data-ra-edit]' ) );
				return;
			}
			const cell = mode === 'click' ? cellAt( event.target ) : null;
			if ( cell ) {
				open( cell );
			}
		};
		const onDblclick = ( event ) => {
			const cell = event.target.closest ? cellAt( event.target ) : null;
			if ( cell ) {
				open( cell );
			}
		};
		const onChange = ( event ) => {
			const sw = event.target;
			if ( ! sw.matches || ! sw.matches( '[data-ra-edit-toggle]' ) || ! scope.contains( sw ) ) {
				return;
			}
			const wrapper = sw.closest( '[data-ra-edit]' );
			const value = sw.checked ? '1' : '0';
			const error = errorOf( wrapper );
			error.hidden = true;
			wrapper.setAttribute( 'aria-busy', 'true' );
			queue( () =>
				save( wrapper, value ).then(
					( res ) => {
						settle( wrapper, value, res );
						wrapper.removeAttribute( 'aria-busy' );
						say( labels.saved );
					},
					( err ) => {
						sw.checked = value !== '1'; // refused: back as it was
						wrapper.removeAttribute( 'aria-busy' );
						error.textContent = ( err && err.message ) || labels.failed; // the alert says it
						error.hidden = false;
					}
				)
			);
		};
		scope.addEventListener( 'click', onClick );
		scope.addEventListener( 'change', onChange );
		if ( mode === 'dblclick' ) {
			scope.addEventListener( 'dblclick', onDblclick );
		}
		return {
			open,
			destroy: () => {
				scope.removeEventListener( 'click', onClick );
				scope.removeEventListener( 'change', onChange );
				scope.removeEventListener( 'dblclick', onDblclick );
				if ( scope.classList ) {
					scope.classList.remove( 'is-edit-click', 'is-edit-dblclick' );
				}
			},
		};
	}

	const declared = new WeakSet(); // the tables wire() already wired

	/**
	 * The tables that declare their save (0.63.0, CONTRACT §8.2: Ui::table()'s `edit`, data-ra-edit-url and its nonce,
	 * mode and context on the table), wired with no script of the product's own: a change is POSTed to the route as form
	 * fields row, key, value, context and _wpnonce (with the nonce in X-WP-Nonce too: a REST route and an admin-ajax
	 * action read it alike); the route answers as a product's save() resolves, or a WP_Error whose message is said.
	 *
	 * @param {Document|Element} scope The document, or the element holding new tables.
	 */
	function wire( scope ) {
		const frames = scope && scope.querySelectorAll ? Array.from( scope.querySelectorAll( '[data-ra-edit-url]' ) ) : [];
		if ( scope && scope.matches && scope.matches( '[data-ra-edit-url]' ) ) {
			frames.push( scope );
		}
		frames.forEach( ( frame ) => {
			if ( declared.has( frame ) ) {
				return;
			}
			declared.add( frame );
			const url = frame.getAttribute( 'data-ra-edit-url' );
			const nonce = frame.getAttribute( 'data-ra-edit-nonce' ) || '';
			const context = frame.getAttribute( 'data-ra-edit-context' ) || 'admin';
			const win = frame.ownerDocument.defaultView || root;
			edit( frame, {
				open: frame.getAttribute( 'data-ra-edit-mode' ) || 'button',
				save: ( change ) =>
					win
						.fetch( url, {
							method: 'POST',
							credentials: 'same-origin',
							headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', Accept: 'application/json', 'X-WP-Nonce': nonce },
							body: new win.URLSearchParams( { row: change.row, key: change.key, value: change.value, context, _wpnonce: nonce } ).toString(),
						} )
						.then( ( res ) =>
							res.json().then(
								( body ) => ( res.ok ? body || {} : Promise.reject( new Error( ( body && body.message ) || res.statusText || 'HTTP ' + res.status ) ) ),
								() => ( res.ok ? {} : Promise.reject( new Error( res.statusText || 'HTTP ' + res.status ) ) )
							)
						),
			} );
		} );
	}

	return { edit, optionsOf, shownText, wire };
} );
