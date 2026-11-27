<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class Ui {

	private static ?bool $forced = null;

	private static array $confirm_printed = array();

	public static function forget(): void {
		self::$confirm_printed = array();
	}

	public static function chrome(): bool {
		if ( null !== self::$forced ) {
			return self::$forced;
		}
		return class_exists( '\Rooster\Admin\Ui' ) && class_exists( '\Rooster\Admin\Library' ) && \Rooster\Admin\Library::booted() && \RoosterLMS\Admin\Home\Chrome::is_ours();
	}

	private static bool $fragment = false;

	public static function admin_fragment( bool $on = true ): bool {
		$was            = self::$fragment;
		self::$fragment = $on;
		return $was;
	}

	public static function kit_markup(): bool {
		return self::chrome() || ( self::$fragment && self::library() );
	}

	private static function library(): bool {
		if ( class_exists( '\Rooster\Admin\Ui', false ) ) {
			return true;
		}
		if ( ! class_exists( '\Rooster\Admin\Library', false ) || '' === \Rooster\Admin\Library::dir() ) {
			return false;
		}
		\Rooster\Admin\Library::ensure_registry();
		return class_exists( '\Rooster\Admin\Ui', false );
	}

	public static function force_chrome( ?bool $on ): void {
		self::$forced = $on;
	}

	public const BUTTONS = array( 'primary', 'secondary', 'outline', 'ghost', 'dim', 'destructive', 'mono' );

	public const BADGES = array( 'primary', 'secondary', 'success', 'warning', 'destructive', 'info', 'mono' );

	public const NOTICES = array( '', 'info', 'success', 'warning', 'destructive' );

	public static function guidance( string $text, array $opts = array() ): string {
		if ( self::kit_markup() && class_exists( '\\Rooster\\Admin\\Guidance' ) ) {
			return \Rooster\Admin\Guidance::text( $text, 'guidance', $opts );
		}
		$id = (string) ( $opts['id'] ?? '' );
		return '<p class="rooster-lms-field__help"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>' . ( '' !== (string) ( $opts['html'] ?? '' ) ? (string) $opts['html'] : esc_html( $text ) ) . '</p>';
	}

	public static function kit_toggle( string $name, bool $on, array $opts = array() ): ?string {
		return self::kit_markup() ? \Rooster\Admin\Ui::toggle( $name, $on, $opts ) : null;
	}

	public static function check( string $input_html, string $label_html, array $opts = array() ): string {
		$more  = (string) ( $opts['class'] ?? '' );
		$attrs = is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array();
		if ( self::kit_markup() && 'lms' !== ( $opts['markup'] ?? '' ) ) {
			return '<label' . self::attrs( array( 'class' => trim( 'rooster-admin-check ' . $more ) ) + $attrs ) . '>' . $input_html . '<span>' . $label_html . '</span></label>';
		}
		$tags = new \WP_HTML_Tag_Processor( $input_html );
		if ( $tags->next_tag( 'input' ) ) {
			$tags->add_class( 'rooster-lms-check__input' );
			$input_html = $tags->get_updated_html();
		}
		return '<label' . self::attrs( array( 'class' => trim( 'rooster-lms-check ' . $more ) ) + $attrs ) . '>' . $input_html . ' ' . $label_html . '</label>';
	}

	public static function checks( string $items_html, array $opts = array() ): string {
		if ( self::kit_markup() ) {
			return '<div class="rooster-admin-checks' . ( ! empty( $opts['inline'] ) ? ' is-inline' : '' ) . ( ! empty( $opts['grid'] ) ? ' is-grid' : '' ) . '">' . $items_html . '</div>';
		}
		return ! empty( $opts['grid'] ) ? '<div class="rooster-lms-field__grid">' . $items_html . '</div>' : $items_html;
	}

	public static function with_unit( string $control_html, string $unit ): string {
		if ( '' === $unit ) {
			return $control_html;
		}
		if ( self::kit_markup() ) {
			return '<span class="rooster-admin-unit">' . $control_html . '<span class="rooster-admin-unit__text">' . esc_html( $unit ) . '</span></span>';
		}
		return $control_html . '<span class="rooster-lms-field__unit">' . esc_html( $unit ) . '</span>';
	}

	public static function kit_field( string $label, string $control_html, array $opts = array() ): ?string {
		if ( ! self::kit_markup() ) {
			return null;
		}
		$for   = (string) ( $opts['for'] ?? '' );
		$field = array(
			'id'        => '' !== $for ? $for : ( '' !== (string) ( $opts['id'] ?? '' ) ? (string) $opts['id'] : wp_unique_id( 'rooster-lms-field-' ) ),
			'label'     => $label,
			'control'   => $control_html,
			'help_html' => '' !== (string) ( $opts['help_html'] ?? '' ) ? (string) $opts['help_html'] : esc_html( (string) ( $opts['help'] ?? '' ) ),
			'required'  => ! empty( $opts['required'] ),
			'group'     => '' === $for,
			'class'     => (string) ( $opts['class'] ?? '' ),
		);
		if ( is_array( $opts['attrs'] ?? null ) ) {
			$field['attrs'] = $opts['attrs'];
		}
		return \Rooster\Admin\Ui::field_row( $field );
	}

	public static function field( string $label, string $control_html, array $opts = array() ): string {
		$kit = self::kit_field( $label, $control_html, $opts );
		if ( null !== $kit ) {
			return $kit;
		}
		$for   = (string) ( $opts['for'] ?? '' );
		$help  = '' !== (string) ( $opts['help_html'] ?? '' ) ? (string) $opts['help_html'] : esc_html( (string) ( $opts['help'] ?? '' ) );
		$attrs = is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array();
		return '<p' . self::attrs( array( 'class' => trim( 'rooster-lms-field ' . (string) ( $opts['class'] ?? '' ) ) ) + $attrs ) . '>'
			. ( '' !== $for ? '<label class="rooster-lms-field__label" for="' . esc_attr( $for ) . '">' . esc_html( $label ) . '</label>' : '<span class="rooster-lms-field__label">' . esc_html( $label ) . '</span>' )
			. $control_html . ( '' !== $help ? '<span class="rooster-lms-field__help">' . $help . '</span>' : '' ) . '</p>';
	}

	public static function media_buttons( string $input_id, bool $has ): string {
		return self::button(
			__( 'Choose image', 'rooster-lms' ),
			'secondary',
			array(
				'data-rooster-lms-media' => $input_id,
				'hidden'                 => true,
			)
		) . ' ' . self::button(
			__( 'Remove', 'rooster-lms' ),
			'dim',
			array(
				'class'                        => 'rooster-lms-button--destructive',
				'data-rooster-lms-media-clear' => $input_id,
				'hidden'                       => ! $has,
			)
		);
	}

	public static function filter_start( string $label, string $control_id ): string {
		if ( self::kit_markup() ) {
			return '<div class="rooster-admin-filters__field"><label class="rooster-admin-filters__label" for="' . esc_attr( $control_id ) . '">' . esc_html( $label ) . '</label>';
		}
		return '<p><label for="' . esc_attr( $control_id ) . '">' . esc_html( $label ) . '</label><br />';
	}

	public static function filter_end(): string {
		return self::kit_markup() ? '</div>' : '</p>';
	}

	public static function filter_actions( string $html ): string {
		return self::kit_markup() ? '<div class="rooster-admin-filters__actions">' . $html . '</div>' : '<p>' . $html . '</p>';
	}

	public static function filters_class( string $page_class = '' ): string {
		return self::kit_markup() ? trim( 'rooster-admin-filters ' . $page_class ) : trim( $page_class . ' rooster-lms-form-row' );
	}

	public static function row_field( string $label, string $control_id, string $control, string $help = '' ): string {
		$kit = self::kit_field(
			$label,
			$control,
			array(
				'for'  => $control_id,
				'help' => $help,
			)
		);
		if ( null !== $kit ) {
			return $kit;
		}
		return '<p><label for="' . esc_attr( $control_id ) . '">' . esc_html( $label ) . '</label><br />' . $control
			. ( '' !== $help ? '<br /><span class="description" id="' . esc_attr( $control_id . '-help' ) . '">' . esc_html( $help ) . '</span>' : '' ) . '</p>';
	}

	public static function kit_grid( string $fields_html ): string {
		return self::kit_markup()
			? '<div class="rooster-admin-fields rooster-admin-fields--stacked rooster-admin-fields--grid">' . $fields_html . '</div>'
			: '<div class="rooster-lms-form-row" style="align-items:flex-start">' . $fields_html . '</div>';
	}

	public static function kit_fields( string $rows_html ): string {
		return self::kit_markup() ? '<div class="rooster-admin-fields rooster-admin-fields--stacked">' . $rows_html . '</div>' : $rows_html;
	}

	public static function search_attrs( string $url, array $keys = array() ): array {
		$p     = self::chrome() ? 'data-ra-' : 'data-rl-';
		$attrs = array(
			$p . 'search'       => str_replace( '%7Bq%7D', '{q}', $url ),
			$p . 'nonce'        => wp_create_nonce( 'wp_rest' ),
			$p . 'search-items' => (string) ( $keys['items'] ?? '' ),
			$p . 'search-value' => (string) ( $keys['value'] ?? 'id' ),
			$p . 'search-label' => (string) ( $keys['label'] ?? 'name' ),
		);
		if ( '' !== (string) ( $keys['meta'] ?? '' ) ) {
			$attrs[ $p . 'search-meta' ] = (string) $keys['meta'];
		}
		return $attrs;
	}

	public static function search_attr( string $url, array $keys = array() ): string {
		$html = '';
		foreach ( self::search_attrs( $url, $keys ) as $name => $value ) {
			$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		return $html;
	}

	public static function input_class( string $ours = 'rooster-lms-input', array $kit = array() ): string {
		if ( ! self::kit_markup() ) {
			return $ours;
		}
		return 'rooster-admin-input' . ( ! empty( $kit['short'] ) ? ' rooster-admin-input--short' : ( ! empty( $kit['medium'] ) ? ' rooster-admin-input--medium' : '' ) ) . ( ! empty( $kit['code'] ) ? ' is-code' : '' );
	}

	public static function textarea_class( string $ours = 'rooster-lms-textarea', array $kit = array() ): string {
		return self::kit_markup() ? 'rooster-admin-textarea' . ( ! empty( $kit['code'] ) ? ' is-code' : '' ) : $ours;
	}

	public static function select_class( string $ours = 'rooster-lms-select' ): string {
		return self::kit_markup() ? 'rooster-admin-select' : $ours;
	}

	public static function button_class( string $variant = 'secondary', array $opts = array() ): string {
		$variant = in_array( $variant, self::BUTTONS, true ) ? $variant : 'secondary';
		$size    = in_array( $opts['size'] ?? '', array( 'sm', 'lg' ), true ) ? (string) $opts['size'] : '';
		$more    = trim( (string) ( $opts['class'] ?? '' ) );
		if ( self::kit_markup() ) {
			$kit = array( 'dim' => 'ghost', 'secondary' => 'outline' )[ $variant ] ?? $variant;
			return 'rooster-admin-button' . ( 'outline' !== $kit ? ' rooster-admin-button--' . $kit : '' ) . ( '' !== $size ? ' rooster-admin-button--' . $size : '' )
				. ( ! empty( $opts['block'] ) ? ' rooster-admin-button--block' : '' ) . ( '' !== $more ? ' ' . $more : '' );
		}
		Assets::enqueue_part( Assets::UI_BUTTON );
		return 'rooster-lms-button rooster-lms-button--' . $variant . ( '' !== $size ? ' rooster-lms-button--' . $size : '' )
			. ( ! empty( $opts['block'] ) ? ' rooster-lms-button--block' : '' ) . ( '' !== $more ? ' ' . $more : '' );
	}

	public static function button( string $label, string $variant = 'secondary', array $attrs = array() ): string {
		$variant = in_array( $variant, self::BUTTONS, true ) ? $variant : 'secondary';
		if ( self::kit_markup() ) {
			$more = preg_split( '/\s+/', trim( (string) ( $attrs['class'] ?? '' ) ) );
			$more = is_array( $more ) ? $more : array();
			if ( in_array( 'rooster-lms-button--destructive', $more, true ) ) {
				$variant = 'destructive';
			}
			$more = array_filter( $more, static fn( string $c ): bool => '' !== $c && ! str_starts_with( $c, 'rooster-lms-button' ) );
			if ( isset( $attrs['class'] ) ) {
				$attrs['class'] = implode( ' ', $more );
			}
			$opts = array( 'variant' => array( 'dim' => 'ghost', 'secondary' => 'outline' )[ $variant ] ?? $variant );
			foreach ( array( 'size', 'block', 'disabled', 'class', 'href', 'type' ) as $key ) {
				if ( isset( $attrs[ $key ] ) ) {
					$opts[ $key ] = $attrs[ $key ];
					unset( $attrs[ $key ] );
				}
			}
			$opts['attrs'] = $attrs;
			return \Rooster\Admin\Ui::button( $label, $opts );
		}
		Assets::enqueue_part( Assets::UI_BUTTON );
		$classes = array( 'rooster-lms-button', 'rooster-lms-button--' . $variant );
		$size    = (string) ( $attrs['size'] ?? '' );
		if ( in_array( $size, array( 'sm', 'lg' ), true ) ) {
			$classes[] = 'rooster-lms-button--' . $size;
		}
		if ( ! empty( $attrs['block'] ) ) {
			$classes[] = 'rooster-lms-button--block';
		}
		$disabled = ! empty( $attrs['disabled'] );
		$link     = isset( $attrs['href'] );
		if ( $disabled && $link ) {
			$classes[] = 'is-disabled';
		}
		if ( ! empty( $attrs['class'] ) ) {
			$classes[] = (string) $attrs['class'];
		}
		unset( $attrs['size'], $attrs['block'], $attrs['disabled'], $attrs['class'] );
		$attrs = array( 'class' => implode( ' ', $classes ) ) + $attrs;
		if ( $link ) {
			if ( $disabled ) {
				unset( $attrs['href'] );
				$attrs['aria-disabled'] = 'true';
				$attrs['role']          = 'link';
				$attrs['tabindex']      = '0';
			}
			return '<a' . self::attrs( $attrs ) . '>' . esc_html( $label ) . '</a>';
		}
		$attrs = array( 'type' => is_string( $attrs['type'] ?? null ) && '' !== $attrs['type'] ? $attrs['type'] : 'button' ) + $attrs;
		if ( $disabled ) {
			$attrs['disabled'] = true;
		}
		return '<button' . self::attrs( $attrs ) . '>' . esc_html( $label ) . '</button>';
	}

	public static function badge( string $label, string $variant = 'secondary', array $opts = array() ): string {
		$parts = preg_split( '/\s+/', trim( $variant ) );
		$parts = is_array( $parts ) ? $parts : array();
		$base  = in_array( $parts[0] ?? '', self::BADGES, true ) ? (string) $parts[0] : 'secondary';
		$more  = trim( (string) ( $opts['class'] ?? '' ) );
		$attrs = is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array();
		$html  = (string) ( $opts['html'] ?? '' );
		if ( self::kit_markup() ) {
			$kit = array(
				'solid' => in_array( 'solid', $parts, true ),
				'sm'    => in_array( 'sm', $parts, true ),
			);
			if ( '' !== $more ) {
				$kit['class'] = $more;
			}
			if ( array() !== $attrs ) {
				$kit['attrs'] = $attrs;
			}
			if ( '' !== $html ) {
				$kit['html'] = $html;
			}
			return \Rooster\Admin\Ui::badge( $label, 'secondary' === $base ? 'mono' : $base, $kit );
		}
		Assets::enqueue_part( Assets::UI_BADGE );
		$classes = 'rooster-lms-badge rooster-lms-badge--' . $base;
		foreach ( array( 'solid', 'sm' ) as $modifier ) {
			if ( in_array( $modifier, $parts, true ) ) {
				$classes .= ' rooster-lms-badge--' . $modifier;
			}
		}
		$classes .= '' !== $more ? ' ' . $more : '';
		return '<span' . self::attrs( array( 'class' => $classes ) + $attrs ) . '>' . ( '' !== $html ? $html : esc_html( $label ) ) . '</span>';
	}

	public static function kit_badge( string $label, string $variant = 'secondary', array $opts = array() ): ?string {
		return self::kit_markup() ? self::badge( $label, $variant, $opts ) : null;
	}

	public static function notice( string $message, string $variant = '', array $opts = array() ): string {
		$variant = in_array( $variant, self::NOTICES, true ) ? $variant : '';
		$detail  = (string) ( $opts['detail'] ?? '' );
		$attrs   = is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array();
		$text    = '' !== (string) ( $opts['html'] ?? '' ) ? (string) $opts['html'] : esc_html( $message );
		if ( self::kit_markup() ) {
			$kit = array( 'inline' => true );
			if ( '' !== $detail ) {
				$kit['detail'] = $detail;
			}
			if ( array() !== $attrs ) {
				$kit['attrs'] = $attrs;
			}
			return \Rooster\Admin\Ui::notice( $text, '' === $variant ? 'mono' : $variant, $kit );
		}
		Assets::enqueue_part( Assets::UI_NOTICE );
		$class   = 'rooster-lms-notice' . ( '' === $variant ? '' : ' rooster-lms-notice--' . $variant ) . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' );
		$role    = 'destructive' === $variant ? 'alert' : 'status';
		return '<div class="' . esc_attr( $class ) . '" role="' . esc_attr( $role ) . '"' . self::attrs( $attrs ) . '><p>' . $text . '</p>' . $detail . '</div>';
	}

	public static function empty_state( string $title, string $text = '', string $action_html = '' ): string {
		if ( self::kit_markup() ) {
			return \Rooster\Admin\Ui::empty_state( $title, $text, array( 'action' => $action_html ) );
		}
		Assets::enqueue_part( Assets::UI_CARD );
		Assets::enqueue_part( Assets::UI_BUTTON );
		$html = '<div class="rooster-lms-empty"><p class="rooster-lms-empty__title">' . esc_html( $title ) . '</p>';
		if ( '' !== $text ) {
			$html .= '<p class="rooster-lms-empty__text">' . esc_html( $text ) . '</p>';
		}
		if ( '' !== $action_html ) {
			$html .= '<p class="rooster-lms-empty__action">' . $action_html . '</p>';
		}
		return $html . '</div>';
	}

	public static function table_scroll( string $label, string $labelledby = '' ): string {
		return '<div class="rooster-lms-table__scroll rooster-lms-table-wrap" role="region" tabindex="0"'
			. ( '' !== $labelledby ? ' aria-labelledby="' . esc_attr( $labelledby ) . '"' : ' aria-label="' . esc_attr( $label ) . '"' ) . '>';
	}

	public static function dialog( string $id, string $title, string $body_html, string $confirm_label, string $variant = 'primary', string $confirm_text = '' ): string {
		if ( self::kit_markup() ) {
			return \Rooster\Admin\Ui::dialog(
				$id,
				$title,
				$body_html,
				array(
					'confirm'      => $confirm_label,
					'variant'      => 'destructive' === $variant ? 'destructive' : '',
					'confirm_word' => $confirm_text,
					'form'         => array( 'method' => 'dialog' ),
					'class'        => 'rooster-lms',
					'attrs'        => array(
						'value'           => 'confirm',
						'data-rl-confirm' => '1',
					),
				)
			);
		}
		Assets::enqueue_part( Assets::UI_DIALOG );
		$heading = $id . '-title';
		$html    = '<dialog class="rooster-lms rooster-lms-dialog" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $heading ) . '"' . ( '' !== $confirm_text ? ' data-rl-confirm-text="' . esc_attr( $confirm_text ) . '"' : '' ) . '>';
		$html   .= '<form method="dialog">';
		$html   .= '<div class="rooster-lms-dialog__header"><h2 id="' . esc_attr( $heading ) . '">' . esc_html( $title ) . '</h2></div>';
		$html   .= '<div class="rooster-lms-dialog__body">' . $body_html;
		if ( '' !== $confirm_text ) {
			$field = $id . '-confirm';
			/* translators: %s: the text to type (an organisation's name). */
			$html .= '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $field ) . '">' . esc_html( sprintf( __( 'Type "%s" to confirm', 'rooster-lms' ), $confirm_text ) ) . '</label>';
			$html .= '<input class="rooster-lms-input" type="text" id="' . esc_attr( $field ) . '" data-rl-confirm-input="1" autocomplete="off" /></p>';
		}
		$html .= '</div><div class="rooster-lms-dialog__footer">';
		$html .= self::button(
			__( 'Cancel', 'rooster-lms' ),
			'outline',
			array(
				'type'           => 'submit',
				'value'          => 'cancel',
				'formnovalidate' => true,
			)
		);
		$html .= self::button(
			$confirm_label,
			$variant,
			array(
				'type'            => 'submit',
				'value'           => 'confirm',
				'data-rl-confirm' => '1',
				'disabled'        => '' !== $confirm_text,
			)
		);
		return $html . '</div></form></dialog>';
	}

	public static function confirm( string $question, string $label, bool $destructive ): array {
		if ( ! self::kit_markup() || ! ( class_exists( '\Rooster\Admin\States' ) || ( function_exists( 'rooster_admin_builders' ) && rooster_admin_builders() ) ) ) {
			return array(
				'attrs'  => array( 'data-rooster-lms-confirm' => $question ),
				'dialog' => '',
			);
		}
		$id                           = 'rl-confirm-' . substr( md5( $question . "\n" . $label . "\n" . ( $destructive ? 'd' : 'a' ) ), 0, 12 );
		$parts                        = preg_split( '/(?<=\?)\s+/u', trim( $question ), 2 );
		$title                        = (string) ( $parts[0] ?? $question );
		$body                         = isset( $parts[1] ) ? '<p>' . esc_html( (string) $parts[1] ) . '</p>' : '';
		$dialog                       = isset( self::$confirm_printed[ $id ] ) ? '' : \Rooster\Admin\States::confirm( $id, $destructive ? 'delete' : 'reset', $title, $body, array( 'confirm' => $label ) );
		self::$confirm_printed[ $id ] = true;
		return array(
			'attrs'  => LibraryTable::confirm_attrs( $id ),
			'dialog' => $dialog,
		);
	}

	public static function stat( string $value, string $label, string $key = '', string $hint = '' ): string {
		if ( self::kit_markup() ) {
			$opts = '' !== $key ? array( 'attrs' => array( 'data-stat' => $key ) ) : array();
			if ( '' !== $hint ) {
				$opts['hint'] = $hint;
			}
			return \Rooster\Admin\Ui::stat( $label, $value, $opts );
		}
		Assets::enqueue_part( Assets::UI_CARD );
		return '<div class="rooster-lms-stat"' . ( '' !== $key ? ' data-stat="' . esc_attr( $key ) . '"' : '' ) . '><span class="rooster-lms-stat__value">' . esc_html( $value ) . '</span><span class="rooster-lms-stat__label">' . esc_html( $label ) . '</span>'
			. ( '' !== $hint ? '<span class="rooster-lms-stat__hint">' . esc_html( $hint ) . '</span>' : '' ) . '</div>';
	}

	public static function card_part(): void {
		Assets::enqueue_part( Assets::UI_CARD );
	}

	public static function attrs( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			$name = (string) preg_replace( '/[^a-zA-Z0-9_:.-]/', '', (string) $name );
			if ( '' === $name || false === $value || null === $value || is_array( $value ) || is_object( $value ) ) {
				continue;
			}
			if ( true === $value ) {
				$out .= ' ' . $name;
				continue;
			}
			$value = in_array( $name, array( 'href', 'src', 'action', 'formaction' ), true ) ? esc_url( (string) $value ) : esc_attr( (string) $value );
			$out  .= ' ' . $name . '="' . $value . '"';
		}
		return $out;
	}
}
