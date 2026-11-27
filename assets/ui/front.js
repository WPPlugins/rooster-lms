/**
 * Rooster LMS front-end widgets (A4b): the menu (burger below its breakpoint, submenu buttons, Escape and outside
 * clicks close), the course search (round-button panel, live suggestions as a combobox: arrows, Enter, Escape), the
 * account button (login dialog posting to REST /session with a nonce fetched when needed, the form posted to its
 * own target, the account page, when that is not possible; the member menu) and the course carousel (previous and next buttons).
 * Every widget works without this script: links and forms keep their own targets.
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
	root.roosterLmsFront = api;
	// The Elementor editor renders widgets after the page loaded.
	root.addEventListener( 'elementor/frontend/init', () => {
		const frontend = root.elementorFrontend;
		if ( frontend && frontend.hooks ) {
			frontend.hooks.addAction(
				'frontend/element_ready/global',
				( $scope ) => $scope && $scope[ 0 ] && api.init( $scope[ 0 ] )
			);
		}
	} );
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
	const L10N = Object.assign(
		{
			noResults: 'No courses found.',
			searching: 'Searching…',
			results: '%d courses suggested. Use the arrow keys to choose one.',
			error: 'The search failed. Try again.',
			loginWait: 'Logging in…',
			loginFail: 'The login failed. Try again.',
		},
		( root && root.roosterLmsFrontL10n ) || {}
	);
	const WIDTHS = { mobile: 767, tablet: 1024 };
	const MIN_CHARS = 2;
	const DELAY = 250;
	const WAIT = 8000;
	let uid = 0;

	/**
	 * Whether a media query matches (false where matchMedia is missing).
	 *
	 * @param {string} query Media query.
	 * @return {boolean} Match.
	 */
	function matches( query ) {
		return !! ( root.matchMedia && root.matchMedia( query ).matches );
	}

	/**
	 * Calls fn when a click lands outside el.
	 *
	 * @param {Element}  el Element.
	 * @param {Function} fn Callback.
	 */
	function onOutsideClick( el, fn ) {
		el.ownerDocument.addEventListener( 'click', ( event ) => {
			if ( ! el.contains( event.target ) ) {
				fn();
			}
		} );
	}

	// ── Menu ───────────────────────────────────────────────────────────────

	/**
	 * The menu's breakpoint name from its class (mobile, tablet or none).
	 *
	 * @param {Element} nav Menu.
	 * @return {string} Breakpoint.
	 */
	function breakpoint( nav ) {
		const found = /rooster-lms-menu--bp-(\w+)/.exec( nav.className );
		return found ? found[ 1 ] : 'none';
	}

	/**
	 * Sets up one menu.
	 *
	 * @param {Element} nav The nav element.
	 * @return {Object} Controls (open, close, collapse) for tests.
	 */
	function initMenu( nav ) {
		const toggle = nav.querySelector( '.rooster-lms-menu__toggle' );
		const close = nav.querySelector( '.rooster-lms-menu__close' );
		const bp = breakpoint( nav );

		function closeSubs( except ) {
			nav.querySelectorAll( '.rooster-lms-menu__item.is-open' ).forEach(
				( li ) => {
					if ( except && li.contains( except ) ) {
						return;
					}
					li.classList.remove( 'is-open' );
					const button = li.querySelector(
						':scope > .rooster-lms-menu__sub-toggle'
					);
					if ( button ) {
						button.setAttribute( 'aria-expanded', 'false' );
					}
				}
			);
		}

		function setOpen( open, focusToggle ) {
			nav.classList.toggle( 'is-open', open );
			if ( toggle ) {
				toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				if ( ! open && focusToggle ) {
					toggle.focus();
				}
			}
			if ( open && close ) {
				close.focus();
			}
			if ( ! open ) {
				closeSubs( null );
			}
		}

		function collapse() {
			const width = WIDTHS[ bp ];
			const collapsed =
				!! width && matches( '(max-width: ' + width + 'px)' );
			nav.classList.toggle( 'is-collapsed', collapsed );
			if ( ! collapsed && nav.classList.contains( 'is-open' ) ) {
				setOpen( false, false );
			}
			return collapsed;
		}

		if ( toggle ) {
			toggle.addEventListener( 'click', () =>
				setOpen( ! nav.classList.contains( 'is-open' ), false )
			);
		}
		if ( close ) {
			close.addEventListener( 'click', () => setOpen( false, true ) );
		}
		nav.querySelectorAll( '.rooster-lms-menu__sub-toggle' ).forEach(
			( button ) => {
				button.addEventListener( 'click', ( event ) => {
					event.stopPropagation();
					const li = button.parentElement;
					const open = ! li.classList.contains( 'is-open' );
					closeSubs( li );
					li.classList.toggle( 'is-open', open );
					button.setAttribute(
						'aria-expanded',
						open ? 'true' : 'false'
					);
				} );
			}
		);
		nav.addEventListener( 'keydown', ( event ) => {
			if ( event.key !== 'Escape' ) {
				return;
			}
			const sub = event.target.closest
				? event.target.closest( '.rooster-lms-menu__item.is-open' )
				: null;
			if ( sub ) {
				const button = sub.querySelector(
					':scope > .rooster-lms-menu__sub-toggle'
				);
				closeSubs( null );
				if ( button ) {
					button.focus();
				}
				return;
			}
			if ( nav.classList.contains( 'is-open' ) ) {
				setOpen( false, true );
			}
		} );
		onOutsideClick( nav, () => {
			closeSubs( null );
			if ( nav.classList.contains( 'is-open' ) ) {
				setOpen( false, false );
			}
		} );
		if ( WIDTHS[ bp ] && root.matchMedia ) {
			const query = root.matchMedia(
				'(max-width: ' + WIDTHS[ bp ] + 'px)'
			);
			if ( query.addEventListener ) {
				query.addEventListener( 'change', collapse );
			}
		}
		collapse();
		return {
			open: () => setOpen( true, false ),
			close: () => setOpen( false, true ),
			collapse,
		};
	}

	// ── Course search ──────────────────────────────────────────────────────

	/**
	 * The suggestion list's markup for a result set (DOM nodes, no HTML strings).
	 *
	 * @param {Element} list   The listbox.
	 * @param {Array}   items  [{title, url, image}].
	 * @param {string}  prefix Option ID prefix.
	 */
	function renderSuggestions( list, items, prefix ) {
		const doc = list.ownerDocument;
		list.textContent = '';
		if ( ! items.length ) {
			const li = doc.createElement( 'li' );
			li.className = 'rooster-lms-course-search__empty';
			li.setAttribute( 'role', 'presentation' );
			li.textContent = L10N.noResults;
			list.appendChild( li );
			return;
		}
		items.forEach( ( item, index ) => {
			const li = doc.createElement( 'li' );
			li.className = 'rooster-lms-course-search__option';
			li.id = prefix + '-' + index;
			li.setAttribute( 'role', 'option' );
			li.setAttribute( 'aria-selected', 'false' );
			const a = doc.createElement( 'a' );
			a.href = String( item.url || '' );
			a.tabIndex = -1;
			if ( item.image ) {
				const img = doc.createElement( 'img' );
				img.className = 'rooster-lms-course-search__thumb';
				img.src = String( item.image );
				img.alt = '';
				img.loading = 'lazy';
				a.appendChild( img );
			}
			const span = doc.createElement( 'span' );
			span.textContent = String( item.title || '' );
			a.appendChild( span );
			li.appendChild( a );
			list.appendChild( li );
		} );
	}

	/**
	 * Sets up one course search.
	 *
	 * @param {Element} el The widget (data-rl-search).
	 * @return {Object} Controls for tests (open, close, suggest).
	 */
	function initSearch( el ) {
		const input = el.querySelector( '.rooster-lms-course-search__input' );
		const list = el.querySelector( '.rooster-lms-course-search__list' );
		const status = el.querySelector( '[data-rl-status]' );
		const panel = el.querySelector( '.rooster-lms-course-search__panel' );
		const opener = el.querySelector( '.rooster-lms-course-search__open' );
		const closer = el.querySelector( '.rooster-lms-course-search__close' );
		const url = el.getAttribute( 'data-suggest' ) || '';
		const prefix = 'rooster-lms-suggest-' + ++uid;
		let timer = null;
		let seq = 0;
		let active = -1;
		let busy = false;
		let pending = '';
		const answers = new Map();

		function options() {
			return list
				? Array.from( list.querySelectorAll( '[role="option"]' ) )
				: [];
		}

		function hideList() {
			if ( ! list ) {
				return;
			}
			list.hidden = true;
			active = -1;
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
		}

		function setActive( index ) {
			const all = options();
			if ( ! all.length ) {
				return;
			}
			active = ( index + all.length ) % all.length;
			all.forEach( ( li, i ) => {
				li.classList.toggle( 'is-active', i === active );
				li.setAttribute(
					'aria-selected',
					i === active ? 'true' : 'false'
				);
			} );
			input.setAttribute( 'aria-activedescendant', all[ active ].id );
		}

		function announce( text ) {
			if ( status ) {
				status.textContent = text;
			}
		}

		function typing() {
			const box = input.form || input;
			const now = el.ownerDocument.activeElement;
			return box === now || box.contains( now );
		}

		function show( items ) {
			renderSuggestions( list, items, prefix );
			list.hidden = false;
			active = -1;
			input.setAttribute( 'aria-expanded', 'true' );
			announce(
				items.length
					? L10N.results.replace( '%d', items.length )
					: L10N.noResults
			);
		}

		/*
		 * One request at a time, as the theme's search suggestions (FB16; the owner's profiler, 29 Oct 2026: bursts of
		 * 1.2 s calls): the server finishes a request the browser aborts, so text typed while an answer is on its way is
		 * asked when that answer arrives. Answers are kept for the page's life (deleting a character is instant); an
		 * answer to older text, or one that lands after the visitor left the form, is kept but not shown.
		 */
		function suggest( q ) {
			const mine = ++seq;
			const ask = q.toLocaleLowerCase();
			pending = '';
			if ( answers.has( ask ) ) {
				show( answers.get( ask ) );
				return Promise.resolve();
			}
			if ( busy ) {
				pending = q;
				return Promise.resolve();
			}
			busy = true;
			const query = new URLSearchParams( {
				q,
				limit: el.getAttribute( 'data-limit' ) || '5',
			} );
			const lang = el.getAttribute( 'data-lang' );
			if ( lang ) {
				query.set( 'lang', lang );
			}
			const headers = { Accept: 'application/json' };
			const nonce = el.getAttribute( 'data-nonce' );
			if ( nonce ) {
				headers[ 'X-WP-Nonce' ] = nonce;
			}
			announce( L10N.searching );
			return root
				.fetch( url + ( url.indexOf( '?' ) < 0 ? '?' : '&' ) + query, {
					credentials: 'same-origin',
					headers,
					// A server that does not answer in 8 s frees the field for the next request.
					signal:
						root.AbortSignal &&
						typeof root.AbortSignal.timeout === 'function'
							? root.AbortSignal.timeout( WAIT )
							: undefined,
				} )
				.then( ( response ) => {
					if ( ! response.ok ) {
						throw new Error( String( response.status ) );
					}
					return response.json();
				} )
				.then( ( data ) => {
					const items =
						data && Array.isArray( data.items ) ? data.items : [];
					answers.set( ask, items );
					if ( mine === seq && typing() ) {
						show( items );
					}
				} )
				.catch( () => {
					if ( mine === seq ) {
						hideList();
						announce( L10N.error );
					}
				} )
				.then( () => {
					busy = false;
					// Typed on meanwhile: the newest text now, unless a pause still runs (it asks itself) or the
					// visitor left.
					if ( pending && ! timer && typing() ) {
						return suggest( pending );
					}
				} );
		}

		function open() {
			if ( ! panel ) {
				return;
			}
			panel.hidden = false;
			if ( opener ) {
				opener.setAttribute( 'aria-expanded', 'true' );
			}
			input.focus();
		}

		function close() {
			if ( ! panel || panel.hidden ) {
				return;
			}
			hideList();
			panel.hidden = true;
			if ( opener ) {
				opener.setAttribute( 'aria-expanded', 'false' );
				opener.focus();
			}
		}

		if ( opener ) {
			opener.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				open();
			} );
			opener.addEventListener( 'keydown', ( event ) => {
				if ( event.key === ' ' ) {
					event.preventDefault();
					open();
				}
			} );
		}
		if ( closer ) {
			closer.addEventListener( 'click', close );
		}
		if ( panel ) {
			panel.addEventListener( 'click', ( event ) => {
				if ( event.target === panel ) {
					close();
				}
			} );
			panel.addEventListener( 'keydown', ( event ) => {
				if ( event.key !== 'Tab' ) {
					return;
				}
				// Keep the focus inside the open panel.
				const focusable = Array.from(
					panel.querySelectorAll(
						'input:not([type="hidden"]), button'
					)
				);
				const first = focusable[ 0 ];
				const last = focusable[ focusable.length - 1 ];
				const doc = el.ownerDocument;
				if ( event.shiftKey && doc.activeElement === first ) {
					event.preventDefault();
					last.focus();
				} else if ( ! event.shiftKey && doc.activeElement === last ) {
					event.preventDefault();
					first.focus();
				}
			} );
		}
		if ( input && list && url ) {
			input.addEventListener( 'input', () => {
				const q = input.value.trim();
				root.clearTimeout( timer );
				timer = null;
				if ( q.length < MIN_CHARS ) {
					seq++;
					pending = '';
					hideList();
					return;
				}
				timer = root.setTimeout( () => {
					timer = null;
					suggest( q );
				}, DELAY );
			} );
			list.addEventListener( 'mousedown', ( event ) =>
				event.preventDefault()
			);
		}
		if ( input ) {
			input.addEventListener( 'keydown', ( event ) => {
				const listOpen = list && ! list.hidden;
				if ( event.key === 'ArrowDown' && listOpen ) {
					event.preventDefault();
					setActive( active + 1 );
				} else if ( event.key === 'ArrowUp' && listOpen ) {
					event.preventDefault();
					setActive( active - 1 );
				} else if ( event.key === 'Enter' && listOpen && active >= 0 ) {
					const link = options()[ active ].querySelector( 'a' );
					if ( link ) {
						event.preventDefault();
						root.location.assign( link.href );
					}
				} else if ( event.key === 'Escape' ) {
					if ( listOpen ) {
						event.preventDefault();
						hideList();
					} else if ( panel ) {
						event.preventDefault();
						close();
					}
				}
			} );
		}
		el.addEventListener( 'keydown', ( event ) => {
			if (
				event.key === 'Escape' &&
				panel &&
				! panel.hidden &&
				event.target !== input
			) {
				close();
			}
		} );
		onOutsideClick( el, () => {
			hideList();
		} );
		return { open, close, suggest, setActive };
	}

	// ── Account ────────────────────────────────────────────────────────────

	/**
	 * Moves the focus through links with the arrows (down and up wrap), Home and End.
	 *
	 * @param {Event}     event Keydown.
	 * @param {Element[]} links The links, in order.
	 * @return {boolean} Whether the key moved the focus.
	 */
	function arrowLinks( event, links ) {
		const at = links.indexOf( root.document.activeElement );
		let next = -1;
		if ( event.key === 'ArrowDown' ) {
			next = at < 0 ? 0 : ( at + 1 ) % links.length;
		} else if ( event.key === 'ArrowUp' ) {
			next = at <= 0 ? links.length - 1 : at - 1;
		} else if ( event.key === 'Home' ) {
			next = 0;
		} else if ( event.key === 'End' ) {
			next = links.length - 1;
		}
		if ( next < 0 || ! links[ next ] ) {
			return false;
		}
		event.preventDefault();
		links[ next ].focus();
		return true;
	}

	/**
	 * The account menu's panel (a computer; Account\AccountMenu): it hangs from the header's lower edge, its end at the
	 * button's, measured on opening (nothing on page load). The button says aria-expanded; Escape closes and the focus
	 * goes back to the button; a click outside closes; the arrows move through every link.
	 *
	 * @param {Element} el     The widget.
	 * @param {Element} button The button.
	 * @param {Element} menu   The panel.
	 * @return {Object} Controls for tests.
	 */
	function initPanel( el, button, menu ) {
		function place() {
			const box = el.getBoundingClientRect();
			const cap = button.getBoundingClientRect();
			const header =
				button.closest( '.rooster-header' ) ||
				button.closest( 'header, [role="banner"]' );
			const edge = header
				? header.getBoundingClientRect().bottom
				: cap.bottom + 8;
			let end = Math.round( box.right - cap.right );
			menu.style.setProperty(
				'--rl-umenu-top',
				Math.round( edge - box.top ) + 'px'
			);
			menu.style.setProperty( '--rl-umenu-end', end + 'px' );
			menu.style.setProperty(
				'--rl-umenu-room',
				Math.max( 240, Math.round( root.innerHeight - edge - 16 ) ) +
					'px'
			);
			// Inside the window: a panel wider than the room before the button moves toward the end (16 px margins).
			const left = menu.getBoundingClientRect().left;
			if ( left < 16 ) {
				end -= Math.ceil( 16 - left );
				menu.style.setProperty( '--rl-umenu-end', end + 'px' );
			}
		}
		const setOpen = ( open, focusButton ) => {
			menu.hidden = ! open;
			button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			if ( open ) {
				place();
				const first = menu.querySelector( 'a[href]' );
				if ( first ) {
					first.focus();
				}
			} else if ( focusButton ) {
				button.focus();
			}
		};
		button.addEventListener( 'click', () => setOpen( menu.hidden, false ) );
		el.addEventListener( 'keydown', ( event ) => {
			if ( menu.hidden ) {
				return;
			}
			if ( event.key === 'Escape' ) {
				setOpen( false, true );
				return;
			}
			arrowLinks(
				event,
				Array.prototype.slice.call( menu.querySelectorAll( 'a[href]' ) )
			);
		} );
		onOutsideClick( el, () => {
			if ( ! menu.hidden ) {
				setOpen( false, false );
			}
		} );
		return {
			open: () => setOpen( true ),
			close: () => setOpen( false ),
		};
	}

	/**
	 * The account menu's sheet (a phone): a modal dialog (FB5): the focus moves inside on opening and stays there,
	 * Escape and the Close button close it, the focus returns to the button. Its tabs (one per area) follow the tab
	 * pattern: a click or the arrows choose, the chosen area shows.
	 *
	 * @param {Element}           button The button.
	 * @param {HTMLDialogElement} menu   The sheet.
	 * @return {Object} Controls for tests.
	 */
	function initSheet( button, menu ) {
		const tabs = Array.prototype.slice.call(
			menu.querySelectorAll( '[role="tab"]' )
		);
		function choose( tab, focus ) {
			tabs.forEach( ( one ) => {
				const on = one === tab;
				one.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				one.tabIndex = on ? 0 : -1;
				const area = root.document.getElementById(
					one.getAttribute( 'aria-controls' )
				);
				if ( area ) {
					area.hidden = ! on;
				}
			} );
			if ( focus ) {
				tab.focus();
			}
		}
		function open() {
			if ( menu.open ) {
				return;
			}
			if ( typeof menu.showModal === 'function' ) {
				menu.showModal();
			} else {
				menu.setAttribute( 'open', '' );
			}
			button.setAttribute( 'aria-expanded', 'true' );
		}
		function done() {
			button.setAttribute( 'aria-expanded', 'false' );
			button.focus();
		}
		function close() {
			if ( typeof menu.close === 'function' ) {
				menu.close();
			} else {
				menu.removeAttribute( 'open' );
				done();
			}
		}
		button.addEventListener( 'click', () =>
			menu.open ? close() : open()
		);
		menu.addEventListener( 'close', done );
		menu.addEventListener( 'click', ( event ) => {
			const target = event.target;
			if ( ! target || ! target.closest ) {
				return;
			}
			if ( target.closest( '[data-rl-close]' ) ) {
				close();
				return;
			}
			const tab = target.closest( '[role="tab"]' );
			if ( tab ) {
				choose( tab, false );
			}
		} );
		menu.addEventListener( 'keydown', ( event ) => {
			const at = tabs.indexOf( root.document.activeElement );
			if ( at >= 0 ) {
				const step = { ArrowRight: 1, ArrowLeft: -1 }[ event.key ];
				let next = -1;
				if ( step ) {
					next = ( at + step + tabs.length ) % tabs.length;
				} else if ( event.key === 'Home' ) {
					next = 0;
				} else if ( event.key === 'End' ) {
					next = tabs.length - 1;
				}
				if ( next >= 0 ) {
					event.preventDefault();
					choose( tabs[ next ], true );
				}
				return;
			}
			const links = Array.prototype.slice
				.call( menu.querySelectorAll( 'a[href]' ) )
				.filter( ( a ) => ! a.closest( '[hidden]' ) );
			if ( links.indexOf( root.document.activeElement ) >= 0 ) {
				arrowLinks( event, links );
			}
		} );
		return { open, close, choose };
	}

	/**
	 * Sets up one account widget.
	 *
	 * @param {Element} el The widget (data-rl-account).
	 * @return {Object} Controls for tests.
	 */
	function initAccount( el ) {
		const button = el.querySelector( '.rooster-lms-account__button' );
		if ( el.getAttribute( 'data-rl-account' ) === 'member' ) {
			const menu = el.querySelector( '[data-rl-umenu]' );
			if ( ! button || ! menu ) {
				return {};
			}
			return menu.getAttribute( 'data-rl-umenu' ) === 'sheet'
				? initSheet( button, menu )
				: initPanel( el, button, menu );
		}
		const dialog =
			el.querySelector( 'dialog[data-rl-dialog="login"]' ) ||
			el.querySelector( 'dialog' );
		const form = dialog ? dialog.querySelector( 'form' ) : null;
		if ( ! dialog || ! form || typeof dialog.showModal !== 'function' ) {
			// No dialog support: the button stays a link to the login page.
			return {};
		}
		const error = form.querySelector( '.rooster-lms-account__error' );
		const submit = form.querySelector( '.rooster-lms-account__submit' );
		const submitText = submit ? submit.textContent : '';
		const sessionUrl = form.getAttribute( 'data-session' ) || '';
		let nonce = '';

		function showError( message ) {
			error.textContent = message;
			error.hidden = false;
		}

		function busy( on ) {
			if ( submit ) {
				submit.disabled = on;
				submit.textContent = on ? L10N.loginWait : submitText;
			}
		}

		function nativeSubmit() {
			// The form's own target (the account page, Account\LoginPost; never wp-login.php), without this handler.
			root.HTMLFormElement.prototype.submit.call( form );
		}

		function getNonce() {
			if ( nonce ) {
				return Promise.resolve( nonce );
			}
			return root
				.fetch( sessionUrl, {
					credentials: 'same-origin',
					headers: { Accept: 'application/json' },
				} )
				.then( ( response ) => response.json() )
				.then( ( data ) => {
					if ( data && data.loggedIn ) {
						root.location.reload();
						return '';
					}
					nonce = data && data.nonce ? String( data.nonce ) : '';
					return nonce;
				} );
		}

		function login( event ) {
			event.preventDefault();
			const log = form.elements.log.value.trim();
			const pwd = form.elements.pwd.value;
			error.hidden = true;
			if ( ! log || ! pwd ) {
				showError( L10N.loginFail );
				( log ? form.elements.pwd : form.elements.log ).focus();
				return Promise.resolve();
			}
			busy( true );
			return getNonce()
				.then( ( value ) => {
					if ( ! value ) {
						throw new Error( 'nonce' );
					}
					return root.fetch( sessionUrl, {
						method: 'POST',
						credentials: 'same-origin',
						headers: {
							Accept: 'application/json',
							'Content-Type': 'application/json',
						},
						body: JSON.stringify( {
							log,
							pwd,
							rememberme: !! (
								form.elements.rememberme &&
								form.elements.rememberme.checked
							),
							redirect_to: form.elements.redirect_to
								? form.elements.redirect_to.value
								: '',
							nonce: value,
						} ),
					} );
				} )
				.then( ( response ) =>
					response.json().then( ( data ) => ( { response, data } ) )
				)
				.then( ( { response, data } ) => {
					if ( response.ok && data && data.redirect ) {
						root.location.assign( data.redirect );
						return;
					}
					if ( data && data.code === 'rooster_lms_login_nonce' ) {
						nativeSubmit();
						return;
					}
					busy( false );
					showError(
						data && data.message
							? String( data.message )
							: L10N.loginFail
					);
					form.elements.pwd.select();
				} )
				.catch( () => {
					// No REST, no nonce or no network: the form's own target does the same work.
					nativeSubmit();
				} );
		}

		button.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			dialog.showModal();
			form.elements.log.focus();
		} );
		dialog.addEventListener( 'click', ( event ) => {
			if ( event.target === dialog ) {
				dialog.close();
			}
		} );
		dialog
			.querySelectorAll( '[data-rl-close]' )
			.forEach( ( closeButton ) =>
				closeButton.addEventListener( 'click', () => dialog.close() )
			);
		dialog.addEventListener( 'close', () => button.focus() );
		form.addEventListener( 'submit', login );
		const register = el.querySelector( 'dialog[data-rl-dialog="register"]' );
		if ( register ) {
			initRegister( el, register, dialog, button );
		}
		return { login };
	}

	/**
	 * The register popup (owner 2026-10-21): the Register links (the login dialog's, the label's second part) open a
	 * dialog holding the registration page's form, fetched once from GET /register/form with its sheets and script
	 * (the script binds the form when it loads). A page that shows the form already keeps its links; if the form
	 * cannot be fetched, the link is followed.
	 *
	 * @param {Element}           el       The account widget.
	 * @param {HTMLDialogElement} register The register dialog.
	 * @param {HTMLDialogElement} loginBox The login dialog.
	 * @param {Element}           button   The account button.
	 */
	function initRegister( el, register, loginBox, button ) {
		const body = register.querySelector( '[data-rl-register-body]' );
		const doc = root.document;
		let loading = null;
		let switching = false;

		function onPage() {
			return Array.prototype.some.call(
				doc.querySelectorAll( 'form[data-rl-register]' ),
				( f ) => ! register.contains( f )
			);
		}

		function linkStyle( handle, href ) {
			return new Promise( ( resolve ) => {
				if (
					doc.getElementById( handle + '-css' ) ||
					doc.getElementById( handle + '-inline-css' )
				) {
					resolve();
					return;
				}
				const l = doc.createElement( 'link' );
				l.id = handle + '-css';
				l.rel = 'stylesheet';
				l.href = href;
				l.onload = () => resolve();
				l.onerror = () => resolve();
				doc.head.appendChild( l );
			} );
		}

		function load() {
			if ( ! loading ) {
				loading = root
					.fetch( register.getAttribute( 'data-form' ) || '', {
						credentials: 'same-origin',
						headers: { Accept: 'application/json' },
					} )
					.then( ( response ) => {
						if ( ! response.ok ) {
							throw new Error( 'form' );
						}
						return response.json();
					} )
					.then( ( data ) => {
						if ( ! data || typeof data.html !== 'string' || ! data.html ) {
							throw new Error( 'form' );
						}
						const styles =
							data.styles && typeof data.styles === 'object'
								? data.styles
								: {};
						return Promise.all(
							Object.keys( styles ).map( ( h ) =>
								linkStyle( h, String( styles[ h ] ) )
							)
						).then( () => {
							// Rendered and escaped by the server (Registration\Front\RegisterBlock::popup()).
							body.innerHTML = data.html;
							return data.module
								? import( String( data.module ) ).catch( () => null )
								: null;
						} );
					} );
				loading.catch( () => {
					loading = null;
				} );
			}
			return loading;
		}

		function open( link ) {
			if ( loginBox.open ) {
				switching = true;
				loginBox.close();
			}
			register.showModal();
			load()
				.then( () => {
					const first = body.querySelector(
						'input:not([type="hidden"]):not([tabindex="-1"]), select, textarea'
					);
					if ( first ) {
						first.focus();
					}
				} )
				.catch( () => {
					register.close();
					root.location.assign( link.href );
				} );
		}

		el.addEventListener( 'click', ( event ) => {
			const link =
				event.target && event.target.closest
					? event.target.closest( 'a[data-rl-open="register"]' )
					: null;
			if ( ! link || ! el.contains( link ) || onPage() ) {
				return;
			}
			event.preventDefault();
			open( link );
		} );
		register.addEventListener( 'click', ( event ) => {
			if ( event.target === register ) {
				register.close();
				return;
			}
			const back =
				event.target && event.target.closest
					? event.target.closest( '.rooster-lms-register__login a' )
					: null;
			if ( back ) {
				// "Already have an account? Log in": back to the login dialog.
				event.preventDefault();
				switching = true;
				register.close();
				loginBox.showModal();
				const log = loginBox.querySelector( 'input[name="log"]' );
				if ( log ) {
					log.focus();
				}
			}
		} );
		register
			.querySelectorAll( '[data-rl-close]' )
			.forEach( ( closeButton ) =>
				closeButton.addEventListener( 'click', () => register.close() )
			);
		register.addEventListener( 'close', () => {
			if ( switching ) {
				switching = false;
				return;
			}
			button.focus();
		} );
		loginBox.addEventListener( 'close', () => {
			switching = false;
		} );
	}

	// ── Carousel ───────────────────────────────────────────────────────────

	/**
	 * Sets up one carousel: the course grid's, or any list marked rooster-lms-carousel__list (the persons block's
	 * slider, owner 2026-10-19).
	 *
	 * @param {Element} el The block (data-rl-carousel).
	 * @return {Object} Controls for tests (update, move).
	 */
	function initCarousel( el ) {
		const list = el.querySelector(
			'.rooster-lms-course-grid__list--carousel, .rooster-lms-carousel__list'
		);
		const prev = el.querySelector( '.rooster-lms-carousel__prev' );
		const next = el.querySelector( '.rooster-lms-carousel__next' );
		if ( ! list || ! prev || ! next ) {
			return {};
		}
		const rtl = () =>
			root.getComputedStyle &&
			root.getComputedStyle( list ).direction === 'rtl';

		function update() {
			const start = Math.abs( list.scrollLeft );
			prev.disabled = start <= 1;
			next.disabled = start + list.clientWidth >= list.scrollWidth - 1;
		}

		function move( step ) {
			const left = step * list.clientWidth * ( rtl() ? -1 : 1 );
			if ( typeof list.scrollBy === 'function' ) {
				list.scrollBy( { left, behavior: 'smooth' } );
			} else {
				list.scrollLeft += left;
			}
			root.setTimeout( update, 400 );
		}

		prev.addEventListener( 'click', () => move( -1 ) );
		next.addEventListener( 'click', () => move( 1 ) );
		list.addEventListener( 'scroll', update, { passive: true } );
		root.addEventListener( 'resize', update );
		el.classList.add( 'is-ready' );
		el.setAttribute( 'data-ready', '' );
		update();
		return { update, move };
	}

	// ── Catalogue (CAT) ────────────────────────────────────────────────────

	/**
	 * A select that applies its form on change (the catalogue's "Sort by"; the form's button shows only without
	 * scripts).
	 *
	 * @param {HTMLSelectElement} select The select (data-rl-autosubmit).
	 */
	function initAutosubmit( select ) {
		select.addEventListener( 'change', () => {
			const form = select.form;
			if ( ! form ) {
				return;
			}
			if ( typeof form.requestSubmit === 'function' ) {
				form.requestSubmit();
			} else {
				form.submit();
			}
		} );
	}

	/**
	 * Where a card's hover summary goes (MasterStudy's popup, owner 2026-10-20): OVER the card itself, from its top-left
	 * corner `pad` px outside it, so the pointer is already inside; it grows to the left (anchored at the card's
	 * right) when it would leave the window on the right; it moves up when it would leave the window at the bottom,
	 * never so far that the card's bottom shows below it, and never above the window's top.
	 *
	 * @param {Object} card    The card's box {left, right, top, height}.
	 * @param {Object} summary The summary's size {width, height}.
	 * @param {Object} view    The window's size {width, height}.
	 * @param {number} pad     How far the summary reaches past the card's edges.
	 * @return {{start: boolean, top: number}} start: grows to the left; top: px from the card's top.
	 */
	function summaryPlace( card, summary, view, pad ) {
		const margin = 8;
		const start =
			card.left - pad + summary.width > view.width - margin &&
			card.right + pad - summary.width >= margin;
		let top = -pad;
		if ( card.top + top + summary.height > view.height - margin ) {
			top = view.height - margin - summary.height - card.top;
		}
		top = Math.max( top, ( card.height || 0 ) + pad - summary.height );
		top = Math.min( top, -pad );
		if ( card.top + top < margin ) {
			top = Math.min( 0, margin - card.top );
		}
		return { start, top: Math.round( top ) };
	}

	/**
	 * The hover summaries of a catalogue's cards, with hover intent: a summary opens when the pointer rests on its card
	 * for OPEN ms, closes when the pointer has left the card (and the summary, which is inside it) for CLOSE ms, and a
	 * card crossed on the way does not open its own. Keyboard focus inside a card shows its summary at once (CSS
	 * :focus-within); Escape closes the summary shown.
	 *
	 * @param {Element} list The cards' list (data-rl-summaries).
	 * @return {Object} {place, open, close, current} for tests.
	 */
	function initSummaries( list ) {
		const OPEN = 250;
		const CLOSE = 200;
		const doc = list.ownerDocument;
		let current = null;
		let pending = null;
		let openTimer = 0;
		let closeTimer = 0;

		function cardOf( el ) {
			const card =
				el && el.closest ? el.closest( '.rooster-lms-card' ) : null;
			return card && list.contains( card ) ? card : null;
		}

		function place( card ) {
			const summary = card.querySelector( '.rooster-lms-card__summary' );
			if ( ! summary ) {
				return;
			}
			const box = card.getBoundingClientRect();
			const where = summaryPlace(
				box,
				{
					width: summary.offsetWidth,
					height: summary.offsetHeight,
				},
				{ width: root.innerWidth, height: root.innerHeight },
				12
			);
			card.classList.toggle( 'is-summary-start', where.start );
			card.style.setProperty( '--rl-summary-top', where.top + 'px' );
		}

		function close( card ) {
			if ( card ) {
				card.classList.remove( 'is-summary-open' );
			}
			if ( card === current ) {
				current = null;
			}
		}

		function open( card ) {
			if ( current && current !== card ) {
				close( current );
			}
			root.clearTimeout( closeTimer );
			closeTimer = 0;
			card.classList.remove( 'is-summary-dismissed' );
			place( card );
			card.classList.add( 'is-summary-open' );
			current = card;
		}

		list.addEventListener( 'mouseover', ( event ) => {
			const card = cardOf( event.target );
			if ( ! card ) {
				return;
			}
			if ( card === current ) {
				// Back on the open card or its summary: it stays.
				root.clearTimeout( closeTimer );
				closeTimer = 0;
				return;
			}
			if ( card !== pending ) {
				root.clearTimeout( openTimer );
				pending = card;
				openTimer = root.setTimeout( () => {
					pending = null;
					open( card );
				}, OPEN );
			}
		} );
		list.addEventListener( 'mouseout', ( event ) => {
			const card = cardOf( event.target );
			if ( ! card || cardOf( event.relatedTarget ) === card ) {
				return; // Moving inside the card (its summary is inside it).
			}
			if ( card === pending ) {
				root.clearTimeout( openTimer );
				pending = null;
			}
			if ( card === current ) {
				root.clearTimeout( closeTimer );
				closeTimer = root.setTimeout( () => {
					closeTimer = 0;
					close( card );
				}, CLOSE );
			}
		} );
		list.addEventListener( 'focusin', ( event ) => {
			const card = cardOf( event.target );
			if ( card ) {
				card.classList.remove( 'is-summary-dismissed' );
				place( card );
			}
		} );
		doc.addEventListener( 'keydown', ( event ) => {
			if ( event.key !== 'Escape' ) {
				return;
			}
			const focused = cardOf( doc.activeElement );
			if ( focused ) {
				focused.classList.add( 'is-summary-dismissed' );
			}
			if ( current ) {
				close( current );
			}
		} );
		return { place, open, close, current: () => current };
	}

	/**
	 * Sets up every widget of a document (once each).
	 *
	 * @param {Document|Element} scope Where to look.
	 */
	function init( scope ) {
		const setups = [
			[ '[data-rl-menu]', initMenu ],
			[ '[data-rl-search]', initSearch ],
			[ '[data-rl-account]', initAccount ],
			[ '[data-rl-carousel]', initCarousel ],
			[ 'select[data-rl-autosubmit]', initAutosubmit ],
			[ '[data-rl-summaries]', initSummaries ],
		];
		setups.forEach( ( [ selector, setup ] ) => {
			scope.querySelectorAll( selector ).forEach( ( el ) => {
				if ( el.hasAttribute( 'data-rl-ready' ) ) {
					return;
				}
				el.setAttribute( 'data-rl-ready', '' );
				el.setAttribute( 'data-ready', '' );
				setup( el );
			} );
		} );
	}

	return {
		init,
		initMenu,
		initSearch,
		initAccount,
		initCarousel,
		initAutosubmit,
		initSummaries,
		summaryPlace,
		renderSuggestions,
		L10N,
	};
} );
