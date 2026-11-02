/**
 * Keeps the searchable combobox (assets/ui/select.js) of a select that the Interactivity API renders.
 *
 * select.js upgrades every select of the server markup before the Interactivity API hydrates: it hides the native
 * select and puts its combobox (a div) right after it. A row of a data-wp-each list is hydrated from the list's
 * template, which has no combobox: Preact keeps the select element (with its "upgraded" flag and hidden class) and
 * removes the div it does not know. The select then stays hidden and nothing shows in its place, and select.js
 * never upgrades it again (it is flagged). keepCombo() puts the controller's own combobox back (same popup, same
 * listeners), or upgrades a select that has none yet.
 */

/**
 * Restores or creates the combobox of a select.
 *
 * @param {HTMLSelectElement|null} select The select.
 * @param {Object|undefined}       lib    The select.js API (window.roosterLmsSelect).
 * @return {string} 'kept', 'restored', 'enhanced' or 'none'.
 */
export function keepCombo( select, lib ) {
	if ( ! select || ! select.isConnected || select.tagName !== 'SELECT' ) {
		return 'none';
	}
	const combo = select.roosterLmsCombo;
	if ( combo && combo.wrap ) {
		if ( select.nextElementSibling === combo.wrap ) {
			return 'kept';
		}
		select.after( combo.wrap );
		if ( typeof combo.refresh === 'function' ) {
			combo.refresh();
		}
		return 'restored';
	}
	if ( ! lib || typeof lib.enhance !== 'function' ) {
		return 'none';
	}
	// Flagged by a script run whose controller is gone: clear the flag so that the select can be upgraded again.
	if ( select.dataset.rlCombo === '1' ) {
		delete select.dataset.rlCombo;
		select.classList.remove( 'rooster-lms-combo__native' );
		select.removeAttribute( 'tabindex' );
		select.removeAttribute( 'aria-hidden' );
	}
	return lib.enhance( select ) ? 'enhanced' : 'none';
}
