<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Prefs {

	public const META = 'rooster_admin_prefs';

	public const PINS = 'pins';

	public const LAYOUT = 'layout';

	public const AUDIENCES = 'audiences';

	public const HINTS = 'hints';

	public const WELCOMED = 'welcomed';

	public const THEME = 'theme';

	public const PANELS = 'panels';

	public const PANEL_STATE = 'panel_state';

	public const WINDOWS = 'windows';

	public const WINDOW_LAYOUTS = array( 'docked', 'floating', 'folded' );

	public const MAX_WINDOWS = 12;

	public const TEXT_SIZES = 'text_sizes';

	public const TEXT_SIZE_LEVELS = array(
		1 => 80,
		2 => 90,
		3 => 100,
		4 => 110,
		5 => 125,
	);

	public const PANEL_LAYOUTS = array( 'left', 'right', 'floating', 'folded' );

	public const BOARDS = 'boards';

	public const GUIDANCE = 'guidance';

	public const TABLES = 'tables';

	public const THEMES = array( 'light', 'dark', 'auto' );

	public const GUIDANCE_LEVELS = array( 'guided', 'compact' );

	public const KEYS = array(
		self::PINS      => true,
		self::LAYOUT    => true,
		self::AUDIENCES => true,
		self::HINTS     => false,
		self::WELCOMED  => true,
		self::THEME     => false,
		self::PANELS    => true,
		self::BOARDS    => true,
		self::GUIDANCE  => false,
		self::TABLES    => true,
		self::PANEL_STATE => true,
		self::TEXT_SIZES  => true,
		self::WINDOWS     => true,
	);

	public const MAX_BYTES = 4096;

	public const LIMITS = array(
		self::PANEL_STATE => 8192,
		self::TEXT_SIZES  => 8192,
		self::WINDOWS     => 8192,
		self::BOARDS      => 16384,
		self::TABLES => 8192,
	);

	public static function clean_panel( $value ): ?array {
		return self::clean_place( $value, array( 'left', 'right', 'floating' ), 'right' );
	}

	public static function clean_window( $value ): ?array {
		return self::clean_place( $value, array( 'docked', 'floating' ), 'docked' );
	}

	public static function clean_windows( $value ): ?array {
		if ( ! is_array( $value ) || ! is_array( $value['o'] ?? null ) || count( $value['o'] ) > self::MAX_WINDOWS || ( isset( $value['s'] ) && ! is_array( $value['s'] ) ) ) {
			return null;
		}
		$order = array();
		foreach ( $value['o'] as $key ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,39}$/', $key ) || in_array( $key, $order, true ) ) {
				return null;
			}
			$order[] = $key;
		}
		$states = array();
		foreach ( $order as $key ) {
			$state = isset( $value['s'][ $key ] ) ? self::clean_window( $value['s'][ $key ] ) : null;
			if ( null !== $state ) {
				$states[ $key ] = $state;
			}
		}
		return array(
			'o' => $order,
			's' => $states,
		);
	}

	private static function clean_place( $value, array $shown, string $fallback ): ?array {
		if ( ! is_array( $value ) || ! in_array( $value['layout'] ?? '', array_merge( $shown, array( 'folded' ) ), true ) ) {
			return null;
		}
		$int    = static fn( $v, int $min, int $max ): ?int => is_numeric( $v ) && (float) $v >= $min && (float) $v <= $max ? (int) round( (float) $v ) : null;
		$layout = (string) $value['layout'];
		$x      = $int( $value['x'] ?? null, 0, 10000 );
		$y      = $int( $value['y'] ?? null, 0, 10000 );
		return array(
			'layout' => $layout,
			'last'   => in_array( $value['last'] ?? '', $shown, true ) ? (string) $value['last'] : ( 'folded' === $layout ? $fallback : $layout ),
			'x'      => null !== $x && null !== $y ? $x : null,
			'y'      => null !== $x && null !== $y ? $y : null,
			'w'      => $int( $value['w'] ?? null, 200, 2000 ),
			'h'      => $int( $value['h'] ?? null, 80, 3000 ),
			'min'    => ! empty( $value['min'] ),
		);
	}

	private static array $cache = array();

	public static function all( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		if ( ! isset( self::$cache[ $user_id ] ) ) {
			$row                      = get_user_meta( $user_id, self::META, true );
			self::$cache[ $user_id ] = is_array( $row ) ? $row : array();
		}
		return self::$cache[ $user_id ];
	}

	public static function get( int $user_id, string $key, ?string $product = null, $fallback = null ) {
		$row = self::all( $user_id );
		if ( ! empty( self::KEYS[ $key ] ) ) {
			return $row[ $key ][ (string) $product ] ?? $fallback;
		}
		return $row[ $key ] ?? $fallback;
	}

	public static function set( int $user_id, string $key, $value, ?string $product = null ): bool {
		if ( $user_id <= 0 || ! isset( self::KEYS[ $key ] ) ) {
			return false;
		}
		$per = self::KEYS[ $key ];
		if ( $per && ( null === $product || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,39}$/', $product ) ) ) {
			return false;
		}
		$json = wp_json_encode( $value );
		if ( ! is_string( $json ) || strlen( $json ) > ( self::LIMITS[ $key ] ?? self::MAX_BYTES ) ) {
			return false;
		}
		$row = self::all( $user_id );
		if ( null === $value ) {
			if ( $per ) {
				unset( $row[ $key ][ $product ] );
				if ( isset( $row[ $key ] ) && array() === $row[ $key ] ) {
					unset( $row[ $key ] );
				}
			} else {
				unset( $row[ $key ] );
			}
		} elseif ( $per ) {
			$row[ $key ]             = is_array( $row[ $key ] ?? null ) ? $row[ $key ] : array();
			$row[ $key ][ $product ] = $value;
		} else {
			$row[ $key ] = $value;
		}
		if ( array() === $row ) {
			delete_user_meta( $user_id, self::META );
		} else {
			update_user_meta( $user_id, self::META, $row );
		}
		self::$cache[ $user_id ] = $row;
		return true;
	}

	public static function migrate( int $user_id, string $product, array $old_ids, callable $map ): array {
		$pins = array_values( array_filter( (array) self::get( $user_id, self::PINS, $product, array() ), 'is_string' ) );
		if ( $user_id <= 0 || array() === $old_ids ) {
			return $pins;
		}
		$registry = Library::registry();
		$visible  = null !== $registry ? $registry->visible( $product ) : null;
		foreach ( $old_ids as $old ) {
			$new = is_string( $old ) ? (string) $map( $old ) : '';
			if ( '' === $new || in_array( $new, $pins, true ) || count( $pins ) >= Chrome::MAX_PINS ) {
				continue;
			}
			if ( null !== $visible && ( ! isset( $visible[ $new ] ) || ! $visible[ $new ]['available'] || ! $visible[ $new ]['pin'] ) ) {
				continue;
			}
			$pins[] = $new;
		}
		self::set( $user_id, self::PINS, $pins, $product );
		return $pins;
	}

	public static function forget(): void {
		self::$cache = array();
	}

	public static function theme( int $user_id ): string {
		$theme = self::get( $user_id, self::THEME, null, 'light' );
		return is_string( $theme ) && in_array( $theme, self::THEMES, true ) ? $theme : 'light';
	}

	public static function guidance( int $user_id ): string {
		$level = self::get( $user_id, self::GUIDANCE, null, 'guided' );
		return is_string( $level ) && in_array( $level, self::GUIDANCE_LEVELS, true ) ? $level : 'guided';
	}
}
