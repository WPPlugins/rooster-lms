<?php

namespace RoosterLMS\UI\Admin;

use RoosterLMS\Admin\Home\Prefs;
use RoosterLMS\Admin\Request;
use RoosterLMS\Data\DbError;

defined( 'ABSPATH' ) || exit;

final class Records {

	public const LAST_ARG = 'rl_record';

	public const LAST = 'last';

	public const MAX_TYPES = 10;

	private const TYPE_PATTERN = '/^[a-z_]{1,20}$/';

	public static function seen( string $type, int $id ): void {
		$user = get_current_user_id();
		if ( $user <= 0 || $id <= 0 || 1 !== preg_match( self::TYPE_PATTERN, $type ) ) {
			return;
		}
		$recent = self::recent( $user );
		if ( ( $recent[ $type ] ?? 0 ) === $id ) {
			return;
		}
		unset( $recent[ $type ] );
		$recent[ $type ] = $id;
		try {
			Prefs::set( $user, Prefs::RECENT, array_slice( $recent, -self::MAX_TYPES, null, true ) );
		} catch ( DbError $e ) {
			unset( $e );
		}
	}

	public static function last( string $type ): int {
		$user = get_current_user_id();
		return $user > 0 ? ( self::recent( $user )[ $type ] ?? 0 ) : 0;
	}

	public static function last_url( string $type, callable $edit_url ): string {
		$id = self::last( $type );
		if ( $id <= 0 ) {
			return '';
		}
		$url = $edit_url( $id );
		return is_string( $url ) && '' !== $url ? remove_query_arg( self::LAST_ARG, $url ) : '';
	}

	public static function open_last( string $type, callable $edit_url ): void {
		if ( self::LAST !== Request::key( self::LAST_ARG ) ) {
			return;
		}
		$url = self::last_url( $type, $edit_url );
		if ( '' === $url ) {
			return;
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ) );
		exit;
	}

	private static function recent( int $user ): array {
		$out = array();
		foreach ( (array) Prefs::get( $user, Prefs::RECENT, array() ) as $type => $id ) {
			if ( is_string( $type ) && 1 === preg_match( self::TYPE_PATTERN, $type ) && is_numeric( $id ) && (int) $id > 0 ) {
				$out[ $type ] = (int) $id;
			}
		}
		return $out;
	}
}
