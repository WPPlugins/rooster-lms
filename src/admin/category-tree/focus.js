/**
 * Focus management of the category tree screen: after a write the rows re-render (and may move), so the keyboard
 * focus is put back on the control the user pressed (M2 review wporg-1, wporg-4).
 */

/**
 * Puts the focus back on a row's control: the element with `data-action="{action}"` inside the row
 * `[data-category="{id}"]` (or `[data-object="{id}"]`), else its `fallback` (the pressed button went: the first row's
 * Move up is an empty place, a saved order's Save goes), else the row's first link or button, else the root.
 *
 * @param {HTMLElement|null}                                                     root    Container of the rows.
 * @param {{id:number, action:string, fallback?:string, attribute?:string}|null} request What to focus.
 * @return {HTMLElement|null} The focused element.
 */
export function restoreFocus( root, request ) {
	if ( ! root || ! request || ! request.id ) {
		return null;
	}
	const attribute = request.attribute || 'data-category';
	const row = root.querySelector(
		`[${ attribute }="${ Number( request.id ) }"]`
	);
	let target = null;
	if ( row && request.action ) {
		target = row.querySelector( `[data-action="${ request.action }"]` );
		if ( ! target && request.fallback ) {
			target = row.querySelector(
				`[data-action="${ request.fallback }"]`
			);
		}
	}
	if ( ! target && row ) {
		target = row.querySelector( 'a[href], button, select, input' );
	}
	if ( ! target ) {
		target = root;
	}
	if ( target === root && ! root.hasAttribute( 'tabindex' ) ) {
		root.setAttribute( 'tabindex', '-1' );
	}
	target.focus();
	return target;
}
