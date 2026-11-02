/**
 * A question in the site's dialog (the front-end review of 28 Oct 2026, FB10 and FB11: none of the browser's own dialogs
 * on the front end; the question names its consequence): a native <dialog> on the kit's rooster-lms-dialog recipe with
 * the question, an optional line of consequence and two buttons in the site's words. Resolves true on the confirming
 * button, false on Cancel, Escape or a press on the backdrop; the focus returns to the control that asked.
 *
 * One copy for both kinds of script: the classic scripts call window.roosterLmsAsk (handle rooster-lms-ask), the
 * blocks' view modules import src/blocks/shared/ask.js, which bundles this file. The kit's dialog sheet
 * (rooster-lms-ui-dialog) comes with the block or page that asks. A candidate for the theme's own dialog primitive
 * once it has one.
 *
 * ask( { question, details, title, confirm, cancel, tone } ):
 * - question  The sentence asked (required); the dialog's name when there is no title.
 * - details   A second line: what is lost or used (the attempt, the questions left unanswered, the people).
 * - title     A heading above the question (optional).
 * - confirm   The confirming button's words (required: name the action, "Submit 2 answers", "Remove Priya").
 * - cancel    The cancelling button's words.
 * - tone      'destructive' paints the confirming button red and puts the focus on Cancel; else the primary button
 *             takes the focus.
 *
 * @param {Window|undefined} root The window (undefined outside a browser).
 */
( function ( root ) {
	'use strict';

	if ( ! root || ! root.document || root.roosterLmsAsk ) {
		return;
	}

	let seq = 0;

	function el( doc, tag, className, text ) {
		const node = doc.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function button( doc, label, value, variant ) {
		const node = el(
			doc,
			'button',
			'rooster-lms-button wp-element-button rooster-lms-button--' +
				variant,
			label
		);
		node.type = 'button';
		node.value = value;
		node.addEventListener( 'click', () => {
			const dialog = node.closest( 'dialog' );
			if ( dialog ) {
				dialog.close( value );
			}
		} );
		return node;
	}

	function ask( options ) {
		const o = options || {};
		const doc = root.document;
		const opener = doc.activeElement;
		const destructive = o.tone === 'destructive';
		const id = 'rooster-lms-ask-' + ++seq;
		const dialog = el(
			doc,
			'dialog',
			'rooster-lms rooster-lms-dialog rooster-lms-ask' +
				( destructive ? ' is-destructive' : '' )
		);
		dialog.id = id;
		dialog.setAttribute( 'data-rooster-ui', 'rooster-lms/ask' ); // Contract C12.
		const form = el( doc, 'form' );
		form.method = 'dialog';
		const described = [];
		if ( o.title ) {
			const header = el( doc, 'div', 'rooster-lms-dialog__header' );
			const heading = el( doc, 'h2', '', o.title );
			heading.id = id + '-title';
			header.appendChild( heading );
			form.appendChild( header );
		}
		const body = el( doc, 'div', 'rooster-lms-dialog__body' );
		const question = el(
			doc,
			'p',
			'rooster-lms-ask__question',
			o.question || ''
		);
		question.id = id + '-question';
		body.appendChild( question );
		if ( o.details ) {
			const details = el(
				doc,
				'p',
				'rooster-lms-ask__details',
				o.details
			);
			details.id = id + '-details';
			body.appendChild( details );
			described.push( details.id );
		}
		if ( o.title ) {
			dialog.setAttribute( 'aria-labelledby', id + '-title' );
			described.unshift( question.id );
		} else {
			dialog.setAttribute( 'aria-labelledby', question.id );
		}
		if ( described.length ) {
			dialog.setAttribute( 'aria-describedby', described.join( ' ' ) );
		}
		form.appendChild( body );
		const foot = el( doc, 'div', 'rooster-lms-dialog__footer' );
		const cancel = button( doc, o.cancel || '', 'cancel', 'outline' );
		const ok = button(
			doc,
			o.confirm || '',
			'confirm',
			destructive ? 'destructive' : 'primary'
		);
		foot.appendChild( cancel );
		foot.appendChild( ok );
		form.appendChild( foot );
		dialog.appendChild( form );
		doc.body.appendChild( dialog );

		return new Promise( ( resolve ) => {
			// A press on the backdrop (the dialog's own box, outside the form) cancels, as Escape does.
			dialog.addEventListener( 'click', ( event ) => {
				if ( event.target === dialog ) {
					dialog.close( 'cancel' );
				}
			} );
			dialog.addEventListener( 'close', () => {
				const yes = dialog.returnValue === 'confirm';
				dialog.remove();
				if ( opener && opener.isConnected && opener.focus ) {
					opener.focus();
				}
				resolve( yes );
			} );
			dialog.showModal();
			( destructive ? cancel : ok ).focus();
		} );
	}

	root.roosterLmsAsk = ask;

	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = { ask }; // Unit tests.
	}
} )( typeof window !== 'undefined' ? window : undefined );
