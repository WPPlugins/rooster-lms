<?php

namespace RoosterLMS\Live;

defined( 'ABSPATH' ) || exit;

final class RecordingStore {

	public const FOLDER = 'rooster-lms-protected/recordings';

	public const TYPES = array(
		'mp4'  => 'video/mp4',
		'm4v'  => 'video/mp4',
		'webm' => 'video/webm',
		'mp3'  => 'audio/mpeg',
		'm4a'  => 'audio/mp4',
		'ogg'  => 'audio/ogg',
	);

	public static function dir(): string {
		$uploads = wp_upload_dir( null, false );
		return untrailingslashit( (string) $uploads['basedir'] ) . '/' . self::FOLDER;
	}

	public static function ensure(): bool {
		$dir  = self::dir();
		$root = dirname( $dir );
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$rules = "# Rooster LMS: protected files are served only through the site's access-checked route.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";
		foreach ( array(
			$root . '/.htaccess'  => $rules,
			$root . '/index.html' => '',
			$dir . '/index.html'  => '',
		) as $file => $content ) {
			if ( ! file_exists( $file ) ) {
				\RoosterLMS\Core\Files::put( $file, $content );
			}
		}
		return file_exists( $root . '/.htaccess' ) && file_exists( $dir . '/index.html' );
	}

	public static function nginx_rule(): string {
		$uploads = wp_upload_dir( null, false );
		$path    = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
		return 'location ^~ ' . untrailingslashit( $path ) . '/' . dirname( self::FOLDER ) . '/ { deny all; return 403; }';
	}

	public static function resolve( string $relative ): string {
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
		if ( '' === $relative || str_contains( $relative, '..' ) || str_contains( $relative, "\0" ) || null === self::mime( $relative ) ) {
			return '';
		}
		$base = realpath( self::dir() );
		$path = realpath( self::dir() . '/' . $relative );
		if ( false === $base || false === $path || ! is_file( $path ) ) {
			return '';
		}
		$base = rtrim( str_replace( '\\', '/', $base ), '/' ) . '/';
		return str_starts_with( str_replace( '\\', '/', $path ), $base ) ? $path : '';
	}

	public static function mime( string $name ): ?string {
		return self::TYPES[ strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ] ?? null;
	}
}
