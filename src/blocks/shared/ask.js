/**
 * The view modules' way to the site's question dialog (assets/ui/ask.js, bundled here so a module needs no classic
 * script on its page): resolves true when the person confirms. See that file for the options.
 */
import '../../../assets/ui/ask.js';

/**
 * Asks a question in the site's dialog.
 *
 * @param {Object} options {question, details, title, confirm, cancel, tone}.
 * @return {Promise<boolean>} Whether the person confirmed.
 */
export function ask( options ) {
	return window.roosterLmsAsk( options );
}

/**
 * Asks before a button's action: the button's words confirm (FB11: the button names the action), red for a delete.
 *
 * @param {string}           question The question (its consequence in it).
 * @param {HTMLElement|null} button   The button that asked.
 * @param {string}           cancel   The cancelling words.
 * @return {Promise<boolean>} Whether the person confirmed.
 */
export function askAbout( question, button, cancel ) {
	const destructive =
		!! button &&
		( ( button.dataset && button.dataset.op === 'delete' ) ||
			button.classList.contains( 'rooster-lms-button--destructive' ) );
	return ask( {
		question,
		confirm: button ? button.textContent.trim() : '',
		cancel,
		tone: destructive ? 'destructive' : '',
	} );
}
