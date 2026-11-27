/**
 * Front-end script module of the enrol form (L5, 23 Nov 2026). The server prints the final form (FE-F5); this only
 * attaches behaviour, and holds no words of its own (they are the form's data-rl-* attributes, in the site's
 * language). Without it the form posts to its page and the server answers on the fields.
 *
 * - The course: «To pay» and the button's words (free or paid) follow the chosen option (its data-price, data-free).
 * - A link to the form on this page with data-course="<course ID or slug>" chooses that course first.
 * - FB9: a field left empty, an address that is not one, the terms unticked: the site's words under the field,
 *   aria-invalid, the focus on the first; nothing is sent.
 * - FB12: the button says at once that it is working (aria-busy) and a second press does nothing while the next page
 *   loads; a page restored from the back-forward cache is ready again.
 * - The answer's argument (?rl_enrol=) leaves the address once its words are on the page.
 * - What happened is said to a look's own script (the block fixes' second round, 27 Nov 2026), as bubbling events on
 *   the block's root (.rooster-lms-enrol-form), nothing personal in them: rooster-lms:enrol:sent {course, free} as
 *   the form leaves for the server (its answer is the next page), rooster-lms:enrol:refused {fields} when a field
 *   stops it here (the names of the fields refused). A refusal the server prints is in the page's markup
 *   (aria-invalid), not announced: a listener added after this script would miss an event at load.
 */
const FORMS = 'form[data-rl-enrol]';
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

function select( form ) {
	return form.querySelector( 'select[name="course"]' );
}

function follow( form ) {
	const list = select( form );
	const option = list ? list.options[ list.selectedIndex ] : null;
	if ( ! option ) {
		return;
	}
	const amount = form.querySelector( '[data-rl-amount]' );
	if ( amount ) {
		amount.textContent = option.getAttribute( 'data-price' ) || '';
	}
	form.setAttribute(
		'data-free',
		option.getAttribute( 'data-free' ) === '1' ? '1' : '0'
	);
}

function words( form, field ) {
	if ( field.type === 'checkbox' ) {
		return field.required && ! field.checked
			? form.getAttribute( 'data-rl-terms' ) || ''
			: '';
	}
	const value = String( field.value || '' ).trim();
	if ( field.required && value === '' ) {
		return form.getAttribute( 'data-rl-required' ) || '';
	}
	if ( field.type === 'email' && value !== '' && ! EMAIL.test( value ) ) {
		return form.getAttribute( 'data-rl-email' ) || '';
	}
	return '';
}

function mark( form, field, text ) {
	const box = form.querySelector( '[data-rl-error="' + field.name + '"]' );
	if ( box ) {
		box.textContent = text;
		box.hidden = text === '';
	}
	if ( text ) {
		field.setAttribute( 'aria-invalid', 'true' );
	} else {
		field.removeAttribute( 'aria-invalid' );
	}
}

function fields( form ) {
	return Array.from(
		form.querySelectorAll( 'select[name="course"], input[name]' )
	).filter(
		( field ) =>
			field.type !== 'hidden' &&
			! field.closest( '.rooster-lms-enrol-form__hp' ) &&
			form.querySelector( '[data-rl-error="' + field.name + '"]' )
	);
}

function check( form ) {
	let first = null;
	fields( form ).forEach( ( field ) => {
		const text = words( form, field );
		mark( form, field, text );
		if ( text && ! first ) {
			first = field;
		}
	} );
	return first;
}

function pick( form, wanted ) {
	const list = select( form );
	const value = String( wanted || '' )
		.trim()
		.toLowerCase();
	if ( ! list || value === '' ) {
		return;
	}
	const option = Array.from( list.options ).find(
		( item ) =>
			! item.disabled &&
			( item.value === value ||
				( item.getAttribute( 'data-slug' ) || '' ) === value )
	);
	if ( option ) {
		list.value = option.value;
		follow( form );
		mark( form, list, '' );
	}
}

function announce( form, name, detail ) {
	( form.closest( '.rooster-lms-enrol-form' ) || form ).dispatchEvent(
		new window.CustomEvent( name, { bubbles: true, detail } )
	);
}

function bind( form ) {
	const list = select( form );
	if ( list ) {
		list.addEventListener( 'change', () => follow( form ) );
	}
	// A browser that kept the choice from an earlier visit (a reload) gets that course's price and words.
	follow( form );
	// A refused field is cleared as soon as it holds an answer.
	form.addEventListener( 'input', ( event ) => {
		const field = event.target;
		if ( field && field.getAttribute( 'aria-invalid' ) === 'true' ) {
			mark( form, field, words( form, field ) );
		}
	} );
	form.addEventListener( 'change', ( event ) => {
		const field = event.target;
		if ( field && field.getAttribute( 'aria-invalid' ) === 'true' ) {
			mark( form, field, words( form, field ) );
		}
	} );
	form.addEventListener( 'submit', ( event ) => {
		if ( form.getAttribute( 'aria-busy' ) === 'true' ) {
			event.preventDefault();
			return;
		}
		const first = check( form );
		if ( first ) {
			event.preventDefault();
			first.focus();
			announce( form, 'rooster-lms:enrol:refused', {
				fields: fields( form )
					.filter(
						( field ) =>
							field.getAttribute( 'aria-invalid' ) === 'true'
					)
					.map( ( field ) => field.name ),
			} );
			return;
		}
		const course = form.querySelector( '[name="course"]' );
		announce( form, 'rooster-lms:enrol:sent', {
			course: course ? Number( course.value ) || 0 : 0,
			free: form.getAttribute( 'data-free' ) === '1',
		} );
		form.setAttribute( 'aria-busy', 'true' );
		const button = form.querySelector( 'button[type="submit"]' );
		if ( button ) {
			button.setAttribute( 'aria-busy', 'true' );
		}
	} );
}

const forms = Array.from( document.querySelectorAll( FORMS ) );
forms.forEach( bind );

// A link to a form on this page that names a course (data-course) chooses it; the link then goes on to the form.
document.addEventListener( 'click', ( event ) => {
	const link =
		event.target && event.target.closest
			? event.target.closest( 'a[data-course]' )
			: null;
	if ( ! link || forms.length === 0 ) {
		return;
	}
	const href = link.getAttribute( 'href' ) || '';
	if ( href.charAt( 0 ) !== '#' ) {
		return;
	}
	let target = null;
	try {
		target = href.length > 1 ? document.querySelector( href ) : null;
	} catch ( e ) {
		target = null;
	}
	let form = null;
	if ( target ) {
		form = target.matches( FORMS ) ? target : target.querySelector( FORMS );
	}
	pick( form || forms[ 0 ], link.getAttribute( 'data-course' ) );
} );

window.addEventListener( 'pageshow', ( event ) => {
	if ( ! event.persisted ) {
		return;
	}
	forms.forEach( ( form ) => {
		form.removeAttribute( 'aria-busy' );
		const button = form.querySelector( 'button[type="submit"]' );
		if ( button ) {
			button.removeAttribute( 'aria-busy' );
		}
		follow( form );
	} );
} );

if ( window.URL && window.history && window.history.replaceState ) {
	const url = new window.URL( window.location.href );
	if ( url.searchParams.has( 'rl_enrol' ) ) {
		url.searchParams.delete( 'rl_enrol' );
		window.history.replaceState( window.history.state, '', url.href );
	}
}
