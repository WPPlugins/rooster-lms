<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

final class Paths {

	public static function library_folder( string $name, int $major, int $minor ): string {
		return $name . '-' . $major . '.' . $minor;
	}

	public static function dir( string $sub = '' ): string {
		$uploads = wp_upload_dir( null, false, true );
		return rtrim( str_replace( '\\', '/', (string) $uploads['basedir'] ), '/' ) . '/rooster-lms/h5p' . ( '' === $sub ? '' : '/' . trim( $sub, '/' ) );
	}

	public static function url( string $sub = '' ): string {
		$uploads = wp_upload_dir( null, false, true );
		return set_url_scheme( rtrim( (string) $uploads['baseurl'], '/' ) . '/rooster-lms/h5p' . ( '' === $sub ? '' : '/' . trim( $sub, '/' ) ) );
	}
}
