/**
 * The guidance level and the toggletips (0.61.0, includes/Guidance.php; UI-Design-Patterns §5, UI-Final-Review FR5,
 * FR6, FR19).
 *
 * - The brand bar's switch (`[data-ra-guidance]`): Guided or Compact, the person's, for every product. A click swaps
 *   the body class (`rooster-admin-guidance-compact`), says so and saves the preference (`guidance`) over the
 *   chrome's route, one save after another.
 * - Compact (the stylesheet hides each guidance text under WordPress's `js` class, so the first paint is right): an
 *   info icon takes each hidden text's place beside what it explains, its tip the same text. After a field's label
 *   (its help: `.rooster-admin-field__help`), after a card's or a section's title or the page's h1 (a description:
 *   `.rooster-admin-card__desc`), or a "Why?" button where no title is near. What stays (and so gets no icon): an
 *   essential text (`.is-essential`, a row with `data-ra-role="essential"`), a help that holds a link or a control. A
 *   reference row's help goes with no icon; a "Learn more" link it held stands beside the label.
 * - The toggletip, for every `[data-ra-toggletip]` (these icons, Guidance::tip(), Guidance::text()'s "Why?"): hover or
 *   keyboard focus shows the text the button's aria-describedby names, a click or a tap pins it (aria-expanded), a
 *   click elsewhere or Escape closes it. One bubble for the page, in the top layer (a manual popover), placed under its
 *   button inside the window; it repeats what the description already gives a screen reader, so it is aria-hidden.
 * - A click on one of Compact's own buttons (an info icon here, Guidance::text()'s "Why?") is the brand bar's switch
 *   (0.68.21, the owner: "the end users natural inclination is to click on them and expect to get something"): Guided,
 *   saved, every explanation shown, the clicked one kept where its button was and given the focus. A tip that is one
 *   in both levels (Guidance::tip()) still pins.
 * - Guided: each text Compact folds starts with the way back (0.68.22, the owner: "the button ought to be present in
 *   the start of the respective paragraph, so that the user can click it to fold all again"), the brand bar's switch
 *   again: its icon and its tip, a click on it is Compact, the text's own icon kept where the button was and focused. A
 *   pointer convenience, out of the tab order and hidden from screen readers (the brand bar's switch is theirs), so a
 *   field's description never reads a button.
 *
 * Loaded on every chrome screen after the chrome's script, whose saving and live region it uses (window.roosterAdmin
 * .prefs.save, .announce). Data and words: window.roosterAdminGuidance (Guidance::script_data()). A product that draws
 * fields or cards after the load calls window.roosterAdmin.guidance.refresh( element ) (Compact also watches the page).
 *
 * @param {Window} root Global object.
 */
( function ( root ) {
	const doc = root.document;
	if ( ! doc || root.roosterAdminGuidanceReady ) {
		return;
	}
	root.roosterAdminGuidanceReady = true;
	const data = root.roosterAdminGuidance || {};
	const words = data.l10n || {};
	const COMPACT = 'rooster-admin-guidance-compact';
	const ICONS = { guided: 'message-square-text', compact: 'info' };
	const rtl = 'rtl' === doc.documentElement.dir;
	const kit = () => root.roosterAdmin || {};
	const say = ( text ) => ( kit().announce || ( () => {} ) )( text );
	const fill = ( text, value ) => String( text || '' ).replace( '%s', value );
	const isCompact = () => doc.body.classList.contains( COMPACT );
	let made = 0;
	const idOf = ( el, base ) => {
		if ( ! el.id ) {
			made += 1;
			el.id = base + '-' + made;
		}
		return el.id;
	};

	// An element's words: its text without what is not read as the text (a "Learn more" link, a hidden mark).
	function textOf( el ) {
		const copy = el.cloneNode( true );
		copy.querySelectorAll( '.rooster-admin-learnmore, [aria-hidden="true"], .rooster-admin-tipbtn, .rooster-admin-pagehead__meta, .rooster-admin-card__meta' ).forEach( ( part ) => part.remove() ); // a title's badge is not its name
		return copy.textContent.replace( /\s+/g, ' ' ).trim();
	}

	function icon( name ) {
		const svg = doc.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
		svg.setAttribute( 'class', 'rooster-admin-ico' );
		svg.setAttribute( 'data-ra-icon', name );
		svg.setAttribute( 'width', '15' );
		svg.setAttribute( 'height', '15' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'focusable', 'false' );
		const use = doc.createElementNS( 'http://www.w3.org/2000/svg', 'use' );
		use.setAttribute( 'href', '#rooster-admin-i-' + name );
		svg.appendChild( use );
		return svg;
	}

	// Compact's info icon: "About <what>", described by the text it stands for; a "Why?" where nothing names it.
	function tipButton( about, describedBy ) {
		const button = doc.createElement( 'button' );
		button.type = 'button';
		button.className = 'rooster-admin-tipbtn is-compact' + ( about ? '' : ' is-why' );
		button.setAttribute( 'aria-expanded', 'false' );
		button.setAttribute( 'aria-describedby', describedBy );
		button.setAttribute( 'data-ra-toggletip', '' );
		button.appendChild( icon( 'info' ) );
		if ( about ) {
			button.setAttribute( 'aria-label', fill( words.about || 'About %s', about ) );
		} else {
			const why = doc.createElement( 'span' );
			why.textContent = words.why || 'Why?';
			button.appendChild( why );
		}
		return button;
	}

	/* ── Compact: the icons in place of the guidance texts. The rules are the stylesheet's (guidance.css): what it hides
	   gets an icon, what it keeps gets none. ── */
	const KEEPS = 'a:not(.rooster-admin-learnmore), button:not(.rooster-admin-foldbtn), input, select, textarea';
	const hiddenHelp = ( help, row ) => ! help.classList.contains( 'is-essential' ) && 'essential' !== row.getAttribute( 'data-ra-role' ) && ! help.querySelector( KEEPS );

	function refresh( scope ) {
		const box = scope && scope.querySelectorAll ? scope : doc;
		box.querySelectorAll( '.rooster-admin-field' ).forEach( ( row ) => {
			if ( row.hasAttribute( 'data-ra-tipped' ) ) {
				return;
			}
			const helps = Array.from( row.children ).filter( ( child ) => child.classList.contains( 'rooster-admin-field__help' ) && hiddenHelp( child, row ) && textOf( child ) );
			const label = row.querySelector( ':scope > .rooster-admin-field__label' );
			if ( ! helps.length || ! label ) {
				return;
			}
			row.setAttribute( 'data-ra-tipped', '' );
			const named = label.querySelector( 'label, span' ) || label;
			if ( 'reference' !== row.getAttribute( 'data-ra-role' ) ) {
				label.appendChild( tipButton( textOf( named ).replace( /\s*\*$/, '' ), helps.map( ( help ) => idOf( help, 'rooster-admin-help' ) ).join( ' ' ) ) );
			}
			helps.forEach( ( help ) =>
				help.querySelectorAll( '.rooster-admin-learnmore' ).forEach( ( link ) => {
					const copy = link.cloneNode( true );
					copy.classList.add( 'is-compact' );
					label.appendChild( copy );
				} )
			);
		} );
		box.querySelectorAll( '.rooster-admin-card__desc:not(.is-essential)' ).forEach( ( desc ) => {
			if ( desc.hasAttribute( 'data-ra-tipped' ) || ! textOf( desc ) ) {
				return;
			}
			desc.setAttribute( 'data-ra-tipped', '' );
			const body = desc.parentElement;
			let title = null;
			if ( body && body.matches( '.rooster-admin-card__body.is-section' ) ) {
				title = body.querySelector( ':scope > .rooster-admin-card__subtitle' );
			} else if ( body && body.matches( '.rooster-admin-card__body' ) && body.parentElement ) {
				title = body.parentElement.querySelector( ':scope > .rooster-admin-card__head > :is(.rooster-admin-card__title, .rooster-admin-pagehead__title)' );
			}
			const button = tipButton( title ? textOf( title ) : '', idOf( desc, 'rooster-admin-desc' ) );
			if ( title ) {
				title.after( button );
			} else {
				desc.before( button );
			}
		} );
	}

	/* ── Guided: the way back at the start of each text Compact folds (the same texts as refresh()'s) ── */
	function foldButton() {
		const button = doc.createElement( 'button' );
		button.type = 'button';
		button.className = 'rooster-admin-foldbtn';
		button.tabIndex = -1;
		button.setAttribute( 'aria-hidden', 'true' );
		button.setAttribute( 'data-ra-tip', ( words.switch || {} ).guided || '' );
		button.appendChild( icon( ICONS.guided ) );
		return button;
	}

	function folds( scope ) {
		const box = scope && scope.querySelectorAll ? scope : doc;
		const texts = [];
		box.querySelectorAll( '.rooster-admin-field:not([data-ra-role="reference"])' ).forEach( ( row ) =>
			Array.from( row.children )
				.filter( ( child ) => child.classList.contains( 'rooster-admin-field__help' ) && hiddenHelp( child, row ) && textOf( child ) )
				.slice( 0, 1 ) // one way back per field, at its first help
				.forEach( ( help ) => texts.push( [ help, 'rooster-admin-help' ] ) )
		);
		box.querySelectorAll( '.rooster-admin-card__desc:not(.is-essential)' ).forEach( ( desc ) => texts.push( [ desc, 'rooster-admin-desc' ] ) );
		box.querySelectorAll( '.rooster-admin-guidance.is-guidance > .rooster-admin-guidance__text' ).forEach( ( text ) => texts.push( [ text, 'rooster-admin-guidance' ] ) );
		texts.forEach( ( [ text, base ] ) => {
			if ( text.hasAttribute( 'data-ra-folds' ) || ! textOf( text ) ) {
				return;
			}
			text.setAttribute( 'data-ra-folds', '' );
			idOf( text, base );
			text.prepend( foldButton() );
		} );
	}

	// Fields and cards a product's script draws later get their icons (Compact) or their way back (Guided), one pass per
	// frame.
	let watcher = null;
	let queued = false;
	function watch( on ) {
		if ( ! on ) {
			if ( watcher ) {
				watcher.disconnect();
			}
			return;
		}
		if ( ! watcher && typeof root.MutationObserver === 'function' ) {
			watcher = new root.MutationObserver( ( records ) => {
				if ( ! queued && records.some( ( record ) => ! bubble || ! bubble.contains( record.target ) ) ) { // the bubble's own text is no new content
					queued = true;
					( root.requestAnimationFrame || root.setTimeout )( () => {
						queued = false;
						if ( isCompact() ) {
							refresh( doc );
						} else {
							folds( doc );
						}
					} );
				}
			} );
		}
		if ( watcher ) {
			watcher.observe( doc.body, { childList: true, subtree: true } );
		}
	}

	/* ── The toggletip: one bubble, shown by hover and focus, pinned by a click ── */
	let bubble = null;
	let shownFor = null;
	let pinned = null;
	const popover = typeof root.HTMLElement === 'function' && 'showPopover' in root.HTMLElement.prototype;

	function bubbleEl() {
		if ( ! bubble ) {
			bubble = doc.createElement( 'div' );
			bubble.className = 'rooster-admin-tipbubble';
			bubble.setAttribute( 'aria-hidden', 'true' );
			if ( popover ) {
				bubble.setAttribute( 'popover', 'manual' );
			} else {
				bubble.hidden = true;
			}
			doc.body.appendChild( bubble );
		}
		return bubble;
	}

	function isOpen() {
		return !! bubble && ( popover ? bubble.matches( ':popover-open' ) : ! bubble.hidden );
	}

	function place( button ) {
		const at = button.getBoundingClientRect();
		const room = doc.documentElement.clientWidth || root.innerWidth;
		const height = root.innerHeight || doc.documentElement.clientHeight;
		const width = bubble.offsetWidth;
		const start = rtl ? at.right - width + 8 : at.left - 8;
		let top = at.bottom + 6;
		if ( top + bubble.offsetHeight > height - 8 && at.top - 6 - bubble.offsetHeight > 8 ) {
			top = at.top - 6 - bubble.offsetHeight; // no room under it: above
		}
		bubble.style.left = Math.round( Math.max( 8, Math.min( start, room - width - 8 ) ) ) + 'px';
		bubble.style.top = Math.round( top ) + 'px';
	}

	function show( button ) {
		const text = ( button.getAttribute( 'aria-describedby' ) || '' )
			.split( /\s+/ )
			.map( ( id ) => doc.getElementById( id ) )
			.filter( Boolean )
			.map( textOf )
			.join( ' ' );
		if ( ! text ) {
			return;
		}
		const el = bubbleEl();
		el.textContent = text;
		if ( popover ) {
			if ( ! el.matches( ':popover-open' ) ) {
				el.showPopover();
			}
		} else {
			el.hidden = false;
		}
		shownFor = button;
		place( button );
	}

	function hide() {
		if ( pinned ) {
			pinned.setAttribute( 'aria-expanded', 'false' );
			pinned = null;
		}
		shownFor = null;
		if ( isOpen() ) {
			if ( popover ) {
				bubble.hidePopover();
			} else {
				bubble.hidden = true;
			}
		}
	}

	const tipOf = ( event ) => ( event.target && event.target.closest ? event.target.closest( '[data-ra-toggletip]' ) : null );
	doc.addEventListener( 'mouseover', ( event ) => {
		const button = tipOf( event );
		if ( button && ! pinned && shownFor !== button ) {
			show( button );
		}
	} );
	doc.addEventListener( 'mouseout', ( event ) => {
		const button = tipOf( event );
		if ( button && ! pinned && shownFor === button && ! button.contains( event.relatedTarget ) ) {
			hide();
		}
	} );
	doc.addEventListener( 'focusin', ( event ) => {
		const button = tipOf( event );
		if ( button && ! pinned ) {
			show( button );
		}
	} );
	doc.addEventListener( 'focusout', ( event ) => {
		const button = tipOf( event );
		if ( button && ! pinned && shownFor === button ) {
			hide();
		}
	} );
	doc.addEventListener( 'click', ( event ) => {
		const fold = event.target && event.target.closest ? event.target.closest( '.rooster-admin-foldbtn' ) : null;
		if ( fold ) {
			event.preventDefault();
			collapse( fold );
			return;
		}
		const button = tipOf( event );
		if ( ! button ) {
			if ( pinned ) {
				hide(); // a click elsewhere closes a pinned tip
			}
			return;
		}
		event.preventDefault();
		if ( isCompact() && button.matches( '.is-compact, .is-why' ) ) {
			expand( button );
			return;
		}
		if ( pinned === button ) {
			hide();
			return;
		}
		if ( pinned ) {
			pinned.setAttribute( 'aria-expanded', 'false' );
		}
		pinned = button;
		button.setAttribute( 'aria-expanded', 'true' );
		show( button );
	} );
	doc.addEventListener( 'keydown', ( event ) => {
		if ( 'Escape' === event.key && isOpen() ) {
			event.preventDefault(); // the first Escape closes the tip, not the dialog it sits in
			hide();
		}
	} );
	const follow = () => {
		if ( shownFor && isOpen() ) {
			place( shownFor );
		}
	};
	root.addEventListener( 'scroll', follow, { capture: true, passive: true } );
	root.addEventListener( 'resize', follow, { passive: true } );

	/* ── The brand bar's switch ── */
	const toggle = doc.querySelector( '[data-ra-guidance]' );
	const labels = words.switch || {};
	let saving = Promise.resolve();
	function level( next ) {
		const compact = 'compact' === next;
		doc.body.classList.toggle( COMPACT, compact );
		hide();
		if ( compact ) {
			refresh( doc );
		} else {
			folds( doc );
		}
		watch( true );
		if ( toggle ) {
			toggle.setAttribute( 'data-ra-guidance', next );
			toggle.setAttribute( 'aria-pressed', compact ? 'true' : 'false' );
			toggle.setAttribute( 'data-ra-tip', labels[ next ] || next );
			const svg = toggle.querySelector( 'svg' );
			const use = toggle.querySelector( 'use' );
			if ( svg && use ) {
				use.setAttribute( 'href', '#rooster-admin-i-' + ICONS[ next ] );
				svg.setAttribute( 'data-ra-icon', ICONS[ next ] );
			}
		}
	}
	// The switch's whole effect: the level, said, saved (one save after another).
	function choose( next ) {
		level( next );
		say( words[ next ] || next );
		const save = kit().prefs && kit().prefs.save;
		if ( save ) {
			saving = saving.then( () => save( 'guidance', next ) ).catch( () => {} ); // the chrome's script announces a failure
		}
	}
	if ( toggle ) {
		toggle.addEventListener( 'click', () => choose( isCompact() ? 'guided' : 'compact' ) );
	}

	// A click on Compact's own button: Guided, the text it stood for kept where the button was (the texts above it open
	// up) and given the focus (the button is gone in Guided).
	function expand( button ) {
		const first = ( button.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( Boolean )[ 0 ];
		const text = first ? doc.getElementById( first ) : null;
		const before = button.getBoundingClientRect().top;
		choose( 'guided' );
		if ( ! text ) {
			return;
		}
		const moved = text.getBoundingClientRect().top - before;
		if ( moved && typeof root.scrollBy === 'function' ) {
			root.scrollBy( 0, moved );
		}
		if ( ! text.hasAttribute( 'tabindex' ) ) {
			text.setAttribute( 'tabindex', '-1' );
		}
		text.focus( { preventScroll: true } );
	}

	// A click on a text's way back: Compact, the text's own icon kept where the button was and given the focus.
	function collapse( fold ) {
		const text = fold.parentElement;
		const before = fold.getBoundingClientRect().top;
		choose( 'compact' );
		const id = text && text.id;
		const tip = id ? Array.from( doc.querySelectorAll( '[data-ra-toggletip]' ) ).find( ( b ) => ( b.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).includes( id ) ) : null;
		if ( ! tip ) {
			return;
		}
		const moved = tip.getBoundingClientRect().top - before;
		if ( moved && typeof root.scrollBy === 'function' ) {
			root.scrollBy( 0, moved );
		}
		tip.focus( { preventScroll: true } );
	}
	if ( isCompact() ) {
		refresh( doc );
	} else {
		folds( doc );
	}
	watch( true );

	const api = { refresh: ( scope ) => ( isCompact() ? refresh( scope ) : folds( scope ) ), level: () => ( isCompact() ? 'compact' : 'guided' ), hide };
	root.roosterAdmin = root.roosterAdmin || {};
	root.roosterAdmin.guidance = api;
} )( typeof window !== 'undefined' ? window : this );
