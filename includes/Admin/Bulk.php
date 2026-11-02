<?php

namespace RoosterLMS\Admin;

use RoosterLMS\UI\BulkAction;

defined( 'ABSPATH' ) || exit;

final class Bulk {

	public const ARCHIVE = 'archive';
	public const RESTORE = 'restore';
	public const DELETE  = 'delete';
	public const TRASH   = 'trash';

	public const MAX = 200;

	public static function fields( string $action ): array {
		return array(
			'action'   => $action,
			'_wpnonce' => wp_create_nonce( AdminPost::nonce_action( $action ) ),
		);
	}

	public static function standard( string $view ): array {
		if ( 'archived' === $view ) {
			return array( self::item( self::RESTORE ), self::item( self::DELETE ) );
		}
		if ( 'trash' === $view ) {
			return array( self::item( self::RESTORE ), self::delete_permanently() );
		}
		return array( self::item( self::ARCHIVE ), self::item( self::DELETE ) );
	}

	public static function item( string $op ): BulkAction {
		return match ( $op ) {
			self::RESTORE => new BulkAction( self::RESTORE, __( 'Restore', 'rooster-lms' ) ),
			self::DELETE => new BulkAction( self::DELETE, __( 'Delete', 'rooster-lms' ), 'destructive', __( 'Delete the selected items? Items still in use are not deleted; you can archive them.', 'rooster-lms' ) ),
			self::TRASH => new BulkAction( self::TRASH, __( 'Trash', 'rooster-lms' ) ),
			default => new BulkAction( self::ARCHIVE, __( 'Archive', 'rooster-lms' ) ),
		};
	}

	public static function delete_permanently(): BulkAction {
		return new BulkAction( self::DELETE, __( 'Delete permanently…', 'rooster-lms' ), 'destructive', __( 'Delete the selected items permanently? This cannot be undone. Items still in use are not deleted.', 'rooster-lms' ) );
	}

	public static function read( string $action, string $capability, int $max = self::MAX ): array {
		if ( ! current_user_can( $capability ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the screen's capability constant.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		Request::check_referer( AdminPost::nonce_action( $action ) );
		$op  = Request::posted_key( 'rl_bulk' );
		$ids = Request::posted_id_list( 'rl_ids' );
		$max = max( 1, min( $max, self::MAX ) );
		if ( count( $ids ) > $max ) {
			wp_die(
				/* translators: %s: the most items one bulk action may change. */
				esc_html( sprintf( __( 'Select at most %s items at a time. Nothing was changed.', 'rooster-lms' ), number_format_i18n( $max ) ) ),
				'',
				array(
					'response'  => 400,
					'back_link' => true,
				)
			);
		}
		return array(
			'op'  => $op,
			'ids' => $ids,
		);
	}
}
