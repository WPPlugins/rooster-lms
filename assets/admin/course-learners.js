/**
 * A course's Learners page (CS; Admin\CourseLearners\CourseLearnersPage): the header's "Add learners" and "Import CSV"
 * open their dialog (native <dialog>, modal) instead of following their link (the link shows the same form in the
 * page without this script); Cancel and Escape close it, and the focus goes back to the button.
 *
 * @param {Window}   root    Global object.
 * @param {Function} factory Builds the API.
 */
( function ( root, factory ) {
	const api = factory( root );
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	} else if ( root.document ) {
		if ( root.document.readyState === 'loading' ) {
			root.document.addEventListener( 'DOMContentLoaded', () =>
				api.init( root.document )
			);
		} else {
			api.init( root.document );
		}
	}
} )( typeof window !== 'undefined' ? window : this, function () {
	/**
	 * Wires the openers and the close buttons of a document (once).
	 *
	 * @param {Document} doc Document.
	 */
	function init( doc ) {
		if ( ! doc || doc.documentElement.hasAttribute( 'data-rl-cl-ready' ) ) {
			return;
		}
		doc.documentElement.setAttribute( 'data-rl-cl-ready', '' );
		doc.addEventListener( 'click', ( event ) => {
			const opener = event.target.closest( '[data-rl-cl-open]' );
			if ( opener ) {
				const dialog = doc.getElementById(
					opener.getAttribute( 'data-rl-cl-open' )
				);
				if ( dialog && typeof dialog.showModal === 'function' ) {
					event.preventDefault();
					if ( dialog.open ) {
						dialog.close();
					}
					dialog.rlBack = opener;
					dialog.showModal();
					const first = dialog.querySelector(
						'input:not([type="hidden"]), select, textarea'
					);
					if ( first ) {
						first.focus();
					}
				}
				return;
			}
			const closer = event.target.closest( '[data-rl-cl-close]' );
			if ( closer ) {
				const dialog = closer.closest( 'dialog' );
				if ( dialog ) {
					event.preventDefault();
					dialog.close();
				}
			}
		} );
		doc.addEventListener(
			'close',
			( event ) => {
				const dialog = event.target;
				if ( dialog && dialog.rlBack ) {
					dialog.rlBack.focus();
					dialog.rlBack = null;
				}
			},
			true
		);
	}

	return { init };
} );
