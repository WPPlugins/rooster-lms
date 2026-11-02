<?php

namespace RoosterLMS\Admin\Connections;

use RoosterLMS\Admin\Request;

defined( 'ABSPATH' ) || exit;

final class BoxResult {

	public const REFRESH_ARG = 'rooster_lms_refresh';

	public const TTL = 60;

	public static function in_block_editor_save(): bool {
		return Request::has( 'meta-box-loader' );
	}

	public static function keep( int $post_id, string $box, int|string $value ): void {
		$user = get_current_user_id();
		if ( $user <= 0 || $post_id <= 0 || ! self::in_block_editor_save() ) {
			return;
		}
		$held         = get_transient( self::key( $user, $post_id ) );
		$held         = is_array( $held ) ? $held : array();
		$held[ $box ] = $value;
		set_transient( self::key( $user, $post_id ), $held, self::TTL );
	}

	public static function take( int $post_id, string $box ): int|string|null {
		$user = get_current_user_id();
		if ( $user <= 0 || $post_id <= 0 || ! Request::has( self::REFRESH_ARG ) ) {
			return null;
		}
		$held = get_transient( self::key( $user, $post_id ) );
		if ( ! is_array( $held ) || ! array_key_exists( $box, $held ) ) {
			return null;
		}
		$value = $held[ $box ];
		unset( $held[ $box ] );
		if ( array() === $held ) {
			delete_transient( self::key( $user, $post_id ) );
		} else {
			set_transient( self::key( $user, $post_id ), $held, self::TTL );
		}
		return is_int( $value ) || is_string( $value ) ? $value : null;
	}

	private static function key( int $user_id, int $post_id ): string {
		return 'rooster_lms_box_result_' . $user_id . '_' . $post_id;
	}
}
