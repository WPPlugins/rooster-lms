/**
 * Rooster LMS "Report a problem" (QR, owner 2026-10-20): a learner's quiz review carries a quiet button under each
 * question and one for the whole attempt ([data-rl-report-open] with data-attempt and data-question, 0 = the
 * attempt). It opens one small dialog: the reason (radio buttons) and an optional message of at most 1,000
 * characters with a counter. Send posts to REST R396 (POST /attempts/{id}/reports, X-WP-Nonce); on success the
 * question's box ([data-rl-report-box]) shows the report's status the server returned and the button goes; a refusal
 * (another open report, the daily limit) is said in the dialog. One delegated listener, so reviews added later (the
 * quiz block's result after a submit) work too. Strings, reasons, REST root and nonce: roosterLmsQuizReport.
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
	root.roosterLmsQuizReport = api;
	api.listen( root.document );
} )( typeof window !== 'undefined' ? window : this, function ( root ) {
	const MAX = 1000;
	let dialog = null;
	let opener = null;
	let listening = false;

	function config() {
		return ( root && root.roosterLmsQuizReportL10n ) || {};
	}

	function text( key, fallback ) {
		const value = config()[ key ];
		return 'string' === typeof value && '' !== value ? value : fallback;
	}

	function el( doc, tag, attrs, content ) {
		const node = doc.createElement( tag );
		Object.keys( attrs || {} ).forEach( ( name ) => {
			node.setAttribute( name, attrs[ name ] );
		} );
		if ( undefined !== content ) {
			node.textContent = content;
		}
		return node;
	}

	/**
	 * Builds the dialog once (text nodes only: no markup from the strings).
	 *
	 * @param {Document} doc Document.
	 * @return {HTMLElement} The dialog.
	 */
	function build( doc ) {
		if ( dialog && dialog.isConnected ) {
			return dialog;
		}
		dialog = el( doc, 'dialog', {
			class: 'rooster-lms rooster-lms-report-dialog',
			'aria-labelledby': 'rooster-lms-report-title',
			'data-rooster-ui': 'rooster-lms/quiz-report/dialog', // In the body: its own marker (contract C12).
		} );
		const form = el( doc, 'form', { method: 'dialog', novalidate: '' } );
		form.appendChild(
			el(
				doc,
				'h2',
				{ id: 'rooster-lms-report-title' },
				text( 'title', 'Report a problem' )
			)
		);
		const set = el( doc, 'fieldset', {
			class: 'rooster-lms-report-dialog__reasons',
		} );
		set.appendChild(
			el( doc, 'legend', {}, text( 'reasonLabel', 'What is wrong?' ) )
		);
		( config().reasons || [] ).forEach( ( reason, i ) => {
			const label = el( doc, 'label', {} );
			const input = el( doc, 'input', {
				type: 'radio',
				name: 'reason',
				value: reason.value,
			} );
			if ( 0 === i ) {
				input.required = true;
			}
			label.appendChild( input );
			label.appendChild( doc.createTextNode( ' ' + reason.label ) );
			set.appendChild( label );
		} );
		form.appendChild( set );
		const area = el( doc, 'textarea', {
			name: 'message',
			id: 'rooster-lms-report-message',
			rows: '4',
			maxlength: String( MAX ),
			dir: 'auto',
			'aria-describedby': 'rooster-lms-report-count',
		} );
		form.appendChild(
			el(
				doc,
				'label',
				{ for: 'rooster-lms-report-message' },
				text( 'messageLabel', 'Message (optional)' )
			)
		);
		form.appendChild( area );
		const count = el( doc, 'p', {
			id: 'rooster-lms-report-count',
			class: 'rooster-lms-report-dialog__count',
			'aria-live': 'polite',
		} );
		form.appendChild( count );
		form.appendChild(
			el( doc, 'p', {
				class: 'rooster-lms-report-dialog__error',
				role: 'alert',
			} )
		);
		const actions = el( doc, 'p', {
			class: 'rooster-lms-report-dialog__actions',
		} );
		// Under the Rooster admin chrome the kit's buttons (roosterAdmin.ui; our plain and outline buttons are both the
		// kit's outline: UI-PLAN Phase 4's tail), ours elsewhere.
		const kit = root && root.roosterAdmin && root.roosterAdmin.ui;
		actions.appendChild(
			el(
				doc,
				'button',
				{
					type: 'submit',
					value: 'cancel',
					class: kit
						? kit.classes.button( 'outline' )
						: 'rooster-lms-button rooster-lms-button--outline',
				},
				text( 'cancel', 'Cancel' )
			)
		);
		actions.appendChild(
			el(
				doc,
				'button',
				{
					type: 'submit',
					value: 'send',
					class: kit
						? kit.classes.button( 'outline' )
						: 'rooster-lms-button',
				},
				text( 'send', 'Send' )
			)
		);
		form.appendChild( actions );
		dialog.appendChild( form );
		area.addEventListener( 'input', () => counter( area, count ) );
		form.addEventListener( 'submit', ( event ) => {
			const submitter = event.submitter;
			if ( submitter && 'cancel' === submitter.value ) {
				return;
			}
			event.preventDefault();
			send( form );
		} );
		dialog.addEventListener( 'close', () => {
			if ( opener && opener.isConnected ) {
				opener.focus();
			}
		} );
		doc.body.appendChild( dialog );
		return dialog;
	}

	function counter( area, out ) {
		const left = MAX - area.value.length;
		out.textContent = text( 'left', '%d characters left' ).replace(
			'%d',
			String( Math.max( 0, left ) )
		);
	}

	function error( form, message ) {
		const out = form.querySelector( '.rooster-lms-report-dialog__error' );
		out.textContent = message || '';
	}

	/**
	 * Opens the dialog for a report button.
	 *
	 * @param {HTMLElement} button [data-rl-report-open].
	 * @return {HTMLElement} The dialog.
	 */
	function open( button ) {
		const doc = button.ownerDocument;
		const box = build( doc );
		opener = button;
		const form = box.querySelector( 'form' );
		form.reset();
		form.removeAttribute( 'aria-busy' );
		error( form, '' );
		counter(
			form.querySelector( 'textarea' ),
			form.querySelector( '.rooster-lms-report-dialog__count' )
		);
		if ( 'function' === typeof box.showModal ) {
			box.showModal();
		} else {
			box.setAttribute( 'open', '' );
		}
		const first = form.querySelector( 'input[name="reason"]' );
		if ( first ) {
			first.focus();
		}
		return box;
	}

	function close() {
		if ( ! dialog ) {
			return;
		}
		if ( 'function' === typeof dialog.close ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
		}
	}

	/**
	 * Posts the report; resolves to true when it was filed.
	 *
	 * @param {HTMLFormElement} form The dialog's form.
	 * @return {Promise<boolean>} Filed.
	 */
	function send( form ) {
		const picked = form.querySelector( 'input[name="reason"]:checked' );
		if ( ! picked ) {
			error( form, text( 'pick', 'Choose what is wrong.' ) );
			return Promise.resolve( false );
		}
		const message = form.querySelector( 'textarea' ).value;
		if ( message.length > MAX ) {
			error( form, text( 'tooLong', 'The message is too long.' ) );
			return Promise.resolve( false );
		}
		const button = opener;
		const attempt = button ? button.getAttribute( 'data-attempt' ) : '';
		const question = button ? button.getAttribute( 'data-question' ) : '0';
		const fetcher = root.fetch;
		if ( ! attempt || 'function' !== typeof fetcher ) {
			error(
				form,
				text( 'failed', 'The report was not sent. Try again.' )
			);
			return Promise.resolve( false );
		}
		form.setAttribute( 'aria-busy', 'true' );
		error( form, '' );
		return fetcher( config().root + 'attempts/' + attempt + '/reports', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config().nonce || '',
			},
			body: JSON.stringify( {
				question: Number( question ) || 0,
				reason: picked.value,
				message,
			} ),
		} )
			.then( ( response ) =>
				response
					.json()
					.catch( () => ( {} ) )
					.then( ( data ) => ( { ok: response.ok, data } ) )
			)
			.then( ( { ok, data } ) => {
				form.removeAttribute( 'aria-busy' );
				if ( ! ok ) {
					error(
						form,
						( data && data.message ) ||
							text(
								'failed',
								'The report was not sent. Try again.'
							)
					);
					return false;
				}
				const box = button.closest( '[data-rl-report-box]' );
				if ( box ) {
					// The server's escaped status markup (ReviewExtras::status_html()).
					box.innerHTML = data.html || '';
					const status = box.querySelector( '[role="status"]' );
					if ( status ) {
						status.setAttribute( 'tabindex', '-1' );
					}
					opener = status || null;
				}
				close();
				return true;
			} )
			.catch( () => {
				form.removeAttribute( 'aria-busy' );
				error(
					form,
					text( 'failed', 'The report was not sent. Try again.' )
				);
				return false;
			} );
	}

	/**
	 * The delegated click listener (once per document).
	 *
	 * @param {Document} doc Document.
	 */
	function listen( doc ) {
		if ( ! doc || listening ) {
			return;
		}
		listening = true;
		doc.addEventListener( 'click', ( event ) => {
			const button =
				event.target &&
				event.target.closest &&
				event.target.closest( '[data-rl-report-open]' );
			if ( button ) {
				event.preventDefault();
				open( button );
			}
		} );
	}

	return {
		listen,
		open,
		send,
		close,
		reset() {
			if ( dialog && dialog.parentNode ) {
				dialog.parentNode.removeChild( dialog );
			}
			dialog = null;
			opener = null;
			listening = false;
		},
	};
} );
