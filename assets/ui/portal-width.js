/**
 * Owner 2026-10-23: the organisation portal's own width switch. A press turns full width on or off at once and saves
 * it as the user's Portal layout setting (PATCH /me/layout; UI\PortalWidth), the address and nonce on the button.
 *
 * Owner 2026-10-24: the full width measured, not assumed. A full-width portal spans the document's client width (no
 * scrollbar) from the viewport's start edge: its container's offset and that width go into two custom properties the
 * style reads (--rl-full-shift, --rl-full-w; org-portal style.scss). The old calc(50% - 50vw) took a centred column
 * and a scrollbar-free 100vw for granted, and the portal ran past the right edge under a theme's wide layout.
 */
const fit = ( portal ) => {
	if ( ! portal.classList.contains( 'rooster-lms-full-width' ) ) {
		portal.style.removeProperty( '--rl-full-shift' );
		portal.style.removeProperty( '--rl-full-w' );
		return;
	}
	const parent = portal.parentElement;
	if ( ! parent ) {
		return;
	}
	const width = document.documentElement.clientWidth;
	const rect = parent.getBoundingClientRect();
	const style = window.getComputedStyle( parent );
	// The containing block is the parent's content box: its edge, from the viewport's start edge.
	const start =
		'rtl' === window.getComputedStyle( portal ).direction
			? width - ( rect.right - parseFloat( style.paddingRight ) - parseFloat( style.borderRightWidth ) )
			: rect.left + parseFloat( style.paddingLeft ) + parseFloat( style.borderLeftWidth );
	portal.style.setProperty( '--rl-full-shift', `${ -Math.round( start * 100 ) / 100 }px` );
	portal.style.setProperty( '--rl-full-w', `${ width }px` );
};

const fitAll = () => {
	document.querySelectorAll( '.rooster-lms-org-portal.rooster-lms-full-width' ).forEach( fit );
};

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', fitAll );
} else {
	fitAll();
}

let frame = 0;
window.addEventListener( 'resize', () => {
	if ( frame ) {
		return;
	}
	frame = window.requestAnimationFrame( () => {
		frame = 0;
		fitAll();
	} );
} );

document.addEventListener( 'click', ( event ) => {
	const button =
		event.target.closest &&
		event.target.closest( '[data-rl-portal-width]' );
	const portal = button && button.closest( '.rooster-lms-org-portal' );
	if ( ! portal ) {
		return;
	}
	const full = ! portal.classList.contains( 'rooster-lms-full-width' );
	portal.classList.toggle( 'rooster-lms-full-width', full );
	portal.classList.toggle( 'alignfull', full ); // Core's constrained layout leaves .alignfull's margins alone (UI\PortalWidth::merge()).
	fit( portal );
	button.setAttribute( 'aria-pressed', full ? 'true' : 'false' );
	window
		.fetch( button.getAttribute( 'data-rl-rest' ), {
			method: 'PATCH',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': button.getAttribute( 'data-rl-nonce' ) || '',
			},
			body: JSON.stringify( { portal_full: full } ),
		} )
		.catch( () => {} );
} );
