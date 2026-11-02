<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Home\Chrome;
use RoosterLMS\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class NoticeFilter {

	public const HOOKS = array( 'admin_notices', 'all_admin_notices', 'network_admin_notices', 'user_admin_notices' );

	public const MODES = array( 'off', 'ours', 'all' );

	private const ROOSTER = array( 'rooster-lms', 'rooster-lms-pro', 'rooster-lti', 'rooster-lrs' );

	public function register(): void {
		add_action( 'in_admin_header', array( $this, 'filter' ), PHP_INT_MAX );
	}

	public function filter(): void {
		$mode = (string) Settings::get( 'quiet_notices' );
		if ( 'all' !== $mode && ( 'ours' !== $mode || ! Chrome::is_ours() ) ) {
			return;
		}
		self::remove_foreign();
	}

	public static function remove_foreign(): int {
		global $wp_filter;
		$kept    = self::kept_roots();
		$removed = 0;
		foreach ( self::HOOKS as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $entry ) {
					$file = self::file_of( $entry['function'] ?? null );
					if ( null === $file || self::kept( $file, $kept ) ) {
						continue;
					}
					remove_action( $hook, $entry['function'], (int) $priority );
					++$removed;
				}
			}
		}
		return $removed;
	}

	private static function kept_roots(): array {
		$sets = array(
			'ours'   => array( ROOSTER_LMS_DIR ),
			'themes' => array( get_template_directory(), get_stylesheet_directory() ),
			'core'   => array( ABSPATH ),
		);
		$out  = array();
		foreach ( $sets as $name => $roots ) {
			$out[ $name ] = array();
			foreach ( $roots as $root ) {
				$out[ $name ][] = self::normal( $root );
				$real           = realpath( $root );
				if ( false !== $real ) {
					$out[ $name ][] = self::normal( $real );
				}
			}
			$out[ $name ] = array_values( array_unique( $out[ $name ] ) );
		}
		return $out;
	}

	private static function kept( string $file, array $kept ): bool {
		$path = self::normal( $file );
		if ( self::under( $path, $kept['ours'] ) ) {
			return true;
		}
		$base = wp_normalize_path( plugin_basename( $file ) );
		if ( trim( wp_normalize_path( $file ), '/' ) !== trim( $base, '/' ) ) {
			return in_array( strtok( $base, '/' ), self::ROOSTER, true );
		}
		return ! self::under( $path, $kept['themes'] ) && self::under( $path, $kept['core'] );
	}

	private static function file_of( $callback ): ?string {
		try {
			if ( $callback instanceof \Closure || ( is_string( $callback ) && ! str_contains( $callback, '::' ) && function_exists( $callback ) ) ) {
				$reflection = new \ReflectionFunction( $callback );
			} elseif ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$reflection = new \ReflectionMethod( $callback );
			} elseif ( is_array( $callback ) && 2 === count( $callback ) && is_string( $callback[1] ) && ( is_object( $callback[0] ) || is_string( $callback[0] ) ) ) {
				$reflection = new \ReflectionMethod( $callback[0], $callback[1] );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$reflection = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				return null;
			}
		} catch ( \ReflectionException $e ) {
			unset( $e );
			return null;
		}
		$file = $reflection->getFileName();
		return false === $file ? null : $file;
	}

	private static function under( string $file, array $roots ): bool {
		foreach ( $roots as $root ) {
			if ( str_starts_with( $file, rtrim( $root, '/' ) . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function normal( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		return 'Windows' === PHP_OS_FAMILY ? strtolower( $path ) : $path;
	}
}
