<?php

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'rooster_table_engine' ) ) {
	function rooster_table_engine( string $dir, string $url, array $opts = array() ): string {
		$handle = 'rooster-table';
		$dir    = rtrim( str_replace( '\\', '/', $dir ), '/' );
		$read   = is_file( $dir . '/version.php' ) ? include $dir . '/version.php' : '';
		$ver    = is_string( $read ) && 1 === preg_match( '/^\d+\.\d+\.\d+/', $read ) ? $read : '0.0.0';
		$known  = wp_scripts()->query( $handle, 'registered' );
		if ( false === $known || version_compare( $ver, (string) $known->ver, '>' ) ) {
			wp_deregister_script( $handle );
			$min = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
			wp_register_script(
				$handle,
				rtrim( $url, '/' ) . '/assets/table' . $min . '.js',
				array(),
				$ver,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
		wp_enqueue_script( $handle );
		if ( ! empty( $opts['edit'] ) ) {
			$known = wp_scripts()->query( $handle . '-edit', 'registered' );
			if ( false === $known || version_compare( $ver, (string) $known->ver, '>' ) ) {
				wp_deregister_script( $handle . '-edit' );
				$min = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
				wp_register_script(
					$handle . '-edit',
					rtrim( $url, '/' ) . '/assets/table-edit' . $min . '.js',
					array( $handle ),
					$ver,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
			}
			wp_add_inline_script( $handle . '-edit', 'window.roosterTableEditLabels = ' . wp_json_encode( rooster_table_edit_labels() ) . ';', 'before' );
			wp_enqueue_script( $handle . '-edit' );
		}
		if ( ! empty( $opts['local'] ) || ! empty( $opts['counts'] ) ) {
			$known = wp_scripts()->query( $handle . '-local', 'registered' );
			if ( false === $known || version_compare( $ver, (string) $known->ver, '>' ) ) {
				wp_deregister_script( $handle . '-local' );
				$min = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
				wp_register_script(
					$handle . '-local',
					rtrim( $url, '/' ) . '/assets/table-local' . $min . '.js',
					array( $handle ),
					$ver,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
			}
			wp_enqueue_script( $handle . '-local' );
			$known = wp_scripts()->query( $handle . '-totals', 'registered' );
			if ( false === $known || version_compare( $ver, (string) $known->ver, '>' ) ) {
				wp_deregister_script( $handle . '-totals' );
				$min = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
				wp_register_script(
					$handle . '-totals',
					rtrim( $url, '/' ) . '/assets/table-totals' . $min . '.js',
					array( $handle . '-local' ),
					$ver,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
			}
			wp_enqueue_script( $handle . '-totals' );
		}
		if ( ! empty( $opts['counts'] ) ) {
			$known = wp_scripts()->query( $handle . '-counts', 'registered' );
			if ( false === $known || version_compare( $ver, (string) $known->ver, '>' ) ) {
				wp_deregister_script( $handle . '-counts' );
				$min = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
				wp_register_script(
					$handle . '-counts',
					rtrim( $url, '/' ) . '/assets/table-counts' . $min . '.js',
					array( $handle . '-local' ),
					$ver,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
			}
			wp_enqueue_script( $handle . '-counts' );
		}
		if ( ! empty( $opts['text_size'] ) ) {
			$known = wp_scripts()->query( $handle . '-size', 'registered' );
			if ( false === $known || version_compare( $ver, (string) $known->ver, '>' ) ) {
				wp_deregister_script( $handle . '-size' );
				$min = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
				wp_register_script(
					$handle . '-size',
					rtrim( $url, '/' ) . '/assets/table-size' . $min . '.js',
					array(),
					$ver,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
			}
			wp_enqueue_script( $handle . '-size' );
		}
		if ( ! empty( $opts['filters'] ) ) {
			$known = wp_scripts()->query( $handle . '-filters', 'registered' );
			if ( false === $known || version_compare( $ver, (string) $known->ver, '>' ) ) {
				wp_deregister_script( $handle . '-filters' );
				$min = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
				wp_register_script(
					$handle . '-filters',
					rtrim( $url, '/' ) . '/assets/filters' . $min . '.js',
					array(),
					$ver,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
			}
			wp_add_inline_script( $handle . '-filters', 'window.roosterTableFiltersConf = ' . wp_json_encode( rooster_table_filters_conf() ) . ';', 'before' );
			wp_enqueue_script( $handle . '-filters' );
		}
		if ( ! empty( $opts['select'] ) ) {
			$known = wp_scripts()->query( $handle . '-select', 'registered' );
			if ( false === $known || version_compare( $ver, (string) $known->ver, '>' ) ) {
				wp_deregister_script( $handle . '-select' );
				wp_deregister_style( $handle . '-select' );
				$min = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
				wp_register_script(
					$handle . '-select',
					rtrim( $url, '/' ) . '/assets/select' . $min . '.js',
					array(),
					$ver,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
				wp_register_style( $handle . '-select', rtrim( $url, '/' ) . '/assets/front-select' . $min . '.css', array(), $ver );
				wp_add_inline_script( $handle . '-select', 'window.roosterSelectL10n = ' . wp_json_encode( rooster_table_select_words() ) . ';', 'before' );
			}
			wp_enqueue_script( $handle . '-select' );
			wp_enqueue_style( $handle . '-select' );
		}
		return $handle;
	}
}

if ( ! function_exists( 'rooster_table_select_words' ) ) {
	function rooster_table_select_words(): array {
		return array(
			'search'    => __( 'Search…', 'rooster-lms' ),
			'choose'    => __( 'Choose…', 'rooster-lms' ),
			'noResults' => __( 'No results', 'rooster-lms' ),
			'searching' => __( 'Searching…', 'rooster-lms' ),
			/* translators: %d: a number of characters. */
			'typeMore'  => __( 'Type at least %d characters to search', 'rooster-lms' ),
			/* translators: %d: a number of options. */
			'more'      => __( '%d more: type to narrow the list', 'rooster-lms' ),
			/* translators: %s: the chosen option's label. */
			'remove'    => __( 'Remove %s', 'rooster-lms' ),
			'clear'     => __( 'Clear', 'rooster-lms' ),
			/* translators: %d: a number of options. */
			'selectAll' => __( 'Select all shown (%d)', 'rooster-lms' ),
			/* translators: %d: a number of options. */
			'selected'  => __( '%d selected', 'rooster-lms' ),
			'separator' => _x( ', ', 'between chosen labels', 'rooster-lms' ),
			'error'     => __( 'The search failed. Try again.', 'rooster-lms' ),
		);
	}
}

if ( ! function_exists( 'rooster_table_text_size' ) ) {
	function rooster_table_text_size( string $key, string $product ): int {
		$user = get_current_user_id();
		$row  = $user > 0 ? get_user_meta( $user, 'rooster_admin_prefs', true ) : null;
		$size = is_array( $row ) && is_array( $row['text_sizes'][ $product ] ?? null ) ? (int) ( $row['text_sizes'][ $product ][ $key ] ?? 3 ) : 3;
		return $size >= 1 && $size <= 5 ? $size : 3;
	}
}

if ( ! function_exists( 'rooster_table_text_size_attrs' ) ) {
	function rooster_table_text_size_attrs( string $target, string $key, string $product, string $label = '' ): string {
		/* translators: %s: the table's text size, "110 %". */
		$label = '' !== $label ? $label : __( 'Text size: %s', 'rooster-lms' );
		$sizes = array( 1 => 80, 2 => 90, 3 => 100, 4 => 110, 5 => 125 );
		$attrs = array(
			'type'                    => 'button',
			'aria-label'              => sprintf( $label, $sizes[ rooster_table_text_size( $key, $product ) ] . ' %' ),
			'data-ra-text-size-for'   => $target,
			'data-ra-text-size-key'   => $key,
			'data-ra-text-size-label' => $label,
		);
		if ( get_current_user_id() > 0 ) {
			$attrs['data-ra-text-size-rest']    = rest_url( 'rooster-admin/v1/prefs' );
			$attrs['data-ra-text-size-nonce']   = wp_create_nonce( 'wp_rest' );
			$attrs['data-ra-text-size-product'] = $product;
		}
		$out = '';
		foreach ( $attrs as $name => $value ) {
			$out .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		return $out;
	}
}

if ( ! function_exists( 'rooster_table_filters_conf' ) ) {
	function rooster_table_filters_conf(): array {
		return array(
			'today' => current_datetime()->format( 'Y-m-d' ),
			'week'  => max( 0, min( 6, (int) get_option( 'start_of_week', 1 ) ) ),
			'words' => array(
				'any'     => __( 'Not set', 'rooster-lms' ),
				/* translators: %s: a range's start. */
				'from'    => __( 'from %s', 'rooster-lms' ),
				/* translators: %s: a range's end. */
				'to'      => __( 'to %s', 'rooster-lms' ),
				'begin'   => __( 'Choose the start date.', 'rooster-lms' ),
				/* translators: %s: the start date chosen ("3 Nov 2026"). */
				'start'   => __( 'Start %s. Now choose the end date.', 'rooster-lms' ),
				/* translators: %s: a day ("Tuesday 3 November 2026"). */
				'first'   => __( '%s, start of the range', 'rooster-lms' ),
				/* translators: %s: a day ("Tuesday 3 November 2026"). */
				'last'    => __( '%s, end of the range', 'rooster-lms' ),
				/* translators: 1: a filter, 2: its range ("When: 1 – 30 Nov 2026"). */
				'chosen'  => __( '%1$s: %2$s', 'rooster-lms' ),
				'noEnd'   => __( 'No end date', 'rooster-lms' ),
				'noStart' => __( 'No start date', 'rooster-lms' ),
				/* translators: %s: a date field's name ("Ends, time"). */
				'time'    => __( '%s, time', 'rooster-lms' ),
				'clear'   => __( 'Clear', 'rooster-lms' ),
				'prev'    => __( 'Previous month', 'rooster-lms' ),
				'next'    => __( 'Next month', 'rooster-lms' ),
				'pick'    => __( 'Choose a date', 'rooster-lms' ),
			),
		);
	}
}

if ( ! function_exists( 'rooster_table_edit_labels' ) ) {
	function rooster_table_edit_labels(): array {
		return array(
			'failed'   => __( 'Not saved', 'rooster-lms' ),
			'required' => __( 'A value is needed', 'rooster-lms' ),
			'invalid'  => __( 'Not a valid value', 'rooster-lms' ),
			'saved'    => __( 'Saved', 'rooster-lms' ),
		);
	}
}
