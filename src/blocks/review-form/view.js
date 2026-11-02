/**
 * The review form (Learn\ReviewForm): R236 POST /courses/{id}/reviews writes or edits the learner's review; the answer's
 * state (pending, approved, rejected) is shown in the status line. Used on the course page and in the account.
 */
import { call, readConfig, say } from '../shared/learn-api';

/**
 * The status notice of a state.
 *
 * @param {string} state pending|approved|rejected.
 * @param {Object} t     Texts.
 * @return {Element} Notice.
 */
function notice( state, t ) {
	const box = document.createElement( 'div' );
	const variant =
		{ approved: 'success', rejected: 'warning' }[ state ] || 'info';
	box.className = 'rooster-lms-notice rooster-lms-notice--' + variant;
	box.setAttribute( 'role', 'status' );
	const p = document.createElement( 'p' );
	p.textContent = t[ state ] || t.pending || '';
	box.appendChild( p );
	return box;
}

function init() {
	document.querySelectorAll( '[data-rl-review]' ).forEach( ( form ) => {
		const cfg = readConfig( form, 'data-rl-review' );
		const t = cfg.i18n || {};
		const msg = form.querySelector( '[data-rl-review-msg]' );
		const status = form.querySelector( '[data-rl-review-status]' );
		form.addEventListener( 'submit', async ( e ) => {
			e.preventDefault();
			const checked = form.querySelector(
				'input[name="rating"]:checked'
			);
			if ( ! checked ) {
				say( msg, t.rating || '' );
				const first = form.querySelector( 'input[name="rating"]' );
				if ( first ) {
					first.focus();
				}
				return;
			}
			const button = form.querySelector( 'button[type="submit"]' );
			if ( button ) {
				button.disabled = true;
			}
			try {
				const res = await call(
					cfg,
					'courses/' + cfg.course + '/reviews',
					{
						method: 'POST',
						json: {
							rating: Number( checked.value ),
							title: ( form.elements.title || {} ).value || '',
							body: ( form.elements.body || {} ).value || '',
						},
					}
				);
				if ( status ) {
					status.textContent = '';
					status.appendChild( notice( res.state, t ) );
				}
				say( msg, t.saved || '' );
				if ( button ) {
					button.textContent = t.update || button.textContent;
				}
			} catch ( err ) {
				say( msg, err.message || t.failed || '' );
			}
			if ( button ) {
				button.disabled = false;
			}
		} );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
