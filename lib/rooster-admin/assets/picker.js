/**
 * The picker (Ui::picker(), CONTRACT §8.8 and §8.9), loaded by the builder where a picker prints (0.93.0: out of
 * assets/chrome.js, the owner's rule: no weight on every screen for a few). Its search, its tree, the count of the
 * chosen; the chosen as a set, kept across searches, which Done commits (the store, the summary's chips,
 * rooster-admin:picked) and any other close leaves as it was; the arrow keys through the rows. With a source
 * (data-ra-picker-source, §8.9) the list comes from the product's route as the user types: asked 250 ms after the last
 * keystroke, the older request aborted and a late answer dropped; pages ("Show more", the answer's `more`) or a capped
 * line (a page as full as `limit`); the chosen listed first under "Chosen" while the search is empty, ticked where they
 * appear while one is typed; a result's children asked for on its first expand. The rows are clones of the picker's
 * template (the server's markup). The picker is a kit dialog too: chrome.js wires its close and its Done
 * (rooster-admin:confirm). For a product's script: roosterAdmin.picker.get( el ), set( el, items ), params( el, params ),
 * and roosterAdminPicker.wire( el ) for a picker drawn later (roosterAdmin.enhance() calls it).
 * 0.94.0 (CONTRACT §8.10): one item (data-ra-picker-single: radios, choosing replaces, the list one Tab stop, the arrows
 * move without choosing, Space or Enter chooses; get() and set() of one); off the chrome (no chrome.js running: a post's
 * editor) the picker wires its own dialog (its opener, its close, its Done), and window.roosterAdminPicker is the API.
 * 0.95.0 (CONTRACT §8.11): a multiple picker's "Select all shown" and "Clear" (the working set, a live line saying what
 * they did) and its chips drawn from its template, each with a remove button that takes its item out at once.
 * 0.96.0 (CONTRACT §8.12): a single picker's one chip has the remove button too; a single picker the script leaves with
 * none (the ×, set( null ), Done) posts its name empty (a blank hidden input), so a handler clears the saved choice.
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	if ( ! doc || root.roosterAdminPicker ) {
		return;
	}
	const dig = ( data, path ) => ( path ? String( path ).split( '.' ).reduce( ( at, key ) => ( at && 'object' === typeof at ? at[ key ] : undefined ), data ) : data );
	const BOX = 'input[type="checkbox"], input[type="radio"]'; // a row's box: a radio in single mode (0.94.0)

	// The pickers (0.22.0): search filters the tree, the footer counts the chosen, Done fills the summary chips. 0.92.0: a
	// set of its own (the picker is a kit dialog too, whose close and Done chrome.js wires). 0.93.0 (CONTRACT §8.9): the
	// chosen are a set, kept across searches; Done commits it (the store, the chips) and sends rooster-admin:picked, any
	// other close goes back to the last Done.
	const pickersWired = new WeakSet();
	const pickerApis = new WeakMap(); // a wired picker => { get, set, params }
	const wirePicker = ( picker ) => {
		if ( pickersWired.has( picker ) ) {
			return;
		}
		pickersWired.add( picker );
		let source = null;
		try {
			source = picker.hasAttribute( 'data-ra-picker-source' ) ? JSON.parse( picker.getAttribute( 'data-ra-picker-source' ) ) : null;
		} catch ( e ) {
			source = null;
		}
		const search = picker.querySelector( '[data-ra-picker-search]' );
		const count = picker.querySelector( '[data-ra-picker-count]' );
		const body = picker.querySelector( '.rooster-admin-picker__body' );
		const none = picker.querySelector( '[data-ra-picker-none]' );
		const store = picker.querySelector( '[data-ra-picker-store]' );
		const word = ( attr ) => picker.getAttribute( attr ) || '';
		const single = picker.hasAttribute( 'data-ra-picker-single' ); // 0.94.0: one item
		// 0.95.0 (CONTRACT §8.11): a multiple picker's tools (Select all shown, Clear, their live line) and its chips'
		// template (a remove button each).
		const tools = picker.querySelector( '[data-ra-picker-tools]' );
		const said = picker.querySelector( '[data-ra-picker-said]' );
		const chipRow = picker.querySelector( 'template[data-ra-picker-chip]' );
		const tell = ( text ) => said && ( said.textContent = text );
		const boxes = () => ( body ? Array.from( body.querySelectorAll( BOX ) ) : [] );
		const shownBoxes = () => boxes().filter( ( box ) => ! box.closest( '[hidden]' ) );
		const itemOf = ( box ) => ( { label: box.getAttribute( 'data-label' ) || box.value, parent: box.getAttribute( 'data-parent' ) || '' } );
		// The committed set (the page's, then each Done's) and the working one (what the open picker shows ticked).
		let committed = new Map();
		const take = ( value, item ) => ( ! single || ! committed.size ) && committed.set( value, item ); // one item: the first
		if ( store ) {
			store.querySelectorAll( 'input' ).forEach( ( input ) => take( input.value, itemOf( input ) ) );
		} else {
			boxes().forEach( ( box ) => box.checked && take( box.value, itemOf( box ) ) );
		}
		let working = new Map( committed );
		const recount = () => {
			if ( count ) {
				count.textContent = ( 1 === working.size ? word( 'data-one' ) : word( 'data-many' ) ).replace( '%s', String( working.size ) );
			}
		};
		// One item (0.94.0): the list is one Tab stop, as a radio group is: the chosen row's radio, else the first row
		// shown; kept as the search, a page or an expand changes the rows shown.
		const rove = () => {
			if ( ! single ) {
				return;
			}
			const shown = shownBoxes();
			const entry = shown.find( ( box ) => box.checked ) || shown[ 0 ] || null;
			boxes().forEach( ( box ) => {
				box.tabIndex = box === entry ? 0 : -1;
			} );
		};
		const sync = () => {
			boxes().forEach( ( box ) => {
				box.checked = working.has( box.value );
			} );
			recount();
			rove();
		};
		const listOf = ( set ) => Array.from( set, ( [ value, item ] ) => ( { value, label: item.label, parent: item.parent } ) );
		// A hidden input: a source's chosen item in its store, or (0.96.0, §8.12) a single picker's blank.
		const hidden = ( into, name, form, value, item ) => {
			const input = doc.createElement( 'input' );
			input.type = 'hidden';
			input.name = name;
			input.value = value;
			input.setAttribute( item ? 'data-label' : 'data-ra-picker-blank', item ? item.label : '' );
			if ( item && item.parent ) {
				input.setAttribute( 'data-parent', item.parent );
			}
			if ( form ) {
				input.setAttribute( 'form', form );
			}
			into.appendChild( input );
		};
		const writeStore = () => {
			const blank = picker.querySelector( '[data-ra-picker-blank]' );
			if ( blank ) {
				blank.remove();
			}
			const first = boxes()[ 0 ]; // a local picker's boxes are its store: a single one's blank takes their name and form
			const name = store ? ( store.getAttribute( 'data-name' ) || picker.id ) + ( single ? '' : '[]' ) : first && first.name; // one item: one value
			const form = store ? store.getAttribute( 'data-form' ) : first && first.getAttribute( 'form' );
			if ( store ) {
				store.textContent = '';
				committed.forEach( ( item, value ) => hidden( store, name, form, value, item ) );
			}
			if ( single && ! committed.size && name ) {
				hidden( store || picker, name, form, '' ); // 0.96.0: none chosen posts the name empty
			}
		};
		const chips = () => {
			const summary = doc.querySelector( '[data-ra-picker-summary="' + picker.id + '"]' );
			if ( ! summary ) {
				return null;
			}
			summary.textContent = '';
			if ( ! committed.size ) {
				summary.textContent = picker.getAttribute( 'data-empty' ) || '';
				return summary;
			}
			let at = 0;
			committed.forEach( ( item, value ) => {
				const text = item.label || value;
				let chip;
				if ( chipRow ) {
					// 0.95.0: the template's chip, its remove button named after the item
					chip = chipRow.content.firstElementChild.cloneNode( true );
					const [ label, x ] = chip.children; // its label's span, its remove button
					label.textContent = text;
					x.setAttribute( 'aria-label', x.getAttribute( 'aria-label' ).replace( '%s', text ) );
					x.addEventListener( 'click', unpick.bind( null, value, at++ ) );
				} else {
					chip = doc.createElement( 'span' );
					chip.className = 'rooster-admin-chip is-primary';
					chip.textContent = text;
				}
				summary.appendChild( chip );
			} );
			return summary;
		};
		// The chips drawn, then fitted on their line as the chrome fits them (chrome.js's: the chips that fit, then +N).
		const fitted = () => {
			const summary = chips();
			const field = summary && summary.closest( '[data-ra-pickfield]' );
			if ( field && root.roosterAdmin && root.roosterAdmin.pickfield ) {
				root.roosterAdmin.pickfield.fit( field );
			}
			return summary;
		};
		const announce = () => {
			const items = listOf( committed );
			picker.dispatchEvent( new ( doc.defaultView || root ).CustomEvent( 'rooster-admin:picked', { bubbles: true, detail: single ? { items, item: items[ 0 ] || null } : { items } } ) );
		};
		// 0.95.0 (§8.11): a chip's remove button takes its item out of the committed set at once (the store, or a local
		// picker's box: the form posts the rest), draws the chips again and moves the focus to the next chip, else to the
		// field's Choose button; then says what is picked. 0.96.0 (§8.12): a single picker's one chip the same (its name
		// posted empty, detail.item null).
		const unpick = ( value, at ) => {
			committed.delete( value );
			working = new Map( committed );
			writeStore();
			sync();
			const summary = fitted();
			const next = summary.querySelectorAll( '.rooster-admin-chip:not([hidden])' )[ at ];
			const opener = '[data-ra-dialog="' + picker.id + '"]';
			const to = next ? next.querySelector( 'button' ) || next : ( summary.closest( '[data-ra-pickfield]' ) || doc ).querySelector( opener + '.rooster-admin-pickfield__' + ( committed.size ? 'add' : 'choose' ) ) || doc.querySelector( opener );
			if ( to ) {
				to.focus();
			}
			announce();
		};
		picker.addEventListener( 'change', ( event ) => {
			const box = event.target;
			if ( ! box.matches || ! box.matches( BOX ) || ! body || ! body.contains( box ) ) {
				return;
			}
			if ( single ) {
				if ( box.checked ) {
					working = new Map( [ [ box.value, itemOf( box ) ] ] ); // choosing replaces the earlier choice
				}
				sync(); // every other radio unticked (a result's radios have no name), the same item's ticked
				return;
			}
			if ( box.checked ) {
				working.set( box.value, itemOf( box ) );
			} else {
				working.delete( box.value );
			}
			boxes().forEach( ( other ) => {
				if ( other !== box && other.value === box.value ) {
					other.checked = box.checked; // the same item in the chosen group and in the results: one state
				}
			} );
			recount();
		} );
		// 0.92.0 (CONTRACT §8.8): the head's count line follows the search, the body says when nothing is found (its
		// height stays: the sheet's), and the arrow keys walk the rows shown, from the search down and back up to it.
		// 0.94.0 (§8.10): Enter on a row ticks it as Space does and never submits a form around the picker (a meta box in
		// the post's form); one item: ← and → walk the rows too, and the arrows move without choosing.
		picker.addEventListener( 'keydown', ( event ) => {
			const key = event.key;
			const row = event.target !== search && !! event.target.matches && event.target.matches( BOX ) && !! body && body.contains( event.target );
			if ( row && 'Enter' === key ) {
				event.preventDefault();
				if ( ! single || ! event.target.checked ) {
					event.target.click();
				}
				return;
			}
			const sideways = single && row && ( 'ArrowLeft' === key || 'ArrowRight' === key );
			if ( 'ArrowDown' !== key && 'ArrowUp' !== key && ! sideways ) {
				return;
			}
			if ( event.target !== search && ! row ) {
				return;
			}
			const list = shownBoxes();
			const at = list.indexOf( event.target );
			if ( event.target !== search && at < 0 ) {
				return;
			}
			event.preventDefault();
			const down = 'ArrowDown' === key || 'ArrowRight' === key;
			const next = event.target === search ? ( down ? list[ 0 ] : null ) : down ? list[ at + 1 ] : list[ at - 1 ] || search;
			if ( next ) {
				next.focus();
				if ( next.scrollIntoView ) {
					next.scrollIntoView( { block: 'nearest' } );
				}
			}
		} );
		let remote = null; // a source's part: { opened, toggled, params, redraw }
		if ( source ) {
			remote = wirePickerSource( picker, source, { search, body, none, word, boxes, working: () => working, rove } );
		} else if ( search ) {
			const items = Array.from( picker.querySelectorAll( '.rooster-admin-picker__item' ) );
			const sub = picker.querySelector( '[data-ra-picker-total]' );
			const say = () => {
				const shown = items.filter( ( item ) => ! item.closest( '[hidden]' ) ).length;
				if ( none ) {
					none.hidden = shown > 0;
				}
				if ( sub ) {
					const total = sub.getAttribute( 'data-ra-picker-total' ) || '0';
					sub.textContent = search.value.trim() ? ( sub.getAttribute( 'data-shown' ) || '%1$s / %2$s' ).replace( '%1$s', String( shown ) ).replace( '%2$s', total ) : sub.getAttribute( 'data-all' ) || '';
				}
			};
			search.addEventListener( 'keydown', ( event ) => {
				if ( 'Enter' === event.key ) {
					event.preventDefault(); // the list filters as it is typed: Enter never submits a form around the picker
				}
			} );
			search.addEventListener( 'input', () => {
				const q = search.value.trim().toLowerCase();
				items.forEach( ( item ) => {
					const text = item.textContent.toLowerCase();
					const hit = ! q || text.includes( q );
					item.hidden = ! hit;
					if ( hit && q ) {
						const parent = item.parentElement.closest( '.rooster-admin-picker__item' );
						if ( parent ) {
							parent.hidden = false;
							const children = parent.querySelector( ':scope > .rooster-admin-picker__children' );
							const toggle = parent.querySelector( ':scope > .rooster-admin-picker__row .rooster-admin-picker__toggle' );
							if ( children ) {
								children.hidden = false;
							}
							if ( toggle ) {
								toggle.setAttribute( 'aria-expanded', 'true' );
							}
						}
					}
				} );
				say();
				rove();
			} );
		}
		picker.addEventListener( 'click', ( event ) => {
			const toggle = event.target.closest && event.target.closest( '.rooster-admin-picker__toggle' );
			if ( ! toggle ) {
				return;
			}
			const open = 'true' === toggle.getAttribute( 'aria-expanded' );
			toggle.setAttribute( 'aria-expanded', open ? 'false' : 'true' );
			const item = toggle.closest( '.rooster-admin-picker__item' );
			const children = item.querySelector( ':scope > .rooster-admin-picker__children' );
			if ( children ) {
				children.hidden = open;
			}
			if ( ! open && remote ) {
				remote.toggled( item );
			}
			rove();
		} );
		// 0.95.0 (§8.11): Select all shown ticks the rows the list shows (those the head's count line counts, an expanded
		// parent's children), Clear unticks every chosen item across searches; the live line says what each did.
		if ( tools ) {
			tools.addEventListener( 'click', ( event ) => {
				const button = event.target.closest( 'button' );
				if ( ! button ) {
					return;
				}
				const all = button.hasAttribute( 'data-ra-picker-all' ); // else Clear
				let n = 0;
				if ( all ) {
					shownBoxes().forEach( ( box ) => {
						if ( ! working.has( box.value ) ) {
							working.set( box.value, itemOf( box ) );
							n++;
						}
					} );
				} else {
					working = new Map();
				}
				sync();
				tell( all ? said.getAttribute( 'data-' + ( 1 === n ? 'one' : 'many' ) ).replace( '%s', String( n ) ) + ( remote && remote.cut() ? ' ' + said.getAttribute( 'data-part' ) : '' ) : count.textContent );
			} );
			search.addEventListener( 'input', () => tell( '' ) ); // the tools sit in the search's block
		}
		// Done commits the working set: the store, the chips, then rooster-admin:picked. Any other close (Cancel, the ×,
		// the backdrop, Escape) goes back to the last Done.
		picker.addEventListener( 'rooster-admin:confirm', () => {
			committed = new Map( working );
			writeStore();
			chips();
			announce();
		} );
		picker.addEventListener( 'close', () => {
			working = new Map( committed );
			sync();
		} );
		let wasOpen = picker.hasAttribute( 'open' );
		if ( root.MutationObserver ) {
			new root.MutationObserver( () => {
				const open = picker.hasAttribute( 'open' );
				if ( open && ! wasOpen ) {
					working = new Map( committed );
					sync();
					tell( '' );
					if ( remote ) {
						remote.opened();
					}
				}
				wasOpen = open;
			} ).observe( picker, { attributes: true, attributeFilter: [ 'open' ] } );
		}
		pickerApis.set( picker, {
			get: () => ( single ? listOf( committed )[ 0 ] || null : listOf( committed ) ), // one item: the item or null
			// set(): items, or (0.94.0) one item, a value (a local picker reads its label from its row), null or '' for none.
			set: ( items ) => {
				const known = store ? null : new Map( boxes().map( ( box ) => [ box.value, box ] ) );
				committed = new Map();
				[].concat( null === items || undefined === items || '' === items ? [] : items ).forEach( ( item ) => {
					const given = item && 'object' === typeof item ? item : { value: item };
					const value = null !== given.value && undefined !== given.value ? String( given.value ) : '';
					if ( '' !== value && ( ! known || known.has( value ) ) ) {
						const row = known ? itemOf( known.get( value ) ) : { label: '', parent: '' };
						take( value, { label: String( given.label || row.label || value ), parent: String( given.parent || row.parent || '' ) } );
					}
				} );
				working = new Map( committed );
				writeStore();
				sync();
				if ( remote ) {
					remote.redraw();
				}
				fitted();
			},
			params: ( params ) => {
				if ( remote ) {
					remote.params( params );
				}
			},
		} );
		recount();
		rove();
		if ( chipRow && committed.size ) {
			fitted(); // 0.95.0: the page's chips become the picker's, each with its remove button
		}
		if ( remote && wasOpen ) {
			remote.opened();
		}
		if ( ! root.roosterAdminChromeReady ) {
			ownDialog( picker ); // 0.94.0 (CONTRACT §8.10): off the chrome no chrome.js wires the dialog
		}
	};

	// Off the chrome (0.94.0, CONTRACT §8.10: a post's editor, an order; chrome.js absent or idle without its data): the
	// picker wires its dialog as the kit's does: its opener, its close buttons and backdrop, its Done
	// (rooster-admin:confirm, then closed). The opener's listener asks at the click whether the chrome runs.
	let openerWired = false;
	function ownDialog( picker ) {
		picker.addEventListener( 'click', ( event ) => {
			if ( event.target === picker ) {
				picker.close(); // the backdrop
				return;
			}
			const target = event.target.closest ? event.target : null;
			if ( target && target.closest( '[data-ra-dialog-close]' ) ) {
				picker.close();
				return;
			}
			const confirm = target && target.closest( '[data-ra-dialog-confirm]' );
			if ( confirm && 'submit' !== confirm.getAttribute( 'type' ) ) {
				picker.dispatchEvent( new ( doc.defaultView || root ).CustomEvent( 'rooster-admin:confirm', { bubbles: true } ) );
				picker.close( 'confirm' );
			}
		} );
		if ( openerWired ) {
			return;
		}
		openerWired = true;
		doc.addEventListener( 'click', ( event ) => {
			const opener = ! root.roosterAdminChromeReady && event.target.closest ? event.target.closest( '[data-ra-dialog]' ) : null;
			const dialog = opener ? doc.getElementById( opener.getAttribute( 'data-ra-dialog' ) ) : null;
			if ( dialog && dialog.matches( 'dialog[data-ra-picker]' ) && dialog.showModal ) {
				event.preventDefault();
				wirePicker( dialog ); // a picker drawn later, not yet wired
				if ( ! dialog.open ) {
					dialog.showModal();
				}
			}
		} );
	}

	const pickerOf = ( el ) => {
		const node = 'string' === typeof el ? doc.getElementById( el ) : el;
		if ( ! node || ! node.matches || ! node.matches( 'dialog[data-ra-picker]' ) ) {
			return null;
		}
		wirePicker( node );
		return pickerApis.get( node ) || null;
	};

	/**
	 * A picker's source (0.93.0, CONTRACT §8.9): its search on the product's route, its pages, its chosen group, its
	 * children asked for on expand. The rows are clones of the picker's template (the server's markup).
	 *
	 * @param {Element} picker The picker.
	 * @param {Object}  source The cleaned source (Ui::picker()'s data-ra-picker-source).
	 * @param {Object}  part   The picker's own parts (chrome.js's): search, body, none, word(), boxes(), working().
	 * @return {{cut: Function, opened: Function, toggled: Function, params: Function, redraw: Function}} What the picker calls.
	 */
	function wirePickerSource( picker, source, part ) {
		const { search, body, none, word } = part;
		const results = picker.querySelector( '[data-ra-picker-results]' );
		const chosenBox = picker.querySelector( '[data-ra-picker-chosen]' );
		const chosenList = chosenBox ? chosenBox.querySelector( '.rooster-admin-picker__list' ) : null;
		const state = picker.querySelector( '[data-ra-picker-state]' );
		const more = picker.querySelector( '[data-ra-picker-more]' );
		const next = more ? more.querySelector( '[data-ra-picker-next]' ) : null;
		const capped = picker.querySelector( '[data-ra-picker-capped]' );
		const sub = picker.querySelector( '[data-ra-picker-sub]' );
		const template = picker.querySelector( 'template[data-ra-picker-row]' );
		const keys = Object.assign( { value: 'id', label: 'text', note: '', count: '', badge: '', children: 'children' }, source.keys || {} );
		const kids = new Map(); // a parent's value => its children's answer (asked once)
		let page = 1;
		let seen = 0; // the results received for this search, every page
		let timer = 0;
		let seq = 0;
		let ctrl = null;
		let loaded = null; // the search and the params of the list shown
		let shownChosen = new Set(); // the chosen the group lists (the results leave them out while the search is empty)
		const term = () => ( search ? search.value.trim() : '' );
		const say = ( text ) => {
			if ( state ) {
				state.textContent = text;
			}
		};
		const address = ( base, q, extra ) => {
			let url = String( base || '' );
			const placed = -1 !== url.indexOf( '{q}' ) || -1 !== url.indexOf( '%7Bq%7D' );
			url = url.split( '{q}' ).join( encodeURIComponent( q || '' ) ).split( '%7Bq%7D' ).join( encodeURIComponent( q || '' ) );
			const query = new URLSearchParams();
			Object.keys( extra ).forEach( ( key ) => '' !== extra[ key ] && query.set( key, extra[ key ] ) );
			if ( ! placed && null !== q ) {
				query.set( 'q', q );
			}
			const params = source.params || {};
			Object.keys( params ).forEach( ( key ) => ! query.has( key ) && query.set( key, String( params[ key ] ) ) );
			const tail = query.toString();
			return tail ? url + ( -1 === url.indexOf( '?' ) ? '?' : '&' ) + tail : url;
		};
		const ask = ( url, signal ) => {
			const headers = { Accept: 'application/json' };
			if ( source.nonce ) {
				headers[ 'X-WP-Nonce' ] = source.nonce;
			}
			return root
				.fetch( url, { credentials: 'same-origin', headers, signal } )
				.then( ( res ) => ( res.ok ? res.json() : Promise.reject( new Error( 'HTTP ' + res.status ) ) ) )
				.then( ( data ) => ( data && false === data.success ? Promise.reject( new Error( 'refused' ) ) : data ) );
		};
		const rowsOf = ( data ) => {
			const rows = dig( data, undefined === source.items ? 'results' : source.items );
			return Array.isArray( rows ) ? rows : [];
		};
		const text = ( row, key ) => {
			const value = key ? dig( row, key ) : undefined;
			return null === value || undefined === value ? '' : String( value );
		};
		// One row: a clone of the template, its value, its label (a path's parts and separators), its note, count and
		// badge; its toggle, children's badge and holder kept only for a result with children.
		const draw = ( value, shown, label, parent, row, kidsOf ) => {
			const li = template.content.firstElementChild.cloneNode( true );
			const box = li.querySelector( BOX );
			box.value = value;
			box.setAttribute( 'data-label', label );
			if ( parent ) {
				box.setAttribute( 'data-parent', parent );
			}
			box.checked = part.working().has( value );
			const place = li.querySelector( '.rooster-admin-picker__label' );
			String( shown ).split( ' › ' ).forEach( ( bit, i ) => {
				if ( i ) {
					const sep = doc.createElement( 'span' );
					sep.className = 'rooster-admin-picker__sep';
					sep.setAttribute( 'aria-hidden', 'true' );
					sep.textContent = '›';
					place.appendChild( sep );
				}
				place.appendChild( doc.createTextNode( bit ) );
			} );
			const extra = ( cls, wrap ) => {
				const bit = text( row, keys[ cls ] );
				if ( row && '' !== bit ) {
					const span = doc.createElement( 'span' );
					span.className = 'rooster-admin-picker__' + cls;
					span.textContent = wrap[ 0 ] + bit + wrap[ 1 ];
					place.append( ' ', span );
				}
			};
			extra( 'note', [ '[', ']' ] );
			extra( 'count', [ '(', ')' ] );
			const badge = li.querySelector( '[data-ra-picker-badge]' );
			const tag = text( row, keys.badge );
			if ( row && '' !== tag ) {
				badge.textContent = tag;
			} else {
				badge.remove();
			}
			const toggle = li.querySelector( '.rooster-admin-picker__toggle' );
			const holder = li.querySelector( '.rooster-admin-picker__children' );
			const many = li.querySelector( '[data-ra-picker-kids]' );
			if ( kidsOf ) {
				li.classList.add( 'has-children' );
				li.setAttribute( 'data-ra-picker-value', value );
				li.setAttribute( 'data-ra-picker-label', label );
				many.textContent = ( 1 === kidsOf.count ? word( 'data-kids-one' ) : word( 'data-kids-many' ) ).replace( '%s', String( kidsOf.count ) );
				if ( kidsOf.rows ) {
					holder.appendChild( list( kidsOf.rows, { value, label } ) );
				} else {
					li.setAttribute( 'data-ra-picker-lazy', '' );
				}
			} else {
				toggle.remove();
				many.remove();
				holder.remove();
			}
			return li;
		};
		const result = ( row, parent ) => {
			const value = text( row, keys.value );
			if ( '' === value ) {
				return null;
			}
			const own = text( row, keys.label ) || value;
			let kidsOf = null;
			const children = keys.children ? dig( row, keys.children ) : undefined;
			if ( ! parent && Array.isArray( children ) && children.length ) {
				kidsOf = { count: children.length, rows: children };
			} else if ( ! parent && source.children && Number( children ) > 0 ) {
				kidsOf = { count: Number( children ), rows: null };
			}
			return draw( value, own, parent ? parent.label + ' › ' + own : own, parent ? parent.value : '', row, kidsOf );
		};
		const list = ( rows, parent ) => {
			const ul = doc.createElement( 'ul' );
			ul.className = 'rooster-admin-picker__list';
			rows.forEach( ( row ) => {
				const li = result( row, parent );
				if ( li ) {
					ul.appendChild( li );
				}
			} );
			return ul;
		};
		const drawChosen = () => {
			shownChosen = new Set();
			if ( ! chosenList ) {
				return;
			}
			chosenList.textContent = '';
			if ( '' === term() ) {
				part.working().forEach( ( item, value ) => {
					chosenList.appendChild( draw( value, item.label, item.label, item.parent, null, null ) );
					shownChosen.add( value );
				} );
			}
			chosenBox.hidden = ! shownChosen.size;
		};
		const count = ( total ) => {
			if ( sub ) {
				sub.textContent = null !== total ? word( 'data-shown' ).replace( '%1$s', String( seen ) ).replace( '%2$s', String( total ) ) : word( 'data-loaded' ).replace( '%s', String( seen ) );
			}
		};
		const keyNow = () => JSON.stringify( [ term(), source.params || {} ] );
		const load = ( append ) => {
			root.clearTimeout( timer );
			if ( ctrl ) {
				ctrl.abort();
				ctrl = null;
			}
			const q = term();
			const mine = ++seq;
			if ( q.length < ( source.min || 0 ) ) {
				drawChosen();
				results.textContent = '';
				seen = 0;
				loaded = null;
				more.hidden = true;
				capped.hidden = true;
				none.hidden = true;
				body.removeAttribute( 'aria-busy' );
				if ( sub ) {
					sub.textContent = '';
				}
				say( word( 'data-type-more' ).replace( '%s', String( source.min ) ) );
				part.rove();
				return;
			}
			const want = append ? page + 1 : 1;
			ctrl = root.AbortController ? new root.AbortController() : null;
			body.setAttribute( 'aria-busy', 'true' );
			say( word( 'data-searching' ) );
			const key = keyNow();
			ask( address( source.url, q, { action: source.action || '', page: String( want ) } ), ctrl ? ctrl.signal : undefined )
				.then( ( data ) => {
					if ( mine !== seq ) {
						return; // a newer search owns the list
					}
					ctrl = null;
					const rows = rowsOf( data );
					const focused = next && doc.activeElement === next;
					const first = results.children.length;
					if ( ! append ) {
						drawChosen();
						results.textContent = '';
						seen = 0;
					}
					page = want;
					seen += rows.length;
					rows.forEach( ( row ) => {
						const value = text( row, keys.value );
						if ( '' === q && shownChosen.has( value ) ) {
							return; // listed first, under Chosen
						}
						const li = result( row, null );
						if ( li ) {
							results.appendChild( li );
						}
					} );
					const flag = dig( data, source.more || 'more' );
					const hasMore = true === flag || 'true' === flag || 1 === flag;
					const raw = dig( data, source.total || 'total' );
					const total = null === raw || undefined === raw || '' === raw || ! Number.isFinite( Number( raw ) ) ? null : Number( raw );
					more.hidden = ! hasMore;
					capped.hidden = hasMore || ! ( source.limit > 0 && rows.length >= source.limit );
					capped.textContent = capped.hidden ? '' : word( 'data-capped' ).replace( '%s', String( source.limit ) );
					none.hidden = seen > 0 || shownChosen.size > 0;
					count( total );
					body.removeAttribute( 'aria-busy' );
					say( '' );
					loaded = key;
					part.rove();
					if ( append && focused && more.hidden ) {
						const box = results.children[ first ] && results.children[ first ].querySelector( BOX );
						if ( box ) {
							box.focus(); // the last page: the focus goes to its first row, not to the body
						}
					}
				} )
				.catch( ( e ) => {
					if ( mine !== seq || ( e && 'AbortError' === e.name ) ) {
						return;
					}
					ctrl = null;
					body.removeAttribute( 'aria-busy' );
					say( word( 'data-failed' ) );
				} );
		};
		if ( search ) {
			search.addEventListener( 'input', () => {
				root.clearTimeout( timer );
				if ( '' !== term() && chosenBox && ! chosenBox.hidden ) {
					chosenBox.hidden = true; // a search lists the chosen where they appear
				}
				timer = root.setTimeout( () => load( false ), 250 );
			} );
			search.addEventListener( 'keydown', ( event ) => {
				if ( 'Enter' === event.key ) {
					event.preventDefault(); // a search field in a form: Enter searches now, it never submits the form
					load( false );
				}
			} );
		}
		if ( next ) {
			next.addEventListener( 'click', () => load( true ) );
		}
		return {
			cut: () => ! more.hidden || ! capped.hidden, // 0.95.0: the list shows part of what matches (Show more, the capped line)
			opened: () => {
				if ( keyNow() !== loaded ) {
					load( false );
				} else {
					drawChosen();
					none.hidden = seen > 0 || shownChosen.size > 0;
					part.rove();
				}
			},
			redraw: () => {
				loaded = null;
				if ( picker.hasAttribute( 'open' ) ) {
					load( false );
				} else {
					drawChosen();
					part.rove();
				}
			},
			params: ( params ) => {
				source.params = Object.assign( {}, source.params || {}, params || {} );
				loaded = null;
				if ( picker.hasAttribute( 'open' ) ) {
					load( false );
				}
			},
			toggled: ( item ) => {
				if ( ! item.hasAttribute( 'data-ra-picker-lazy' ) ) {
					return;
				}
				item.removeAttribute( 'data-ra-picker-lazy' );
				const holder = item.querySelector( ':scope > .rooster-admin-picker__children' );
				const value = item.getAttribute( 'data-ra-picker-value' );
				const parent = { value, label: item.getAttribute( 'data-ra-picker-label' ) || value };
				const line = doc.createElement( 'p' );
				line.className = 'rooster-admin-picker__state';
				line.textContent = word( 'data-searching' );
				holder.appendChild( line );
				const c = source.children || {};
				const got = kids.has( value )
					? Promise.resolve( kids.get( value ) )
					: ask( address( c.url || source.url, null, { action: c.action || '', [ c.param || 'parent' ]: value } ) ).then( ( data ) => {
							kids.set( value, data );
							return data;
					  } );
				got.then(
					( data ) => {
						const rows = rowsOf( data );
						holder.textContent = '';
						if ( ! rows.length ) {
							holder.hidden = true; // none after all: the toggle and the badge go
							const toggle = item.querySelector( ':scope > .rooster-admin-picker__row .rooster-admin-picker__toggle' );
							const many = item.querySelector( ':scope > .rooster-admin-picker__row [data-ra-picker-kids]' );
							[ toggle, many ].forEach( ( el ) => el && el.remove() );
							item.classList.remove( 'has-children' );
							return;
						}
						holder.appendChild( list( rows, parent ) );
						part.rove();
					},
					() => {
						line.textContent = word( 'data-failed' );
						item.setAttribute( 'data-ra-picker-lazy', '' ); // the next expand asks again
					}
				);
			},
		};
	}

	const api = {
		get: ( el ) => {
			const p = pickerOf( el );
			return p ? p.get() : [];
		},
		set: ( el, items ) => {
			const p = pickerOf( el );
			if ( p ) {
				p.set( items );
			}
		},
		params: ( el, params ) => {
			const p = pickerOf( el );
			if ( p ) {
				p.params( params );
			}
		},
	};
	root.roosterAdminPicker = Object.assign( { wire: wirePicker }, api );
	if ( root.roosterAdmin ) {
		root.roosterAdmin.picker = api;
	}
	doc.querySelectorAll( 'dialog[data-ra-picker]' ).forEach( wirePicker );
} )( typeof window !== 'undefined' ? window : this );
