<?php

namespace RoosterLMS\Import\MasterStudy;

defined( 'ABSPATH' ) || exit;

final class QuizUuid {

	public const NAMESPACE_ID = '8a3f0c52-6d1e-4b7a-9c25-3e81f4a6d0b9';

	public const SECRET_OPTION = 'rooster_lms_import_uuid_secret';

	public static function secret(): string {
		$secret = get_option( self::SECRET_OPTION, '' );
		if ( is_string( $secret ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $secret ) ) {
			return $secret;
		}
		add_option( self::SECRET_OPTION, bin2hex( random_bytes( 16 ) ), '', false );
		wp_cache_delete( self::SECRET_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$secret = get_option( self::SECRET_OPTION, '' );
		return is_string( $secret ) ? $secret : '';
	}

	public static function v5( string $name ): string {
		$ns = (string) hex2bin( str_replace( '-', '', self::NAMESPACE_ID ) );
		$h  = sha1( $ns . $name );
		return sprintf(
			'%s-%s-%04x-%04x-%s',
			substr( $h, 0, 8 ),
			substr( $h, 8, 4 ),
			( (int) hexdec( substr( $h, 12, 4 ) ) & 0x0fff ) | 0x5000,
			( (int) hexdec( substr( $h, 16, 4 ) ) & 0x3fff ) | 0x8000,
			substr( $h, 20, 12 )
		);
	}

	public static function question( int $home ): string {
		return self::named( 'masterstudy:question:' . $home );
	}

	public static function option( int $home, int $index ): string {
		return self::named( 'masterstudy:question:' . $home . ':' . $index );
	}

	public static function target( int $home, int $index ): string {
		return self::named( 'masterstudy:question:' . $home . ':' . $index . ':match' );
	}

	public static function gap( int $home, int $index ): string {
		return self::named( 'masterstudy:question:' . $home . ':gap:' . $index );
	}

	private static function named( string $name ): string {
		return self::v5( self::secret() . ':' . $name );
	}
}
