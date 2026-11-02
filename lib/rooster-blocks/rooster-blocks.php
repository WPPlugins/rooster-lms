<?php

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'rooster_blocks_register' ) ) {
	function rooster_blocks_register( string $dir, string $version = '', string $url = '' ): void {
		$dir = rtrim( str_replace( '\\', '/', $dir ), '/' );
		if ( ! is_file( $dir . '/includes/Library.php' ) ) {
			return;
		}
		if ( '' === $version && is_file( $dir . '/version.php' ) ) {
			$read    = include $dir . '/version.php';
			$version = is_string( $read ) ? $read : '';
		}
		if ( 1 !== preg_match( '/^\d+\.\d+\.\d+/', $version ) ) {
			return;
		}
		$candidates                           = is_array( $GLOBALS['rooster_blocks_candidates'] ?? null ) ? $GLOBALS['rooster_blocks_candidates'] : array();
		$candidates[ $dir ]                   = $version;
		$GLOBALS['rooster_blocks_candidates'] = $candidates; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the loader's own global.
		if ( '' !== $url ) {
			$urls                           = is_array( $GLOBALS['rooster_blocks_urls'] ?? null ) ? $GLOBALS['rooster_blocks_urls'] : array();
			$urls[ $dir ]                   = rtrim( $url, '/' );
			$GLOBALS['rooster_blocks_urls'] = $urls; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the loader's own global.
		}
	}
}

if ( ! function_exists( 'rooster_blocks_newest' ) ) {
	function rooster_blocks_newest( array $candidates ): string {
		$best    = '';
		$version = '';
		foreach ( $candidates as $dir => $candidate ) {
			if ( '' === $best || version_compare( (string) $candidate, $version, '>' ) ) {
				$best    = (string) $dir;
				$version = (string) $candidate;
			}
		}
		return $best;
	}
}

if ( ! function_exists( 'rooster_blocks_loaded' ) ) {
	function rooster_blocks_loaded(): string {
		if ( ! class_exists( '\Rooster\Blocks\Library', false ) ) {
			return '';
		}
		$file = (string) ( new \ReflectionClass( '\Rooster\Blocks\Library' ) )->getFileName();
		$dir = rtrim( str_replace( '\\', '/', dirname( $file ) ), '/' );
		if ( str_ends_with( $dir, '/includes' ) ) {
			$dir = substr( $dir, 0, -9 );
		}
		$real = rtrim( str_replace( '\\', '/', (string) realpath( $dir ) ), '/' );
		$known = is_array( $GLOBALS['rooster_blocks_candidates'] ?? null ) ? array_keys( $GLOBALS['rooster_blocks_candidates'] ) : array();
		foreach ( $known as $registered ) {
			$spelled = rtrim( str_replace( '\\', '/', (string) $registered ), '/' );
			if ( $spelled === $dir || ( '' !== $real && rtrim( str_replace( '\\', '/', (string) realpath( $spelled ) ), '/' ) === $real ) ) {
				return (string) $registered;
			}
		}
		return $dir;
	}
}

if ( ! function_exists( 'rooster_blocks_load' ) ) {
	function rooster_blocks_load(): string {
		$dir = rooster_blocks_loaded();
		if ( '' !== $dir ) {
			return $dir;
		}
		if ( ! did_action( 'init' ) ) {
			return '';
		}
		$candidates = is_array( $GLOBALS['rooster_blocks_candidates'] ?? null ) ? $GLOBALS['rooster_blocks_candidates'] : array();
		$dir        = rooster_blocks_newest( $candidates );
		if ( '' === $dir ) {
			return '';
		}
		require_once $dir . '/includes/Library.php';
		$urls = is_array( $GLOBALS['rooster_blocks_urls'] ?? null ) ? $GLOBALS['rooster_blocks_urls'] : array();
		\Rooster\Blocks\Library::load( $dir, is_string( $urls[ $dir ] ?? null ) ? $urls[ $dir ] : '' );
		return $dir;
	}
}

if ( ! function_exists( 'rooster_blocks_elementor' ) ) {
	function rooster_blocks_elementor(): ?\Rooster\Blocks\Elementor\Factory {
		if ( '' === rooster_blocks_load() ) {
			return null;
		}
		return \Rooster\Blocks\Elementor\Factory::instance();
	}
}
