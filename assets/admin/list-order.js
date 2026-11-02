/**
 * The Order column of the course, lesson, quiz and certificate-template lists: drag a row by the handle at the end of
 * the row, or move it with the up/down buttons (keyboard), then the new order of the page's rows is saved.
 */
/**
 * @param {Function} $   jQuery.
 * @param {Object}   cfg roosterLmsListOrder (REST URL, nonce, post type, labels).
 */
( function ( $, cfg ) {
	'use strict';
	if ( ! $ || ! cfg ) {
		return;
	}
	const $list = $( 'table.wp-list-table #the-list' );
	if ( ! $list.length ) {
		return;
	}
	const $live = $(
		'<div class="screen-reader-text" role="status" aria-live="polite"></div>'
	).appendTo( document.body );

	function ids() {
		return $list
			.children( 'tr' )
			.map( function () {
				return (
					Number(
						$( this ).find( '.rooster-lms-order' ).data( 'id' )
					) || 0
				);
			} )
			.get()
			.filter( Boolean );
	}

	function refreshButtons() {
		const rows = $list.children( 'tr' );
		rows.each( function ( i ) {
			$( this )
				.find( '.rooster-lms-order__up' )
				.prop( 'disabled', ! cfg.enabled || 0 === i );
			$( this )
				.find( '.rooster-lms-order__down' )
				.prop( 'disabled', ! cfg.enabled || i === rows.length - 1 );
		} );
	}

	function save() {
		$list.attr( 'aria-busy', 'true' );
		$.ajax( {
			url: cfg.restUrl,
			method: 'POST',
			contentType: 'application/json',
			headers: { 'X-WP-Nonce': cfg.nonce },
			data: JSON.stringify( { post_type: cfg.postType, ids: ids() } ),
		} )
			.done( function () {
				$live.text( cfg.i18n.saved );
			} )
			.fail( function () {
				$live.text( cfg.i18n.failed );
				// eslint-disable-next-line no-alert
				window.alert( cfg.i18n.failed );
			} )
			.always( function () {
				$list.removeAttr( 'aria-busy' );
				refreshButtons();
			} );
	}

	if ( ! cfg.enabled ) {
		$list
			.find( '.rooster-lms-order' )
			.attr( 'title', cfg.i18n.disabled )
			.addClass( 'is-disabled' );
		refreshButtons();
		return;
	}

	$list.sortable( {
		items: '> tr',
		handle: '.rooster-lms-order__handle',
		axis: 'y',
		cursor: 'move',
		placeholder: 'rooster-lms-order__placeholder',
		start( e, ui ) {
			ui.placeholder.html(
				'<td colspan="' +
					ui.item.children( 'td, th' ).length +
					'"></td>'
			);
			ui.placeholder.height( ui.item.height() );
		},
		update: save,
	} );

	$list.on( 'click', '.rooster-lms-order button', function () {
		const $btn = $( this );
		const $row = $btn.closest( 'tr' );
		const move = Number( $btn.data( 'move' ) );
		const $to = move < 0 ? $row.prev( 'tr' ) : $row.next( 'tr' );
		if ( ! $to.length ) {
			return;
		}
		if ( move < 0 ) {
			$row.insertBefore( $to );
		} else {
			$row.insertAfter( $to );
		}
		// Keep the keyboard on the same control of the moved row.
		$row.find(
			move < 0 ? '.rooster-lms-order__up' : '.rooster-lms-order__down'
		).trigger( 'focus' );
		save();
	} );

	refreshButtons();
} )( window.jQuery, window.roosterLmsListOrder );
