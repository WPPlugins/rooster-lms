/**
 * Rooster LMS course page sections (W2 mad): the wishlist hearts on course cards (R245 / R246), the coming-soon
 * waitlist (R241 / R242: one click for members, an e-mail address for guests) and the countdowns. Settings come from
 * window.roosterLmsCoursePage ({root, nonce, l10n}). Every widget reads right without this script: the countdown's
 * date and time left are printed by the server; the heart and the waitlist button do nothing without it.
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
	root.roosterLmsCoursePage = Object.assign(
		root.roosterLmsCoursePage || {},
		{ api }
	);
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
	/**
	 * The settings printed by the server.
	 *
	 * @return {{root: string, nonce: string, l10n: Object}} Settings.
	 */
	function settings() {
		const s = ( root && root.roosterLmsCoursePage ) || {};
		return {
			root: s.root || '/wp-json/rooster-lms/v1/',
			nonce: s.nonce || '',
			l10n: Object.assign(
				{
					saved: 'Saved to your courses.',
					removed: 'Removed from your saved courses.',
					error: 'That did not work. Try again.',
					joined: 'You are on the waitlist. We will e-mail you when the course opens.',
					left: 'You left the waitlist.',
					confirm:
						'Check your e-mail: open the link we sent to confirm.',
					badEmail: 'Enter a valid e-mail address.',
					tooMany: 'Too many requests. Try again later.',
					loginFirst: 'Log in to save courses.',
				},
				s.l10n || {}
			),
		};
	}

	/**
	 * Time left until a moment: whole days, hours, minutes and seconds (zeros once it passed).
	 *
	 * @param {number} untilMs Moment (ms since the epoch).
	 * @param {number} nowMs   Now (ms).
	 * @return {{d: number, h: number, m: number, s: number, done: boolean}} Parts.
	 */
	function remaining( untilMs, nowMs ) {
		const left = Math.max( 0, Math.floor( ( untilMs - nowMs ) / 1000 ) );
		return {
			d: Math.floor( left / 86400 ),
			h: Math.floor( ( left % 86400 ) / 3600 ),
			m: Math.floor( ( left % 3600 ) / 60 ),
			s: left % 60,
			done: left === 0,
		};
	}

	/**
	 * Two digits.
	 *
	 * @param {number} n Number.
	 * @return {string} Padded.
	 */
	function pad( n ) {
		return n < 10 ? '0' + n : String( n );
	}

	/**
	 * A REST request of ours.
	 *
	 * @param {string} method HTTP method.
	 * @param {string} path   Path below rooster-lms/v1/.
	 * @param {Object} body   JSON body (or null).
	 * @return {Promise<{status: number, data: Object}>} Response.
	 */
	function request( method, path, body ) {
		const s = settings();
		const headers = { Accept: 'application/json' };
		if ( s.nonce ) {
			headers[ 'X-WP-Nonce' ] = s.nonce;
		}
		if ( body ) {
			headers[ 'Content-Type' ] = 'application/json';
		}
		return root
			.fetch( s.root + path, {
				method,
				headers,
				credentials: 'same-origin',
				body: body ? JSON.stringify( body ) : undefined,
			} )
			.then( ( response ) =>
				response
					.json()
					.catch( () => ( {} ) )
					.then( ( data ) => ( { status: response.status, data } ) )
			);
	}

	/**
	 * A short polite announcement next to an element (an existing status region, else a visually hidden one).
	 *
	 * @param {Element} el   Element.
	 * @param {string}  text Text.
	 */
	function announce( el, text ) {
		let region =
			el.querySelector( '[role="status"]' ) ||
			( el.parentNode &&
				el.parentNode.querySelector( '.rooster-lms-heart-status' ) );
		if ( ! region && el.ownerDocument ) {
			region = el.ownerDocument.createElement( 'span' );
			region.className = 'screen-reader-text rooster-lms-heart-status';
			region.setAttribute( 'role', 'status' );
			el.insertAdjacentElement( 'afterend', region );
		}
		if ( region ) {
			region.textContent = text;
		}
	}

	/**
	 * Shows a course as saved or not on every heart of the page and on the course page's labels ("Add to
	 * favourites" / "See your favourites").
	 *
	 * @param {Document} doc    Document.
	 * @param {string}   course Course ID.
	 * @param {boolean}  saved  Whether saved.
	 */
	function paintSaved( doc, course, saved ) {
		doc.querySelectorAll( '[data-rl-wishlist]' ).forEach( ( heart ) => {
			if ( heart.getAttribute( 'data-rl-wishlist' ) === course ) {
				heart.setAttribute( 'aria-pressed', saved ? 'true' : 'false' );
			}
		} );
		doc.querySelectorAll( '[data-rl-wishlist-wrap]' ).forEach( ( wrap ) => {
			if ( wrap.getAttribute( 'data-rl-wishlist-wrap' ) !== course ) {
				return;
			}
			wrap.classList.toggle( 'is-saved', saved );
			wrap.querySelectorAll( '[data-rl-when]' ).forEach( ( el ) => {
				el.hidden =
					el.getAttribute( 'data-rl-when' ) !==
					( saved ? 'saved' : 'unsaved' );
			} );
		} );
	}

	/**
	 * A wishlist heart (owner 2026-10-19, Rooster One's pattern): the new state shows at once, the request follows,
	 * and the page goes back as it was when the save fails. The course page's "Add to favourites" label and the
	 * catalogue cards' words (data-rl-wishlist-toggle) click it; paintSaved() swaps the words.
	 *
	 * @param {Element} button The heart (data-rl-wishlist = course ID).
	 */
	function initHeart( button ) {
		const doc = button.ownerDocument;
		const wrap = button.closest( '[data-rl-wishlist-wrap]' );
		// The course page's "Add to favourites"; the catalogue cards' "Add to wishlist" / "Remove from wishlist" (CAT2).
		( wrap
			? wrap.querySelectorAll(
					'[data-rl-when="unsaved"], [data-rl-wishlist-toggle]'
			  )
			: []
		).forEach( ( label ) =>
			label.addEventListener( 'click', () => button.click() )
		);
		button.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			event.stopPropagation();
			const s = settings();
			if ( ! s.nonce ) {
				announce( button, s.l10n.loginFirst );
				return;
			}
			if ( button.getAttribute( 'aria-busy' ) === 'true' ) {
				return;
			}
			const course = button.getAttribute( 'data-rl-wishlist' );
			const saved = button.getAttribute( 'aria-pressed' ) === 'true';
			paintSaved( doc, course, ! saved );
			button.setAttribute( 'aria-busy', 'true' );
			request( saved ? 'DELETE' : 'PUT', 'me/wishlist/' + course, null )
				.then( ( result ) => {
					if ( result.status >= 200 && result.status < 300 ) {
						announce(
							button,
							saved ? s.l10n.removed : s.l10n.saved
						);
						return;
					}
					paintSaved( doc, course, saved );
					announce( button, s.l10n.error );
				} )
				.catch( () => {
					paintSaved( doc, course, saved );
					announce( button, s.l10n.error );
				} )
				.finally( () => button.removeAttribute( 'aria-busy' ) );
		} );
	}

	/**
	 * The course tabs (owner 2026-10-19): the links already work without this (CSS :target); here a click switches
	 * without moving the page, the address keeps the tab (#curriculum), and the ARIA tab pattern holds: aria-selected,
	 * one tab in the tab order, arrow keys, Home and End.
	 *
	 * @param {Element} el The tabs (data-rl-tabs).
	 */
	function initTabs( el ) {
		const tabs = Array.from(
			el.querySelectorAll(
				':scope > .rooster-lms-course-tabs__nav > [role="tab"]'
			)
		);
		if ( ! tabs.length ) {
			return;
		}
		const panel = ( tab ) =>
			el.querySelector( '#' + tab.getAttribute( 'aria-controls' ) );
		function show( tab, focus ) {
			tabs.forEach( ( t ) => {
				const on = t === tab;
				t.classList.toggle( 'is-active', on );
				t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				t.setAttribute( 'tabindex', on ? '0' : '-1' );
				const p = panel( t );
				if ( p ) {
					p.classList.toggle( 'is-active', on );
				}
			} );
			if ( focus ) {
				tab.focus();
			}
		}
		tabs.forEach( ( tab, i ) => {
			tab.addEventListener( 'click', ( e ) => {
				e.preventDefault();
				show( tab, false );
				if ( root.history && root.history.replaceState ) {
					root.history.replaceState(
						null,
						'',
						'#' + tab.getAttribute( 'aria-controls' )
					);
				}
			} );
			tab.addEventListener( 'keydown', ( e ) => {
				const last = tabs.length - 1;
				const to = {
					ArrowRight: i === last ? 0 : i + 1,
					ArrowLeft: i === 0 ? last : i - 1,
					Home: 0,
					End: last,
				}[ e.key ];
				if ( to !== undefined ) {
					e.preventDefault();
					show( tabs[ to ], true );
				}
			} );
		} );
		const hash = ( root.location && root.location.hash ) || '';
		const wanted = tabs.find(
			( t ) => '#' + t.getAttribute( 'aria-controls' ) === hash
		);
		show( wanted || tabs[ 0 ], false );
		el.classList.add( 'is-ready' );
		el.setAttribute( 'data-ready', '' );
	}

	/**
	 * Share: the device's share sheet, else the address copied (and said).
	 *
	 * @param {Element} button The button (data-rl-share = the course address).
	 */
	function initShare( button ) {
		button.addEventListener( 'click', () => {
			const url = button.getAttribute( 'data-rl-share' );
			const title = button.getAttribute( 'data-rl-share-title' ) || '';
			const nav = root.navigator || {};
			if ( typeof nav.share === 'function' ) {
				nav.share( { title, url } ).catch( () => {} );
				return;
			}
			const done = () => announce( button, settings().l10n.copied );
			if ( nav.clipboard && nav.clipboard.writeText ) {
				nav.clipboard.writeText( url ).then( done, () => {} );
			}
		} );
	}

	/**
	 * The waitlist: a member's toggle button, a guest's e-mail form.
	 *
	 * @param {Element} el The widget (data-rl-waitlist = course ID).
	 */
	function initWaitlist( el ) {
		const course = el.getAttribute( 'data-rl-waitlist' );
		const status = el.querySelector( '[role="status"]' );
		const say = ( text ) => {
			if ( status ) {
				status.textContent = text;
			}
		};
		const toggle = el.querySelector( '.rooster-lms-waitlist__toggle' );
		if ( toggle ) {
			toggle.addEventListener( 'click', () => {
				const s = settings();
				const joined = toggle.getAttribute( 'aria-pressed' ) === 'true';
				toggle.disabled = true;
				request(
					joined ? 'DELETE' : 'POST',
					'courses/' + course + '/waitlist',
					joined ? null : {}
				)
					.then( ( result ) => {
						if ( result.status >= 200 && result.status < 300 ) {
							toggle.setAttribute(
								'aria-pressed',
								joined ? 'false' : 'true'
							);
							toggle.textContent = toggle.getAttribute(
								joined ? 'data-join' : 'data-leave'
							);
							say( joined ? s.l10n.left : s.l10n.joined );
						} else {
							say(
								result.status === 429
									? s.l10n.tooMany
									: s.l10n.error
							);
						}
					} )
					.catch( () => say( s.l10n.error ) )
					.finally( () => {
						toggle.disabled = false;
					} );
			} );
		}
		const form = el.querySelector( 'form' );
		if ( form ) {
			form.addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				const s = settings();
				const input = form.querySelector( 'input[type="email"]' );
				const email = input ? input.value.trim() : '';
				if ( ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( email ) ) {
					say( s.l10n.badEmail );
					if ( input ) {
						input.setAttribute( 'aria-invalid', 'true' );
						input.focus();
					}
					return;
				}
				if ( input ) {
					input.removeAttribute( 'aria-invalid' );
				}
				const submit = form.querySelector( 'button' );
				if ( submit ) {
					submit.disabled = true;
				}
				request( 'POST', 'courses/' + course + '/waitlist', {
					email,
				} )
					.then( ( result ) => {
						if ( result.status >= 200 && result.status < 300 ) {
							say( s.l10n.confirm );
							form.reset();
						} else {
							say(
								result.status === 429
									? s.l10n.tooMany
									: s.l10n.error
							);
						}
					} )
					.catch( () => say( s.l10n.error ) )
					.finally( () => {
						if ( submit ) {
							submit.disabled = false;
						}
					} );
			} );
		}
	}

	/**
	 * A countdown: updates its four values every second; at zero it shows its "Now open." line.
	 *
	 * @param {Element} el The countdown (data-until = ms).
	 */
	function initCountdown( el ) {
		const until = parseInt( el.getAttribute( 'data-until' ), 10 );
		if ( ! until ) {
			return;
		}
		const cells = {};
		el.querySelectorAll( '[data-unit]' ).forEach( ( cell ) => {
			cells[ cell.getAttribute( 'data-unit' ) ] = cell;
		} );
		let timer = null;
		const tick = () => {
			const left = remaining( until, Date.now() );
			[ 'd', 'h', 'm', 's' ].forEach( ( key ) => {
				if ( cells[ key ] ) {
					cells[ key ].textContent = pad( left[ key ] );
				}
			} );
			if ( left.done ) {
				el.setAttribute( 'data-done', 'true' );
				const done = el.querySelector( '.rooster-lms-countdown__done' );
				if ( done ) {
					done.hidden = false;
				}
				if ( timer ) {
					root.clearInterval( timer );
				}
			}
		};
		tick();
		if ( el.getAttribute( 'data-done' ) !== 'true' ) {
			timer = root.setInterval( tick, 1000 );
		}
	}

	/**
	 * Starts every widget below a node once.
	 *
	 * @param {ParentNode} scope Node.
	 */
	function init( scope ) {
		if ( ! scope || ! scope.querySelectorAll ) {
			return;
		}
		[
			[ '[data-rl-wishlist]', initHeart ],
			[ '[data-rl-waitlist]', initWaitlist ],
			[ '[data-rl-countdown]', initCountdown ],
			[ '[data-rl-tabs]', initTabs ],
			[ '[data-rl-share]', initShare ],
		].forEach( ( [ selector, start ] ) => {
			scope.querySelectorAll( selector ).forEach( ( el ) => {
				if ( el.hasAttribute( 'data-rl-ready' ) ) {
					return;
				}
				el.setAttribute( 'data-rl-ready', '' );
				el.setAttribute( 'data-ready', '' );
				start( el );
			} );
		} );
	}

	return { init, remaining, pad, settings };
} );
