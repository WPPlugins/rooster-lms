/**
 * The course outline after a lesson is completed on its page (the mark-complete block; FB2, the front-end review of
 * 28 Oct 2026). Plain DOM, unit-tested.
 */

/**
 * Marks a completed item in every course outline on the page (FB2, the front-end review of 28 Oct 2026: the outline
 * agrees with the button and the bar at once): the done class and the "Completed" flag after the title, as the server
 * draws them; an "In progress" flag goes.
 *
 * @param {Document} doc    Document.
 * @param {number}   itemId Item.
 * @param {string}   flag   The flag's word.
 */
export function markOutline( doc, itemId, flag ) {
	doc.querySelectorAll(
		`.rooster-lms-outline__item[data-item="${ Number( itemId ) }"]`
	).forEach( ( li ) => {
		li.classList.add( 'is-done' );
		li.setAttribute( 'data-status', 'completed' );
		if ( li.querySelector( '.rooster-lms-outline__flag.is-completed' ) ) {
			return;
		}
		li.querySelectorAll(
			'.rooster-lms-outline__flag.is-in-progress'
		).forEach( ( old ) => old.remove() );
		const span = doc.createElement( 'span' );
		span.className = 'rooster-lms-outline__flag is-completed';
		span.setAttribute( 'data-status', 'completed' );
		span.textContent = flag;
		const title = li.querySelector( 'a, .rooster-lms-outline__title' );
		if ( title ) {
			title.after( span );
		} else {
			li.appendChild( span );
		}
	} );
}
