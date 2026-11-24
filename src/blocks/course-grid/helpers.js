/**
 * Pure helpers of the catalogue's live controls (view.js): which forms and links of a course grid change its results
 * in place, and the address each one leads to (the same address the plain form or link opens without the script).
 */

/** The catalogue's GET forms: the search, the sort, the filter panel, the dates and places filters. */
export const FORMS =
	'.rooster-lms-archive-search, .rooster-lms-sort, .rooster-lms-catalogue-filters, .rooster-lms-course-grid__s1-filters';

/**
 * Where a link changes the results: the grid / list switch (Prospectus's density switch), the pages, the category pills,
 * the panel ("Reset all"), and Prospectus's resets (.rooster-lms-catalogue-reset: "Clear the search and filters" of
 * its empty result, "Clear" of its search).
 */
export const LINKS =
	'.rooster-lms-view-switch, .rooster-lms-pager, .rooster-lms-facets, .rooster-lms-catalogue-filters, .rooster-lms-catalogue-reset';

/**
 * The sentence filters' form (filtersLayout `sentence`, Display\CatalogueSentence): its action is the catalogue, for
 * pages without the script module; with it, a choice shows its courses here (sentenceUrl()).
 */
export const SENTENCE = '.rooster-lms-sentence';

/**
 * The address of this page with the sentence's choices (its selects; an empty one, "anything", left out) in place of
 * the ones it had, the paging dropped, the page's other arguments kept: the address its form shows the courses at in
 * place. '' when the form is not the sentence.
 *
 * @param {HTMLFormElement} form The form.
 * @param {Location}        loc  The page's location.
 * @return {string} Address, or ''.
 */
export function sentenceUrl( form, loc ) {
	if ( ! form || 'FORM' !== form.tagName || ! form.matches( SENTENCE ) ) {
		return '';
	}
	const url = new URL( loc.href );
	const names = new Set( [ 'rl_page' ] );
	Array.from( form.elements ).forEach( ( el ) => {
		if ( el.name ) {
			names.add( el.name );
		}
	} );
	names.forEach( ( name ) => {
		url.searchParams.delete( name );
		url.searchParams.delete( name + '[]' );
	} );
	for ( const [ key, value ] of new FormData( form ) ) {
		if ( 'string' === typeof value && '' !== value ) {
			url.searchParams.append( key, value );
		}
	}
	url.hash = '';
	return url.href;
}

/**
 * Whether an address is this page with other arguments (the only navigations done in place).
 *
 * @param {URL}      url The address.
 * @param {Location} loc The page's location.
 * @return {boolean} Same page.
 */
export function samePage( url, loc ) {
	return url.origin === loc.origin && url.pathname === loc.pathname;
}

/**
 * The address a catalogue form submits to, or '' when the form is not one of ours or leaves the page.
 * Empty fields are left out ("All", an empty search), like a clean link.
 *
 * @param {HTMLFormElement}  form      The form.
 * @param {HTMLElement|null} submitter The button that submitted it.
 * @param {Location}         loc       The page's location.
 * @return {string} Address, or ''.
 */
export function formUrl( form, submitter, loc ) {
	if (
		! form ||
		'FORM' !== form.tagName ||
		! form.matches( FORMS ) ||
		'get' !== ( form.getAttribute( 'method' ) || 'get' ).toLowerCase()
	) {
		return '';
	}
	const url = new URL( form.getAttribute( 'action' ) || loc.href, loc.href );
	if ( ! samePage( url, loc ) ) {
		return '';
	}
	const params = new URLSearchParams();
	const data = submitter
		? new FormData( form, submitter )
		: new FormData( form );
	for ( const [ key, value ] of data ) {
		if ( 'string' === typeof value && '' !== value ) {
			params.append( key, value );
		}
	}
	url.search = params.toString();
	url.hash = '';
	return url.href;
}

/**
 * The address of a catalogue control's link for a plain left click, or ''.
 *
 * @param {MouseEvent} event The click.
 * @param {Location}   loc   The page's location.
 * @return {string} Address, or ''.
 */
export function linkUrl( event, loc ) {
	if (
		event.defaultPrevented ||
		0 !== event.button ||
		event.metaKey ||
		event.ctrlKey ||
		event.shiftKey ||
		event.altKey
	) {
		return '';
	}
	const link =
		event.target && event.target.closest
			? event.target.closest( 'a[href]' )
			: null;
	if (
		! link ||
		! link.closest( LINKS ) ||
		link.hasAttribute( 'download' ) ||
		( link.target && '_self' !== link.target )
	) {
		return '';
	}
	const url = new URL( link.getAttribute( 'href' ), loc.href );
	return samePage( url, loc ) ? url.href : '';
}

/**
 * The address a control under the pointer or the focus would lead to, for the router to fetch it ahead, or '': a
 * catalogue link's address, or the filter panel's address with that check box or radio button toggled (formUrl(), so
 * the address is the one the change then submits). The box is put back at once; nothing fires.
 *
 * @param {Element|null} target The element under the pointer or focused.
 * @param {Location}     loc    The page's location.
 * @return {string} Address, or ''.
 */
export function intentUrl( target, loc ) {
	if ( ! target || ! target.closest ) {
		return '';
	}
	const link = target.closest( 'a[href]' );
	if ( link ) {
		if (
			! link.closest( LINKS ) ||
			link.hasAttribute( 'download' ) ||
			( link.target && '_self' !== link.target ) ||
			'true' === link.getAttribute( 'aria-disabled' )
		) {
			return '';
		}
		const url = new URL( link.getAttribute( 'href' ), loc.href );
		return samePage( url, loc ) && url.href !== loc.href ? url.href : '';
	}
	const choice = target.closest( 'label' );
	const box =
		target.matches && target.matches( 'input' )
			? target
			: choice && choice.querySelector( 'input' );
	if (
		! box ||
		! box.form ||
		! box.form.matches( '.rooster-lms-catalogue-filters' ) ||
		! box.matches( 'input[type="checkbox"], input[type="radio"]' ) ||
		( 'radio' === box.type && box.checked )
	) {
		return '';
	}
	const was =
		'radio' === box.type
			? Array.from( box.form.elements ).find(
					( el ) =>
						'radio' === el.type &&
						el.name === box.name &&
						el.checked
			  )
			: null;
	box.checked = ! box.checked;
	const href = formUrl( box.form, null, loc );
	box.checked = ! box.checked;
	if ( was ) {
		was.checked = true;
	}
	return href;
}
