/**
 * The repeaters of the person editor (links ≤ 12, files): "Add" clones the `<template data-rl-template>` row with a
 * fresh key (the `__key__` of its names), focuses its first control and announces it; at the maximum the button is
 * disabled. Rows the server printed keep their keys; PHP reads the posted rows in document order.
 */
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

let counter = 0;

/**
 * A key no row of the page uses yet.
 *
 * @return {string} Key.
 */
export function freshKey() {
	counter++;
	return 'n' + Date.now().toString( 36 ) + counter;
}

/**
 * A row made from a template's markup with a key.
 *
 * @param {HTMLTemplateElement} template Template.
 * @param {string}              key      Row key.
 * @return {Element|null} Row.
 */
export function rowFrom( template, key ) {
	const html = template.innerHTML.split( '__key__' ).join( key );
	const holder = document.createElement( 'tbody' );
	holder.innerHTML = html.trim();
	return holder.querySelector( 'tr' );
}

/**
 * Sets up one repeater.
 *
 * @param {Element}  repeater The [data-rl-repeater] element.
 * @param {Function} announce Announcer.
 * @return {Object|null} Controls (tests).
 */
export function initRepeater( repeater, announce = speak ) {
	const body = repeater.querySelector( '[data-rl-rows]' );
	const template = repeater.querySelector( 'template[data-rl-template]' );
	const add = repeater.querySelector( '[data-rl-add]' );
	if ( ! body || ! template || ! add || repeater.dataset.rlReady ) {
		return null;
	}
	repeater.dataset.rlReady = '1';
	const max = Number( repeater.dataset.rlMax ) || 0;
	const count = () =>
		body.querySelectorAll( ':scope > tr[data-rl-row]' ).length;
	const sync = () => {
		add.disabled = max > 0 && count() >= max;
	};
	add.addEventListener( 'click', () => {
		if ( max > 0 && count() >= max ) {
			/* translators: %d: most rows. */
			announce( sprintf( __( 'At most %d.', 'rooster-lms' ), max ) );
			return;
		}
		const row = rowFrom( template, freshKey() );
		if ( ! row ) {
			return;
		}
		body.appendChild( row );
		const first = row.querySelector( 'input:not([type="hidden"]), select' );
		if ( first ) {
			first.focus();
		}
		announce( __( 'Row added.', 'rooster-lms' ) );
		sync();
	} );
	new window.MutationObserver( sync ).observe( body, { childList: true } );
	sync();
	return { body, add, count };
}

/**
 * Sets up every repeater of a root.
 *
 * @param {Document|Element} root     Root.
 * @param {Function}         announce Announcer.
 * @return {number} Repeaters set up.
 */
export function initRepeaters( root, announce = speak ) {
	let n = 0;
	root.querySelectorAll( '[data-rl-repeater]' ).forEach( ( repeater ) => {
		if ( initRepeater( repeater, announce ) ) {
			n++;
		}
	} );
	return n;
}
