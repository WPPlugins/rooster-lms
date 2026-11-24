/**
 * Panel tabs (0.102.0, CONTRACT §8.14): tabs that switch panels in place, the WAI-ARIA tabs pattern on the tab strip's
 * recipe (`Ui::tab_panels()` prints them; `roosterAdmin.ui.tabPanels()` is its twin, joining the kit's twins of
 * assets/chrome.js). The strip is the page tabs' list (`ul.rooster-admin-tabs__list[role=tablist]`, each tab a
 * `button[role=tab]` in its `li[role=presentation]`), then the panels (`[role=tabpanel]`, all but the chosen one
 * `hidden`). Left and Right move and choose (automatic activation), Home and End go to the first and the last, a click
 * chooses; the panel shown at the first paint is the server's, so nothing moves when this script arrives. After a
 * change `rooster-admin:tab` is sent on the strip's holder (bubbles; detail: tab, panel, previous). A script chooses
 * with `roosterAdmin.tabs.select( holder, id )`. Loaded by the builder that prints panel tabs, or with the schema form
 * (rooster_admin_schema_form_assets()): the common path pays nothing for it.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API from the kit's twins.
 */
( function ( root, factory ) {
	const node = typeof module === 'object' && module.exports; // Node (the tests): the kit's twins are required beside it
	const ui = root.roosterAdminUi || ( node ? require( './chrome.js' ) : null );
	if ( ! ui ) {
		return;
	}
	const api = factory( root, ui );
	if ( ! ui.tabPanels ) {
		ui.tabPanels = api.tabPanels;
	}
	if ( node ) {
		module.exports = api;
		return;
	}
	if ( root.document && ! root.roosterAdminTabs ) {
		root.roosterAdminTabs = api;
		if ( root.roosterAdmin ) {
			root.roosterAdmin.tabs = api;
		}
		api.wire( root.document );
	}
} )( typeof window !== 'undefined' ? window : this, function ( root, ui ) {
	const HOLDER = 'rooster-admin-tabpanels';
	const docOf = ( o ) => ( o && o.doc ) || root.document;
	const words = ( ...parts ) => parts.filter( Boolean ).join( ' ' );
	const TONES = [ 'primary', 'success', 'warning', 'destructive', 'info', 'mono' ];

	function attrs( el, map ) {
		Object.keys( map || {} ).forEach( ( name ) => {
			const value = map[ name ];
			if ( value !== false && value !== null && value !== undefined ) {
				el.setAttribute( name, value === true ? '' : String( value ) );
			}
		} );
		return el;
	}
	// A caller's attributes (Ui::merge_attrs()): its class is added to the builder's own, never in place of it.
	function mergeAttrs( node, map ) {
		const more = { ...( map || {} ) };
		const cls = more.class;
		delete more.class;
		attrs( node, more );
		if ( cls ) {
			node.className = ( node.className + ' ' + cls ).trim();
		}
		return node;
	}
	function el( tag, cls, o ) {
		const n = docOf( o ).createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		return n;
	}
	// A panel's content: a node, nodes, or escaped HTML (the server's, as Ui::tab_panels() takes it).
	function fill( holder, content, o ) {
		if ( null === content || undefined === content ) {
			return;
		}
		if ( 'string' === typeof content ) {
			const t = docOf( o ).createElement( 'template' );
			t.innerHTML = content; // escaped HTML by contract (the server's markup), never a registrant's text
			holder.appendChild( t.content );
			return;
		}
		[].concat( content ).forEach( ( n ) => n && holder.appendChild( n ) );
	}

	/**
	 * Ui::tab_panels()'s twin.
	 *
	 * @param {Object[]} tabs   {id, label, panel (a node, nodes or escaped HTML), count, icon, marker (a tone), markerLabel}.
	 * @param {string}   active The chosen tab's id (the first when it names none).
	 * @param {Object}   o      id (the ids' prefix), label (the strip's name), sub (the secondary look), class, attrs, doc.
	 * @return {Element} The holder: the strip, then the panels.
	 */
	function tabPanels( tabs, active, o = {} ) {
		const list = ( tabs || [] ).filter( ( t ) => t && '' !== String( t.label || '' ) );
		const prefix = o.id || 'rooster-admin-tabs';
		const chosen = list.some( ( t ) => String( t.id ) === String( active ) ) ? String( active ) : list.length ? String( list[ 0 ].id ) : '';
		const holder = attrs( el( 'div', words( HOLDER, o.sub && 'is-sub', o.class ), o ), { id: prefix, 'data-ra-tabpanels': true } );
		mergeAttrs( holder, o.attrs );
		const strip = el( 'div', words( 'rooster-admin-tabs', 'is-panels', o.sub && 'rooster-admin-tabs--sub' ), o );
		const ul = attrs( el( 'ul', 'rooster-admin-tabs__list', o ), { role: 'tablist', 'aria-label': o.label || null } );
		strip.appendChild( ul );
		holder.appendChild( strip );
		list.forEach( ( t ) => {
			const id = String( t.id );
			const on = id === chosen;
			const li = attrs( el( 'li', 'rooster-admin-tabs__item', o ), { role: 'presentation' } );
			const b = attrs( el( 'button', words( 'rooster-admin-tabs__link', on && 'is-current' ), o ), {
				type: 'button',
				role: 'tab',
				id: prefix + '-tab-' + id,
				'aria-controls': prefix + '-panel-' + id,
				'aria-selected': on ? 'true' : 'false',
				tabindex: on ? '0' : '-1',
				'data-ra-tab': id,
			} );
			if ( t.icon && ui.icon ) {
				b.appendChild( ui.icon( t.icon, 15, '', o ) );
			}
			const span = el( 'span', '', o );
			span.textContent = String( t.label );
			b.appendChild( span );
			if ( undefined !== t.count && null !== t.count ) {
				const c = el( 'span', 'rooster-admin-tabs__count', o );
				c.textContent = String( t.count );
				b.appendChild( c );
			}
			if ( t.marker ) {
				b.appendChild( marker( t.marker, t.markerLabel, o ) );
			}
			li.appendChild( b );
			ul.appendChild( li );
		} );
		list.forEach( ( t ) => {
			const id = String( t.id );
			const panel = attrs( el( 'div', HOLDER + '__panel', o ), {
				role: 'tabpanel',
				id: prefix + '-panel-' + id,
				'aria-labelledby': prefix + '-tab-' + id,
				tabindex: '0',
				hidden: id !== chosen,
			} );
			fill( panel, t.panel, o );
			holder.appendChild( panel );
		} );
		return holder;
	}

	// The marker after a tab's label: a dot in its tone, its words for a screen reader («, has an error»).
	function marker( tone, label, o ) {
		const m = attrs( el( 'span', words( 'rooster-admin-tabs__marker', 'is-' + ( TONES.includes( tone ) ? tone : 'mono' ) ), o ), { 'data-ra-marker': true } );
		const sr = el( 'span', 'screen-reader-text', o );
		sr.textContent = ', ' + ( label || ( root.roosterAdminTabsL10n || {} ).attention || 'needs attention' ); // Library: the words in the site's language
		m.appendChild( sr );
		return m;
	}

	/* ── The behaviour ── */
	const tabsOf = ( holder ) => Array.from( holder.querySelectorAll( ':scope > .rooster-admin-tabs [role="tab"]' ) );
	const panelOf = ( tab ) => ( tab ? tab.ownerDocument.getElementById( tab.getAttribute( 'aria-controls' ) ) : null );

	/**
	 * Chooses a tab: its panel shown, the others hidden, the roving tabindex on it.
	 *
	 * @param {Element}        holder The holder (`[data-ra-tabpanels]`).
	 * @param {string|Element} which  The tab's id (`data-ra-tab`) or the tab.
	 * @param {Object}         o      focus (move the focus to the tab), quiet (send no event).
	 * @return {boolean} Whether a tab was chosen.
	 */
	function select( holder, which, o = {} ) {
		const all = holder ? tabsOf( holder ) : [];
		const tab = 'string' === typeof which ? all.find( ( t ) => t.getAttribute( 'data-ra-tab' ) === which ) : which;
		if ( ! tab || ! all.includes( tab ) ) {
			return false;
		}
		const previous = all.find( ( t ) => 'true' === t.getAttribute( 'aria-selected' ) ) || null;
		all.forEach( ( t ) => {
			const on = t === tab;
			t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			t.setAttribute( 'tabindex', on ? '0' : '-1' );
			t.classList.toggle( 'is-current', on );
			const p = panelOf( t );
			if ( p ) {
				p.hidden = ! on;
			}
		} );
		if ( o.focus ) {
			tab.focus();
		}
		const panel = panelOf( tab );
		// A select in a panel that was hidden was left native by the searchable select (it skips what is hidden).
		if ( panel && root.roosterAdminSelect && root.roosterAdminSelect.scan ) {
			root.roosterAdminSelect.scan( panel );
		}
		if ( previous !== tab && ! o.quiet ) {
			holder.dispatchEvent( new root.CustomEvent( 'rooster-admin:tab', { bubbles: true, detail: { tab: tab.getAttribute( 'data-ra-tab' ), panel, previous: previous ? previous.getAttribute( 'data-ra-tab' ) : '' } } ) );
		}
		return true;
	}

	/**
	 * Puts a marker on a tab, or takes it away (the schema form's language tab with an error).
	 *
	 * @param {Element}     holder The holder.
	 * @param {string}      id     The tab's id.
	 * @param {string|null} tone   The tone, or null for none.
	 * @param {string}      label  The marker's words.
	 */
	function mark( holder, id, tone, label ) {
		const tab = tabsOf( holder ).find( ( t ) => t.getAttribute( 'data-ra-tab' ) === id );
		if ( ! tab ) {
			return;
		}
		const old = tab.querySelector( ':scope > [data-ra-marker]' );
		if ( old ) {
			old.remove();
		}
		if ( tone ) {
			tab.appendChild( marker( tone, label, { doc: tab.ownerDocument } ) );
		}
	}

	function wire( doc ) {
		doc.addEventListener( 'click', ( event ) => {
			const tab = event.target.closest && event.target.closest( '[data-ra-tabpanels] > .rooster-admin-tabs [role="tab"]' );
			if ( tab ) {
				select( tab.closest( '[data-ra-tabpanels]' ), tab );
			}
		} );
		doc.addEventListener( 'keydown', ( event ) => {
			const tab = event.target.closest && event.target.closest( '[data-ra-tabpanels] > .rooster-admin-tabs [role="tab"]' );
			if ( ! tab || event.altKey || event.ctrlKey || event.metaKey ) {
				return;
			}
			const holder = tab.closest( '[data-ra-tabpanels]' );
			const all = tabsOf( holder );
			const i = all.indexOf( tab );
			const rtl = 'rtl' === ( holder.closest( '[dir]' ) || doc.documentElement ).getAttribute( 'dir' );
			const step = { ArrowRight: rtl ? -1 : 1, ArrowLeft: rtl ? 1 : -1 }[ event.key ];
			let next = null;
			if ( step ) {
				next = all[ ( i + step + all.length ) % all.length ];
			} else if ( 'Home' === event.key ) {
				next = all[ 0 ];
			} else if ( 'End' === event.key ) {
				next = all[ all.length - 1 ];
			}
			if ( next ) {
				event.preventDefault();
				select( holder, next, { focus: true } );
			}
		} );
	}

	return { tabPanels, select, mark, wire };
} );
