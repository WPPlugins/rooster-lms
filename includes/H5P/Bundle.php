<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

final class Bundle {

	public const LIB_PREFIX = 'rooster-lms-h5p-lib-';

	public const PREFIX = 'rooster-lms-h5p-libs-';

	public const DIR = 'cachedassets';

	public const MAX_AGE_DAYS = 30;

	public static function hooks(): void {
		add_action( 'wp_head', array( self::class, 'styles' ), 0 );
		add_action( 'wp_print_styles', array( self::class, 'styles' ), 1 );
		add_action( 'admin_print_styles', array( self::class, 'styles' ), 1 );
		add_action( 'wp_print_footer_scripts', array( self::class, 'footer' ), 2 );
		add_action( 'admin_print_footer_scripts', array( self::class, 'footer' ), 2 );
	}

	public static function styles(): void {
		self::swap( wp_styles(), 'css' );
	}

	public static function footer(): void {
		self::swap( wp_scripts(), 'js' );
		self::swap( wp_styles(), 'css' );
	}

	public static function swap( \WP_Dependencies $deps, string $type ): string {
		$layer   = 'css' === $type && \RoosterLMS\UI\Assets::layered();
		$least   = $layer ? 1 : 2;
		$handles = array();
		foreach ( (array) $deps->queue as $handle ) {
			$handle = (string) $handle;
			if ( str_starts_with( $handle, self::LIB_PREFIX ) && ! in_array( $handle, (array) $deps->done, true ) && isset( $deps->registered[ $handle ] ) ) {
				$handles[] = $handle;
			}
		}
		if ( count( $handles ) < $least ) {
			return '';
		}
		$base  = Paths::url( 'libraries' ) . '/';
		$files = array();
		$after = array();
		$kept  = array();
		foreach ( $handles as $handle ) {
			$src = $deps->registered[ $handle ]->src;
			if ( ! is_string( $src ) || '' === $src ) {
				continue;
			}
			if ( ! str_starts_with( set_url_scheme( $src ), set_url_scheme( $base ) ) ) {
				return '';
			}
			$kept[] = $handle;
			$files[] = substr( set_url_scheme( $src ), strlen( set_url_scheme( $base ) ) );
			foreach ( (array) $deps->registered[ $handle ]->deps as $dep ) {
				if ( ! in_array( (string) $dep, $handles, true ) ) {
					$after[] = (string) $dep;
				}
			}
		}
		if ( count( $kept ) < $least ) {
			return '';
		}
		$handles = $kept;
		$key     = self::build( $files, $type, $layer );
		if ( '' === $key ) {
			return '';
		}
		$bundle = self::PREFIX . $key;
		$url    = Paths::url( self::DIR ) . '/' . $key . '.' . $type;
		if ( $deps instanceof \WP_Scripts ) {
			wp_register_script( $bundle, $url, array_values( array_unique( $after ) ), null, Player::DEFER ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the key is the version.
			foreach ( array( Player::SCRIPT, Player::WIDGETS ) as $ours ) {
				if ( isset( $deps->registered[ $ours ] ) && ! in_array( $bundle, $deps->registered[ $ours ]->deps, true ) ) {
					$deps->registered[ $ours ]->deps[] = $bundle;
				}
			}
		} else {
			wp_register_style( $bundle, $url, array_values( array_unique( $after ) ), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the key is the version.
			wp_style_add_data( $bundle, 'path', Paths::dir( self::DIR ) . '/' . $key . '.css' );
			if ( isset( $deps->registered[ Player::STYLE ] ) && ! in_array( $bundle, $deps->registered[ Player::STYLE ]->deps, true ) ) {
				$deps->registered[ Player::STYLE ]->deps[] = $bundle;
			}
		}
		foreach ( $handles as $handle ) {
			$deps->dequeue( $handle );
			$deps->done[] = $handle;
		}
		$deps->enqueue( $bundle );
		return $bundle;
	}

	public static function build( array $files, string $type, bool $layer = false ): string {
		$root  = Paths::dir( 'libraries' ) . '/';
		$parts = array();
		foreach ( $files as $file ) {
			$path = $root . $file;
			if ( str_contains( $file, '..' ) || ! is_file( $path ) ) {
				return '';
			}
			$parts[] = $file . ':' . (int) filesize( $path ) . ':' . (int) filemtime( $path );
		}
		$key    = substr( md5( $type . ( $layer ? '|' . \RoosterLMS\UI\VendorLayer::NAME . '|' . \RoosterLMS\UI\VendorLayer::VERSION : '' ) . '|' . implode( '|', $parts ) ), 0, 16 );
		$dir    = Paths::dir( self::DIR );
		$target = $dir . '/' . $key . '.' . $type;
		if ( is_file( $target ) ) {
			\RoosterLMS\Core\Files::touch( $target );
			return $key;
		}
		if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
			return '';
		}
		$content = '';
		foreach ( $files as $file ) {
			$text = (string) file_get_contents( $root . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local library file.
			if ( 'js' === $type ) {
				$content .= '/* ' . $file . " */\n" . $text . "\n;\n";
				continue;
			}
			$folder   = preg_replace( '#[^/]+$#', '', $file );
			$content .= '/* ' . $file . " */\n" . preg_replace_callback(
				'/url\(\s*[\'"]?([^"\')]+)[\'"]?\s*\)/i',
				static function ( array $m ) use ( $folder ): string {
					if ( 1 === preg_match( '#^(data:|([a-z0-9]+:)?/|\#)#i', $m[1] ) ) {
						return $m[0];
					}
					return 'url("../libraries/' . $folder . $m[1] . '")';
				},
				$text
			) . "\n";
		}
		if ( $layer ) {
			$content = \RoosterLMS\UI\VendorLayer::wrap( $content );
		}
		$tmp = $target . '.' . wp_generate_password( 8, false ) . '.tmp';
		if ( false === file_put_contents( $tmp, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- our uploads folder, as H5P core's aggregated assets.
			return '';
		}
		if ( ! \RoosterLMS\Core\Files::move( $tmp, $target ) ) {
			wp_delete_file( $tmp );
			return is_file( $target ) ? $key : '';
		}
		return $key;
	}

	public static function prune( ?int $now = null ): int {
		$limit = ( $now ?? time() ) - self::MAX_AGE_DAYS * DAY_IN_SECONDS;
		$count = 0;
		foreach ( (array) glob( Paths::dir( self::DIR ) . '/*.{js,css,tmp}', GLOB_BRACE ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) && (int) filemtime( $file ) < $limit ) {
				wp_delete_file( $file );
				++$count;
			}
		}
		return $count;
	}
}
