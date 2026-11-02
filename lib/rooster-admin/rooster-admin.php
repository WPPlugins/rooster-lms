<?php

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'rooster_admin_register' ) ) {
	function rooster_admin_register( string $dir, string $version = '', string $url = '' ): void {
		$noted = rtrim( str_replace( '\\', '/', $dir ), '/' );
		if ( is_file( $noted . '/includes/Library.php' ) ) {
			$read   = '' === $version && is_file( $noted . '/version.php' ) ? include $noted . '/version.php' : $version;
			$copies = is_array( $GLOBALS['rooster_admin_copies'] ?? null ) ? $GLOBALS['rooster_admin_copies'] : array();
			if ( is_string( $read ) && 1 === preg_match( '/^\d+\.\d+\.\d+/', $read ) ) {
				$copies[ $noted ]                = array( $read, $url );
				$GLOBALS['rooster_admin_copies'] = $copies; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the loader's own global.
			}
		}
		$rest = doing_action( 'rest_api_init' );
		if ( ! $rest && ( ! is_admin() || did_action( 'init' ) ) ) {
			return;
		}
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
		$candidates = $GLOBALS['rooster_admin_candidates'] ?? array();
		if ( ! is_array( $candidates ) ) {
			$candidates = array();
		}
		$candidates[ $dir ]                   = $version;
		$GLOBALS['rooster_admin_candidates'] = $candidates; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the loader's own global.
		if ( '' !== $url ) {
			$urls                           = $GLOBALS['rooster_admin_urls'] ?? array();
			$urls[ $dir ]                   = $url;
			$GLOBALS['rooster_admin_urls'] = $urls; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the loader's own global.
		}
		if ( $rest ) {
			if ( ! has_action( 'rest_api_init', 'rooster_admin_rest' ) ) {
				add_action( 'rest_api_init', 'rooster_admin_rest', 99 );
			}
			return;
		}
		if ( ! has_action( 'init', 'rooster_admin_boot' ) ) {
			add_action( 'init', 'rooster_admin_boot', 5 );
		}
	}
}

if ( ! function_exists( 'rooster_admin_loaded' ) ) {
	function rooster_admin_loaded(): string {
		if ( ! class_exists( '\Rooster\Admin\Library', false ) ) {
			return '';
		}
		$file = (string) ( new \ReflectionClass( '\Rooster\Admin\Library' ) )->getFileName();
		$dir = rtrim( str_replace( '\\', '/', dirname( $file ) ), '/' );
		if ( str_ends_with( $dir, '/includes' ) ) {
			$dir = substr( $dir, 0, -9 );
		}
		$real = rtrim( str_replace( '\\', '/', (string) realpath( $dir ) ), '/' );
		foreach ( array( 'rooster_admin_candidates', 'rooster_admin_copies' ) as $list ) {
			$known = is_array( $GLOBALS[ $list ] ?? null ) ? array_keys( $GLOBALS[ $list ] ) : array();
			foreach ( $known as $registered ) {
				$spelled = rtrim( str_replace( '\\', '/', (string) $registered ), '/' );
				if ( $spelled === $dir || ( '' !== $real && rtrim( str_replace( '\\', '/', (string) realpath( $spelled ) ), '/' ) === $real ) ) {
					return (string) $registered;
				}
			}
		}
		return $dir;
	}
}

if ( ! function_exists( 'rooster_admin_rest' ) ) {
	function rooster_admin_rest(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$dir = rooster_admin_loaded();
		if ( '' === $dir ) {
			$candidates = $GLOBALS['rooster_admin_candidates'] ?? array();
			$dir        = is_array( $candidates ) ? rooster_admin_newest( $candidates ) : '';
			if ( '' === $dir ) {
				return;
			}
			require_once $dir . '/includes/Library.php';
		}
		$urls = $GLOBALS['rooster_admin_urls'] ?? array();
		\Rooster\Admin\Library::rest( $dir, is_array( $urls ) && is_string( $urls[ $dir ] ?? null ) ? $urls[ $dir ] : '' );
	}
}

if ( ! function_exists( 'rooster_admin_builders' ) ) {
	function rooster_admin_builders(): bool {
		if ( class_exists( '\\Rooster\\Admin\\Ui', false ) ) {
			return true;
		}
		$copies = is_array( $GLOBALS['rooster_admin_copies'] ?? null ) ? $GLOBALS['rooster_admin_copies'] : array();
		$dir    = rooster_admin_loaded();
		if ( '' === $dir ) {
			$dir = rooster_admin_newest( array_map( static fn( array $copy ): string => (string) $copy[0], $copies ) );
			if ( '' === $dir ) {
				return false;
			}
			require_once $dir . '/includes/Library.php';
		}
		\Rooster\Admin\Library::builders( $dir, (string) ( $copies[ $dir ][1] ?? '' ) );
		return true;
	}
}

if ( ! function_exists( 'rooster_admin_newest' ) ) {
	function rooster_admin_newest( array $candidates ): string {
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

if ( ! function_exists( 'rooster_admin_skips_boot' ) ) {
	function rooster_admin_skips_boot(): bool {
		return wp_doing_ajax() && ! is_user_logged_in();
	}
}

if ( ! function_exists( 'rooster_admin_boot' ) ) {
	function rooster_admin_boot(): void {
		if ( rooster_admin_skips_boot() ) {
			return;
		}
		if ( class_exists( '\Rooster\Admin\Library', false ) && \Rooster\Admin\Library::booted() ) {
			return;
		}
		$dir = rooster_admin_loaded();
		if ( '' === $dir ) {
			$candidates = $GLOBALS['rooster_admin_candidates'] ?? array();
			$dir        = is_array( $candidates ) ? rooster_admin_newest( $candidates ) : '';
			if ( '' === $dir ) {
				return;
			}
			require_once $dir . '/includes/Library.php';
		}
		$urls = $GLOBALS['rooster_admin_urls'] ?? array();
		\Rooster\Admin\Library::boot( $dir, is_array( $urls ) && is_string( $urls[ $dir ] ?? null ) ? $urls[ $dir ] : '' );
	}
}

if ( ! function_exists( 'rooster_admin_view_url' ) ) {
	function rooster_admin_view_url( string $url ): string {
		$hash     = strpos( $url, '#' );
		$fragment = false === $hash ? '' : substr( $url, $hash );
		$url      = false === $hash ? $url : substr( $url, 0, $hash );
		$url      = rtrim( (string) preg_replace( '/([?&])rooster_view=[^&]*(?:&|$)/', '$1', $url ), '?&' );
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . 'rooster_view=' . rawurlencode( wp_create_nonce( 'rooster_admin_view' ) ) . $fragment;
	}
}

if ( ! function_exists( 'rooster_admin_view_field' ) ) {
	function rooster_admin_view_field(): string {
		return '<input type="hidden" name="rooster_view" value="' . esc_attr( wp_create_nonce( 'rooster_admin_view' ) ) . '" />';
	}
}

if ( ! function_exists( 'rooster_admin' ) ) {
	function rooster_admin(): ?\Rooster\Admin\Registry {
		return class_exists( '\Rooster\Admin\Library', false ) ? \Rooster\Admin\Library::registry() : null;
	}
}
