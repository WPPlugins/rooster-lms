/**
 * Rooster LMS searchable select (A2): every native <select> inside a Rooster screen becomes a combobox with
 * type-ahead filtering (accent- and case-insensitive, Greek final sigma folded), keyboard navigation, chips for
 * multiple selection, "select all shown" / "clear", and optional server search (data-rl-search). The native select
 * stays in the document as the form value and the source of truth: picking an option sets it and fires `input` and
 * `change` on it, so forms, the data table and Interactivity handlers keep working. Opt out with data-rl-native.
 *
 * Filter mode (a multiple select with data-rl-summary, the data tables' multi-select filters): the closed control
 * reads like a single select and summarises the choice ("Kitchen, Housekeeping", "3 selected"; with nothing chosen
 * the label of the option of value '', "Any …"); a click on an option adds it or takes it out and the list stays
 * open; the option '' clears the choice; an option with data-rl-exclusive ("Not assigned") is chosen alone.
 *
 * Remote options: data-rl-search = URL with {q}; data-rl-nonce = REST nonce; data-rl-search-items = key of the
 * result list ('' = the response is the list); data-rl-search-value / -label / -meta = keys of each result.
 *
 * The popup's search field (owner 2026-10-19, the gradebook's course picker: "make it searchable"): a list of more
 * than SEARCH_MIN options opens with a visible search field at the top of its popup (the type-ahead in the control
 * keeps working; the field is the same filter, seen). A server-searched select has none: its control is the search.
 *
 * Runs as a plain footer script (no defer) so it upgrades the server markup before the Interactivity API hydrates.
 * Until then, on admin screens, components.css draws each select it will upgrade with the combobox's box (the select
 * reservation); `data-rl-ready` marks an upgraded select and ends the reservation.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	} else {
		root.roosterLmsSelect = api;
	}
	if ( root.document && ! ( typeof module === 'object' && module.exports ) ) {
		api.init( root.document );
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const SCOPE =
		'.rooster-lms, .rooster-lms-admin, .rooster-lti-admin, .rooster-lms-pro-admin, .rooster-lms-course-box, .rooster-lms-quiz-box';
	const MAX_RENDER = 200;
	const MIN_SEARCH = 2;
	// Options above which the popup shows its own search field (a shorter list is read at a glance).
	const SEARCH_MIN = 8;
	// Lucide's x (the library's close icon, 0.68.18), never the × character (the owner, 28 Oct: one icon set, no glyphs);
	// UI\ComboShell prints the same.
	const X_ICON = ( size ) =>
		'<svg class="rooster-admin-ico rooster-admin-icon rooster-admin-icon--close" width="' +
		size +
		'" height="' +
		size +
		'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
	let uid = 0;
	let open = null;

	const L10N = Object.assign(
		{
			search: 'Search…',
			choose: 'Choose…',
			noResults: 'No results',
			searching: 'Searching…',
			typeMore: 'Type at least %d characters to search',
			more: '%d more: type to narrow the list',
			remove: 'Remove %s',
			clear: 'Clear',
			selectAll: 'Select all shown (%d)',
			selected: '%d selected',
			separator: ', ',
			error: 'The search failed. Try again.',
		},
		( root && root.roosterLmsSelectL10n ) || {}
	);

	/**
	 * Lowercase, without accents, Greek final sigma folded: the form both sides of a match use.
	 *
	 * @param {string} text Text.
	 * @return {string} Folded text.
	 */
	function fold( text ) {
		return String( text || '' )
			.normalize( 'NFD' )
			.replace( /[̀-ͯ]/g, '' )
			.toLowerCase()
			.replace( /ς/g, 'σ' )
			.trim();
	}

	/**
	 * Whether every word of the query occurs in the text.
	 *
	 * @param {string} haystack Folded text.
	 * @param {string} query    Folded query.
	 * @return {boolean} Match.
	 */
	function matches( haystack, query ) {
		if ( ! query ) {
			return true;
		}
		return query
			.split( /\s+/ )
			.every( ( word ) => haystack.indexOf( word ) !== -1 );
	}

	/**
	 * The options of a native select as plain items (hidden options left out). A label's leading "— " runs give the
	 * depth of a tree (data-depth wins).
	 *
	 * @param {HTMLSelectElement} select Select.
	 * @return {Array<Object>} Items.
	 */
	function itemsOf( select ) {
		const out = [];
		Array.from( select.options ).forEach( ( option ) => {
			if ( option.hidden ) {
				return;
			}
			let label = option.textContent || '';
			let depth = Number( option.dataset.depth || 0 );
			const dashes = label.match( /^(?:—\s)+/ );
			if ( dashes ) {
				depth = depth || dashes[ 0 ].split( '—' ).length - 1;
				label = label.slice( dashes[ 0 ].length );
			}
			const group =
				option.parentElement &&
				option.parentElement.tagName === 'OPTGROUP'
					? option.parentElement.label
					: '';
			out.push( {
				value: option.value,
				label: label.trim(),
				meta: option.dataset.meta || '',
				depth,
				group,
				disabled: option.disabled,
				selected: option.selected,
				option,
				key: fold( label + ' ' + ( option.dataset.meta || '' ) ),
			} );
		} );
		return out;
	}

	/**
	 * Creates an element.
	 *
	 * @param {string} tag   Tag.
	 * @param {string} cls   Class.
	 * @param {Object} attrs Attributes.
	 * @return {HTMLElement} Element.
	 */
	function el( tag, cls, attrs ) {
		const node = root.document.createElement( tag );
		if ( cls ) {
			node.className = cls;
		}
		Object.keys( attrs || {} ).forEach( ( key ) =>
			node.setAttribute( key, attrs[ key ] )
		);
		return node;
	}

	/**
	 * Fires input and change on the native select.
	 *
	 * @param {HTMLSelectElement} select Select.
	 */
	function notify( select ) {
		select.dataset.rlSyncing = '1';
		select.dispatchEvent( new root.Event( 'input', { bubbles: true } ) );
		select.dispatchEvent( new root.Event( 'change', { bubbles: true } ) );
		delete select.dataset.rlSyncing;
	}

	/**
	 * Whether a select should stay native.
	 *
	 * @param {HTMLSelectElement} select Select.
	 * @return {boolean} Skip.
	 */
	function skip( select ) {
		return (
			select.dataset.rlCombo === '1' ||
			select.hasAttribute( 'data-rl-native' ) ||
			select.closest( '[data-rl-native]' ) !== null ||
			! select.closest( SCOPE ) ||
			select.closest( '.rooster-lms-combo' ) !== null
		);
	}

	/**
	 * Upgrades one native select.
	 *
	 * @param {HTMLSelectElement} select Select.
	 * @return {Object|null} Controller.
	 */
	function enhance( select ) {
		if ( skip( select ) ) {
			return null;
		}
		select.dataset.rlCombo = '1';
		const multi = select.multiple;
		const summary = multi && select.hasAttribute( 'data-rl-summary' );
		const remote = select.dataset.rlSearch || '';
		const id = 'rooster-lms-combo-' + ++uid;
		const listId = id + '-list';

		let kind = ' is-single';
		if ( summary ) {
			kind = ' is-single is-summary';
		} else if ( multi ) {
			kind = ' is-multi';
		}
		// A combobox the server drew (UI\ComboShell, data-rl-shell; owner 2026-10-28: the first paint is the final one):
		// its parts are adopted as they are, nothing is drawn again.
		const shell =
			select.hasAttribute( 'data-rl-shell' ) &&
			select.nextElementSibling &&
			select.nextElementSibling.matches( '.rooster-lms-combo' )
				? select.nextElementSibling
				: null;
		const part = ( name ) =>
			shell ? shell.querySelector( '.rooster-lms-combo__' + name ) : null;
		const wrap = shell || el( 'div', 'rooster-lms-combo' + kind );
		const control =
			part( 'control' ) || el( 'div', 'rooster-lms-combo__control' );
		const chips =
			part( 'chips' ) ||
			el( 'ul', 'rooster-lms-combo__chips', {
				'aria-live': 'polite',
			} );
		const input =
			part( 'input' ) ||
			el( 'input', 'rooster-lms-combo__input', {
				type: 'text',
				role: 'combobox',
				autocomplete: 'off',
				spellcheck: 'false',
				'aria-autocomplete': 'list',
				'aria-expanded': 'false',
				'aria-haspopup': 'listbox',
			} );
		input.id = input.id || ( select.id ? select.id + '-combo' : id );
		input.setAttribute( 'aria-controls', listId );
		input.readOnly = false;
		const clear =
			part( 'clear' ) ||
			el( 'button', 'rooster-lms-combo__clear', {
				type: 'button',
				tabindex: '-1',
				'aria-label': L10N.clear,
				hidden: '',
			} );
		clear.innerHTML = X_ICON( 14 );
		const caret =
			part( 'caret' ) ||
			el( 'span', 'rooster-lms-combo__caret', {
				'aria-hidden': 'true',
			} );
		// Moved to the body, so it carries its own provenance marker (contract C12).
		const pop = el( 'div', 'rooster-lms-combo__pop', {
			hidden: '',
			'data-rooster-ui': 'rooster-lms/combo/pop',
		} );
		// The popup's own search field: shown by show() for a long list (SEARCH_MIN), never for a server search.
		const finder = el( 'div', 'rooster-lms-combo__search', { hidden: '' } );
		const field = el( 'input', 'rooster-lms-combo__search-input', {
			type: 'search',
			autocomplete: 'off',
			spellcheck: 'false',
			placeholder: L10N.search,
			'aria-label': L10N.search,
			'aria-autocomplete': 'list',
			'aria-controls': listId,
		} );
		finder.append( field );
		const list = el( 'ul', 'rooster-lms-combo__list', {
			id: listId,
			role: 'listbox',
		} );
		if ( multi ) {
			list.setAttribute( 'aria-multiselectable', 'true' );
		}
		const status = el( 'div', 'rooster-lms-combo__status', {
			role: 'status',
		} );
		const actions = el( 'div', 'rooster-lms-combo__actions' );
		pop.append( finder, list, status, actions );
		if ( ! shell ) {
			if ( multi && ! summary ) {
				control.append( chips );
			}
			control.append( input, clear, caret );
			wrap.append( control );
		}
		root.document.body.append( pop );

		// Accessible name: the select's label now points at the input.
		if ( select.id ) {
			root.document
				.querySelectorAll( 'label[for="' + select.id + '"]' )
				.forEach( ( label ) => {
					label.htmlFor = input.id;
				} );
		}
		[ 'aria-label', 'aria-labelledby', 'aria-describedby' ].forEach(
			( name ) => {
				if ( select.hasAttribute( name ) ) {
					input.setAttribute( name, select.getAttribute( name ) );
				}
			}
		);
		if ( select.required ) {
			input.setAttribute( 'aria-required', 'true' );
		}

		select.classList.add( 'rooster-lms-combo__native' );
		select.setAttribute( 'tabindex', '-1' );
		select.setAttribute( 'aria-hidden', 'true' );
		if ( ! shell ) {
			select.after( wrap );
		}
		// In the same step as the combobox: the select leaves the reservation rule (components.css), the combobox takes
		// the box it held, so nothing around them moves (ADMIN-CARDS-CONTRACT 6.6).
		select.setAttribute( 'data-rl-ready', '1' );
		select.setAttribute( 'data-ready', '' );

		const state = {
			query: '',
			dirty: false,
			active: -1,
			shown: [],
			remoteItems: [],
			seq: 0,
			timer: 0,
			loading: false,
			failed: false,
		};

		function current() {
			const items = itemsOf( select );
			if ( ! remote ) {
				return items;
			}
			const seen = new Set( items.map( ( i ) => i.value ) );
			return items.concat(
				state.remoteItems.filter( ( i ) => ! seen.has( i.value ) )
			);
		}

		function selectedItems() {
			return itemsOf( select ).filter(
				( i ) =>
					i.selected && ( ( multi && ! summary ) || i.value !== '' )
			);
		}

		// Filter mode: the closed control's text (the "any" option's label, up to two labels, or "N selected").
		function summaryText() {
			const chosen = selectedItems();
			if ( ! chosen.length ) {
				const any = itemsOf( select ).find( ( i ) => i.value === '' );
				return any ? any.label : '';
			}
			if ( chosen.length <= 2 ) {
				return chosen.map( ( i ) => i.label ).join( L10N.separator );
			}
			return L10N.selected.replace( '%d', String( chosen.length ) );
		}

		function placeholderText() {
			return (
				select.dataset.placeholder ||
				( remote ? L10N.search : L10N.choose )
			);
		}

		function renderValue() {
			const chosen = selectedItems();
			if ( summary ) {
				if ( ! state.dirty ) {
					input.value = summaryText();
				}
				input.placeholder = placeholderText();
				clear.hidden = true;
			} else if ( multi ) {
				chips.textContent = '';
				chosen.forEach( ( item ) => {
					const chip = el( 'li', 'rooster-lms-combo__chip' );
					const text = el( 'span', 'rooster-lms-combo__chip-text' );
					text.textContent = item.label;
					const x = el( 'button', 'rooster-lms-combo__chip-remove', {
						type: 'button',
						tabindex: '-1',
						'aria-label': L10N.remove.replace( '%s', item.label ),
					} );
					x.innerHTML = X_ICON( 12 );
					x.addEventListener( 'mousedown', ( e ) =>
						e.preventDefault()
					);
					x.addEventListener( 'click', () =>
						toggle( item.value, false )
					);
					chip.append( text, x );
					chips.append( chip );
				} );
				input.placeholder = chosen.length ? '' : placeholderText();
				clear.hidden = chosen.length === 0 || select.disabled;
			} else {
				const item = itemsOf( select ).find( ( i ) => i.selected );
				if ( ! state.dirty ) {
					input.value = item ? item.label : '';
				}
				input.placeholder = placeholderText();
				clear.hidden = true;
			}
			if ( selectedItems().length ) {
				wrap.classList.remove( 'is-invalid' );
				input.removeAttribute( 'aria-invalid' );
			}
			wrap.classList.toggle( 'is-disabled', select.disabled );
			input.disabled = select.disabled;
		}

		// The filter typed: the control's text while the user types there (dirty), else the popup search field's.
		function queryText() {
			if ( state.dirty ) {
				return input.value;
			}
			return finder.hidden ? '' : field.value;
		}

		// Which text box owns the list right now (aria-activedescendant, the focus after a pick).
		function typist() {
			return root.document.activeElement === field ? field : input;
		}

		function renderList() {
			const query = fold( queryText() );
			const all = current();
			const found = all.filter( ( i ) => matches( i.key, query ) );
			state.shown = found.slice( 0, MAX_RENDER );
			list.textContent = '';
			let group = null;
			// Filter mode: the "any" option reads as chosen while nothing else is.
			const none = summary && ! selectedItems().length;
			state.shown.forEach( ( item, index ) => {
				if ( item.group && item.group !== group ) {
					group = item.group;
					const head = el( 'li', 'rooster-lms-combo__group', {
						role: 'presentation',
					} );
					head.textContent = group;
					list.append( head );
				}
				const on = summary && item.value === '' ? none : item.selected;
				const li = el( 'li', 'rooster-lms-combo__option', {
					id: id + '-o' + index,
					role: 'option',
					'aria-selected': on ? 'true' : 'false',
				} );
				if ( item.disabled ) {
					li.setAttribute( 'aria-disabled', 'true' );
				}
				if ( item.depth ) {
					li.style.setProperty(
						'--rooster-lms-depth',
						String( item.depth )
					);
				}
				const text = el( 'span', 'rooster-lms-combo__option-text' );
				text.textContent = item.label;
				li.append( text );
				if ( item.meta ) {
					const meta = el( 'span', 'rooster-lms-combo__option-meta' );
					meta.textContent = item.meta;
					li.append( meta );
				}
				li.addEventListener( 'mousedown', ( e ) => e.preventDefault() );
				li.addEventListener( 'click', () => choose( index ) );
				list.append( li );
			} );
			let message = '';
			if ( remote && state.loading ) {
				message = L10N.searching;
			} else if ( remote && state.failed ) {
				message = L10N.error;
			} else if (
				remote &&
				query.length < MIN_SEARCH &&
				! found.length
			) {
				message = L10N.typeMore.replace( '%d', String( MIN_SEARCH ) );
			} else if ( ! found.length ) {
				message = L10N.noResults;
			} else if ( found.length > state.shown.length ) {
				message = L10N.more.replace(
					'%d',
					String( found.length - state.shown.length )
				);
			}
			status.textContent = message;
			status.hidden = message === '';
			actions.textContent = '';
			if ( multi && ! summary && state.shown.length > 1 ) {
				const pickable = state.shown.filter(
					( i ) => ! i.disabled && ! i.selected
				);
				if ( pickable.length > 1 ) {
					const pickAll = el( 'button', 'rooster-lms-combo__action', {
						type: 'button',
						tabindex: '-1',
					} );
					pickAll.textContent = L10N.selectAll.replace(
						'%d',
						String( pickable.length )
					);
					pickAll.addEventListener( 'mousedown', ( e ) =>
						e.preventDefault()
					);
					pickAll.addEventListener( 'click', () => {
						pickable.forEach( ( i ) => setSelected( i, true ) );
						notify( select );
						renderValue();
						renderList();
					} );
					actions.append( pickAll );
				}
			}
			actions.hidden = actions.childNodes.length === 0;
			state.active = Math.min( state.active, state.shown.length - 1 );
			if ( state.active < 0 && state.shown.length ) {
				const first = state.shown.findIndex( ( i ) => i.selected );
				state.active = first >= 0 ? first : 0;
			}
			highlight();
		}

		function highlight() {
			const options = list.querySelectorAll( '[role="option"]' );
			options.forEach( ( li, index ) =>
				li.classList.toggle( 'is-active', index === state.active )
			);
			const active = options[ state.active ];
			const owner = typist();
			const other = owner === field ? input : field;
			other.removeAttribute( 'aria-activedescendant' );
			if ( active ) {
				owner.setAttribute( 'aria-activedescendant', active.id );
				const top = active.offsetTop;
				const bottom = top + active.offsetHeight;
				if ( top < list.scrollTop ) {
					list.scrollTop = top;
				} else if ( bottom > list.scrollTop + list.clientHeight ) {
					list.scrollTop = bottom - list.clientHeight;
				}
			} else {
				owner.removeAttribute( 'aria-activedescendant' );
			}
		}

		function place() {
			const rect = control.getBoundingClientRect();
			const below = root.innerHeight - rect.bottom;
			const up = below < 260 && rect.top > below;
			pop.style.left = Math.max( 4, rect.left ) + 'px';
			pop.style.minWidth = rect.width + 'px';
			pop.style.maxWidth =
				Math.max( rect.width, Math.min( 560, root.innerWidth - 8 ) ) +
				'px';
			if ( up ) {
				pop.style.top = '';
				pop.style.bottom = root.innerHeight - rect.top + 4 + 'px';
			} else {
				pop.style.bottom = '';
				pop.style.top = rect.bottom + 4 + 'px';
			}
			pop.classList.toggle( 'is-up', up );
		}

		function show() {
			if ( select.disabled || ! pop.hidden ) {
				return;
			}
			if ( open && open !== api ) {
				open.hide();
			}
			open = api;
			pop.hidden = false;
			wrap.classList.add( 'is-open' );
			input.setAttribute( 'aria-expanded', 'true' );
			// A long list gets the visible search field (a server search has the control itself).
			finder.hidden = !! remote || current().length <= SEARCH_MIN;
			state.active = -1;
			renderList();
			place();
		}

		function hide() {
			if ( pop.hidden ) {
				return;
			}
			pop.hidden = true;
			wrap.classList.remove( 'is-open' );
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
			field.removeAttribute( 'aria-activedescendant' );
			field.value = '';
			finder.hidden = true;
			state.dirty = false;
			if ( multi && ! summary ) {
				input.value = '';
			}
			if ( open === api ) {
				open = null;
			}
			renderValue();
		}

		function setSelected( item, on ) {
			let option = item.option;
			if ( ! option ) {
				option = Array.from( select.options ).find(
					( o ) => o.value === item.value
				);
			}
			if ( ! option ) {
				option = el( 'option', '', { value: item.value } );
				option.textContent = item.label;
				if ( item.meta ) {
					option.dataset.meta = item.meta;
				}
				select.append( option );
			}
			option.selected = on;
		}

		function toggle( value, on ) {
			const item = current().find( ( i ) => i.value === value );
			if ( ! item ) {
				return;
			}
			setSelected( item, on );
			notify( select );
			renderValue();
			if ( ! pop.hidden ) {
				renderList();
			}
		}

		// Filter mode: the "any" option clears the choice; another adds itself or takes itself out (an exclusive one
		// is chosen alone, and leaves when another is chosen). The list stays open for further clicks.
		function chooseFilter( item ) {
			const options = Array.from( select.options );
			if ( item.value === '' ) {
				options.forEach( ( o ) => {
					o.selected = false;
				} );
			} else {
				const on = ! item.selected;
				const alone = !! (
					item.option &&
					item.option.hasAttribute( 'data-rl-exclusive' )
				);
				if ( on ) {
					options.forEach( ( o ) => {
						if (
							o.value !== item.value &&
							( alone ||
								o.value === '' ||
								o.hasAttribute( 'data-rl-exclusive' ) )
						) {
							o.selected = false;
						}
					} );
				}
				setSelected( item, on );
			}
			notify( select );
			state.dirty = false;
			renderValue();
			renderList();
			// The list stays open: the focus stays where the user types (the popup's search field or the control).
			const box = typist();
			box.focus();
			box.select();
		}

		function choose( index ) {
			const item = state.shown[ index ];
			if ( ! item || item.disabled ) {
				return;
			}
			if ( summary ) {
				chooseFilter( item );
				return;
			}
			if ( multi ) {
				setSelected( item, ! item.selected );
				notify( select );
				input.value = '';
				state.dirty = false;
				renderValue();
				renderList();
				typist().focus();
				return;
			}
			setSelected( item, true );
			state.dirty = false;
			notify( select );
			hide();
			input.focus();
		}

		function search() {
			if ( ! remote ) {
				return;
			}
			const term = String( input.value || '' ).trim();
			root.clearTimeout( state.timer );
			if ( term.length < MIN_SEARCH ) {
				state.remoteItems = [];
				state.loading = false;
				renderList();
				return;
			}
			state.loading = true;
			state.failed = false;
			const seq = ++state.seq;
			state.timer = root.setTimeout( () => {
				const url = remote
					.replace( '{q}', encodeURIComponent( term ) )
					.replace( '%7Bq%7D', encodeURIComponent( term ) );
				const headers = { Accept: 'application/json' };
				if ( select.dataset.rlNonce ) {
					headers[ 'X-WP-Nonce' ] = select.dataset.rlNonce;
				}
				// SB-AR: inside a portal with an apparent root, its token (the answer hides what lies above it).
				const portal = select.closest( '[data-rl-ar]' );
				if ( portal && portal.getAttribute( 'data-rl-ar' ) ) {
					headers[ 'X-Rooster-Apparent-Root' ] =
						portal.getAttribute( 'data-rl-ar' );
				}
				root.fetch( url, { credentials: 'same-origin', headers } )
					.then( ( res ) =>
						res.ok ? res.json() : Promise.reject()
					)
					.then( ( data ) => {
						if ( seq !== state.seq ) {
							return;
						}
						const key = select.dataset.rlSearchItems || '';
						const rows = key
							? ( data && data[ key ] ) || []
							: data || [];
						const vKey = select.dataset.rlSearchValue || 'id';
						const lKey = select.dataset.rlSearchLabel || 'name';
						const mKey = select.dataset.rlSearchMeta || '';
						state.remoteItems = (
							Array.isArray( rows ) ? rows : []
						)
							.map( ( row ) => {
								const value = String( row[ vKey ] || '' );
								const label = String( row[ lKey ] || value );
								const meta = mKey
									? String( row[ mKey ] || '' )
									: '';
								return {
									value,
									label,
									meta,
									depth: 0,
									group: '',
									disabled: false,
									selected: false,
									option: null,
									key: fold( label + ' ' + meta ),
								};
							} )
							.filter(
								( i ) => i.value !== '' && i.value !== '0'
							);
						state.loading = false;
						renderList();
					} )
					.catch( () => {
						if ( seq === state.seq ) {
							state.loading = false;
							state.failed = true;
							renderList();
						}
					} );
			}, 250 );
			renderList();
		}

		control.addEventListener( 'mousedown', ( e ) => {
			if ( e.target === clear || select.disabled ) {
				return;
			}
			if ( e.target !== input ) {
				e.preventDefault();
				input.focus();
			}
			if ( pop.hidden ) {
				show();
			} else if ( e.target !== input ) {
				hide();
			}
		} );
		// Inside a <label>, a click on the chips or the caret must not be forwarded to the hidden native select.
		control.addEventListener( 'click', ( e ) => {
			if ( e.target !== input ) {
				e.preventDefault();
			}
		} );
		select.addEventListener( 'invalid', () => {
			wrap.classList.add( 'is-invalid' );
			input.setAttribute( 'aria-invalid', 'true' );
			input.focus();
		} );
		input.addEventListener( 'focus', () => {
			if ( ! multi || summary ) {
				input.select();
			}
		} );
		input.addEventListener( 'input', () => {
			state.dirty = true;
			state.active = -1;
			// The control's text is the filter now; the popup's field starts over.
			field.value = '';
			show();
			if ( remote ) {
				search();
			} else {
				renderList();
			}
		} );
		// The popup's search field: the same filter, the control keeps showing the choice.
		field.addEventListener( 'input', () => {
			state.dirty = false;
			state.active = -1;
			renderList();
		} );
		field.addEventListener( 'blur', () => {
			root.setTimeout( () => {
				const focused = root.document.activeElement;
				if ( focused !== input && focused !== field ) {
					hide();
				}
			}, 0 );
		} );
		const onKeydown = ( e ) => {
			const count = state.shown.length;
			switch ( e.key ) {
				case 'ArrowDown':
				case 'ArrowUp':
					e.preventDefault();
					if ( pop.hidden ) {
						show();
						return;
					}
					if ( count ) {
						const step = e.key === 'ArrowDown' ? 1 : -1;
						state.active = ( state.active + step + count ) % count;
						highlight();
					}
					return;
				case 'PageDown':
				case 'PageUp':
					if ( ! pop.hidden && count ) {
						e.preventDefault();
						const jump = e.key === 'PageDown' ? 10 : -10;
						state.active = Math.max(
							0,
							Math.min( count - 1, state.active + jump )
						);
						highlight();
					}
					return;
				case 'Enter':
					if ( ! pop.hidden && state.active >= 0 ) {
						e.preventDefault();
						choose( state.active );
					}
					return;
				case 'Escape':
					if ( ! pop.hidden ) {
						e.preventDefault();
						hide();
					}
					return;
				case 'Tab':
					hide();
					return;
				case 'Backspace':
					// In the control only: the popup's field edits its own text.
					if (
						e.target === input &&
						multi &&
						! summary &&
						input.value === ''
					) {
						const chosen = selectedItems();
						if ( chosen.length ) {
							toggle( chosen[ chosen.length - 1 ].value, false );
						}
					}
			}
		};
		input.addEventListener( 'keydown', onKeydown );
		field.addEventListener( 'keydown', onKeydown );
		input.addEventListener( 'blur', () => {
			root.setTimeout( () => {
				const focused = root.document.activeElement;
				if ( focused !== input && focused !== field ) {
					hide();
				}
			}, 0 );
		} );
		clear.addEventListener( 'click', () => {
			Array.from( select.options ).forEach( ( o ) => {
				o.selected = false;
			} );
			notify( select );
			renderValue();
			input.focus();
		} );

		// The native select changed from elsewhere (script, Interactivity, form reset).
		select.addEventListener( 'change', () => {
			if ( select.dataset.rlSyncing !== '1' ) {
				renderValue();
			}
		} );
		const form = select.form;
		if ( form ) {
			form.addEventListener( 'reset', () =>
				root.setTimeout( renderValue, 0 )
			);
		}
		const watcher = new root.MutationObserver( () => {
			renderValue();
			if ( ! pop.hidden ) {
				renderList();
			}
		} );
		watcher.observe( select, {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: [ 'disabled', 'hidden', 'selected', 'label' ],
		} );

		const api = {
			select,
			wrap,
			input,
			pop,
			hide,
			show,
			refresh: renderValue,
			place,
		};
		select.roosterLmsCombo = api;
		renderValue();
		return api;
	}

	/**
	 * Upgrades every select of a subtree.
	 *
	 * @param {Document|Element} scope Document or element.
	 * @return {number} Upgraded selects.
	 */
	function scan( scope ) {
		let n = 0;
		( scope || root.document )
			.querySelectorAll( 'select' )
			.forEach( ( select ) => {
				if ( enhance( select ) ) {
					n++;
				}
			} );
		return n;
	}

	/**
	 * Upgrades the document now and every select added later (table fragments, Interactivity lists).
	 *
	 * @param {Document} doc Document.
	 */
	function init( doc ) {
		scan( doc );
		if ( doc.readyState === 'loading' ) {
			doc.addEventListener( 'DOMContentLoaded', () => scan( doc ) );
		}
		let pending = false;
		new root.MutationObserver( ( records ) => {
			// Popups of removed selects go with them.
			records.forEach( ( record ) =>
				record.removedNodes.forEach( ( node ) => {
					if ( node.nodeType !== 1 ) {
						return;
					}
					const selects =
						node.tagName === 'SELECT'
							? [ node ]
							: Array.from( node.querySelectorAll( 'select' ) );
					selects.forEach( ( s ) => {
						if ( s.roosterLmsCombo && ! doc.contains( s ) ) {
							s.roosterLmsCombo.pop.remove();
						}
					} );
				} )
			);
			if ( pending ) {
				return;
			}
			pending = true;
			root.requestAnimationFrame( () => {
				pending = false;
				scan( doc );
			} );
		} ).observe( doc.documentElement, { childList: true, subtree: true } );
		doc.addEventListener( 'mousedown', ( e ) => {
			if (
				open &&
				! open.wrap.contains( e.target ) &&
				! open.pop.contains( e.target )
			) {
				open.hide();
			}
		} );
		const reposition = () => {
			if ( open ) {
				open.place();
			}
		};
		root.addEventListener( 'resize', reposition );
		root.addEventListener( 'scroll', reposition, true );
	}

	return { init, scan, enhance, fold, matches, itemsOf };
} );
