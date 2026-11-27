/**
 * Rooster LMS account (A5-PLAN 3.1–3.5): the Instructor-mode switch (opens the other mode's dashboard), the phone
 * menu button, the log-out confirmation, the forms that save through REST (settings, announcements) and the custom
 * date range of Analytics. Every link keeps its own target without this script.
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
	root.roosterLmsAccount = api;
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
			root: '/wp-json/rooster-lms/v1/',
			nonce: '',
			saving: 'Saving…',
			saved: 'Saved.',
			failed: 'That did not work. Try again.',
			confirm: 'Are you sure?',
		},
		root.roosterLmsAccountL10n || {}
	);

	/**
	 * The fields of a form as a JSON body: checkboxes are booleans, empty password fields are left out.
	 *
	 * @param {HTMLFormElement} form Form.
	 * @return {Object} Body.
	 */
	function body( form ) {
		const out = {};
		Array.prototype.forEach.call( form.elements, ( el ) => {
			if ( ! el.name || el.disabled ) {
				return;
			}
			if ( el.type === 'checkbox' ) {
				out[ el.name ] = !! el.checked;
			} else if ( el.type === 'password' && el.value === '' ) {
				// Not sent: the server only needs it when the e-mail changes.
			} else if ( el.type !== 'submit' && el.type !== 'button' ) {
				out[ el.name ] = el.value;
			}
		} );
		return out;
	}

	/**
	 * Sets up a form that saves through REST (data-rl-rest = route, data-rl-method).
	 *
	 * @param {HTMLFormElement} form Form.
	 * @return {Object} Controls for tests.
	 */
	function initForm( form ) {
		const msg = form.querySelector( '.rooster-lms-account-page__form-msg' );
		const submit = form.querySelector( '[type="submit"]' );
		const email = form.querySelector( '[data-rl-email]' );
		const extra = form.querySelector(
			'.rooster-lms-account-page__when-email'
		);
		function say( text, ok, outcome ) {
			if ( msg ) {
				msg.textContent = text;
				msg.classList.toggle( 'is-error', ! ok );
				msg.classList.toggle( 'is-ok', !! ok );
				// What happened (the vocabulary of states, rule 2): done, refused or failed; none while it saves.
				if ( outcome ) {
					msg.setAttribute( 'data-state', outcome );
				} else {
					msg.removeAttribute( 'data-state' );
				}
			}
		}
		if ( email && extra ) {
			email.addEventListener( 'input', () => {
				extra.hidden =
					email.value.trim().toLowerCase() ===
					String(
						email.getAttribute( 'data-rl-email' )
					).toLowerCase();
			} );
		}
		function send( event ) {
			if ( event ) {
				event.preventDefault();
			}
			if ( form.hasAttribute( 'data-rl-confirm' ) && ! form.rlAsked ) {
				// FB10, FB11: the form's own question (its consequence) in the site's dialog; the button names the action.
				return root
					.roosterLmsAsk( {
						question:
							form.getAttribute( 'data-rl-confirm' ) ||
							L10N.confirm,
						confirm: submit ? submit.textContent.trim() : '',
						cancel: L10N.cancel,
						tone:
							submit &&
							submit.classList.contains(
								'rooster-lms-button--destructive'
							)
								? 'destructive'
								: '',
					} )
					.then( ( yes ) => {
						if ( ! yes ) {
							return null;
						}
						form.rlAsked = true;
						return send().finally( () => {
							form.rlAsked = false;
						} );
					} );
			}
			if ( submit ) {
				submit.disabled = true;
			}
			say( L10N.saving, true );
			return root
				.fetch( L10N.root + form.getAttribute( 'data-rl-rest' ), {
					method: form.getAttribute( 'data-rl-method' ) || 'POST',
					credentials: 'same-origin',
					headers: {
						Accept: 'application/json',
						'Content-Type': 'application/json',
						'X-WP-Nonce': L10N.nonce,
					},
					body: JSON.stringify( body( form ) ),
				} )
				.then( ( response ) =>
					response
						.json()
						.catch( () => ( {} ) )
						.then( ( data ) => ( { response, data } ) )
				)
				.then( ( { response, data } ) => {
					if ( submit ) {
						submit.disabled = false;
					}
					if ( ! response.ok ) {
						say(
							( data && data.message ) || L10N.failed,
							false,
							'refused'
						);
						return data;
					}
					say( ( data && data.message ) || L10N.saved, true, 'done' );
					if ( form.hasAttribute( 'data-rl-clear' ) ) {
						form.reset();
					}
					if ( form.hasAttribute( 'data-rl-reload' ) ) {
						root.location.reload();
					}
					return data;
				} )
				.catch( () => {
					if ( submit ) {
						submit.disabled = false;
					}
					say( L10N.failed, false, 'failed' );
					return null;
				} );
		}
		form.addEventListener( 'submit', send );
		return { send };
	}

	/**
	 * Sets up one account page: switch, phone menu, log out, forms, date range.
	 *
	 * @param {Element} el The account (data-rl-account-page).
	 * @return {Object} Controls for tests.
	 */
	function initPage( el ) {
		el.classList.add( 'is-js' );
		el.setAttribute( 'data-ready', '' );
		const toggle = el.querySelector(
			'.rooster-lms-account-page__nav-toggle'
		);
		const nav = el.querySelector( '.rooster-lms-account-page__nav' );
		function setOpen( open ) {
			if ( toggle && nav ) {
				nav.classList.toggle( 'is-open', open );
				// On a phone the profile and the mode switch live in the menu too (account.css).
				el.classList.toggle( 'is-menu-open', open );
				toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			}
		}
		if ( toggle && nav ) {
			toggle.addEventListener( 'click', () =>
				setOpen( ! nav.classList.contains( 'is-open' ) )
			);
			nav.addEventListener( 'keydown', ( event ) => {
				if (
					event.key === 'Escape' &&
					nav.classList.contains( 'is-open' )
				) {
					setOpen( false );
					toggle.focus();
				}
			} );
		}
		el.querySelectorAll( '[data-rl-mode-switch]' ).forEach( ( input ) =>
			input.addEventListener( 'change', () =>
				root.location.assign( input.getAttribute( 'data-rl-href' ) )
			)
		);
		const dialog = el.querySelector( 'dialog' );
		if ( dialog ) {
			// The dialog's buttons carry their answer in value (cancel, confirm).
			dialog.addEventListener( 'click', ( event ) => {
				const button =
					event.target && event.target.closest
						? event.target.closest( 'button[value]' )
						: null;
				if ( button && typeof dialog.close === 'function' ) {
					event.preventDefault();
					dialog.close( button.value );
				} else if ( event.target === dialog ) {
					dialog.close( 'cancel' );
				}
			} );
		}
		el.querySelectorAll( '[data-rl-logout]' ).forEach( ( link ) =>
			link.addEventListener( 'click', ( event ) => {
				if ( ! dialog || typeof dialog.showModal !== 'function' ) {
					return;
				}
				event.preventDefault();
				dialog.returnValue = '';
				dialog.showModal();
				dialog.addEventListener(
					'close',
					() => {
						if ( dialog.returnValue === 'confirm' ) {
							root.location.assign( link.getAttribute( 'href' ) );
						} else {
							link.focus();
						}
					},
					{ once: true }
				);
			} )
		);
		el.querySelectorAll( '[data-rl-range]' ).forEach( ( select ) => {
			const form = select.form;
			if ( ! form ) {
				return;
			}
			form.querySelectorAll( 'input[type="date"]' ).forEach( ( input ) =>
				input.addEventListener( 'change', () => {
					select.value = 'custom';
				} )
			);
		} );
		const forms = [];
		el.querySelectorAll( 'form[data-rl-rest]' ).forEach( ( form ) =>
			forms.push( initForm( form ) )
		);
		return { setOpen, forms };
	}

	/**
	 * Sets up every account page of a document (once each).
	 *
	 * @param {Document|Element} scope Where to look.
	 */
	function init( scope ) {
		scope.querySelectorAll( '[data-rl-account-page]' ).forEach( ( el ) => {
			if ( el.hasAttribute( 'data-rl-ready' ) ) {
				return;
			}
			el.setAttribute( 'data-rl-ready', '' );
			el.setAttribute( 'data-ready', '' );
			initPage( el );
		} );
	}

	return { init, initPage, initForm, body, L10N };
} );
