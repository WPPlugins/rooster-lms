<?php

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'rooster_admin_front' ) ) {
	function rooster_admin_front( string $dir, string $url, array $opts = array() ): string {
		$handle = 'rooster-admin-front';
		$dir    = rtrim( str_replace( '\\', '/', $dir ), '/' );
		$url    = rtrim( $url, '/' );
		$read   = is_file( $dir . '/version.php' ) ? include $dir . '/version.php' : '';
		$ver    = is_string( $read ) && 1 === preg_match( '/^\d+\.\d+\.\d+/', $read ) ? $read : '0.0.0';
		$min    = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
		rooster_admin_front_style( $handle, $url . '/assets/front-app' . $min . '.css', $ver, array() );
		wp_enqueue_style( $handle );
		if ( ! function_exists( 'rooster_admin_builders' ) ) {
			require_once $dir . '/rooster-admin.php';
		}
		rooster_admin_register( $dir, $ver, $url );
		rooster_admin_builders();
		\Rooster\Admin\Library::front_sprite();
		if ( '' !== (string) ( $opts['product'] ?? '' ) ) {
			\Rooster\Admin\Library::front_product( (string) $opts['product'] );
		}
		if ( ! empty( $opts['table'] ) ) {
			require_once $dir . '/table-engine.php';
			rooster_table_engine( $dir, $url, is_array( $opts['table'] ) ? $opts['table'] : array() );
		}
		$base = ! empty( $opts['dialogs'] ) || ! empty( $opts['board'] ) || ! empty( $opts['windows'] );
		if ( $base ) {
			rooster_admin_front_script( $handle, $url . '/assets/front' . $min . '.js', $ver, array() );
			if ( ! wp_scripts()->get_data( $handle, 'before' ) ) {
				$data = array(
					'rest'    => esc_url_raw( rest_url( 'rooster-admin/v1/prefs' ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'product' => (string) ( $opts['product'] ?? '' ),
					'failed'  => __( 'Not saved', 'rooster-lms' ),
				);
				wp_add_inline_script( $handle, 'window.roosterAdminFront = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
			}
			if ( ! empty( $opts['dialogs'] ) ) {
				wp_enqueue_script( $handle );
			}
		}
		foreach ( array( 'board', 'windows' ) as $part ) {
			if ( empty( $opts[ $part ] ) ) {
				continue;
			}
			rooster_admin_front_style( $handle . '-' . $part, $url . '/assets/front-' . $part . $min . '.css', $ver, array( $handle ) );
			wp_enqueue_style( $handle . '-' . $part );
			rooster_admin_front_script( 'rooster-admin-' . $part, $url . '/assets/' . $part . $min . '.js', $ver, array( $handle ) );
			if ( 'board' === $part ) {
				require_once $dir . '/includes/Board.php';
				if ( ! wp_scripts()->get_data( 'rooster-admin-board', 'before' ) ) {
					wp_add_inline_script( 'rooster-admin-board', 'window.roosterAdminBoardWords = ' . wp_json_encode( \Rooster\Admin\Board::words(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
				}
			}
		}
		return $handle;
	}
}

if ( ! function_exists( 'rooster_admin_front_style' ) ) {
	function rooster_admin_front_style( string $handle, string $src, string $ver, array $deps ): void {
		$known = wp_styles()->query( $handle, 'registered' );
		if ( false === $known || version_compare( $ver, (string) $known->ver, '>' ) ) {
			wp_deregister_style( $handle );
			wp_register_style( $handle, $src, $deps, $ver );
		}
	}
}

if ( ! function_exists( 'rooster_admin_front_script' ) ) {
	function rooster_admin_front_script( string $handle, string $src, string $ver, array $deps ): void {
		$known = wp_scripts()->query( $handle, 'registered' );
		if ( false === $known || version_compare( $ver, (string) $known->ver, '>' ) ) {
			wp_deregister_script( $handle );
			wp_register_script(
				$handle,
				$src,
				$deps,
				$ver,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
	}
}
