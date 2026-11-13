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
 * - A click on one of Compact's own buttons (an explanation's button here, Guidance::text()'s "Why?") is the brand
 *   bar's switch (0.68.21, the owner: "the end users natural inclination is to click on them and expect to get
 *   something"): Guided, saved, every explanation shown. A tip that is one in both levels (Guidance::tip()) still pins.
 * - The explanation's button stays in Guided (0.89.0, the owner: "When I press the info button... It disappears!!! …
 *   keep the button when the info is displayed so that it folds again the explanations if you click it. Also use the
 *   same symbol that we are using in the explanations - the comment cloud. Use the accent colour of the current main
 *   category."): beside the same title or label, kept in place and focused, aria-expanded while the texts show, its
 *   tip the fold's; a click on it is Compact again. Its icon is the explanations' comment cloud, in the section's
 *   accent (guidance.css). A "Why?" (no title near) is gone in Guided, where its text stands in its place.
 * - One button for a title (0.90.2, the owner, 12 Nov 2026: "I also noticed that you have the comment icons under the
 *   title - it has to be beside it!"; the audit that followed found a row of the same icon after one title wherever a
 *   card body held several descriptions): a card's descriptions share the one button after its title, which names them
 *   all (aria-describedby, in the page's order; Compact's tip joins their words). A description that stands under a
 *   subtitle of its own in the body has its button beside that subtitle instead.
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

	// The explanation's button beside what it explains: "About <what>", described by the text it stands for; a "Why?"
	// where nothing names it. The explanations' own icon (the comment cloud), in the section's accent (0.89.0).
	function tipButton( about, describedBy ) {
		const button = doc.createElement( 'button' );
		button.type = 'button';
		button.className = 'rooster-admin-tipbtn is-compact' + ( about ? '' : ' is-why' );
		button.setAttribute( 'aria-expanded', isCompact() ? 'false' : 'true' );
		button.setAttribute( 'aria-describedby', describedBy );
		button.setAttribute( 'data-ra-toggletip', '' );
		if ( ! isCompact() ) {
			button.setAttribute( 'data-ra-tip', ( words.switch || {} ).guided || '' );
		}
		button.appendChild( icon( ICONS.guided ) );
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
	const KEEPS = 'a:not(.rooster-admin-learnmore), button, input, select, textarea';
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
		// A description's button stands beside the words it explains, one button for a title (0.90.2). The title: the
		// subtitle the description stands under in its body (the descriptions straight after a subtitle are that
		// subtitle's; one a script has not given its words yet names nothing), else its section's subtitle, else its
		// card's title or the page's h1. A title that has its button gets no second one: the description joins it, the
		// button's texts named in the page's order, and a text that has left the card no longer named.
		box.querySelectorAll( '.rooster-admin-card__desc:not(.is-essential)' ).forEach( ( desc ) => {
			if ( desc.hasAttribute( 'data-ra-tipped' ) || ! textOf( desc ) ) {
				return;
			}
			desc.setAttribute( 'data-ra-tipped', '' );
			const body = desc.parentElement;
			let title = null;
			if ( body && body.matches( '.rooster-admin-card__body' ) ) {
				let above = desc.previousElementSibling;
				while ( above && above.matches( '.rooster-admin-card__desc, .rooster-admin-tipbtn' ) ) {
					above = above.previousElementSibling;
				}
				if ( above && above.matches( '.rooster-admin-card__subtitle' ) && textOf( above ) ) {
					title = above;
				} else if ( body.matches( '.is-section' ) ) {
					title = body.querySelector( ':scope > .rooster-admin-card__subtitle' );
				} else if ( body.parentElement ) {
					title = body.parentElement.querySelector( ':scope > .rooster-admin-card__head > :is(.rooster-admin-card__title, .rooster-admin-pagehead__title)' );
				}
			}
			const id = idOf( desc, 'rooster-admin-desc' );
			const has = title ? title.nextElementSibling : null;
			if ( has && has.matches( '.rooster-admin-tipbtn.is-compact:not(.is-why)' ) ) {
				const ids = ( has.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).concat( id );
				has.setAttribute(
					'aria-describedby',
					Array.from( ( body.parentElement || body ).querySelectorAll( '.rooster-admin-card__desc' ), ( text ) => text.id )
						.filter( ( one ) => one && ids.includes( one ) )
						.join( ' ' )
				);
				return;
			}
			const button = tipButton( title ? textOf( title ) : '', id );
			if ( title ) {
				title.after( button );
			} else {
				desc.before( button );
			}
		} );
	}

	// The explanations' buttons beside what they explain, in both levels (0.89.0, the owner: "keep the button when the
	// info is displayed so that it folds again the explanations if you click it"). Each button says whether its text is
	// shown (aria-expanded), and in Guided its tip is the fold's. No second button inside the texts (0.89.3, the owner:
	// "you add an additional icon in the text. This is too much"): the 0.68.22 way back at each text's start is gone, and
	// with it the first line's 22 px room; the level is the whole application's, so any of these buttons folds them all.
	function pass( scope ) {
		refresh( scope );
		sync( scope );
	}

	function sync( scope ) {
		const box = scope && scope.querySelectorAll ? scope : doc;
		const compact = isCompact();
		const fold = ( words.switch || {} ).guided || '';
		box.querySelectorAll( '.rooster-admin-tipbtn.is-compact' ).forEach( ( button ) => {
			button.setAttribute( 'aria-expanded', compact ? 'false' : 'true' );
			if ( compact ) {
				button.removeAttribute( 'data-ra-tip' );
			} else {
				button.setAttribute( 'data-ra-tip', fold );
			}
		} );
	}

	// Fields and cards a product's script draws later get their buttons (and in Guided their way back), one pass per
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
						pass( doc );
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

	// An explanation's button shows its text in the bubble only while the text is folded (Compact): in Guided the text is
	// on the page, and the button's own tip says it folds them.
	const tipOf = ( event ) => {
		const button = event.target && event.target.closest ? event.target.closest( '[data-ra-toggletip]' ) : null;
		return button && ( isCompact() || ! button.matches( '.is-compact' ) ) ? button : null;
	};
	const toggleOf = ( event ) => ( event.target && event.target.closest ? event.target.closest( '.rooster-admin-tipbtn.is-compact' ) : null );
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
		const own = toggleOf( event );
		if ( own && ! isCompact() ) {
			event.preventDefault();
			collapse( own ); // Guided: the button that opened the texts folds them again (0.89.0)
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
		pass( doc );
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

	// Keep an element where it was on screen after the texts above it opened or folded.
	function keepPlace( el, before ) {
		const moved = el.getBoundingClientRect().top - before;
		if ( moved && typeof root.scrollBy === 'function' ) {
			root.scrollBy( 0, moved );
		}
	}

	// A click on an explanation's button in Compact: Guided, saved. The button stays where it was, now its text's way
	// back, and keeps the focus (0.89.0); a "Why?" (no title near: Guided shows the text in its place) gives the focus to
	// the text it stood for, kept where the button was.
	function expand( button ) {
		const first = ( button.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( Boolean )[ 0 ];
		const text = first ? doc.getElementById( first ) : null;
		const before = button.getBoundingClientRect().top;
		choose( 'guided' );
		if ( ! button.matches( '.is-why' ) && button.isConnected ) {
			keepPlace( button, before );
			button.focus( { preventScroll: true } );
			return;
		}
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

	// A click on a way back, the explanation's button beside a title or a label, or the fold at a text's start: Compact,
	// saved, the explanation's button kept where the clicked one was and given the focus.
	function collapse( fold ) {
		if ( fold.matches( '.rooster-admin-tipbtn.is-compact' ) ) {
			const at = fold.getBoundingClientRect().top;
			choose( 'compact' );
			keepPlace( fold, at );
			fold.focus( { preventScroll: true } );
			return;
		}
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
	pass( doc );
	watch( true );

	const api = { refresh: ( scope ) => pass( scope ), level: () => ( isCompact() ? 'compact' : 'guided' ), hide };
	root.roosterAdmin = root.roosterAdmin || {};
	root.roosterAdmin.guidance = api;
} )( typeof window !== 'undefined' ? window : this );
