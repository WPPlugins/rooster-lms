<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class LanguagePacks {

	private const DOMAIN = 'rooster-lms';

	public const OPTION = 'rooster_lms_wporg_packs_checked';

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_clean' ) );
		add_action( 'upgrader_process_complete', array( self::class, 'clean' ), 20, 0 );
	}

	public static function bundles( string $locale ): bool {
		$base = ROOSTER_LMS_DIR . 'languages/' . self::DOMAIN . '-' . $locale;
		return '' !== $locale && ( is_readable( $base . '.mo' ) || is_readable( $base . '.l10n.php' ) );
	}

	public static function is_pack_dir( string $path ): bool {
		return '' !== $path && untrailingslashit( wp_normalize_path( $path ) ) === wp_normalize_path( WP_LANG_DIR . '/plugins' );
	}

	public static function maybe_clean(): void {
		if ( ROOSTER_LMS_VERSION !== get_option( self::OPTION ) ) {
			self::clean();
			update_option( self::OPTION, ROOSTER_LMS_VERSION, true );
		}
	}

	public static function clean(): array {
		$deleted = array();
		foreach ( self::bundled_locales() as $locale ) {
			$base  = WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $locale;
			$files = array_merge( array( $base . '.po', $base . '.mo', $base . '.l10n.php' ), (array) glob( $base . '-*.json' ) );
			foreach ( $files as $file ) {
				if ( is_string( $file ) && is_readable( $file ) && self::by_glotpress( $file ) ) {
					wp_delete_file( $file );
					$deleted[] = basename( $file );
				}
			}
		}
		return $deleted;
	}

	private static function bundled_locales(): array {
		$locales = array();
		$files   = array_merge( (array) glob( ROOSTER_LMS_DIR . 'languages/' . self::DOMAIN . '-*.mo' ), (array) glob( ROOSTER_LMS_DIR . 'languages/' . self::DOMAIN . '-*.l10n.php' ) );
		foreach ( $files as $file ) {
			if ( is_string( $file ) && 1 === preg_match( '/^' . self::DOMAIN . '-([A-Za-z]{2,3}(?:_[A-Za-z0-9]+)*)\.(?:mo|l10n\.php)$/', basename( $file ), $m ) ) {
				$locales[ $m[1] ] = true;
			}
		}
		return array_keys( $locales );
	}

	private static function by_glotpress( string $file ): bool {
		if ( str_ends_with( $file, '.po' ) ) {
			$generator = wp_get_pomo_file_data( $file )['X-Generator'] ?? '';
		} elseif ( str_ends_with( $file, '.json' ) ) {
			$data      = wp_json_file_decode( $file, array( 'associative' => true ) );
			$generator = is_array( $data ) ? ( $data['generator'] ?? '' ) : '';
		} else {
			$compiled  = \WP_Translation_File::create( $file );
			$generator = false !== $compiled ? ( $compiled->headers()['x-generator'] ?? '' ) : '';
		}
		return false !== stripos( (string) $generator, 'GlotPress' );
	}
}
