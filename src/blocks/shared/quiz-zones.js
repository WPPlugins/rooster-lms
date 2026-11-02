/**
 * QT S17 (QT-PLAN §5 N8): the Hotspot's clicks in a quiz or feedback form (store rooster-lms/quiz-zones, imported
 * by the quiz store). A click on the image marks a point (one question with one right area: the point moves; with
 * several: up to the form's maximum); a click on a mark removes it; "Remove the marks" clears them. The points go to
 * the question's hidden field as "x,y;x,y" (0..1 of the image), which the quiz store's buildAnswers() reads; choosing
 * an area from the list (radios) clears the marks, and a click clears the radios, so one answer stands. The image's
 * areas never reach the browser. Markup: Blocks\ZoneMarkup::hotspot().
 */
import { store, getElement } from '@wordpress/interactivity';
import { formatPoints, parsePoints, round4 } from './zone-geometry';

/**
 * The parts of a Hotspot from any element inside it.
 *
 * @param {Element} el Element.
 * @return {{root: Element, input: HTMLInputElement, marks: Element}|null} Parts.
 */
function partsOf( el ) {
	const root = el && el.closest ? el.closest( '.rooster-lms-zones' ) : null;
	if ( ! root ) {
		return null;
	}
	const input = root.querySelector( '.rooster-lms-zones__points' );
	const marks = root.querySelector( '.rooster-lms-zones__marks' );
	return input && marks ? { root, input, marks } : null;
}

/**
 * Draws the marks of the points.
 *
 * @param {Element}                       marks  The marks layer.
 * @param {Array<{x: number, y: number}>} points Points.
 */
function draw( marks, points ) {
	marks.textContent = '';
	points.forEach( ( p, i ) => {
		const mark = document.createElement( 'span' );
		mark.className = 'rooster-lms-zones__mark';
		mark.style.left = `${ p.x * 100 }%`;
		mark.style.top = `${ p.y * 100 }%`;
		mark.dataset.index = String( i );
		marks.appendChild( mark );
	} );
}

/**
 * Stores the points in the field (its input event saves the quiz draft) and draws them.
 *
 * @param {Object}                        parts  partsOf().
 * @param {Array<{x: number, y: number}>} points Points.
 */
function save( parts, points ) {
	parts.input.value = formatPoints( points );
	parts.input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	draw( parts.marks, points );
}

/**
 * Draws the marks of every Hotspot of a form from its field (after the quiz store puts a saved draft back).
 *
 * @param {Element} form The answer form.
 */
export function redrawZones( form ) {
	for ( const input of form && form.querySelectorAll
		? form.querySelectorAll( '.rooster-lms-zones__points' )
		: [] ) {
		const parts = partsOf( input );
		if ( parts ) {
			draw( parts.marks, parsePoints( parts.input.value ) );
		}
	}
}

store( 'rooster-lms/quiz-zones', {
	actions: {
		point( event ) {
			const { ref } = getElement();
			const parts = partsOf( ref );
			if ( ! parts || parts.input.disabled ) {
				return;
			}
			let points = parsePoints( parts.input.value );
			const target = event.target;
			if (
				target &&
				target.classList &&
				target.classList.contains( 'rooster-lms-zones__mark' )
			) {
				points.splice( Number( target.dataset.index ), 1 );
				save( parts, points );
				return;
			}
			const image = ref.querySelector( 'img' ) || ref;
			const box = image.getBoundingClientRect();
			if ( ! box.width || ! box.height ) {
				return;
			}
			const x = ( event.clientX - box.left ) / box.width;
			const y = ( event.clientY - box.top ) / box.height;
			if ( x < 0 || x > 1 || y < 0 || y > 1 ) {
				return;
			}
			const p = { x: round4( x ), y: round4( y ) };
			if ( parts.root.dataset.multi === '1' ) {
				const max = parseInt( parts.root.dataset.max, 10 ) || 30;
				if ( points.length >= max ) {
					return;
				}
				points.push( p );
			} else {
				points = [ p ];
				for ( const radio of parts.root.querySelectorAll(
					'input[type="radio"]'
				) ) {
					radio.checked = false;
				}
			}
			save( parts, points );
		},
		clear() {
			const { ref } = getElement();
			const parts = partsOf( ref );
			if ( parts ) {
				save( parts, [] );
			}
		},
		pick( event ) {
			// One right area: an area chosen from the list replaces the marks.
			const parts = partsOf( event.target );
			if (
				parts &&
				parts.root.dataset.multi !== '1' &&
				event.target.type === 'radio' &&
				event.target.checked
			) {
				save( parts, [] );
			}
		},
	},
	callbacks: {
		hotspot() {
			const { ref } = getElement();
			const parts = partsOf( ref );
			if ( parts ) {
				draw( parts.marks, parsePoints( parts.input.value ) );
			}
		},
	},
} );
