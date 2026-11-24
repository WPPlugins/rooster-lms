/**
 * The Rooster admin chrome: the menu bar's dropdowns and the tier popover, the audience picker, the pins (THE pin
 * pattern: every [data-ra-pin] button, wherever a product prints it), the settings screens' colour fields and the
 * Ctrl+K palette. The page board's moves, the Home's included, are assets/board.js (0.58.0). Preferences go to the
 * REST route (rooster-admin/v1/prefs). Data: window.roosterAdminChrome (Chrome::script_data()).
 *
 * Scripts that add pin buttons later call window.roosterAdmin.pins.refresh(); window.roosterAdmin.palette.open()
 * opens the palette with a query.
 *
 * @param {Window} root Global object.
 */
/**
 * The view nonce (0.100.0: carried here, the text of assets/view.js, which a test holds equal). This file is on every
 * chrome screen, so the sixty lines travel in it and the screen makes one request fewer; assets/view.js stays for a
 * Rooster page without the chrome and for a screen a product turns it on for (rooster_admin_view_script). It runs
 * first, as it did as a file of its own, and once (roosterAdminViewReady). Data: window.roosterAdminView, printed
 * before this file.
 */
( function ( root ) {
	try {
		const doc = root.document;
		const view = root.roosterAdminView;
		if ( ! doc || ! view || ! view.nonce || ! Array.isArray( view.pages ) || ! view.pages.length || ! root.URL || root.roosterAdminViewReady ) {
			return;
		}
		root.roosterAdminViewReady = true;
		const pages = new Set( view.pages );
		const adminPath = new URL( view.admin || '/wp-admin/', root.location.href ).pathname;
		const ours = ( url ) => url.origin === root.location.origin && url.pathname.startsWith( adminPath ) && pages.has( url.searchParams.get( 'page' ) || '' );
		const parse = ( href ) => {
			try {
				return new URL( href, root.location.href );
			} catch ( e ) {
				return null;
			}
		};
		// 0.96.1: a same-document link (it differs from the present address only by its fragment, a bare #id included) is
		// left alone: signed on an address without rooster_view, a jump within the page became a navigation that left it.
		const bare = ( href ) => href.split( '#' )[ 0 ];
		const samePage = ( url ) => -1 !== url.href.indexOf( '#' ) && bare( url.href ) === bare( root.location.href );
		const signLink = ( link ) => {
			const url = parse( link.getAttribute( 'href' ) || '' );
			if ( url && ours( url ) && ! samePage( url ) && url.searchParams.get( 'rooster_view' ) !== view.nonce ) {
				url.searchParams.set( 'rooster_view', view.nonce );
				link.setAttribute( 'href', url.href );
			}
		};
		const signForm = ( form ) => {
			if ( 'get' !== ( form.getAttribute( 'method' ) || 'get' ).toLowerCase() ) {
				return;
			}
			const url = parse( form.getAttribute( 'action' ) || root.location.href );
			const page = form.querySelector( 'input[name="page"]' );
			if ( ! url || url.origin !== root.location.origin || ! url.pathname.startsWith( adminPath ) || ! pages.has( page ? page.value : url.searchParams.get( 'page' ) || '' ) ) {
				return;
			}
			let field = form.querySelector( 'input[name="rooster_view"]' );
			if ( ! field ) {
				field = doc.createElement( 'input' );
				field.type = 'hidden';
				field.name = 'rooster_view';
				form.appendChild( field );
			}
			field.value = view.nonce;
		};
		const onLink = ( event ) => {
			const link = event.target && event.target.closest ? event.target.closest( 'a[href]' ) : null;
			if ( link ) {
				signLink( link );
			}
		};
		[ 'click', 'auxclick', 'contextmenu', 'dragstart' ].forEach( ( type ) => doc.addEventListener( type, onLink, true ) );
		doc.addEventListener( 'submit', ( event ) => event.target && 'FORM' === event.target.tagName && signForm( event.target ), true );
		root.roosterAdminView.sign = signLink; // a script that builds links may sign one at once (roosterAdminView.sign( a ))
		const here = parse( root.location.href );
		if ( view.ok && here && ours( here ) && here.searchParams.get( 'rooster_view' ) !== view.nonce && root.history && root.history.replaceState ) {
			here.searchParams.set( 'rooster_view', view.nonce );
			root.history.replaceState( root.history.state, '', here.href );
		}
	} catch ( e ) {
		// 0.100.0: this code is also the first function of the chrome's script (assets/chrome.js carries it), where a
		// failure here (an admin path that is no address, an address bar the browser refuses to rewrite) would stop
		// the menu bar, the palette and the pins with it. So it never stops the file it is in: the error is thrown
		// again once that file has run, and still reaches the console.
		root.setTimeout( () => {
			throw e;
		} );
	}
} )( typeof window !== 'undefined' ? window : this );

/**
 * The kit's markup for scripts (0.54.0, UI-PLAN Phase 4: a product's script or React component draws the kit's markup,
 * not its own classes redrawn by an alias). The twins of Ui.php's builders: `classes` gives the class strings (a
 * React className), the builders give elements, the same tags, classes and attributes the server prints (a test
 * compares them with Ui.php's output: tests/js/ui.test.mjs). On a chrome screen it is window.roosterAdmin.ui (and
 * window.roosterAdminUi); a script checks for it and keeps its own markup where it is absent (the front end). The
 * table's twin (table(), rows(), classes.table(), classes.cell(), names) is assets/table-twin.js (0.74.0), loaded
 * where a script draws a table (Library::table_assets( array( 'twin' ) )), so the common path pays nothing for it.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	if ( root ) {
		root.roosterAdminUi = api;
	}
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const BUTTONS = [ 'outline', 'primary', 'secondary', 'ghost', 'destructive', 'mono' ];
	const TONES = [ 'primary', 'success', 'warning', 'destructive', 'info', 'mono' ];
	const NOTICES = { info: 'info', success: 'circle-check', warning: 'triangle-alert', destructive: 'circle-alert', mono: 'message-square' };
	const SVG = 'http://www.w3.org/2000/svg';
	const words = ( ...parts ) => parts.filter( Boolean ).join( ' ' );
	// A control's width (Ui::width(), 0.59.0): xs 6rem, short 10rem, medium 20rem, the first given.
	const width = ( kind, o ) => {
		const size = [ 'xs', 'short', 'medium' ].find( ( w ) => o[ w ] );
		return size ? 'rooster-admin-' + kind + '--' + size : '';
	};
	// The words a builder prints (the chrome sets them in the site's language).
	const labels = { dismiss: 'Dismiss', close: 'Close', cancel: 'Cancel', confirm: 'Confirm', typeToConfirm: 'Type %s to confirm', newTab: '(opens in a new tab)' };

	const classes = {
		button: ( variant, o = {} ) =>
			words(
				'rooster-admin-button',
				BUTTONS.includes( variant ) && 'outline' !== variant && 'rooster-admin-button--' + variant,
				[ 'sm', 'lg' ].includes( o.size ) && 'rooster-admin-button--' + o.size,
				o.block && 'rooster-admin-button--block',
				o.iconOnly && 'rooster-admin-button--icon',
				o.done && 'is-done',
				o.class
			),
		badge: ( tone, o = {} ) =>
			words( o.chip ? 'rooster-admin-chip' : 'rooster-admin-badge', 'is-' + ( TONES.includes( tone ) ? tone : 'mono' ), o.solid && 'is-solid', o.sm && 'is-sm', o.lg && 'is-lg', o.class ),
		notice: ( tone, o = {} ) => words( 'rooster-admin-notice', 'is-' + ( NOTICES[ tone ] ? tone : 'info' ), o.inline && 'is-inline' ),
		input: ( o = {} ) => words( 'rooster-admin-input', width( 'input', o ), o.code && 'is-code' ),
		select: ( o = {} ) => words( 'rooster-admin-select', width( 'select', o ) ), // 0.59.0: xs, short, medium
		textarea: () => 'rooster-admin-textarea',
		checks: ( o = {} ) => words( 'rooster-admin-checks', o.inline && 'is-inline', o.grid && 'is-grid' ),
		check: () => 'rooster-admin-check',
		fields: ( o = {} ) => words( 'rooster-admin-fields', false !== o.stacked && 'rooster-admin-fields--stacked' ),
		field: ( o = {} ) => words( 'rooster-admin-field', o.invalid && 'is-invalid', o.class ),
		empty: ( o = {} ) => words( 'rooster-admin-empty', o.compact && 'is-compact' ),
	};

	const docOf = ( o ) => ( o && o.doc ) || root.document;

	// Attributes: false or null leave one out, true prints it bare.
	function attrs( el, map ) {
		Object.keys( map || {} ).forEach( ( name ) => {
			const value = map[ name ];
			if ( value !== false && value !== null && value !== undefined ) {
				el.setAttribute( name, value === true ? '' : String( value ) );
			}
		} );
		return el;
	}

	// An icon of the page's sprite (Icons::svg()): a reference to its symbol.
	function icon( name, size, extra, o ) {
		const doc = docOf( o );
		const svg = doc.createElementNS( SVG, 'svg' );
		attrs( svg, { class: words( 'rooster-admin-ico', extra ), 'data-ra-icon': name, width: size, height: size, 'aria-hidden': 'true', focusable: 'false' } );
		const use = doc.createElementNS( SVG, 'use' );
		use.setAttribute( 'href', '#rooster-admin-i-' + name );
		svg.appendChild( use );
		return svg;
	}

	function el( tag, cls, o ) {
		const node = docOf( o ).createElement( tag );
		if ( cls ) {
			node.className = cls;
		}
		return node;
	}

	function text( tag, cls, words_, o ) {
		const node = el( tag, cls, o );
		node.textContent = words_;
		return node;
	}

	/**
	 * Ui::button(): `<a>` with href, else `<button type="button">` (o.type: submit).
	 *
	 * @param {string} label Label.
	 * @param {Object} o     variant, size (sm, lg), block, icon (Lucide), iconOnly, href, external (a new tab, said so:
	 *                       0.64.3), type, disabled, done (its action is done: `is-done`, 0.77.1), class, attrs.
	 * @return {Element} The button.
	 */
	function button( label, o = {} ) {
		const node = el( o.href ? 'a' : 'button', classes.button( o.variant || 'outline', o ), o );
		const external = o.external && o.href;
		attrs( node, o.attrs );
		if ( o.iconOnly ) {
			attrs( node, { 'aria-label': external ? label + ' ' + labels.newTab : label, 'data-ra-tip': label } );
		}
		if ( o.href ) {
			node.setAttribute( 'href', o.href );
			if ( external ) {
				attrs( node, { target: '_blank', rel: 'noopener noreferrer' } );
			}
			if ( o.disabled && ! node.hasAttribute( 'aria-disabled' ) ) {
				node.setAttribute( 'aria-disabled', 'true' ); // a disabled link says so, as Ui::button() prints it (0.74.0)
			}
		} else {
			node.setAttribute( 'type', o.type || 'button' );
			if ( o.disabled ) {
				node.disabled = true;
			}
		}
		if ( o.icon ) {
			node.appendChild( icon( o.icon, o.iconOnly ? 16 : 15, '', o ) );
		}
		node.appendChild( o.iconOnly ? text( 'span', 'screen-reader-text', label, o ) : docOf( o ).createTextNode( label ) );
		if ( external ) {
			node.appendChild( icon( 'external-link', 13, 'rooster-admin-icon rooster-admin-icon--external', o ) );
			if ( ! o.iconOnly ) {
				node.appendChild( text( 'span', 'screen-reader-text', ' ' + labels.newTab, o ) );
			}
		}
		return node;
	}

	/**
	 * Ui::badge().
	 *
	 * @param {string} label Text.
	 * @param {string} tone  A tone.
	 * @param {Object} o     solid, sm, dot, chip, class, attrs.
	 * @return {Element} The badge.
	 */
	function badge( label, tone, o = {} ) {
		const node = attrs( el( 'span', classes.badge( tone, o ), o ), o.attrs );
		if ( o.dot ) {
			node.appendChild( attrs( el( 'span', 'rooster-admin-badge__dot', o ), { 'aria-hidden': 'true' } ) );
		}
		node.appendChild( docOf( o ).createTextNode( label ) );
		return node;
	}

	/**
	 * Ui::notice(): its tone's icon, the text (plain), a title, actions (elements), a dismiss button.
	 *
	 * @param {string} message Text.
	 * @param {string} tone    info, success, warning, destructive, mono.
	 * @param {Object} o       inline, title, dismissible, actions (an element or a list), id, attrs.
	 * @return {Element} The notice.
	 */
	function notice( message, tone, o = {} ) {
		const t = NOTICES[ tone ] ? tone : 'info';
		const node = attrs( el( 'div', classes.notice( t, o ), o ), { role: 'destructive' === t || 'warning' === t ? 'alert' : 'status', id: o.id || null } );
		attrs( node, o.attrs );
		node.appendChild( icon( NOTICES[ t ], 18, 'rooster-admin-notice__icon', o ) );
		const body = el( 'div', 'rooster-admin-notice__body', o );
		if ( o.title ) {
			body.appendChild( text( 'p', 'rooster-admin-notice__title', o.title, o ) );
		}
		body.appendChild( text( 'p', 'rooster-admin-notice__text', message, o ) );
		const actions = [].concat( o.actions || [] );
		if ( actions.length ) {
			const row = el( 'div', 'rooster-admin-notice__actions', o );
			actions.forEach( ( a ) => row.appendChild( a ) );
			body.appendChild( row );
		}
		node.appendChild( body );
		if ( o.dismissible ) {
			const x = attrs( el( 'button', 'rooster-admin-notice__x', o ), { type: 'button', 'data-ra-dismiss': true, 'aria-label': labels.dismiss } );
			x.appendChild( icon( 'x', 14, 'rooster-admin-icon rooster-admin-icon--close', o ) );
			node.appendChild( x );
		}
		return node;
	}

	/**
	 * Ui::toggle(), the switch: a checkbox with role=switch under a track.
	 *
	 * @param {Object} o name, checked, label, labelHidden, id, value, disabled, attrs (on the input), hidden (false: no
	 *                   hidden 0 with a name).
	 * @return {Element} The switch's label.
	 */
	function toggle( o = {} ) {
		const wrap = el( 'label', 'rooster-admin-switch', o );
		if ( o.name && false !== o.hidden ) {
			wrap.appendChild( attrs( el( 'input', '', o ), { type: 'hidden', name: o.name, value: '0' } ) );
		}
		const input = attrs( el( 'input', '', o ), { type: 'checkbox', role: 'switch', class: 'rooster-admin-switch__input', value: o.value || '1', id: o.id || null, name: o.name || null } );
		attrs( input, o.attrs );
		if ( o.checked ) {
			input.setAttribute( 'checked', '' );
		}
		if ( o.disabled ) {
			input.setAttribute( 'disabled', '' );
		}
		wrap.appendChild( input );
		const track = attrs( el( 'span', 'rooster-admin-switch__track', o ), { 'aria-hidden': 'true' } );
		track.appendChild( el( 'span', 'rooster-admin-switch__thumb', o ) );
		wrap.appendChild( track );
		if ( o.label ) {
			wrap.appendChild( text( 'span', words( 'rooster-admin-switch__label', o.labelHidden && 'screen-reader-text' ), o.label, o ) );
		}
		return wrap;
	}

	/**
	 * Ui::empty_state().
	 *
	 * @param {string} title   Title.
	 * @param {string} message Text ('' for none).
	 * @param {Object} o       icon (Lucide, inbox), compact, action (an element).
	 * @return {Element} The empty state.
	 */
	function empty( title, message, o = {} ) {
		const node = el( 'div', classes.empty( o ), o );
		const holder = attrs( el( 'span', 'rooster-admin-empty__icon', o ), { 'aria-hidden': 'true' } );
		holder.appendChild( icon( o.icon || 'inbox', 28, '', o ) );
		node.appendChild( holder );
		node.appendChild( text( 'p', 'rooster-admin-empty__title', title, o ) );
		if ( message ) {
			node.appendChild( text( 'p', 'rooster-admin-empty__text', message, o ) );
		}
		if ( o.action ) {
			const act = el( 'div', 'rooster-admin-empty__action', o );
			act.appendChild( o.action );
			node.appendChild( act );
		}
		return node;
	}

	/**
	 * Ui::dialog(), wired as the chrome wires a printed one: the close buttons and the backdrop close it, the
	 * confirming button (not a form's submit) sends `rooster-admin:confirm` and closes it, a confirm word enables it.
	 * The caller appends it and calls showModal().
	 *
	 * @param {string}           id    The element id.
	 * @param {string}           title The title.
	 * @param {Node|Node[]}      body  The body.
	 * @param {Object}           o     confirm ('' for none), cancel, variant (destructive), confirmWord, form ({method,
	 *                                 action}), wide, class, attrs (the confirming button), dialogAttrs, titleAttrs,
	 *                                 cancelAttrs, footer (nodes in place of Cancel and the confirming button); 0.102.0:
	 *                                 sheet (one height, the body alone scrolling: Ui::dialog()'s, CONTRACT §8.8),
	 *                                 footerStart (nodes at the footer's start, before its actions: CONTRACT §8.14).
	 * @return {Element} The dialog.
	 */
	function dialog( id, title, body, o = {} ) {
		const destructive = 'destructive' === o.variant;
		const confirm = undefined === o.confirm ? labels.confirm : o.confirm;
		const dlg = attrs( el( 'dialog', words( 'rooster-admin-dialog rooster-admin-dialog--kit', o.wide && 'is-wide', destructive && 'is-destructive', o.sheet && 'is-sheet', o.class ), o ), { id, 'aria-labelledby': id + '-title' } );
		attrs( dlg, o.dialogAttrs );
		let holder = dlg;
		if ( o.form ) {
			holder = attrs( el( 'form', '', o ), { method: o.form.method || 'post', action: o.form.action || null } );
			dlg.appendChild( holder );
		}
		const head = el( 'div', 'rooster-admin-dialog__header', o );
		head.appendChild( attrs( text( 'h2', '', title, o ), { id: id + '-title' } ) );
		attrs( head.lastChild, o.titleAttrs );
		const x = attrs( el( 'button', 'rooster-admin-dialog__x', o ), { type: 'button', 'data-ra-dialog-close': true, 'aria-label': labels.close } );
		x.appendChild( icon( 'x', 16, 'rooster-admin-icon rooster-admin-icon--close', o ) );
		head.appendChild( x );
		holder.appendChild( head );
		const main = el( 'div', 'rooster-admin-dialog__body', o );
		[].concat( body || [] ).forEach( ( node ) => main.appendChild( 'string' === typeof node ? docOf( o ).createTextNode( node ) : node ) );
		let word = null;
		if ( o.confirmWord ) {
			const p = el( 'p', 'rooster-admin-dialog__confirmword', o );
			const label = attrs( el( 'label', '', o ), { for: id + '-word' } );
			const parts = labels.typeToConfirm.split( '%s' );
			label.appendChild( docOf( o ).createTextNode( parts[ 0 ] ) );
			label.appendChild( text( 'code', '', o.confirmWord, o ) );
			label.appendChild( docOf( o ).createTextNode( parts[ 1 ] || '' ) );
			word = attrs( el( 'input', 'rooster-admin-input', o ), { type: 'text', id: id + '-word', 'data-ra-confirm-word': o.confirmWord, autocomplete: 'off' } );
			p.append( label, word );
			main.appendChild( p );
		}
		holder.appendChild( main );
		const foot = el( 'div', 'rooster-admin-dialog__footer', o );
		if ( o.footerStart ) {
			const start = el( 'div', 'rooster-admin-dialog__start', o );
			[].concat( o.footerStart ).forEach( ( n ) => start.appendChild( n ) );
			foot.appendChild( start );
		}
		let ok = null;
		if ( o.footer ) {
			[].concat( o.footer ).forEach( ( node ) => foot.appendChild( node ) );
		} else {
			foot.appendChild( button( undefined === o.cancel ? labels.cancel : o.cancel, { ...o, variant: 'outline', size: '', block: false, iconOnly: false, icon: '', href: '', type: 'button', class: '', attrs: { ...( o.cancelAttrs || {} ), 'data-ra-dialog-close': true } } ) );
			if ( '' !== confirm ) {
				ok = button( confirm, { ...o, variant: destructive ? 'destructive' : 'primary', size: '', block: false, iconOnly: false, icon: '', href: '', class: '', type: o.form ? 'submit' : 'button', attrs: { ...( o.attrs || {} ), 'data-ra-dialog-confirm': true }, disabled: !! o.confirmWord } );
				foot.appendChild( ok );
			}
		}
		holder.appendChild( foot );
		// The chrome's wiring of a printed dialog, for this one.
		dlg.querySelectorAll( '[data-ra-dialog-close]' ).forEach( ( b ) => b.addEventListener( 'click', () => dlg.close() ) );
		dlg.addEventListener( 'click', ( event ) => {
			if ( event.target === dlg ) {
				dlg.close();
			}
		} );
		if ( word && ok ) {
			word.addEventListener( 'input', () => {
				ok.disabled = word.value.trim() !== o.confirmWord;
			} );
		}
		if ( ok && ! o.form ) {
			ok.addEventListener( 'click', () => {
				dlg.dispatchEvent( new ( ( docOf( o ).defaultView || root ).CustomEvent )( 'rooster-admin:confirm', { bubbles: true } ) );
				dlg.close( 'confirm' );
			} );
		}
		return dlg;
	}

	return { classes, labels, icon, button, badge, notice, toggle, empty, dialog };
} );

( function ( root ) {
	const doc = root.document;
	const data = root.roosterAdminChrome;
	if ( ! doc || ! data || root.roosterAdminChromeReady ) {
		return;
	}
	root.roosterAdminChromeReady = true;
	const l10n = data.l10n || {};
	const entries = Array.isArray( data.entries ) ? data.entries : [];
	const byId = {};
	entries.forEach( ( e ) => {
		byId[ e.id ] = e;
	} );
	const product = data.product || '';

	function secClass( entry ) {
		return 'rooster-admin-sec-' + entry.pr + '--' + entry.s;
	}

	/* ── Icons: the server printed each one once (Icons::svg()) ──────── */
	function icon( name, size ) {
		if ( ! name ) {
			return null;
		}
		const source = doc.querySelector(
			'svg[data-ra-icon="' + String( name ).replace( /[^a-z0-9-]/g, '' ) + '"]'
		);
		if ( ! source ) {
			return null;
		}
		const copy = source.cloneNode( true );
		copy.setAttribute( 'width', String( size ) );
		copy.setAttribute( 'height', String( size ) );
		copy.setAttribute( 'class', 'rooster-admin-ico' );
		return copy;
	}

	/* ── Saving and announcing ─────────────────────────────────────────── */
	let live = null;
	function announce( text ) {
		if ( ! live ) {
			live = doc.createElement( 'p' );
			live.className = 'screen-reader-text';
			live.setAttribute( 'aria-live', 'polite' );
			doc.body.appendChild( live );
		}
		live.textContent = '';
		root.setTimeout( () => {
			live.textContent = text;
		}, 30 );
	}

	// A save made as a page is left can reach the server after the next page's request, which the server answers side by
	// side and draws as before (0.68.15, Rooster One's finding on request 52: fold a window, reload at once, the old
	// layout comes back for one page). So each value is kept in the tab's sessionStorage until the route has taken it,
	// and a page that loads within PENDING_MS of a save never confirmed gets it from prefs.pending( key, extra ): the
	// panel's and the windows' scripts draw it and save it again.
	const PENDING_MS = 30000;
	const slot = ( key, extra ) => [ 'rooster-admin-pending', data.user || 0, product, key, JSON.stringify( extra || {} ) ].join( ':' );
	const kept = ( name ) => {
		try {
			return JSON.parse( root.sessionStorage.getItem( name ) || 'null' );
		} catch ( e ) {
			return null;
		}
	};
	const keep = ( name, entry ) => {
		try {
			if ( entry ) {
				root.sessionStorage.setItem( name, JSON.stringify( entry ) );
			} else {
				root.sessionStorage.removeItem( name );
			}
		} catch ( e ) {} // a storage that is off or full: the save goes all the same
	};
	const flying = {}; // the saves out, per item
	function pending( key, extra ) {
		const entry = kept( slot( key, extra ) );
		const age = entry && 'number' === typeof entry.at ? Date.now() - entry.at : -1;
		return age >= 0 && age < PENDING_MS ? entry.value : null;
	}

	// One preference to the REST route (data.rest): POST with the value, DELETE without; the wp_rest nonce in the header.
	// `extra` adds arguments (0.58.0: a page board's key, `board`, for the `boards` preference).
	function save( key, value, extra, options ) { // options: the fetch's own (0.67.0: keepalive as a page goes)
		const remove = null === value;
		const more = Object.entries( extra || {} );
		const name = slot( key, extra );
		const at = Date.now();
		keep( name, remove ? null : { at, value } );
		flying[ name ] = ( flying[ name ] || 0 ) + 1;
		// The value is forgotten once it is the newest and taken with no older save still out (0.68.16, Rooster One: an
		// older save sent before the page left can reach the server after the newer one, so the newer waits for the next
		// page until then), or once it is the newest and refused; a save lost on the way leaves it waiting.
		let settled = false;
		const done = ( how ) => {
			if ( settled ) {
				return;
			}
			settled = true;
			flying[ name ] -= 1;
			const entry = kept( name );
			if ( entry && at === entry.at && ( 'refused' === how || ( 'taken' === how && 0 === flying[ name ] ) ) ) {
				keep( name, null );
			}
		};
		const url = remove
			? data.rest + ( data.rest.includes( '?' ) ? '&' : '?' ) + 'key=' + encodeURIComponent( key ) + '&product=' + encodeURIComponent( product ) + more.map( ( [ k, v ] ) => '&' + encodeURIComponent( k ) + '=' + encodeURIComponent( v ) ).join( '' )
			: data.rest;
		const init = Object.assign( { method: remove ? 'DELETE' : 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': data.nonce, Accept: 'application/json' } }, options || {} );
		if ( ! remove ) {
			init.headers[ 'Content-Type' ] = 'application/json';
			init.body = JSON.stringify( Object.assign( { key, product, value }, extra || {} ) );
		}
		return root
			.fetch( url, init )
			.then( ( response ) => {
				if ( ! response.ok ) {
					done( 'refused' ); // never drawn again
					throw new Error( String( response.status ) );
				}
				return response.json();
			} )
			.then( ( json ) => {
				if ( ! json || json.key !== key ) {
					done( 'refused' );
					throw new Error( 'refused' );
				}
				done( 'taken' ); // the server's page is right from now on, unless an older save is still out
				return json;
			} )
			.catch( ( error ) => {
				done( 'lost' );
				announce( l10n.failed || '' );
				throw error;
			} );
	}

	/* ── Popovers (0.27.0): the section dropdowns, the audience picker, the tier and site panels, on the popover
	   attribute. The browser does the light dismiss, Escape, the top layer and the one-at-a-time rule; the script
	   keeps the hover opening, the arrow keys, the focus-out closing, aria-expanded, and places a panel under its
	   button where anchor positioning is missing (--ra-top, --ra-left or --ra-right; the stylesheet reads them). ── */
	let openGroup = null;
	let hoverTimer = 0;
	let hoverOpenedAt = 0;
	const anchored = !! ( root.CSS && root.CSS.supports && root.CSS.supports( 'anchor-name: --a' ) );

	function parts( group ) {
		const button = group.querySelector( ':scope > button[popovertarget]' );
		const panel = button ? doc.getElementById( button.getAttribute( 'popovertarget' ) ) : null;
		return { button, panel };
	}

	function isOpen( panel ) {
		return !! panel && panel.matches( ':popover-open' );
	}

	function close( group, focus ) {
		const { button, panel } = parts( group );
		if ( isOpen( panel ) ) {
			panel.hidePopover();
		}
		if ( focus && button ) {
			button.focus();
		}
	}

	function open( group ) {
		const { panel } = parts( group );
		if ( panel && ! isOpen( panel ) ) {
			panel.showPopover(); // an "auto" popover closes any other open one
		}
	}

	// An open panel never leaves the window: placed under its button where the stylesheet cannot anchor it, shifted
	// by --ra-shift, no taller than the room below it (--ra-max-h). Called once the panel shows (the toggle event).
	function fit( panel ) {
		const group = panel.closest( '[data-ra-popover]' );
		const button = group ? parts( group ).button : null;
		if ( button && ! anchored ) {
			const at = button.getBoundingClientRect();
			panel.style.setProperty( '--ra-top', Math.round( at.bottom ) + 'px' );
			if ( panel.classList.contains( 'rooster-admin-tierpill__panel' ) || panel.classList.contains( 'rooster-admin-lens__menu' ) ) { // the end-aligned panels
				panel.style.setProperty( '--ra-right', Math.round( ( doc.documentElement.clientWidth || root.innerWidth ) - at.right ) + 'px' );
			} else {
				panel.style.setProperty( '--ra-left', Math.round( at.left ) + 'px' );
			}
		}
		panel.style.removeProperty( '--ra-shift' );
		const top = panel.getBoundingClientRect().top;
		const height = root.innerHeight || doc.documentElement.clientHeight;
		panel.style.setProperty( '--ra-max-h', Math.max( 240, Math.round( height - top - 16 ) ) + 'px' );
		const box = panel.getBoundingClientRect();
		const width = doc.documentElement.clientWidth || root.innerWidth;
		let shift = 0;
		if ( box.right > width - 16 ) {
			shift = width - 16 - box.right;
		}
		if ( box.left + shift < 16 ) {
			shift = 16 - box.left;
		}
		if ( shift ) {
			panel.style.setProperty( '--ra-shift', Math.round( shift ) + 'px' );
		}
	}

	doc.querySelectorAll( '[data-ra-popover]' ).forEach( ( group ) => {
		const { button, panel } = parts( group );
		if ( ! button || ! panel ) {
			return;
		}
		if ( anchored ) {
			// Named, not implicit: the implicit anchor of a popover's invoker does not resolve everywhere, and a panel
			// the hover opens has no invoker at all. The names are the script's, never the markup's.
			button.style.setProperty( 'anchor-name', '--ra-' + panel.id );
			panel.style.setProperty( 'position-anchor', '--ra-' + panel.id );
		}
		panel.addEventListener( 'toggle', ( event ) => {
			const opened = 'open' === event.newState;
			button.setAttribute( 'aria-expanded', opened ? 'true' : 'false' );
			if ( opened ) {
				openGroup = group;
				fit( panel );
			} else if ( openGroup === group ) {
				openGroup = null;
			}
		} );
		// A click on the button of a panel the hover just opened keeps it open (the pointer arrived to open it).
		button.addEventListener( 'click', ( event ) => {
			if ( isOpen( panel ) && Date.now() - hoverOpenedAt < 600 ) {
				event.preventDefault();
			}
		} );
		if ( 'hover' === group.getAttribute( 'data-ra-popover' ) ) {
			group.addEventListener( 'pointerenter', ( event ) => {
				if ( 'mouse' !== event.pointerType ) {
					return;
				}
				root.clearTimeout( hoverTimer );
				hoverTimer = root.setTimeout(
					() => {
						if ( openGroup !== group ) {
							open( group );
							hoverOpenedAt = Date.now();
						}
					},
					openGroup ? 0 : 90
				);
			} );
			group.addEventListener( 'pointerleave', ( event ) => {
				if ( 'mouse' !== event.pointerType ) {
					return;
				}
				root.clearTimeout( hoverTimer );
				hoverTimer = root.setTimeout( () => {
					if ( openGroup === group && ! group.contains( doc.activeElement ) ) {
						close( group, false );
					}
				}, 220 );
			} );
		}
	} );

	doc.addEventListener( 'click', ( event ) => {
		// A parent's children in a dropdown, folded behind their count.
		const toggle = event.target.closest( '[data-ra-toggle]' );
		if ( ! toggle ) {
			return;
		}
		const sub = doc.getElementById( toggle.getAttribute( 'aria-controls' ) );
		const open = 'true' === toggle.getAttribute( 'aria-expanded' );
		toggle.setAttribute( 'aria-expanded', open ? 'false' : 'true' );
		if ( sub ) {
			sub.hidden = open;
		}
		const panel = toggle.closest( '.rooster-admin-dropdown' );
		if ( panel ) {
			fit( panel );
		}
	} );

	doc.addEventListener( 'keydown', ( event ) => {
		if ( ! openGroup ) {
			const button = event.target.closest && event.target.closest( '[data-ra-popover] > button[popovertarget]' );
			if ( button && 'ArrowDown' === event.key ) {
				event.preventDefault();
				open( button.parentElement );
				const first = parts( button.parentElement ).panel.querySelector( 'a:not([hidden]), input, button' );
				if ( first ) {
					first.focus();
				}
			}
			return;
		}
		if ( 'Escape' === event.key ) {
			close( openGroup, true ); // the browser closes it too; the focus goes back to the button
			return;
		}
		if ( 'ArrowDown' !== event.key && 'ArrowUp' !== event.key ) {
			return;
		}
		const panel = parts( openGroup ).panel;
		const items = Array.from( panel.querySelectorAll( 'li:not([hidden]) > a, .rooster-admin-dropdown__foot' ) ).filter(
			( node ) => node.getClientRects().length > 0
		);
		if ( ! items.length ) {
			return;
		}
		event.preventDefault();
		const at = items.indexOf( doc.activeElement );
		const next = 'ArrowDown' === event.key ? at + 1 : at - 1;
		items[ ( next + items.length ) % items.length ].focus();
	} );

	doc.addEventListener( 'focusout', ( event ) => {
		if ( openGroup && event.relatedTarget && ! openGroup.contains( event.relatedTarget ) ) {
			close( openGroup, false );
		}
	} );

	/* ── Audience picker ───────────────────────────────────────────────── */
	const lensForm = doc.querySelector( '.rooster-admin-lens__form' );

	function chosen() {
		return lensForm
			? Array.from( lensForm.querySelectorAll( 'input[name="audiences[]"]:checked' ) ).map( ( i ) => i.value )
			: [];
	}

	function matches( audiences, selected ) {
		if ( ! selected.length || selected.some( ( key ) => ( data.all || [] ).includes( key ) ) ) {
			return true;
		}
		return audiences.some( ( key ) => selected.includes( key ) );
	}

	function layoutGrouped( menu ) {
		const cols = menu.querySelector( '.rooster-admin-dropdown__cols' );
		if ( ! cols ) {
			return;
		}
		const stacks = Array.from( menu.querySelectorAll( '.rooster-admin-dropdown__stack' ) );
		stacks.forEach( ( stack ) => {
			stack.hidden = ! stack.querySelector( '.rooster-admin-dropdown__col:not([hidden])' );
		} );
		const shown = menu.querySelectorAll( 'li[data-audiences]:not([hidden])' ).length;
		const used = stacks.filter( ( stack ) => ! stack.hidden ).length;
		const max = parseInt( menu.getAttribute( 'data-ra-list-max' ), 10 );
		const wide = shown > ( isNaN( max ) ? 6 : max ) && used > 1;
		menu.classList.remove( 'is-wide', 'is-cols-2', 'is-cols-3', 'is-cols-4', 'is-cols-5' );
		if ( wide ) {
			menu.classList.add( 'is-wide', 'is-cols-' + Math.min( 5, used ) ); // Chrome::MAX_COLS
		}
		cols.classList.toggle( 'is-stacked', ! wide );
	}

	function applyAudiences( selected ) {
		doc.querySelectorAll( '[data-audiences]' ).forEach( ( item ) => {
			const audiences = ( item.getAttribute( 'data-audiences' ) || '' ).split( ' ' ).filter( Boolean );
			item.hidden = ! matches( audiences, selected );
		} );
		doc.querySelectorAll( '.rooster-admin-dropdown__col[data-ra-group]' ).forEach( ( col ) => {
			col.hidden = ! col.querySelector( 'li:not([hidden])' );
		} );
		doc.querySelectorAll( '.rooster-admin-dropdown[data-ra-list-max]' ).forEach( layoutGrouped );
		doc.querySelectorAll( 'p.rooster-admin-block__group' ).forEach( ( head ) => {
			const list = head.nextElementSibling;
			head.hidden = ! ( list && list.querySelector( '.rooster-admin-block__item:not([hidden])' ) );
		} );
		let any = false;
		doc.querySelectorAll( '.rooster-admin-block' ).forEach( ( block ) => {
			const shown = block.querySelectorAll( '.rooster-admin-block__item:not([hidden])' ).length;
			const count = block.querySelector( '[data-ra-count]' );
			if ( count ) {
				count.textContent = String( shown );
			}
			block.hidden = 0 === shown;
			any = any || shown > 0;
		} );
		const none = doc.querySelector( '[data-ra-none]' );
		if ( none ) {
			none.hidden = any || ! doc.querySelector( '.rooster-admin-block' );
		}
		const note = doc.querySelector( '[data-ra-filter-note]' );
		if ( note ) {
			note.hidden = ! selected.length;
		}
		const pill = doc.querySelector( '.rooster-admin-lens__pill' );
		if ( pill ) {
			const names = selected.map( ( key ) => ( data.personas || {} )[ key ] || key );
			pill.querySelector( '.rooster-admin-lens__text' ).textContent = names.length
				? ( l10n.for || '%s' ).replace( '%s', names.join( l10n.sep || ', ' ) )
				: l10n.everyone || '';
			const dots = pill.querySelector( '.rooster-admin-lens__dots' );
			dots.textContent = '';
			selected.forEach( ( key ) => {
				const dot = doc.createElement( 'span' );
				dot.className = 'rooster-admin-persona-dot rooster-admin-persona-' + product + '--' + key;
				dot.setAttribute( 'aria-hidden', 'true' );
				dots.appendChild( dot );
			} );
		}
	}

	if ( lensForm ) {
		const apply = ( selected ) => {
			applyAudiences( selected );
			// The menu bar and Home fold by the choice: drawn again by the server.
			save( 'audiences', selected )
				.then( () => root.location.reload() )
				.catch( () => {} );
			const group = lensForm.closest( '[data-ra-popover]' );
			if ( group ) {
				close( group, true );
			}
		};
		lensForm.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			apply( chosen() );
		} );
		const all = lensForm.querySelector( '[data-ra-lens-all]' );
		if ( all ) {
			all.addEventListener( 'click', () => {
				lensForm.querySelectorAll( 'input[name="audiences[]"]' ).forEach( ( input ) => {
					input.checked = false;
				} );
				apply( [] );
			} );
		}
	}

	/* ── Pins ──────────────────────────────────────────────────────────── */
	const strip = doc.querySelector( '.rooster-admin-pins' );
	let pins = Array.isArray( data.pins ) ? data.pins.slice() : [];
	const maxPins = data.maxPins || 32;

	function chipText( entry ) {
		return entry.c ? ( l10n.chip || '%1$s: %2$s' ).replace( '%1$s', entry.c ).replace( '%2$s', entry.t ) : entry.t;
	}

	function chip( entry ) {
		const label = chipText( entry );
		const span = doc.createElement( 'span' );
		span.className = 'rooster-admin-pin-chip ' + secClass( entry );
		span.setAttribute( 'role', 'listitem' );
		span.setAttribute( 'data-id', entry.id );
		span.setAttribute( 'data-kind', entry.kd || 'p' );
		const link = doc.createElement( 'a' );
		link.href = entry.u;
		const glyph = icon( entry.i, 14 );
		if ( glyph ) {
			link.appendChild( glyph );
		}
		const text = doc.createElement( 'span' );
		text.className = 'rooster-admin-pin-chip__text';
		text.textContent = label;
		link.appendChild( text );
		const x = doc.createElement( 'button' );
		x.type = 'button';
		x.className = 'rooster-admin-pin-chip__x';
		x.setAttribute( 'data-ra-unpin', entry.id );
		x.setAttribute( 'aria-label', ( l10n.unpin || '%s' ).replace( '%s', label ) );
		x.innerHTML =
			'<svg class="rooster-admin-ico rooster-admin-icon rooster-admin-icon--close" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
		span.append( link, x );
		return span;
	}

	function drawStrip() {
		const kept = {};
		Array.from( strip.children ).forEach( ( node ) => {
			const id = node.getAttribute( 'data-id' );
			if ( id && pins.includes( id ) && ! kept[ id ] ) {
				kept[ id ] = node;
			} else {
				node.remove();
			}
		} );
		let at = strip.firstChild;
		pins.forEach( ( id ) => {
			let node = kept[ id ];
			if ( ! node && byId[ id ] ) {
				node = chip( byId[ id ] );
			}
			if ( ! node ) {
				return;
			}
			if ( node === at ) {
				at = at.nextSibling;
			} else {
				strip.insertBefore( node, at );
			}
		} );
		strip.classList.toggle( 'is-empty', ! strip.children.length );
	}

	function drawPins() {
		if ( strip ) {
			drawStrip();
		}
		doc.querySelectorAll( '[data-ra-pin]' ).forEach( ( button ) => {
			const on = pins.includes( button.getAttribute( 'data-ra-pin' ) );
			const label = button.getAttribute( on ? 'data-label-unpin' : 'data-label-pin' );
			button.classList.toggle( 'is-on', on );
			button.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			if ( label ) {
				button.setAttribute( 'aria-label', label );
				button.setAttribute( 'data-ra-tip', label );
			}
		} );
	}

	function setPins( next ) {
		if ( next.length > maxPins ) {
			announce( l10n.tooMany || '' );
			return;
		}
		const before = pins;
		pins = next;
		drawPins();
		save( 'pins', pins ).catch( () => {
			pins = before;
			drawPins();
		} );
	}

	doc.addEventListener( 'click', ( event ) => {
		const pin = event.target.closest( '[data-ra-pin]' );
		if ( pin ) {
			const id = pin.getAttribute( 'data-ra-pin' );
			setPins( pins.includes( id ) ? pins.filter( ( p ) => p !== id ) : pins.concat( [ id ] ) );
			return;
		}
		const unpin = event.target.closest( '[data-ra-unpin]' );
		if ( unpin ) {
			setPins( pins.filter( ( p ) => p !== unpin.getAttribute( 'data-ra-unpin' ) ) );
		}
	} );

	/* ── Ctrl+K palette ────────────────────────────────────────────────── */
	const palette = doc.getElementById( 'rooster-admin-palette' );
	const input = palette ? palette.querySelector( '.rooster-admin-palette__input' ) : null;
	const list = palette ? palette.querySelector( '.rooster-admin-palette__list' ) : null;
	const empty = palette ? palette.querySelector( '.rooster-admin-palette__empty' ) : null;
	const status = doc.getElementById( 'rooster-admin-palette-status' );
	const sections = data.sections || {};
	const groups = data.groups || {};
	const products = data.products || {};
	let results = [];
	let active = 0;

	function fold( text ) {
		return String( text || '' )
			.toLowerCase()
			.normalize( 'NFD' )
			.replace( /[̀-ͯ]/g, '' )
			.replace( /ς/g, 'σ' );
	}

	const index = entries.map( ( entry, order ) => ( {
		entry,
		order,
		own: entry.pr === product ? 0 : 1,
		card: entry.kd && 'p' !== entry.kd ? 1 : 0,
		title: fold( entry.t ),
		rest: fold(
			[ entry.c, entry.k, entry.d, sections[ entry.pr + '--' + entry.s ], groups[ entry.pr + '--' + entry.s + '--' + entry.g ], products[ entry.pr ] ].join( ' ' )
		),
	} ) );

	function search( query ) {
		const words = fold( query ).trim().split( /\s+/ ).filter( Boolean );
		if ( ! words.length ) {
			return index
				.slice()
				.sort( ( a, b ) => a.own - b.own || ( b.entry.m || 0 ) - ( a.entry.m || 0 ) || a.card - b.card || a.order - b.order );
		}
		const out = [];
		index.forEach( ( row ) => {
			let score = 0;
			for ( const word of words ) {
				if ( row.title.startsWith( word ) ) {
					score += 4;
				} else if ( row.title.includes( word ) ) {
					score += 3;
				} else if ( row.rest.includes( word ) ) {
					score += 1;
				} else {
					return;
				}
			}
			out.push( Object.assign( { score }, row ) );
		} );
		return out.sort(
			( a, b ) => a.own - b.own || ( b.entry.m || 0 ) - ( a.entry.m || 0 ) || b.score - a.score || a.card - b.card || a.order - b.order
		);
	}

	function select( at ) {
		const options = list.querySelectorAll( '[role="option"]' );
		if ( ! options.length ) {
			input.removeAttribute( 'aria-activedescendant' );
			return;
		}
		active = ( at + options.length ) % options.length;
		options.forEach( ( option, i ) => option.setAttribute( 'aria-selected', i === active ? 'true' : 'false' ) );
		input.setAttribute( 'aria-activedescendant', options[ active ].id );
		options[ active ].scrollIntoView( { block: 'nearest' } );
	}

	function render() {
		results = search( input.value ).slice( 0, 60 );
		list.textContent = '';
		results.forEach( ( row, i ) => {
			const entry = row.entry;
			const option = doc.createElement( 'li' );
			option.id = 'rooster-admin-palette-opt-' + i;
			option.className = 'rooster-admin-palette__opt ' + secClass( entry );
			option.setAttribute( 'role', 'option' );
			option.setAttribute( 'data-index', String( i ) );
			const line = doc.createElement( 'div' );
			line.className = 'rooster-admin-palette__line';
			const glyph = icon( entry.i, 16 );
			if ( glyph ) {
				line.appendChild( glyph );
			}
			const title = doc.createElement( 'span' );
			title.className = 'rooster-admin-palette__title';
			title.textContent = entry.c
				? ( l10n.crumb || '%1$s › %2$s' ).replace( '%1$s', entry.c ).replace( '%2$s', entry.t )
				: entry.t;
			line.appendChild( title );
			if ( ! entry.v && entry.b ) {
				const badge = doc.createElement( 'span' );
				badge.className = 'rooster-admin-tier';
				badge.textContent = entry.b;
				line.appendChild( badge );
			}
			const section = doc.createElement( 'span' );
			section.className = 'rooster-admin-palette__sec';
			const name = sections[ entry.pr + '--' + entry.s ] || '';
			section.textContent = row.own
				? ( l10n.inOther || '%1$s · %2$s' ).replace( '%1$s', products[ entry.pr ] || entry.pr ).replace( '%2$s', name )
				: name;
			line.appendChild( section );
			option.appendChild( line );
			if ( entry.d ) {
				const desc = doc.createElement( 'p' );
				desc.className = 'rooster-admin-palette__desc';
				desc.textContent = entry.d;
				option.appendChild( desc );
			}
			list.appendChild( option );
		} );
		empty.hidden = results.length > 0;
		if ( status ) {
			status.textContent = results.length
				? ( l10n.results || '%d' ).replace( '%d', String( results.length ) )
				: l10n.noResult || '';
		}
		select( 0 );
	}

	function go( at, newTab ) {
		const row = results[ at ];
		if ( ! row ) {
			return;
		}
		if ( newTab ) {
			root.open( row.entry.u, '_blank', 'noopener' );
		} else {
			root.location.href = row.entry.u;
		}
	}

	function openPalette( query ) {
		if ( ! palette || ! palette.showModal ) {
			return;
		}
		if ( openGroup ) {
			close( openGroup, false );
		}
		input.value = query || '';
		render();
		if ( ! palette.open ) {
			palette.showModal();
		}
		input.focus();
		const end = input.value.length;
		input.setSelectionRange( end, end );
	}

	if ( palette && input && list ) {
		input.addEventListener( 'input', render );
		input.addEventListener( 'keydown', ( event ) => {
			if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) {
				event.preventDefault();
				select( active + ( 'ArrowDown' === event.key ? 1 : -1 ) );
			} else if ( 'Enter' === event.key ) {
				event.preventDefault();
				go( active, event.ctrlKey || event.metaKey );
			}
		} );
		list.addEventListener( 'click', ( event ) => {
			const option = event.target.closest( '[role="option"]' );
			if ( option ) {
				go( Number( option.getAttribute( 'data-index' ) ), event.ctrlKey || event.metaKey );
			}
		} );
		list.addEventListener( 'mousemove', ( event ) => {
			const option = event.target.closest( '[role="option"]' );
			if ( option && Number( option.getAttribute( 'data-index' ) ) !== active ) {
				select( Number( option.getAttribute( 'data-index' ) ) );
			}
		} );
		palette.addEventListener( 'click', ( event ) => {
			if ( event.target === palette ) {
				palette.close();
			}
		} );
		// Capture on window: the chrome's screens answer Ctrl+K / Cmd+K before any other admin navigator.
		root.addEventListener(
			'keydown',
			( event ) => {
				if ( ( event.ctrlKey || event.metaKey ) && ! event.altKey && 'k' === String( event.key ).toLowerCase() ) {
					event.preventDefault();
					event.stopImmediatePropagation();
					if ( palette.open ) {
						palette.close();
					} else {
						openPalette( '' );
					}
				}
			},
			true
		);
		doc.addEventListener( 'click', ( event ) => {
			if ( event.target.closest( '[data-ra-palette]' ) ) {
				event.preventDefault();
				openPalette( '' );
			}
		} );
		doc.querySelectorAll( '[data-ra-palette-input]' ).forEach( ( field ) => {
			field.addEventListener( 'input', () => {
				const query = field.value;
				field.value = '';
				openPalette( query );
			} );
			if ( field.form ) {
				field.form.addEventListener( 'submit', ( event ) => {
					event.preventDefault();
					openPalette( field.value );
				} );
			}
		} );
	}

	/* ── Dialogs (0.20.0): the brand bar's feedback dialog and the welcome ── */
	function wireDialog( dialog ) {
		dialog.querySelectorAll( '[data-ra-dialog-close]' ).forEach( ( button ) => {
			button.addEventListener( 'click', () => dialog.close() );
		} );
		dialog.addEventListener( 'click', ( event ) => {
			if ( event.target === dialog ) {
				dialog.close(); // the backdrop
			}
		} );
	}

	const feedbackDialog = doc.getElementById( 'rooster-admin-feedback' );
	if ( feedbackDialog && feedbackDialog.showModal ) {
		wireDialog( feedbackDialog );
		const feedback = data.feedback || {};
		const message = feedbackDialog.querySelector( '#rooster-admin-feedback-msg' );
		const email = feedbackDialog.querySelector( '#rooster-admin-feedback-email' );
		const anonymous = feedbackDialog.querySelector( '#rooster-admin-feedback-anon' );
		const status = feedbackDialog.querySelector( '.rooster-admin-feedback__status' );
		const body = feedbackDialog.querySelector( '.rooster-admin-feedback__body' );
		const foot = feedbackDialog.querySelector( '.rooster-admin-feedback__foot' );
		const thanks = feedbackDialog.querySelector( '.rooster-admin-feedback__thanks' );
		const send = feedbackDialog.querySelector( '[data-ra-feedback-send]' );
		const stars = Array.from( feedbackDialog.querySelectorAll( '.rooster-admin-feedback__star' ) );
		let rating = 0;
		let sending = false;
		function paintStars() {
			stars.forEach( ( star ) => {
				const on = Number( star.getAttribute( 'data-v' ) ) <= rating;
				star.classList.toggle( 'is-on', on );
				star.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			} );
		}
		stars.forEach( ( star ) => {
			star.addEventListener( 'click', () => {
				const value = Number( star.getAttribute( 'data-v' ) );
				rating = rating === value ? 0 : value; // the current rating clicked again clears it: the rating is optional
				paintStars();
			} );
		} );
		if ( anonymous && email ) {
			anonymous.addEventListener( 'change', () => {
				email.disabled = anonymous.checked;
			} );
		}
		function showFeedback() {
			if ( thanks ) {
				thanks.hidden = true;
			}
			if ( body ) {
				body.hidden = false;
			}
			if ( foot ) {
				foot.hidden = false;
			}
			if ( status ) {
				status.textContent = '';
			}
			if ( message ) {
				message.value = '';
			}
			rating = 0;
			paintStars();
			sending = false;
			if ( send ) {
				send.disabled = false;
			}
			if ( ! feedbackDialog.open ) {
				feedbackDialog.showModal();
			}
			if ( message ) {
				message.focus();
			}
		}
		function failed( text ) {
			sending = false;
			if ( send ) {
				send.disabled = false;
			}
			if ( status ) {
				status.textContent = text || l10n.sendFailed || '';
			}
		}
		doc.addEventListener( 'click', ( event ) => {
			if ( event.target.closest( '[data-ra-feedback]' ) ) {
				event.preventDefault();
				showFeedback();
			}
		} );
		if ( send ) {
			send.addEventListener( 'click', () => {
				if ( sending ) {
					return;
				}
				const text = ( message ? message.value : '' ).trim();
				if ( text.length < 3 ) {
					if ( status ) {
						status.textContent = l10n.tooShort || '';
					}
					if ( message ) {
						message.focus();
					}
					return;
				}
				sending = true;
				send.disabled = true;
				if ( status ) {
					status.textContent = '';
				}
				const category = feedbackDialog.querySelector( 'input[name="rooster_admin_feedback_cat"]:checked' );
				const anon = !! ( anonymous && anonymous.checked );
				root.fetch( feedback.rest || '', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': data.nonce || '' },
					body: JSON.stringify( {
						product,
						message: text,
						category: category ? category.value : 'other',
						rating,
						anonymous: anon,
						email: anon || ! email ? '' : email.value,
						screen: feedback.screen || '',
					} ),
				} )
					.then( ( response ) => response.json().then( ( json ) => ( { ok: response.ok, json } ) ) )
					.then( ( result ) => {
						if ( ! result.ok ) {
							failed( result.json && result.json.message );
							return;
						}
						if ( body ) {
							body.hidden = true;
						}
						if ( foot ) {
							foot.hidden = true;
						}
						if ( thanks ) {
							thanks.hidden = false;
						}
					} )
					.catch( () => failed( '' ) );
			} );
		}
	}

	/* ── The kit (0.22.0): any dialog by id, the confirm word, dismissable notices, toasts, select-all, the combobox ── */
	// A kit notice a product prints on admin_notices sits before its page's wrapper: it goes under the page head, as
	// WordPress's common.js moves its own notices there (0.53.0), in the order they were printed.
	const headEnd = doc.querySelector( '#wpbody-content .wrap .wp-header-end' );
	if ( headEnd ) {
		let at = headEnd;
		doc.querySelectorAll( '#wpbody-content > .rooster-admin-notice' ).forEach( ( notice ) => {
			at.after( notice );
			at = notice;
		} );
	}
	// A dialog wears the section of the control that opened it (0.65.9, Rooster One's request 41, the owner: "the buttons
	// in the modals ought to follow the category they are coming from"): a card wears its entry's section, a dialog is
	// printed after the page, in the body's colour (the screen's section, else the product's). Its primary button, its
	// focus and its accents follow; the destructive one stays red. A dialog printed with a section of its own keeps it.
	let opener = null;
	doc.addEventListener( 'click', ( event ) => ( opener = event.target ), true );
	doc.addEventListener( 'keydown', ( event ) => ( 'Enter' === event.key || ' ' === event.key ) && ( opener = event.target ), true );
	const SEC = 'rooster-admin-sec-';
	const inkOf = ( dialog ) => {
		const mine = Array.from( dialog.classList ).filter( ( c ) => c.startsWith( SEC ) );
		const added = dialog.hasAttribute( 'data-ra-sec' );
		if ( mine.length && ! added ) {
			return; // printed with its own
		}
		mine.forEach( ( c ) => dialog.classList.remove( c ) );
		dialog.removeAttribute( 'data-ra-sec' );
		const from = opener && opener.closest && ! dialog.contains( opener ) ? opener.closest( '[class*="' + SEC + '"]' ) : null;
		const sec = from ? Array.from( from.classList ).find( ( c ) => c.startsWith( SEC ) ) : '';
		if ( sec ) {
			dialog.classList.add( sec );
			dialog.setAttribute( 'data-ra-sec', '' );
		}
	};
	new root.MutationObserver( ( records ) =>
		records.forEach( ( r ) => r.target.matches && r.target.matches( 'dialog.rooster-admin-dialog[open]' ) && inkOf( r.target ) )
	).observe( doc.body, { attributes: true, attributeFilter: [ 'open' ], subtree: true } );

	// The kit's parts a page holds are wired once each (0.65.5): at load, and in content drawn later (enhance()).
	const kitWired = new WeakSet();
	const wireKitDialog = ( dialog ) => {
		if ( kitWired.has( dialog ) ) {
			return;
		}
		kitWired.add( dialog );
		wireDialog( dialog );
		const word = dialog.querySelector( '[data-ra-confirm-word]' );
		const confirm = dialog.querySelector( '[data-ra-dialog-confirm]' );
		if ( word && confirm ) {
			word.addEventListener( 'input', () => {
				confirm.disabled = word.value.trim() !== word.getAttribute( 'data-ra-confirm-word' );
			} );
		}
		if ( confirm && 'submit' !== confirm.getAttribute( 'type' ) ) {
			confirm.addEventListener( 'click', () => {
				dialog.dispatchEvent( new CustomEvent( 'rooster-admin:confirm', { bubbles: true } ) );
				dialog.close( 'confirm' );
			} );
		}
	};
	doc.querySelectorAll( 'dialog.rooster-admin-dialog--kit' ).forEach( wireKitDialog );
	doc.addEventListener( 'click', ( event ) => {
		const opener = event.target.closest( '[data-ra-dialog]' );
		if ( opener ) {
			const dialog = doc.getElementById( opener.getAttribute( 'data-ra-dialog' ) );
			if ( dialog && dialog.showModal ) {
				event.preventDefault();
				// An opener in a popover (0.79.0: a row's menu, Ui::row_menu()): the popover closes first, the focus on its
				// button, so the dialog gives the focus back there when it closes (the opener is hidden by then).
				const pop = opener.closest( '[popover]' );
				const button = pop && pop.id ? Array.from( doc.querySelectorAll( '[popovertarget]' ) ).find( ( b ) => b.getAttribute( 'popovertarget' ) === pop.id ) : null;
				if ( button && pop.matches( ':popover-open' ) ) {
					button.focus( { preventScroll: true } );
					pop.hidePopover();
				}
				if ( ! dialog.open ) {
					dialog.showModal();
				}
			}
			return;
		}
		const dismiss = event.target.closest( '[data-ra-dismiss]' );
		if ( dismiss ) {
			const notice = dismiss.closest( '.rooster-admin-notice' );
			if ( notice ) {
				notice.remove();
			}
			return;
		}
		const toaster = event.target.closest( '[data-ra-toast]' );
		if ( toaster ) {
			event.preventDefault();
			toast( toaster.getAttribute( 'data-ra-toast' ) || '', toaster.getAttribute( 'data-ra-toast-tone' ) || 'primary' );
		}
	} );

	/* ── A dismissible card (0.64.3): hidden for the person, a line with Undo in its place, the key saved in the
	   person's `hints`; Reset layout brings back the page's hidden cards (cards.restore(), from board.js) ── */
	const hints = Array.isArray( data.hints ) ? data.hints.slice() : [];
	const cardWords = l10n.card || {};
	let hintsSaved = Promise.resolve();
	// The list as it stands, sent after the save before it: a dismiss and its Undo reach the route in the order made.
	function saveHints() {
		const value = hints.slice();
		hintsSaved = hintsSaved.catch( () => {} ).then( () => save( 'hints', value ) );
		return hintsSaved;
	}
	const cardTitle = ( card ) => ( card.querySelector( '.rooster-admin-card__title' ) || card ).textContent.trim();
	// The reset dialog's sentence about the hidden cards (Board::reset_dialog()): shown while the page has one.
	function syncReset() {
		const line = doc.querySelector( '[data-ra-reset-cards]' );
		if ( line ) {
			line.hidden = ! doc.querySelector( '[data-ra-dismissible][data-ra-dismissed]' );
		}
	}
	function hideCard( card ) {
		const key = card.getAttribute( 'data-ra-dismissible' );
		const kit = root.roosterAdminUi;
		card.hidden = true;
		card.setAttribute( 'data-ra-dismissed', '' );
		if ( kit ) {
			const back = doc.querySelector( '[data-ra-reset], [data-ra-board-reset]:not([hidden])' ) ? cardWords.back : cardWords.hidden;
			const undo = kit.button( cardWords.undo || 'Undo', { size: 'sm', attrs: { 'data-ra-card-undo': key } } );
			card.after( kit.notice( ( back || '%s' ).replace( '%s', cardTitle( card ) ), 'info', { inline: true, actions: undo, attrs: { 'data-ra-card-note': key } } ) );
			undo.focus();
		}
		if ( ! hints.includes( key ) ) {
			hints.push( key );
			hints.splice( 0, Math.max( 0, hints.length - 50 ) ); // the route keeps 50: the oldest go
		}
		syncReset();
		saveHints().catch( () => showCard( card, false ) ); // not saved (save() said so): the card is back
	}
	function showCard( card, saved ) {
		const key = card.getAttribute( 'data-ra-dismissible' );
		const note = card.nextElementSibling;
		if ( note && note.getAttribute( 'data-ra-card-note' ) === key ) {
			note.remove();
		}
		card.hidden = false;
		card.removeAttribute( 'data-ra-dismissed' );
		const at = hints.indexOf( key );
		if ( at > -1 ) {
			hints.splice( at, 1 );
		}
		syncReset();
		const button = card.querySelector( '[data-ra-card-dismiss]' );
		if ( button ) {
			button.focus( { preventScroll: true } );
		}
		if ( saved ) {
			announce( ( cardWords.shown || '%s' ).replace( '%s', cardTitle( card ) ) );
			saveHints().catch( () => {} );
		}
	}
	doc.addEventListener( 'click', ( event ) => {
		const dismiss = event.target.closest && event.target.closest( '[data-ra-card-dismiss]' );
		const card = dismiss && dismiss.closest( '[data-ra-dismissible]' );
		if ( card ) {
			hideCard( card );
			return;
		}
		const undo = event.target.closest && event.target.closest( '[data-ra-card-undo]' );
		const hidden = undo && doc.querySelector( '[data-ra-dismissible="' + root.CSS.escape( undo.getAttribute( 'data-ra-card-undo' ) ) + '"]' );
		if ( hidden ) {
			showCard( hidden, true );
		}
	} );
	syncReset();
	// Reset layout (board.js): the page's hidden cards leave the list, so the reloaded page prints them.
	function restoreCards() {
		const keys = Array.from( doc.querySelectorAll( '[data-ra-dismissible][data-ra-dismissed]' ), ( card ) => card.getAttribute( 'data-ra-dismissible' ) );
		const left = hints.filter( ( key ) => ! keys.includes( key ) );
		if ( left.length === hints.length ) {
			return Promise.resolve();
		}
		hints.splice( 0, hints.length, ...left );
		return saveHints();
	}

	function toast( text, tone ) {
		const region = doc.getElementById( 'rooster-admin-toasts' );
		if ( ! region || ! text ) {
			return;
		}
		const item = doc.createElement( 'div' );
		item.className = 'rooster-admin-toast is-' + ( tone || 'primary' ).replace( /[^a-z]/g, '' );
		item.setAttribute( 'role', 'status' );
		const icons = { success: 'circle-check', warning: 'triangle-alert', destructive: 'circle-alert', info: 'info', primary: 'info', mono: 'info' };
		const glyph = icon( icons[ tone ] || 'info', 16 );
		if ( glyph ) {
			glyph.classList.add( 'rooster-admin-toast__icon' );
			item.appendChild( glyph );
		}
		const body = doc.createElement( 'div' );
		body.className = 'rooster-admin-toast__text';
		body.textContent = text;
		item.appendChild( body );
		const close = doc.createElement( 'button' );
		close.type = 'button';
		close.className = 'rooster-admin-toast__x';
		close.setAttribute( 'aria-label', l10n.close || 'Close' );
		close.textContent = '×';
		close.addEventListener( 'click', () => item.remove() );
		item.appendChild( close );
		region.appendChild( item );
		root.setTimeout( () => {
			item.classList.add( 'is-leaving' );
			root.setTimeout( () => item.remove(), 220 );
		}, 5000 );
		return item;
	}

	/* Select all is the table engine's (0.65.4, assets/table.js): delegated, a table drawn later and off the chrome too. */

	/* The combobox is assets/select.js (0.36.0): every native select on a chrome screen. */

	/* The pickers (0.22.0; Ui::picker()): their search, their chosen, Done and Cancel are assets/picker.js's since
	   0.93.0, loaded by the builder where a picker prints (no weight on every screen for a few); a kit dialog's close and
	   Done stay the kit's (wireKitDialog), and the pick field's chips are fitted below. */

	/* ── The wizard (0.28.0): Back and Next move between the panels; the indicator follows; the last Next finishes. 0.91.0
	   (CONTRACT §8.6): its actions in the card's footer (data-ra-wizard-for), the rail's done steps as buttons back, a
	   cancelable rooster-admin:wizard-move before each move, Enter in a field moves on, roosterAdmin.wizard.go() and
	   busy() for a product's script. 0.100.1, an opt-in (data-ra-wizard-reached, Ui::wizard()'s `reached`): the rail
	   offers every step reached, not only those before the one shown, and roosterAdmin.wizard.flag() marks the steps
	   that hold a problem ── */
	const wizards = new WeakMap(); // a wired wizard => its go() and busy()
	const wireWizard = ( wizard ) => {
		if ( kitWired.has( wizard ) ) {
			return;
		}
		kitWired.add( wizard );
		const panels = Array.from( wizard.querySelectorAll( '[data-ra-wizard-panel]' ) );
		const steps = Array.from( wizard.querySelectorAll( '.rooster-admin-steps__step' ) );
		const id = wizard.id && root.CSS && root.CSS.escape ? root.CSS.escape( wizard.id ) : wizard.id;
		const own = ( key ) => wizard.querySelector( '[' + key + ']' ) || ( id ? doc.querySelector( '[' + key + '][data-ra-wizard-for="' + id + '"]' ) : null );
		const back = own( 'data-ra-wizard-back' );
		const next = own( 'data-ra-wizard-next' );
		const bar = next && next.parentElement; // its actions, or the card's footer
		const submits = wizard.hasAttribute( 'data-ra-wizard-submit' );
		let at = parseInt( wizard.getAttribute( 'data-ra-wizard' ), 10 ) || 1;
		let busy = false;
		// 0.100.1: the furthest step reached (0: the wizard does not say, and only the steps before the one shown are
		// buttons, as before); the steps a script flagged.
		let reached = parseInt( wizard.getAttribute( 'data-ra-wizard-reached' ), 10 ) || 0;
		const flagged = new Set();
		const tick = () => {
			const svg = doc.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
			svg.setAttribute( 'class', 'rooster-admin-ico' );
			svg.setAttribute( 'width', '12' );
			svg.setAttribute( 'height', '12' );
			svg.setAttribute( 'aria-hidden', 'true' );
			const use = doc.createElementNS( 'http://www.w3.org/2000/svg', 'use' );
			use.setAttribute( 'href', '#rooster-admin-i-check' );
			svg.appendChild( use );
			return svg;
		};
		// While an answer is awaited (busy()): the actions and the rail's buttons say so and keep the focus.
		const mark = () => {
			( bar ? Array.from( bar.querySelectorAll( 'button, input[type="submit"], a' ) ) : [] ).concat( Array.from( wizard.querySelectorAll( '[data-ra-wizard-to]' ) ) ).forEach( ( b ) => {
				if ( busy && 'true' !== b.getAttribute( 'aria-disabled' ) ) {
					b.setAttribute( 'aria-disabled', 'true' );
					b.setAttribute( 'data-ra-wizard-busy', '' );
				} else if ( ! busy && b.hasAttribute( 'data-ra-wizard-busy' ) ) {
					b.removeAttribute( 'aria-disabled' );
					b.removeAttribute( 'data-ra-wizard-busy' );
				}
			} );
		};
		const show = ( n ) => {
			at = Math.max( 1, Math.min( n, panels.length ) );
			wizard.setAttribute( 'data-ra-wizard', String( at ) );
			panels.forEach( ( panel, i ) => {
				const on = i + 1 === at;
				panel.hidden = ! on;
				if ( on ) {
					panel.removeAttribute( 'inert' );
				} else {
					panel.setAttribute( 'inert', '' );
				}
			} );
			rail();
			mark();
			const last = at === panels.length;
			if ( back ) {
				back.disabled = 1 === at;
			}
			if ( next ) {
				next.textContent = wizard.getAttribute( last ? 'data-ra-wizard-finish' : 'data-ra-wizard-next' ) || '';
				next.setAttribute( 'type', last && submits ? 'submit' : 'button' );
			}
			wizard.dispatchEvent( new CustomEvent( 'rooster-admin:wizard', { bubbles: true, detail: { step: at, last } } ) );
			// 0.92.0 (the offers' wizard, window G): the focus goes to the panel's first field control (an input, a select,
			// a textarea, a combobox, a date field's button), past the help tips before it; the first focusable only when
			// the panel holds no field.
			const panel = panels[ at - 1 ];
			const usable = ( el ) => ! el.disabled && ! el.closest( '[hidden], [aria-hidden="true"]' ) && '-1' !== el.getAttribute( 'tabindex' );
			const first = panel
				? Array.from( panel.querySelectorAll( 'input:not([type="hidden"]), select, textarea, [role="combobox"], [role="textbox"], .rooster-admin-fc__button' ) ).find( usable ) ||
				  Array.from( panel.querySelectorAll( 'button, a[href]' ) ).find( ( el ) => usable( el ) && ! el.matches( '.rooster-admin-tipbtn' ) ) ||
				  Array.from( panel.querySelectorAll( 'button, a[href]' ) ).find( usable )
				: null;
			if ( first ) {
				first.focus();
			}
		};
		// The rail for the step shown: the done ones ticked, the current one marked, the buttons, the flags.
		const rail = () => {
			if ( reached ) {
				reached = Math.max( reached, at );
				wizard.setAttribute( 'data-ra-wizard-reached', String( reached ) );
			}
			steps.forEach( ( step, i ) => {
				const k = i + 1;
				step.classList.toggle( 'is-done', k < at );
				step.classList.toggle( 'is-current', k === at );
				if ( k === at ) {
					step.setAttribute( 'aria-current', 'step' );
				} else {
					step.removeAttribute( 'aria-current' );
				}
				const num = step.querySelector( '.rooster-admin-steps__num' );
				if ( num ) {
					num.textContent = '';
					if ( flagged.has( k ) ) {
						num.textContent = '!'; // a mark of its own, never the colour alone
					} else if ( k < at ) {
						num.appendChild( tick() );
					} else {
						num.textContent = String( k );
					}
				}
				// Every step before the one shown is done and a button back to it; the current and later ones are not. Where
				// the wizard says how far it was reached (0.100.1), every reached step but the current one is a button.
				const linked = k !== at && ( k < at || k <= reached );
				let link = step.querySelector( 'button.rooster-admin-steps__link' );
				if ( linked && ! link ) {
					link = doc.createElement( 'button' );
					link.type = 'button';
					link.className = 'rooster-admin-steps__link';
					link.setAttribute( 'data-ra-wizard-to', String( k ) );
					link.append( ...step.childNodes );
					step.appendChild( link );
				} else if ( ! linked && link ) {
					step.append( ...link.childNodes );
					link.remove();
					link = null;
				}
				// A flagged step says so in words, inside its button where it is one (its name then holds them).
				let said = step.querySelector( '[data-ra-wizard-flag]' );
				step.classList.toggle( 'is-flagged', flagged.has( k ) );
				if ( flagged.has( k ) && ! said ) {
					said = doc.createElement( 'span' );
					said.className = 'screen-reader-text';
					said.setAttribute( 'data-ra-wizard-flag', '' );
					said.textContent = ' (' + ( wizard.getAttribute( 'data-ra-wizard-problem' ) || '!' ) + ')';
					( link || step ).appendChild( said );
				} else if ( ! flagged.has( k ) && said ) {
					said.remove();
				}
			} );
		};
		// A move by Back, Next, the rail or Enter asks first: a listener's preventDefault() keeps the step.
		const move = ( n ) => {
			if ( ! busy && n !== at && wizard.dispatchEvent( new CustomEvent( 'rooster-admin:wizard-move', { bubbles: true, cancelable: true, detail: { from: at, to: n } } ) ) ) {
				show( n );
			}
		};
		if ( back ) {
			back.addEventListener( 'click', () => move( at - 1 ) );
		}
		if ( next ) {
			next.addEventListener( 'click', ( event ) => {
				if ( at < panels.length ) {
					event.preventDefault(); // the button turns submit as the last step shows: this press never sends the form
					move( at + 1 );
				} else if ( ! wizard.dispatchEvent( new CustomEvent( 'rooster-admin:finish', { bubbles: true, cancelable: true } ) ) || ! submits ) {
					event.preventDefault(); // 0.91.0: a listener holds the submit
				}
			} );
		}
		wizard.addEventListener( 'click', ( event ) => {
			const to = event.target.closest && event.target.closest( '[data-ra-wizard-to]' );
			if ( to ) {
				move( parseInt( to.getAttribute( 'data-ra-wizard-to' ), 10 ) );
			}
		} );
		const hold = ( event ) => {
			if ( busy && event.target.closest && event.target.closest( 'button, input, a' ) ) {
				event.preventDefault(); // a submit included
				event.stopImmediatePropagation();
			}
		};
		[ bar, steps[ 0 ] && steps[ 0 ].parentElement ].forEach( ( el ) => el && el.addEventListener( 'click', hold, true ) );
		// Enter in a panel's field moves on, or presses the last step's button: never the form's implicit submission.
		wizard.addEventListener( 'keydown', ( event ) => {
			const field = event.target;
			if ( 'Enter' !== event.key || event.defaultPrevented || event.isComposing || 'INPUT' !== field.tagName || /^(button|submit|reset|image|file)$/.test( field.type ) || 'combobox' === field.getAttribute( 'role' ) || ! field.closest( '[data-ra-wizard-panel]' ) ) {
				return;
			}
			event.preventDefault();
			if ( busy ) {
				return;
			}
			if ( at < panels.length ) {
				move( at + 1 );
			} else if ( next ) {
				next.click();
			}
		} );
		wizards.set( wizard, {
			go: ( n ) => {
				show( parseInt( n, 10 ) || 1 );
				return at;
			},
			busy: ( on ) => {
				busy = !! on;
				if ( busy ) {
					wizard.setAttribute( 'aria-busy', 'true' );
				} else {
					wizard.removeAttribute( 'aria-busy' );
				}
				mark();
			},
			// 0.100.1: the steps that hold a problem (their numbers; none: every mark is taken away).
			flag: ( list ) => {
				flagged.clear();
				( Array.isArray( list ) ? list : [] ).forEach( ( n ) => flagged.add( parseInt( n, 10 ) ) );
				rail();
				mark();
			},
		} );
	};
	doc.querySelectorAll( '[data-ra-wizard]' ).forEach( wireWizard );
	// A wizard for a script (0.91.0): the wizard, an element in it, of its footer or its card, or its id.
	const wizardOf = ( el ) => {
		const node = 'string' === typeof el ? doc.getElementById( el ) : el;
		const wizard = node && node.closest ? node.closest( '[data-ra-wizard]' ) || doc.getElementById( node.getAttribute( 'data-ra-wizard-for' ) || '' ) || ( node.closest( '.rooster-admin-card' ) || node ).querySelector( '[data-ra-wizard]' ) : null;
		if ( wizard ) {
			wireWizard( wizard );
		}
		return wizard ? wizards.get( wizard ) : null;
	};

	/* ── The theme toggle (0.24.0): light, dark, the device's; the body classes now, the preference saved ── */
	const themeButton = doc.querySelector( '[data-ra-theme]' );
	if ( themeButton ) {
		const order = [ 'light', 'dark', 'auto' ];
		const symbols = { light: 'sun', dark: 'moon', auto: 'sun-moon' };
		const labels = l10n.theme || {};
		let saving = Promise.resolve();
		themeButton.addEventListener( 'click', () => {
			const current = themeButton.getAttribute( 'data-ra-theme' ) || 'light';
			const next = order[ ( order.indexOf( current ) + 1 ) % order.length ];
			doc.body.classList.toggle( 'rooster-admin-dark', 'dark' === next );
			doc.body.classList.toggle( 'rooster-admin-scheme-auto', 'auto' === next );
			themeButton.setAttribute( 'data-ra-theme', next );
			themeButton.setAttribute( 'aria-label', labels[ next ] || next );
			themeButton.setAttribute( 'data-ra-tip', labels[ next ] || next );
			const use = themeButton.querySelector( 'use' );
			const svg = themeButton.querySelector( 'svg' );
			if ( use && svg ) {
				use.setAttribute( 'href', '#rooster-admin-i-' + symbols[ next ] );
				svg.setAttribute( 'data-ra-icon', symbols[ next ] );
				svg.setAttribute( 'class', 'rooster-admin-ico rooster-admin-icon rooster-admin-icon--theme-' + next );
			}
			announce( labels[ next ] || next );
			saving = saving.then( () => save( 'theme', next ) ).catch( () => {} ); // one save after another: two quick clicks never race
		} );
	}

	/* The pick fields: one line; the chips that fit, then a "+N" chip whose tip names the rest. */
	function fitChips( field ) {
		const summary = field.querySelector( '.rooster-admin-picker-summary' );
		if ( ! summary ) {
			return;
		}
		summary.querySelectorAll( '.is-more' ).forEach( ( more ) => more.remove() );
		summary.style.removeProperty( '--ra-chip-max' );
		const chips = Array.from( summary.querySelectorAll( '.rooster-admin-chip' ) );
		chips.forEach( ( chip ) => {
			chip.hidden = false;
		} );
		if ( ! chips.length ) {
			return;
		}
		if ( chips.length > 1 ) { // the first chip may take at most the box less the +N chip's room, so the +N chip always lands inside
			summary.style.setProperty( '--ra-chip-max', Math.max( 72, summary.clientWidth - 56 ) + 'px' );
		}
		const room = summary.clientWidth - 56; // the +N chip's own room
		let used = 0;
		let shown = 0;
		chips.forEach( ( chip ) => {
			used += chip.offsetWidth + 6;
			if ( used <= room || 0 === shown ) { // the first chip always shows (clipped by its own width), the rest only when they fit
				shown++;
			} else {
				chip.hidden = true;
			}
		} );
		if ( shown < chips.length ) {
			const more = doc.createElement( 'span' );
			more.className = 'rooster-admin-chip is-primary is-more';
			more.setAttribute( 'tabindex', '0' );
			summary.appendChild( more );
			const label = () => {
				more.textContent = '+' + ( chips.length - shown );
				more.setAttribute( 'data-ra-tip', chips.slice( shown ).map( ( chip ) => chip.textContent.trim() ).join( ', ' ) );
			};
			label();
			while ( summary.scrollWidth > summary.clientWidth && shown > 1 ) { // still over: fold one more chip until the +N chip sits inside
				shown--;
				chips[ shown ].hidden = true;
				label();
			}
		}
	}
	const pickfields = Array.from( doc.querySelectorAll( '[data-ra-pickfield]' ) );
	if ( pickfields.length ) {
		pickfields.forEach( fitChips );
		let resizeTimer = 0;
		root.addEventListener( 'resize', () => {
			root.clearTimeout( resizeTimer );
			resizeTimer = root.setTimeout( () => pickfields.forEach( fitChips ), 120 );
		} );
		doc.addEventListener( 'rooster-admin:confirm', ( event ) => {
			const picker = event.target.closest && event.target.closest( 'dialog[data-ra-picker]' );
			if ( picker ) {
				const summary = doc.querySelector( '[data-ra-picker-summary="' + picker.id + '"]' );
				const field = summary && summary.closest( '[data-ra-pickfield]' );
				if ( field ) {
					root.setTimeout( () => fitChips( field ), 0 );
				}
			}
		} );
	}

	const welcomeDialog = doc.getElementById( 'rooster-admin-welcome' );
	if ( welcomeDialog && welcomeDialog.showModal ) {
		wireDialog( welcomeDialog );
		doc.addEventListener( 'click', ( event ) => {
			if ( event.target.closest( '[data-ra-welcome]' ) ) {
				event.preventDefault();
				if ( ! welcomeDialog.open ) {
					welcomeDialog.showModal();
				}
			}
		} );
		if ( '1' === welcomeDialog.getAttribute( 'data-ra-autoopen' ) ) {
			welcomeDialog.showModal();
		}
	}

	/* ── Settings: the colour fields ───────────────────────────────────── */
	if ( root.jQuery && root.jQuery.fn && root.jQuery.fn.wpColorPicker ) {
		root.jQuery( '.rooster-admin-color' ).wpColorPicker();
	}

	// THE pin button is printed with what it pins (0.87.0): the card builder's, its entry's or the one its anchor names
	// (Registry::anchored()), and rooster_admin_pin_button( $id ) in a product's own markup. The script no longer adds
	// pins after the load (pins.attach() and byAnchor() are gone): a late pin moved a phone's card head.

	// The side panels (0.46.0): their wiring and layouts are assets/panel.js's since 0.67.0, loaded where a panel is
	// printed (Ui::panel_open()); it fills this object: roosterAdmin.panels[ key ].open().
	const panels = {};

	// A code block that scrolls takes the keyboard's focus while it does and gives it back when it no longer scrolls
	// (0.98.0, CONTRACT §8.13; axe's scrollable-region-focusable). It was the table engine's to wire, on every chrome
	// screen; since 0.101.0 the engine loads only where a table is, so a page of code blocks alone is wired here (the
	// engine keeps its own for a page without the chrome; the two write the same attributes).
	const codeFit = ( el ) => {
		const over = el.scrollWidth - el.clientWidth > 1;
		if ( over && ! el.hasAttribute( 'tabindex' ) ) {
			el.setAttribute( 'tabindex', '0' );
			el.setAttribute( 'data-ra-region-auto', '' );
		} else if ( ! over && el.hasAttribute( 'data-ra-region-auto' ) ) {
			el.removeAttribute( 'tabindex' );
			el.removeAttribute( 'data-ra-region-auto' );
		}
	};
	const codeWatch = root.ResizeObserver ? new root.ResizeObserver( ( entries ) => entries.forEach( ( entry ) => codeFit( entry.target ) ) ) : null;
	const codes = ( scope ) =>
		scope.querySelectorAll( '.rooster-admin-code' ).forEach( ( el ) => {
			codeFit( el );
			if ( codeWatch ) {
				codeWatch.observe( el ); // its width changes with the window, a panel, a tab shown
			}
		} );
	codes( doc );

	root.roosterAdmin = {
		panels, // a product's script opens a folded panel (a drag starts toward it): roosterAdmin.panels[ key ].open()
		pins: { refresh: drawPins },
		pickfield: { fit: fitChips, refresh: () => pickfields.forEach( fitChips ) }, // a product's script re-renders a field's chips, then fits them (0.43.0)
		palette: { open: openPalette },
		toast,
		ui: root.roosterAdminUi, // the kit's markup for scripts (0.54.0)
		prefs: { save, pending }, // one preference to the REST route (0.58.0: the board's script saves its arrangement here); a save not yet taken (0.68.15)
		// A wizard moved and held from a script (0.91.0): go( el, n ) moves to step n without asking, busy( el, on ) while
		// an answer is awaited (its buttons aria-disabled, a press does nothing).
		wizard: {
			go: ( el, n ) => {
				const w = wizardOf( el );
				return w ? w.go( n ) : 0;
			},
			busy: ( el, on ) => {
				const w = wizardOf( el );
				if ( w ) {
					w.busy( on );
				}
			},
			// 0.100.1: flag( el, [ 2, 5 ] ) marks the steps that hold a problem in the rail; flag( el, [] ) clears them.
			flag: ( el, list ) => {
				const w = wizardOf( el );
				if ( w ) {
					w.flag( list );
				}
			},
		},
		// The kit's parts in content drawn later (0.65.5, an AJAX answer): its dialogs, pickers and wizards, card forms,
		// in-place saves, alpha colour fields; each once. roosterAdminTable.enhance( element, icons ) calls it.
		enhance( scope ) {
			if ( ! scope || ! scope.querySelectorAll ) {
				return;
			}
			const all = ( sel ) => ( scope.matches && scope.matches( sel ) ? [ scope ] : [] ).concat( Array.from( scope.querySelectorAll( sel ) ) );
			all( 'dialog.rooster-admin-dialog--kit' ).forEach( wireKitDialog );
			all( 'dialog[data-ra-picker]' ).forEach( ( picker ) => root.roosterAdminPicker && root.roosterAdminPicker.wire( picker ) ); // assets/picker.js's (0.93.0)
			all( '[data-ra-wizard]' ).forEach( wireWizard );
			codes( scope ); // 0.101.0: a code block in content drawn later
			[ root.roosterAdminStates, root.roosterAdminFields, root.roosterTableFilters ].forEach( ( part ) => part && part.enhance && part.enhance( scope ) ); // 0.92.0: the date fields
		},
		cards: { restore: restoreCards }, // Reset layout brings back the page's hidden cards (0.64.3)
		announce, // a polite live region (0.58.0)
	};
	if ( root.roosterAdminUi && l10n.ui ) {
		Object.assign( root.roosterAdminUi.labels, l10n.ui ); // the twins' words in the site's language
	}
} )( typeof window !== 'undefined' ? window : this );
