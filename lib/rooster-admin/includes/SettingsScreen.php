<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class SettingsScreen {

	public const TYPES = array( 'text', 'url', 'number', 'select', 'checkbox', 'multicheck', 'color', 'textarea', 'lines', 'html' );

	public static function admin_menu(): void {
		$registry = Library::registry();
		if ( null === $registry ) {
			return;
		}
		foreach ( $registry->screens() as $slug => $screen ) {
			if ( ! $screen['menu'] ) {
				continue;
			}
			$product = $registry->product( $screen['product'] );
			$parent  = '' !== $screen['parent'] ? $screen['parent'] : ( '' !== $product['home']['parent'] ? $product['home']['parent'] : $product['home']['slug'] );
			add_submenu_page(
				$parent,
				$screen['title'],
				$screen['menu_title'],
				$screen['capability'],
				$slug,
				static function () use ( $slug ): void {
					self::render( $slug );
				}
			);
		}
		add_action( 'admin_init', array( self::class, 'register_settings' ) );
	}

	public const CARD_FIELD = 'rooster_admin_settings_card';

	private static $sanitizing = array();

	public static function register_settings(): void {
		$registry = Library::registry();
		if ( null === $registry ) {
			return;
		}
		foreach ( $registry->screens() as $screen ) {
			if ( ! has_filter( 'sanitize_option_' . $screen['option'], array( self::class, 'complete' ) ) ) {
				add_filter( 'sanitize_option_' . $screen['option'], array( self::class, 'complete' ), 9, 2 );
			}
			if ( $screen['register'] ) {
				register_setting(
					$screen['option_group'],
					$screen['option'],
					array(
						'type'              => 'array',
						'sanitize_callback' => array( self::class, 'sanitize' ),
						'default'           => array(),
						'show_in_rest'      => false,
					)
				);
			}
		}
	}

	public static function complete( $value, $option = '' ) {
		$registry = Library::registry();
		if ( ! is_array( $value ) || null === $registry ) {
			return $value;
		}
		$group = '';
		foreach ( $registry->screens() as $screen ) {
			if ( $screen['option'] === $option ) {
				$group = (string) $screen['option_group'];
				break;
			}
		}
		if ( '' === $group ) {
			return $value;
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), $group . '-options' ) ) {
			return $value;
		}
		if ( ! isset( $_POST[ self::CARD_FIELD ] ) ) {
			return $value;
		}
		foreach ( $registry->screens() as $screen ) {
			if ( $screen['option'] !== $option ) {
				continue;
			}
			foreach ( $screen['groups'] as $group ) {
				$sub = (string) $group['post'];
				if ( isset( $value[ $sub ] ) && ! is_array( $value[ $sub ] ) ) {
					continue;
				}
				foreach ( $group['fields'] as $name => $field ) {
					if ( ! isset( $value[ $sub ] ) || ! array_key_exists( $name, $value[ $sub ] ) ) {
						$value[ $sub ][ $name ] = self::posted( $field, self::value( $screen, $sub, $name, $field ) );
					}
				}
			}
		}
		return $value;
	}

	public static function sanitize( $value ): array {
		$registry = Library::registry();
		$option   = (string) preg_replace( '/^sanitize_option_/', '', (string) current_filter() );
		if ( isset( self::$sanitizing[ $option ] ) ) {
			return is_array( $value ) ? $value : array();
		}
		self::$sanitizing[ $option ] = true;
		try {
			foreach ( null !== $registry ? $registry->screens() : array() as $screen ) {
				if ( $screen['option'] !== $option ) {
					continue;
				}
				if ( is_callable( $screen['sanitize'] ) ) {
					$clean = call_user_func( $screen['sanitize'], $value );
					return is_array( $clean ) ? $clean : array();
				}
				return self::sanitize_fields( $screen, $value );
			}
			return array();
		} finally {
			unset( self::$sanitizing[ $option ] );
		}
	}

	public static function sanitize_fields( array $screen, $value ): array {
		$value = is_array( $value ) ? $value : array();
		$clean = array();
		foreach ( $screen['groups'] as $group ) {
			$sub  = (string) $group['post'];
			$from = isset( $value[ $sub ] ) && is_array( $value[ $sub ] ) ? $value[ $sub ] : array();
			foreach ( $group['fields'] as $name => $field ) {
				if ( array_key_exists( $name, $from ) ) {
					$clean[ $sub ][ $name ] = self::sanitize_field( $field, $from[ $name ] );
				}
			}
		}
		return $clean;
	}

	private static function sanitize_field( array $field, $value ) {
		$text    = static fn( $item ): string => is_scalar( $item ) ? sanitize_text_field( (string) $item ) : '';
		$options = is_array( $field['options'] ?? null ) ? array_map( 'strval', array_keys( $field['options'] ) ) : array();
		switch ( $field['type'] ?? 'text' ) {
			case 'url':
				return esc_url_raw( $text( $value ) );
			case 'number':
				return is_numeric( $value ) ? $value + 0 : '';
			case 'select':
				$value = $text( $value );
				return array() === $options || in_array( $value, $options, true ) ? $value : '';
			case 'checkbox':
				return ! empty( $value ) ? '1' : '0';
			case 'multicheck':
				return array_values( array_intersect( array_map( $text, is_array( $value ) ? $value : array() ), $options ) );
			case 'color':
				return (string) sanitize_hex_color( $text( $value ) );
			case 'textarea':
			case 'lines':
				return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : '';
			case 'html':
				if ( is_callable( $field['sanitize'] ?? null ) ) {
					return call_user_func( $field['sanitize'], $value );
				}
				return is_array( $value ) ? map_deep( $value, $text ) : $text( $value );
			default:
				return $text( $value );
		}
	}

	private static function posted( array $field, $value ) {
		switch ( $field['type'] ) {
			case 'checkbox':
				return ! empty( $value ) ? '1' : '0';
			case 'multicheck':
				return array_map( 'strval', (array) $value );
			case 'textarea':
			case 'lines':
				return is_array( $value ) ? implode( "\n", array_map( 'strval', $value ) ) : (string) $value;
			case 'select':
				$value = is_scalar( $value ) ? (string) $value : '';
				return isset( $field['options'][ $value ] ) || array() === $field['options'] ? $value : (string) array_key_first( $field['options'] );
			case 'html':
				return $value;
			default:
				return is_scalar( $value ) ? (string) $value : ( null === $value ? '' : $value );
		}
	}

	public static function is_current(): bool {
		$registry = Library::registry();
		return null !== $registry && isset( $registry->screens()[ Registry::current_page() ] );
	}

	public static function url( array $screen, array $product ): string {
		$parent = '' !== $screen['parent'] ? $screen['parent'] : ( '' !== $product['home']['parent'] ? $product['home']['parent'] : $product['home']['slug'] );
		return Registry::page_url( $parent, $screen['slug'] );
	}

	public static function card_id( string $slug, string $group ): string {
		return 'rooster-admin-card-' . $slug . '-' . str_replace( '_', '-', $group );
	}

	public static function field_id( string $slug, string $group, string $name ): string {
		return 'rooster-admin-field-' . $slug . '-' . str_replace( '_', '-', $group ) . '-' . str_replace( '_', '-', $name );
	}

	public static function entries_of( array $screen, Registry $registry ): array {
		$product = $registry->product( $screen['product'] );
		if ( null === $product ) {
			return array();
		}
		$first = (string) ( array_key_first( $product['sections'] ) ?? '' );
		$url   = self::url( $screen, $product );
		$root  = $product['slug'] . '/settings/' . $screen['slug'];
		$out = array(
			array(
				'id'           => $root,
				'kind'         => Registry::PAGE,
				'product'      => $product['slug'],
				'section'      => isset( $product['sections'][ $screen['section'] ] ) ? $screen['section'] : $first,
				'title'        => $screen['title'],
				'description'  => $screen['intro'],
				'url'          => $url,
				'icon'         => $screen['icon'],
				'capabilities' => array( $screen['capability'] ),
				'keywords'     => array( 'settings' ),
				'group'        => (string) ( $screen['group'] ?? '' ),
				'audiences'    => (array) ( $screen['audiences'] ?? array() ),
			),
		);
		foreach ( $screen['extra'] as $key => $tab ) {
			$out[] = array(
				'id'           => $product['slug'] . '/settings/' . $screen['slug'] . '/' . $key,
				'kind'         => Registry::PAGE,
				'product'      => $product['slug'],
				'section'      => isset( $product['sections'][ $tab['section'] ] ) ? $tab['section'] : $first,
				'title'        => $tab['title'],
				'description'  => $tab['description'],
				'url'          => add_query_arg( 'tab', $key, $url ),
				'icon'         => $tab['icon'],
				'capabilities' => array( $tab['capability'] ),
				'keywords'     => $tab['keywords'],
				'group'        => (string) ( $tab['group'] ?? '' ),
				'audiences'    => (array) ( $tab['audiences'] ?? array() ),
				'parent'       => $root,
			);
		}
		foreach ( $screen['groups'] as $key => $group ) {
			$section = isset( $product['sections'][ $group['section'] ] ) ? $group['section'] : $first;
			$base    = $root . '/' . $key;
			$out[]   = array(
				'id'           => $base,
				'kind'         => Registry::CARD,
				'product'      => $product['slug'],
				'section'      => $section,
				'group'        => $group['group'],
				'title'        => $group['title'],
				'description'  => $group['description'],
				'url'          => $url . '#' . self::card_id( $screen['slug'], $key ),
				'icon'         => $group['icon'],
				'capabilities' => array( $screen['capability'] ),
				'keywords'     => $group['keywords'],
				'audiences'    => (array) ( $group['audiences'] ?? array() ),
				'parent'       => $root,
			);
			foreach ( $group['fields'] as $name => $field ) {
				$out[] = array(
					'id'           => $base . '/' . $name,
					'kind'         => Registry::SETTING,
					'product'      => $product['slug'],
					'section'      => $section,
					'group'        => $group['group'],
					'title'        => $field['label'],
					'description'  => $field['help'],
					'url'          => $url . '#' . self::field_id( $screen['slug'], $key, $name ),
					'icon'         => '' !== $field['icon'] ? $field['icon'] : $group['icon'],
					'capabilities' => array( $screen['capability'] ),
					'keywords'     => array_merge( $field['keywords'], array_map( 'strval', array_values( $field['options'] ) ) ),
					'audiences'    => (array) ( $group['audiences'] ?? array() ),
					'parent'       => $base,
				);
			}
		}
		return $out;
	}

	public static function render( string $slug ): void {
		$registry = Library::registry();
		$screen   = null !== $registry ? ( $registry->screens()[ $slug ] ?? null ) : null;
		if ( null === $screen || ! current_user_can( $screen['capability'] ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the product's own capability.
			return;
		}
		$tab = Request::key( 'tab' );
		if ( isset( $screen['extra'][ $tab ] ) ) {
			$extra = $screen['extra'][ $tab ];
			if ( ! current_user_can( $extra['capability'] ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the product's own capability.
				return;
			}
			$id      = self::card_id( $screen['slug'], $tab );
			$entry   = $registry->get( $screen['product'] . '/settings/' . $screen['slug'] . '/' . $tab );
			$section = null !== $entry ? (string) $entry['section'] : '';
			$titled  = '' !== $extra['card_title'];
			Markup::out(
				'<div class="wrap rooster-admin rooster-admin-adopt rooster-admin-settings rooster-admin-settings--extra">' . self::head( $registry, $screen, $extra['title'], $extra['icon'], $extra['description'] )
				. '<section class="rooster-admin-card rooster-admin-settings__extra' . ( '' !== $section ? ' ' . esc_attr( Chrome::sec_class( $screen['product'], $section ) ) : '' ) . '" id="' . esc_attr( $id ) . '"' . ( $titled ? ' aria-labelledby="' . esc_attr( $id ) . '-title"' : '' ) . '>'
				. ( $titled ? '<header class="rooster-admin-card__head">' . Icons::svg( $extra['icon'], 18, 'rooster-admin-card__icon' ) . '<h2 class="rooster-admin-card__title" id="' . esc_attr( $id ) . '-title">' . esc_html( $extra['card_title'] ) . '</h2></header>' : '' )
				. '<div class="rooster-admin-card__body">'
			);
			call_user_func( $extra['render'] );
			Markup::out( '</div></section></div>' );
			return;
		}
		$parts = explode( self::FIELDS_MARK, self::html( $registry, $screen, true ) );
		foreach ( $parts as $i => $part ) {
			if ( $i > 0 ) {
				settings_fields( $screen['option_group'] );
			}
			Markup::out( $part );
		}
	}

	private const FIELDS_MARK = '<!--rooster-admin-settings-fields-->';

	private static function head( Registry $registry, array $screen, string $title, string $icon, string $intro, string $board = '' ): string {
		$product = $registry->product( $screen['product'] );
		return '<hr class="wp-header-end" />' . Ui::pagehead(
			$title,
			array(
				'icon'        => $icon,
				'version'     => (string) $product['version'],
				'description' => $intro,
				'board'       => $board,
			)
		);
	}

	public static function html( Registry $registry, array $screen, bool $mark = false ): string {
		$product = $registry->product( $screen['product'] );
		$focus   = Request::key( 'tab' );
		$html    = '<div class="wrap rooster-admin rooster-admin-settings">' . self::head( $registry, $screen, $screen['title'], $screen['icon'], $screen['intro'], $screen['slug'] );
		if ( function_exists( 'settings_errors' ) ) {
			ob_start();
			settings_errors();
			$html .= (string) ob_get_clean();
		}
		if ( $mark ) {
			$hidden = self::FIELDS_MARK;
		} else {
			ob_start();
			settings_fields( $screen['option_group'] );
			$hidden = (string) ob_get_clean();
		}
		$cards = array();
		foreach ( $screen['groups'] as $key => $group ) {
			$entry   = $registry->get( $product['slug'] . '/settings/' . $screen['slug'] . '/' . $key );
			$cards[] = self::card( $registry, $screen, $product, $key, $group, $entry, $focus === $key, $hidden );
		}
		$html .= Board::render( $screen['slug'], array( array( 'key' => 'groups', 'cards' => $cards ) ) );
		return $html . '</div>';
	}

	private static function card( Registry $registry, array $screen, array $product, string $key, array $group, ?array $entry, bool $focus, string $hidden = '' ): string {
		$id      = self::card_id( $screen['slug'], $key );
		$section = null !== $entry ? (string) $entry['section'] : (string) ( array_key_first( $product['sections'] ) ?? '' );
		$html    = '<section class="rooster-admin-card rooster-admin-settings__card ' . esc_attr( Chrome::sec_class( $product['slug'], $section ) ) . ( $focus ? ' is-focus' : '' ) . '" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-title" data-ra-card="' . esc_attr( (string) ( $entry['id'] ?? '' ) ) . '">'
			. '<header class="rooster-admin-card__head">' . Icons::svg( $group['icon'], 18, 'rooster-admin-card__icon' ) . '<h2 class="rooster-admin-card__title" id="' . esc_attr( $id ) . '-title">' . esc_html( $group['title'] ) . '</h2>' . ( null !== $entry ? Chrome::pin_button( $entry ) : '' ) . '</header>'
			. '<div class="rooster-admin-card__body">';
		if ( '' !== $group['description'] ) {
			$html .= '<p class="rooster-admin-card__desc">' . esc_html( $group['description'] ) . '</p>';
		}
		$fields = '<div class="rooster-admin-fields">';
		foreach ( $group['fields'] as $name => $field ) {
			$fields .= self::row( $registry, $screen, $product, $key, $name, $field );
		}
		$fields .= '</div>';
		$html .= States::form(
			$id . '-form',
			$hidden . '<input type="hidden" name="' . esc_attr( self::CARD_FIELD ) . '" value="' . esc_attr( $key ) . '" />' . $fields,
			array(
				'url'    => '',
				'action' => admin_url( 'options.php' ),
				'class'  => 'rooster-admin-settings__form',
			)
		);
		return $html . '</div><div class="rooster-admin-card__footer">' . States::save_button( $id . '-form' ) . '</div></section>';
	}

	public static function value( array $screen, string $group, string $name, array $field ) {
		if ( null !== $screen['value'] ) {
			return call_user_func( $screen['value'], $group, $name );
		}
		$option = get_option( $screen['option'] );
		if ( is_array( $option ) && isset( $option[ $group ] ) && is_array( $option[ $group ] ) && array_key_exists( $name, $option[ $group ] ) ) {
			return $option[ $group ][ $name ];
		}
		return $field['default'];
	}

	private static function row( Registry $registry, array $screen, array $product, string $group, string $name, array $field ): string {
		$id      = self::field_id( $screen['slug'], $group, $name );
		$control = $id . '-control';
		$help    = $id . '-help';
		$entry   = $registry->get( $product['slug'] . '/settings/' . $screen['slug'] . '/' . $group . '/' . $name );
		$stored  = (string) $screen['groups'][ $group ]['post'];
		$value   = self::value( $screen, $stored, $name, $field );
		$post    = $screen['option'] . '[' . $stored . '][' . $name . ']';
		$type    = $field['type'];
		$labels  = in_array( $type, array( 'checkbox', 'multicheck' ), true );
		$html    = '<div class="rooster-admin-field rooster-admin-field--' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '"' . ( $labels ? ' role="group" aria-labelledby="' . esc_attr( $id ) . '-label"' : '' ) . ' data-ra-field="' . esc_attr( (string) ( $entry['id'] ?? '' ) ) . '">';
		$html   .= '<div class="rooster-admin-field__label">' . ( $labels || 'html' === $type ? '<span id="' . esc_attr( $id ) . '-label">' . esc_html( 'checkbox' === $type ? $field['label'] : $field['label'] ) . '</span>' : '<label for="' . esc_attr( $control ) . '">' . esc_html( $field['label'] ) . '</label>' ) . '</div>';
		$html   .= '<div class="rooster-admin-field__control">' . self::control( $type, $control, $post, $value, $field, $help ) . '</div>';
		$html   .= '<div class="rooster-admin-field__pin">' . ( null !== $entry ? Chrome::pin_button( $entry ) : '' ) . '</div>';
		if ( '' !== $field['help'] ) {
			$html .= '<p class="rooster-admin-field__help" id="' . esc_attr( $help ) . '">' . esc_html( $field['help'] ) . '</p>';
		}
		return $html . '</div>';
	}

	public static function control( string $type, string $id, string $name, $value, array $field, string $help ): string {
		$described = '' !== $field['help'] ? ' aria-describedby="' . esc_attr( $help ) . '"' : '';
		switch ( $type ) {
			case 'checkbox':
				return '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" /><label class="rooster-admin-check"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) $value, true, false ) . $described . ' /><span>' . esc_html( (string) ( $field['text'] ?? __( 'On', 'rooster-lms' ) ) ) . '</span></label>';
			case 'multicheck':
				$html = '<input type="hidden" name="' . esc_attr( $name ) . '[]" value="" /><div class="rooster-admin-checks">';
				foreach ( $field['options'] as $opt => $label ) {
					$html .= '<label class="rooster-admin-check"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $opt ) . '"' . checked( in_array( (string) $opt, array_map( 'strval', (array) $value ), true ), true, false ) . ' /><span>' . esc_html( (string) $label ) . '</span></label>';
				}
				return $html . '</div>';
			case 'select':
				$html = '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $described . '>';
				foreach ( $field['options'] as $opt => $label ) {
					$html .= '<option value="' . esc_attr( (string) $opt ) . '"' . selected( (string) $value, (string) $opt, false ) . '>' . esc_html( (string) $label ) . '</option>';
				}
				return $html . '</select>';
			case 'color':
				return '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="rooster-admin-color" data-default-color=""' . $described . ' />';
			case 'textarea':
			case 'lines':
				return '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="' . (int) $field['rows'] . '" class="rooster-admin-textarea"' . $described . '>' . esc_textarea( is_array( $value ) ? implode( "\n", $value ) : (string) $value ) . '</textarea>';
			case 'html':
				$out = null !== $field['render'] ? call_user_func( $field['render'], $id, $name, $value, $field ) : '';
				return is_string( $out ) ? $out : '';
			case 'number':
				return '<input type="number" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="rooster-admin-input rooster-admin-input--short"' . $described . ' />';
			default:
				return '<input type="' . ( 'url' === $type ? 'url' : 'text' ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="rooster-admin-input"' . $described . ' />';
		}
	}
}
