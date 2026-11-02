<?php

namespace RoosterLMS\Core;

defined( 'ABSPATH' ) || exit;

final class PluginFiles {

	private static ?array $plugins = null;

	public static function all(): array {
		if ( null === self::$plugins ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			self::$plugins = (array) get_plugins();
		}
		return self::$plugins;
	}

	public static function installed( string $basename ): bool {
		return isset( self::all()[ $basename ] );
	}

	public static function version( string $basename ): string {
		return (string) ( self::all()[ $basename ]['Version'] ?? '' );
	}

	public static function forget(): void {
		self::$plugins = null;
	}
}
