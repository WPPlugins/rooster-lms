<?php

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'rooster_admin_pin_button' ) ) {
	function rooster_admin_pin_button( string $id ): string {
		$registry = \Rooster\Admin\Library::registry();
		if ( null === $registry || '' === $registry->current_product() ) {
			return '';
		}
		$entry = $registry->visible( null )[ $id ] ?? null;
		return null === $entry ? '' : \Rooster\Admin\Chrome::pin_button( $entry );
	}
}

if ( ! function_exists( 'rooster_admin_card_open_html' ) ) {
	function rooster_admin_card_open_html( string $id, string $title, array $opts = array() ): string {
		$registry = \Rooster\Admin\Library::registry();
		$entry    = null !== $registry && '' !== $id ? $registry->get( $id ) : null;
		$dom      = (string) ( $opts['dom_id'] ?? ( '' !== $id ? 'rooster-admin-card-' . sanitize_html_class( str_replace( '/', '-', $id ) ) : '' ) );
		$sec      = '';
		if ( null !== $entry ) {
			$sec = \Rooster\Admin\Chrome::sec_class( (string) $entry['product'], (string) $entry['section'] );
		} elseif ( null !== $registry && '' !== $registry->current_product() ) {
			$slug    = $registry->current_product();
			$section = $registry->current_section( $slug, $registry->visible( $slug ) );
			$sec     = '' !== $section ? \Rooster\Admin\Chrome::sec_class( $slug, $section ) : '';
		}
		$pin   = array_key_exists( 'pin', $opts ) ? ( false === $opts['pin'] ? '' : (string) $opts['pin'] ) : ( null !== $entry ? \Rooster\Admin\Chrome::pin_button( $entry ) : null );
		$place = array(
			'data-ra-col'     => isset( $opts['col'] ) && (int) $opts['col'] >= 1 ? (string) min( 3, (int) $opts['col'] ) : null,
			'data-ra-span'    => 'all' === ( $opts['span'] ?? '' ) ? 'all' : null,
			'data-ra-min'     => isset( $opts['min'] ) && (float) $opts['min'] > 0 ? (string) (float) $opts['min'] : null,
			'data-ra-movable' => array_key_exists( 'movable', $opts ) && false === $opts['movable'] ? 'false' : null,
		);
		$key   = ! empty( $opts['dismissible'] ) && class_exists( '\Rooster\Admin\Chrome', false ) ? \Rooster\Admin\Chrome::card_key( $dom ) : '';
		$gone  = '' !== $key && \Rooster\Admin\Chrome::card_dismissed( $key );
		$place += array(
			'data-ra-dismissible' => '' !== $key ? $key : null,
			'data-ra-dismissed'   => $gone,
			'hidden'              => $gone,
		);
		$place = array_filter( $place, static fn( $value ): bool => null !== $value && false !== $value );
		return \Rooster\Admin\Ui::card_open(
			$title,
			array(
				'id'          => $dom,
				'entry'       => null !== $entry ? $id : '',
				'section'     => $sec,
				'flush'       => ! empty( $opts['flush'] ),
				'class'       => (string) ( $opts['class'] ?? '' ),
				'icon'        => (string) ( $opts['icon'] ?? ( null !== $entry ? $entry['icon'] : '' ) ),
				'meta'        => (string) ( $opts['meta'] ?? '' ),
				'tools'       => (string) ( $opts['tools'] ?? '' ),
				'dismiss'     => '' !== $key ? \Rooster\Admin\Chrome::dismiss_button( $title ) : '',
				'pin'         => $pin,
				'level'       => (int) ( $opts['level'] ?? 2 ),
				'hosted'      => ! empty( $opts['hosted'] ),
				'body_class'  => (string) ( $opts['body_class'] ?? '' ),
				'attrs'       => $place + ( is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array() ),
				'description' => (string) ( $opts['description'] ?? '' ),
				'essential'   => ! empty( $opts['essential'] ),
			)
		);
	}
}

if ( ! function_exists( 'rooster_admin_card_section_html' ) ) {
	function rooster_admin_card_section_html( string $title = '', array $opts = array() ): string {
		return \Rooster\Admin\Ui::card_section( $title, $opts );
	}
}

if ( ! function_exists( 'rooster_admin_board' ) ) {
	function rooster_admin_board( string $key, array $bands, array $opts = array() ): string {
		return \Rooster\Admin\Board::render( $key, $bands, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_board_capture' ) ) {
	function rooster_admin_board_capture( string $key, array $opts, callable $render ): void {
		\Rooster\Admin\Board::capture( $key, $opts, $render );
	}
}
if ( ! function_exists( 'rooster_admin_board_html' ) ) {
	function rooster_admin_board_html( string $key, string $html, array $opts = array() ): string {
		return \Rooster\Admin\Board::from_html( $key, $html, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_board_open' ) ) {
	function rooster_admin_board_open( string $key, array $opts = array() ): void {
		\Rooster\Admin\Board::open( $key, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_band_open' ) ) {
	function rooster_admin_band_open( array $opts = array() ): void {
		\Rooster\Admin\Board::band_open( $opts );
	}
}
if ( ! function_exists( 'rooster_admin_band_close' ) ) {
	function rooster_admin_band_close(): void {
		\Rooster\Admin\Board::band_close();
	}
}
if ( ! function_exists( 'rooster_admin_board_close' ) ) {
	function rooster_admin_board_close(): void {
		\Rooster\Admin\Board::close();
	}
}

if ( ! function_exists( 'rooster_admin_card_close_html' ) ) {
	function rooster_admin_card_close_html(): string {
		return \Rooster\Admin\Ui::card_close();
	}
}

if ( ! function_exists( 'rooster_admin_table_assets' ) ) {
	function rooster_admin_table_assets( array $parts = array(), array $icons = array() ): void {
		\Rooster\Admin\Library::table_assets( $parts, $icons );
	}
}

if ( ! function_exists( 'rooster_admin_picker_assets' ) ) {
	function rooster_admin_picker_assets(): void {
		\Rooster\Admin\Library::picker_assets();
	}
}

if ( ! function_exists( 'rooster_admin_schema_form_assets' ) ) {
	function rooster_admin_schema_form_assets( array $icons = array() ): void {
		\Rooster\Admin\Library::schema_form_assets( $icons );
	}
}

if ( ! function_exists( 'rooster_admin_chips' ) ) {
	function rooster_admin_chips( string $name, array $values, array $opts = array() ): string {
		return \Rooster\Admin\Fields::chips( $name, $values, $opts );
	}
}

if ( ! function_exists( 'rooster_admin_tab_panels' ) ) {
	function rooster_admin_tab_panels( array $tabs, string $active, array $opts = array() ): string {
		return \Rooster\Admin\Ui::tab_panels( $tabs, $active, $opts );
	}
}

if ( ! function_exists( 'rooster_admin_card' ) ) {
	function rooster_admin_card( string $id, string $title, string $body, array $opts = array() ): string {
		$footer = isset( $opts['footer'] ) && '' !== (string) $opts['footer'] ? rooster_admin_card_footer_html( is_array( $opts['footer_opts'] ?? null ) ? $opts['footer_opts'] : array() ) . (string) $opts['footer'] : '';
		return rooster_admin_card_open_html( $id, $title, $opts ) . $body . $footer . rooster_admin_card_close_html();
	}
}

if ( ! function_exists( 'rooster_admin_card_footer_html' ) ) {
	function rooster_admin_card_footer_html( array $opts = array() ): string {
		return \Rooster\Admin\Ui::card_footer( $opts );
	}
}

if ( ! function_exists( 'rooster_admin_card_open' ) ) {
	function rooster_admin_card_open( string $id, string $title, array $opts = array() ): void {
		\Rooster\Admin\Markup::out( rooster_admin_card_open_html( $id, $title, $opts ) );
	}
}

if ( ! function_exists( 'rooster_admin_card_close' ) ) {
	function rooster_admin_card_close(): void {
		\Rooster\Admin\Markup::out( rooster_admin_card_close_html() );
	}
}

if ( ! function_exists( 'rooster_admin_page_open' ) ) {
	function rooster_admin_page_open( string $title, array $opts = array() ): void {
		$registry = \Rooster\Admin\Library::registry();
		$slug     = null !== $registry ? $registry->current_product() : '';
		$section  = '' !== $slug ? $registry->current_section( $slug, $registry->visible( $slug ) ) : '';
		$icon     = (string) ( $opts['icon'] ?? 'layout-grid' );
		$adopt    = ! isset( $opts['adopt'] ) || ! empty( $opts['adopt'] );
		$actions  = '';
		foreach ( is_array( $opts['actions'] ?? null ) ? $opts['actions'] : array() as $action ) {
			if ( ! is_array( $action ) || '' === (string) ( $action['label'] ?? '' ) || '' === (string) ( $action['url'] ?? '' ) ) {
				continue;
			}
			$external = ! empty( $action['external'] );
			$actions .= '<a class="rooster-admin-button" href="' . esc_url( (string) $action['url'] ) . '"' . ( $external ? ' target="_blank" rel="noopener"' : '' ) . '>'
				. ( '' !== (string) ( $action['icon'] ?? '' ) ? \Rooster\Admin\Icons::svg( (string) $action['icon'], 15 ) : '' ) . esc_html( (string) $action['label'] )
				. ( $external ? \Rooster\Admin\Icons::ui( 'external', 13 ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span>' : '' ) . '</a>';
		}
		$html     = '<div class="wrap rooster-admin' . ( $adopt ? ' rooster-admin-adopt' : '' ) . ( isset( $opts['class'] ) ? ' ' . esc_attr( (string) $opts['class'] ) : '' ) . '"><hr class="wp-header-end" />'
			. \Rooster\Admin\Ui::pagehead(
				$title,
				array(
					'icon'        => $icon,
					'actions'     => $actions,
					'description' => (string) ( $opts['description'] ?? '' ),
					'class'       => '' !== $section ? \Rooster\Admin\Chrome::sec_class( $slug, $section ) : '',
					'board'       => (string) ( $opts['board'] ?? '' ),
					'essential'   => ! empty( $opts['essential'] ),
				)
			);
		\Rooster\Admin\Markup::out( $html );
	}
}

if ( ! function_exists( 'rooster_admin_page_close' ) ) {
	function rooster_admin_page_close(): void {
		echo '</div>';
	}
}

if ( ! function_exists( 'rooster_admin_icon' ) ) {
	function rooster_admin_icon( string $name, int $size = 16 ): string {
		return \Rooster\Admin\Icons::svg( $name, $size );
	}
}

if ( ! function_exists( 'rooster_admin_kses' ) ) {
	function rooster_admin_kses( string $html ): void {
		\Rooster\Admin\Markup::out( $html );
	}
}

if ( ! function_exists( 'rooster_admin_button' ) ) {
	function rooster_admin_button( string $label, array $opts = array() ): string {
		return \Rooster\Admin\Ui::button( $label, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_badge' ) ) {
	function rooster_admin_badge( string $label, string $tone = 'mono', array $opts = array() ): string {
		return \Rooster\Admin\Ui::badge( $label, $tone, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_notice' ) ) {
	function rooster_admin_notice( string $html, string $tone = 'info', array $opts = array() ): string {
		return \Rooster\Admin\Ui::notice( $html, $tone, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_tabs' ) ) {
	function rooster_admin_tabs( array $tabs, string $active, array $opts = array() ): string {
		return \Rooster\Admin\Ui::tabs( $tabs, $active, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_field_row' ) ) {
	function rooster_admin_field_row( array $field ): string {
		return \Rooster\Admin\Ui::field_row( $field );
	}
}
if ( ! function_exists( 'rooster_admin_input' ) ) {
	function rooster_admin_input( string $name, string $value = '', array $opts = array() ): string {
		return \Rooster\Admin\Ui::input( $name, $value, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_select' ) ) {
	function rooster_admin_select( string $name, array $options, string $value = '', array $opts = array() ): string {
		return \Rooster\Admin\Ui::select( $name, $options, $value, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_textarea' ) ) {
	function rooster_admin_textarea( string $name, string $value = '', array $opts = array() ): string {
		return \Rooster\Admin\Ui::textarea( $name, $value, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_checks' ) ) {
	function rooster_admin_checks( string $name, array $options, array $values = array(), array $opts = array() ): string {
		return \Rooster\Admin\Ui::checks( $name, $options, $values, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_toggle' ) ) {
	function rooster_admin_toggle( string $name, bool $on, array $opts = array() ): string {
		return \Rooster\Admin\Ui::toggle( $name, $on, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_combo' ) ) {
	function rooster_admin_combo( string $name, array $options, string $value = '', array $opts = array() ): string {
		return \Rooster\Admin\Ui::combo( $name, $options, $value, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_dialog' ) ) {
	function rooster_admin_dialog( string $id, string $title, string $body, array $opts = array() ): string {
		return \Rooster\Admin\Ui::dialog( $id, $title, $body, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_empty' ) ) {
	function rooster_admin_empty( string $title, string $text = '', array $opts = array() ): string {
		return \Rooster\Admin\Ui::empty_state( $title, $text, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_pager' ) ) {
	function rooster_admin_pager( int $page, int $pages, string $base, array $opts = array() ): string {
		return \Rooster\Admin\Ui::pager( $page, $pages, $base, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_table' ) ) {
	function rooster_admin_table( array $columns, array $rows, array $opts = array() ): string {
		return \Rooster\Admin\Ui::table( $columns, $rows, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_progress' ) ) {
	function rooster_admin_progress( float $value, float $max = 100, array $opts = array() ): string {
		return \Rooster\Admin\Ui::progress( $value, $max, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_steps' ) ) {
	function rooster_admin_steps( array $steps, int $current, array $opts = array() ): string {
		return \Rooster\Admin\Ui::steps( $steps, $current, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_stars' ) ) {
	function rooster_admin_stars( int $value, array $opts = array() ): string {
		return \Rooster\Admin\Ui::stars( $value, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_stat' ) ) {
	function rooster_admin_stat( string $label, string $value, array $opts = array() ): string {
		return \Rooster\Admin\Ui::stat( $label, $value, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_chart' ) ) {
	function rooster_admin_chart( string $kind, array $series, array $opts = array() ): string {
		return \Rooster\Admin\Ui::chart( $kind, $series, $opts );
	}
}

if ( ! function_exists( 'rooster_admin_chart_svg' ) ) {
	function rooster_admin_chart_svg( array $spec ): string {
		return \Rooster\Admin\Ui::chart_svg( $spec );
	}
}
if ( ! function_exists( 'rooster_admin_meter' ) ) {
	function rooster_admin_meter( float $value, array $opts = array() ): string {
		return \Rooster\Admin\Ui::meter( $value, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_wizard' ) ) {
	function rooster_admin_wizard( string $id, array $steps, int $current, array $opts = array() ): string {
		return \Rooster\Admin\Ui::wizard( $id, $steps, $current, $opts );
	}
}

if ( ! function_exists( 'rooster_admin_color' ) ) {
	function rooster_admin_color( string $name, string $value = '', array $opts = array() ): string {
		return \Rooster\Admin\Fields::color( $name, $value, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_segmented' ) ) {
	function rooster_admin_segmented( string $name, array $options, string $value = '', array $opts = array() ): string {
		return \Rooster\Admin\Fields::segmented( $name, $options, $value, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_compound' ) ) {
	function rooster_admin_compound( array $parts, array $opts = array() ): string {
		return \Rooster\Admin\Fields::compound( $parts, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_media_picker' ) ) {
	function rooster_admin_media_picker( string $name, array $items, array $opts = array() ): string {
		return \Rooster\Admin\Fields::media_picker( $name, $items, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_repeater' ) ) {
	function rooster_admin_repeater( string $name, array $rows, array $opts = array() ): string {
		return \Rooster\Admin\Fields::repeater( $name, $rows, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_repeater_rows' ) ) {
	function rooster_admin_repeater_rows( $posted, array $fields, array $opts = array() ): array {
		return \Rooster\Admin\Fields::repeater_rows( $posted, $fields, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_ordered_list' ) ) {
	function rooster_admin_ordered_list( array $rows, array $opts = array() ): string {
		return \Rooster\Admin\Fields::ordered_list( $rows, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_windows' ) ) {
	function rooster_admin_windows( string $key, array $windows ): string {
		return \Rooster\Admin\Ui::windows( $key, $windows );
	}
}
if ( ! function_exists( 'rooster_admin_change_row' ) ) {
	function rooster_admin_change_row( string $value_html, array $opts = array() ): string {
		return \Rooster\Admin\Fields::change_row( $value_html, $opts );
	}
}
if ( ! function_exists( 'rooster_admin_secret' ) ) {
	function rooster_admin_secret( string $name, bool $saved, array $opts = array() ): string {
		return \Rooster\Admin\Fields::secret( $name, $saved, $opts );
	}
}
