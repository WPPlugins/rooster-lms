/**
 * Media pickers of the person editor (photo, files): "Choose" opens the media library (wp.media, an image library for
 * the photo), the choice fills the hidden attachment ID and the preview; "Remove" empties them. Without wp.media (no
 * upload_files) the buttons stay inert and the stored value is kept.
 */
import { __ } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

/**
 * Shows an attachment in a field: its ID, a thumbnail (image) or its file name (file), the Remove button.
 *
 * @param {Element}     field      The [data-rl-media] element.
 * @param {Object|null} attachment The attachment's JSON (id, url, filename, sizes), null to empty the field.
 */
export function fill( field, attachment ) {
	const id = field.querySelector( '[data-rl-media-id]' );
	const preview = field.querySelector( '[data-rl-media-preview]' );
	const remove = field.querySelector( '[data-rl-media-remove]' );
	if ( id ) {
		id.value = attachment ? String( attachment.id ) : '0';
	}
	if ( preview ) {
		preview.textContent = '';
		if ( attachment && field.dataset.rlMedia === 'image' ) {
			const size =
				( attachment.sizes &&
					( attachment.sizes.thumbnail ||
						attachment.sizes.medium ) ) ||
				attachment;
			const img = document.createElement( 'img' );
			img.src = size.url;
			img.alt = '';
			img.className = 'rooster-lms-person-editor__photo';
			preview.appendChild( img );
		} else if ( attachment ) {
			preview.textContent =
				attachment.filename ||
				attachment.title ||
				String( attachment.id );
		}
	}
	if ( remove ) {
		remove.hidden = ! attachment;
	}
}

/**
 * Sets up the media fields of a root (delegated: rows added later work too).
 *
 * @param {Document|Element} root     Root.
 * @param {Object}           wp       The wp global (wp.media).
 * @param {Function}         announce Announcer.
 */
export function initMedia( root, wp = window.wp, announce = speak ) {
	root.addEventListener( 'click', ( event ) => {
		const target =
			event.target instanceof window.Element ? event.target : null;
		const choose = target && target.closest( '[data-rl-media-choose]' );
		const remove = target && target.closest( '[data-rl-media-remove]' );
		const field =
			( choose || remove ) &&
			( choose || remove ).closest( '[data-rl-media]' );
		if ( ! field ) {
			return;
		}
		event.preventDefault();
		if ( remove ) {
			fill( field, null );
			announce( __( 'Removed.', 'rooster-lms' ) );
			if ( field.querySelector( '[data-rl-media-choose]' ) ) {
				field.querySelector( '[data-rl-media-choose]' ).focus();
			}
			return;
		}
		if ( ! wp || typeof wp.media !== 'function' ) {
			announce(
				__(
					'The media library is not available to you.',
					'rooster-lms'
				)
			);
			return;
		}
		const frame = wp.media( {
			title: field.dataset.rlMediaTitle || __( 'Choose', 'rooster-lms' ),
			button: {
				text:
					field.dataset.rlMediaButton ||
					__( 'Use this', 'rooster-lms' ),
			},
			library: field.dataset.rlMedia === 'image' ? { type: 'image' } : {},
			multiple: false,
		} );
		frame.on( 'select', () => {
			const chosen = frame.state().get( 'selection' ).first();
			if ( chosen ) {
				fill( field, chosen.toJSON() );
				announce( __( 'Chosen.', 'rooster-lms' ) );
			}
			choose.focus();
		} );
		frame.open();
	} );
}
