<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;

defined( 'ABSPATH' ) || exit;

final class Prefs {

	public const PINS = 'pins';

	public const LAYOUT = 'home_layout';

	public const AUDIENCES = 'audiences';

	public const BUILDER = 'builder';

	public const EDITOR = 'editor';

	public const UI_LANGUAGE = 'ui_language';

	public const HINTS = 'hints';

	public const FIELD_SIZES = 'field_sizes';

	public const FIELD_SIZES_MAX = 60;

	public const OUTLINE = 'designer_outline';

	public const QUESTIONS_VIEW = 'questions_view';

	public const HINT_IDS = array( 'lessons_dnd' );

	public const BUILDER_PANE = 'builder_pane';

	public const PORTAL_WIDTH = 'portal_width';

	public const KEYS = array( self::BUILDER, self::EDITOR, self::HINTS, self::UI_LANGUAGE, self::FIELD_SIZES, self::OUTLINE, self::QUESTIONS_VIEW, self::BUILDER_PANE, self::PORTAL_WIDTH );

	public const LEGACY = array( self::PINS, self::LAYOUT, self::AUDIENCES );

	public const RECENT = 'recent';

	public const ANNOUNCEMENTS_SEEN = 'announcements_seen';

	public const SERVER_KEYS = array( self::RECENT, self::ANNOUNCEMENTS_SEEN );

	public const MAX_BYTES = 4096;

	private static array $cache = array();

	public static function all( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		if ( isset( self::$cache[ $user_id ] ) ) {
			return self::$cache[ $user_id ];
		}
		$out = array();
		try {
			foreach ( Db::rows( 'SELECT pref_key, value FROM %i WHERE user_id = %d', Db::table( 'ui_prefs' ), $user_id ) as $row ) {
				$value = json_decode( (string) $row['value'], true );
				if ( null !== $value ) {
					$out[ (string) $row['pref_key'] ] = $value;
				}
			}
		} catch ( DbError $e ) {
			unset( $e );
		}
		self::$cache[ $user_id ] = $out;
		return $out;
	}

	public static function get( int $user_id, string $key, $fallback = null ) {
		return self::all( $user_id )[ $key ] ?? $fallback;
	}

	public static function set( int $user_id, string $key, $value ): bool {
		$json = wp_json_encode( $value );
		if ( $user_id <= 0 || ! self::known( $key ) || ! is_string( $json ) || strlen( $json ) > self::MAX_BYTES ) {
			return false;
		}
		Db::query( 'INSERT INTO %i (user_id, pref_key, value, updated_at) VALUES (%d, %s, %s, %s) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)', Db::table( 'ui_prefs' ), $user_id, $key, $json, Clock::now() );
		if ( isset( self::$cache[ $user_id ] ) ) {
			self::$cache[ $user_id ][ $key ] = json_decode( $json, true );
		}
		return true;
	}

	public static function delete( int $user_id, string $key ): void {
		if ( $user_id <= 0 || ( ! self::known( $key ) && ! in_array( $key, self::LEGACY, true ) ) ) {
			return;
		}
		Db::query( 'DELETE FROM %i WHERE user_id = %d AND pref_key = %s', Db::table( 'ui_prefs' ), $user_id, $key );
		unset( self::$cache[ $user_id ][ $key ] );
	}

	private static function known( string $key ): bool {
		return in_array( $key, self::KEYS, true ) || in_array( $key, self::SERVER_KEYS, true );
	}

	public static function forget(): void {
		self::$cache = array();
	}
}
