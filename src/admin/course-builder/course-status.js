/**
 * The course's status on its title's line (the owner, 26 Oct 2026): the page head's badge kept current.
 *
 * @package
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { BADGE_TONES } from '../kit/chrome-kit';

/**
 * The course's status in the page head (BuilderPage::status_badge(), `#rl-cb-status`), kept current: its words and
 * its tone, on the kit's badge (a chrome screen) or the LMS's. False where the page has no such badge (the portal),
 * where the app shows the status in its own tools.
 *
 * @param {string}   status The post status.
 * @param {Document} doc    Document.
 * @return {boolean} Whether the head carries the status.
 */
export function syncStatus( status, doc = document ) {
	const badge = doc && doc.getElementById( 'rl-cb-status' );
	if ( ! badge ) {
		return false;
	}
	const labels = {
		publish: __( 'Published', 'rooster-lms' ),
		draft: __( 'Draft', 'rooster-lms' ),
		pending: __( 'Pending review', 'rooster-lms' ),
		private: __( 'Private', 'rooster-lms' ),
		future: __( 'Scheduled', 'rooster-lms' ),
	};
	const tone =
		{ publish: 'success', pending: 'warning', future: 'info' }[ status ] ||
		'secondary';
	const label = labels[ status ] || status;
	if ( badge.textContent !== label ) {
		badge.textContent = label;
	}
	if ( badge.classList.contains( 'rooster-admin-badge' ) ) {
		[
			'primary',
			'success',
			'warning',
			'destructive',
			'info',
			'mono',
		].forEach( ( t ) => badge.classList.remove( 'is-' + t ) );
		badge.classList.add( 'is-' + ( BADGE_TONES[ tone ] || 'mono' ) );
	} else {
		Array.from( badge.classList )
			.filter(
				( c ) =>
					0 === c.indexOf( 'rooster-lms-badge--' ) &&
					'rooster-lms-badge--sm' !== c
			)
			.forEach( ( c ) => badge.classList.remove( c ) );
		badge.classList.add( 'rooster-lms-badge--' + tone );
	}
	return true;
}
