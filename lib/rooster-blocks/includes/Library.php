<?php

namespace Rooster\Blocks;

defined( 'ABSPATH' ) || exit;

final class Library {

	public const VERSION = '1.0.3';

	private static string $dir = '';

	private static string $url = '';

	public static function load( string $dir, string $url = '' ): void {
		if ( '' !== self::$dir ) {
			return;
		}
		self::$dir = rtrim( str_replace( '\\', '/', $dir ), '/' );
		self::$url = rtrim( $url, '/' );
		spl_autoload_register( array( self::class, 'autoload' ) );
	}

	public static function autoload( string $class_name ): void {
		if ( ! str_starts_with( $class_name, __NAMESPACE__ . '\\' ) || '' === self::$dir ) {
			return;
		}
		$path = str_replace( '\\', '/', substr( $class_name, strlen( __NAMESPACE__ ) + 1 ) );
		if ( 1 !== preg_match( '/^[A-Za-z]+(\/[A-Za-z]+)?$/', $path ) ) {
			return;
		}
		$file = self::$dir . '/includes/' . $path . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}

	public static function dir(): string {
		return self::$dir;
	}

	public static function url(): string {
		return self::$url;
	}
}
