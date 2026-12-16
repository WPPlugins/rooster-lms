<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Ui {

	public const TONES = array( 'primary', 'success', 'warning', 'destructive', 'info', 'mono' );

	public const TIMELINE_STATES = array(
		'draft'     => 'mono',
		'scheduled' => 'info',
		'running'   => 'success',
		'paused'    => 'warning',
		'exhausted' => 'mono',
		'ended'     => 'mono',
		'archived'  => 'mono',
	);

	public const BUTTON_VARIANTS = array( 'outline', 'primary', 'secondary', 'ghost', 'destructive', 'mono' );

	private static function tone( string $tone, string $fallback = 'mono' ): string {
		return in_array( $tone, self::TONES, true ) ? $tone : $fallback;
	}

	public static function attrs( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			if ( null === $value || false === $value ) {
				continue;
			}
			$name = (string) $name;
			if ( 1 !== preg_match( '/^[a-zA-Z][a-zA-Z0-9:_-]*$/', $name ) ) {
				continue;
			}
			if ( true === $value || '' === $value ) {
				$out .= ' ' . $name;
				continue;
			}
			$out .= ' ' . $name . '="' . ( in_array( $name, array( 'href', 'src', 'formaction' ), true ) ? esc_url( (string) $value ) : esc_attr( (string) $value ) ) . '"';
		}
		return $out;
	}

	public static function merge_attrs( array $own, $more ): array {
		$more = is_array( $more ) ? $more : array();
		$add  = trim( (string) ( $more['class'] ?? '' ) );
		unset( $more['class'] );
		if ( '' !== $add ) {
			$own['class'] = trim( (string) ( $own['class'] ?? '' ) . ' ' . $add );
		}
		return $own + $more;
	}

	private static function split_class( $attrs ): array {
		$attrs = is_array( $attrs ) ? $attrs : array();
		$class = trim( (string) ( $attrs['class'] ?? '' ) );
		unset( $attrs['class'] );
		return array( '' !== $class ? ' ' . esc_attr( $class ) : '', $attrs );
	}

	public static function button( string $label, array $opts = array() ): string {
		$reason = (string) ( $opts['reason'] ?? '' );
		if ( '' !== $reason ) {
			$attrs = is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array();
			$rid   = ( '' !== (string) ( $attrs['id'] ?? '' ) ? (string) $attrs['id'] : wp_unique_id( 'rooster-admin-button-' ) ) . '-reason';
			$opts  = array(
				'disabled' => true,
				'reason'   => '',
				'attrs'    => array( 'aria-describedby' => trim( (string) ( $attrs['aria-describedby'] ?? '' ) . ' ' . $rid ) ) + $attrs,
			) + $opts;
			return self::button( $label, $opts ) . '<span class="rooster-admin-reason is-essential" id="' . esc_attr( $rid ) . '">' . esc_html( $reason ) . '</span>';
		}
		$variant = (string) ( $opts['variant'] ?? 'outline' );
		$class   = 'rooster-admin-button' . ( in_array( $variant, self::BUTTON_VARIANTS, true ) && 'outline' !== $variant ? ' rooster-admin-button--' . $variant : '' )
			. ( in_array( $opts['size'] ?? '', array( 'sm', 'lg' ), true ) ? ' rooster-admin-button--' . $opts['size'] : '' )
			. ( ! empty( $opts['block'] ) ? ' rooster-admin-button--block' : '' )
			. ( ! empty( $opts['icon_only'] ) ? ' rooster-admin-button--icon' : '' )
			. ( ! empty( $opts['done'] ) ? ' is-done' : '' )
			. ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' );
		$icon    ='' !== (string) ( $opts['icon'] ?? '' ) ? Icons::svg( (string) $opts['icon'], ! empty( $opts['icon_only'] ) ? 16 : 15 ) : '';
		$text    = ! empty( $opts['icon_only'] ) ? '<span class="screen-reader-text">' . esc_html( $label ) . '</span>' : esc_html( $label );
		$attrs   = is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array();
		$attrs   = self::merge_attrs( array( 'class' => $class ), $attrs );
		$external = ! empty( $opts['external'] ) && '' !== (string) ( $opts['href'] ?? '' );
		$new_tab  = __( '(opens in a new tab)', 'rooster-lms' );
		if ( ! empty( $opts['icon_only'] ) ) {
			$attrs += array(
				'aria-label'  => $external ? $label . ' ' . $new_tab : $label,
				'data-ra-tip' => $label,
			);
		}
		if ( '' !== (string) ( $opts['href'] ?? '' ) ) {
			$attrs += array( 'href' => (string) $opts['href'] );
			if ( $external ) {
				$attrs += array(
					'target' => '_blank',
					'rel'    => 'noopener noreferrer',
				);
			}
			if ( ! empty( $opts['disabled'] ) ) {
				$attrs += array( 'aria-disabled' => 'true' );
			}
			return '<a' . self::attrs( $attrs ) . '>' . $icon . $text . ( $external ? Icons::ui( 'external', 13 ) . ( empty( $opts['icon_only'] ) ? '<span class="screen-reader-text"> ' . esc_html( $new_tab ) . '</span>' : '' ) : '' ) . '</a>';
		}
		$attrs += array( 'type' => in_array( $opts['type'] ?? '', array( 'submit', 'reset' ), true ) ? (string) $opts['type'] : 'button' );
		if ( ! empty( $opts['disabled'] ) ) {
			$attrs += array( 'disabled' => true );
		}
		return '<button' . self::attrs( $attrs ) . '>' . $icon . $text . '</button>';
	}

	public static function badge( string $label, string $tone = 'mono', array $opts = array() ): string {
		$clip  = (int) ( $opts['clip'] ?? 0 );
		$long  = $clip > 0 && mb_strlen( $label ) > $clip;
		$class = ( ! empty( $opts['chip'] ) ? 'rooster-admin-chip' : 'rooster-admin-badge' ) . ' is-' . self::tone( $tone )
			. ( ! empty( $opts['solid'] ) ? ' is-solid' : '' ) . ( ! empty( $opts['sm'] ) ? ' is-sm' : '' ) . ( ! empty( $opts['lg'] ) ? ' is-lg' : '' ) . ( $long ? ' is-clipped' : '' )
			. ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' );
		$attrs = self::merge_attrs( array( 'class' => $class ), $opts['attrs'] ?? null );
		if ( $long ) {
			$attrs += array(
				'data-ra-tip' => (string) ( $opts['tip'] ?? $label ),
				'tabindex'    => '0',
			);
		}
		$html = '<span' . self::attrs( $attrs ) . '>' . ( ! empty( $opts['dot'] ) ? '<span class="rooster-admin-badge__dot" aria-hidden="true"></span>' : '' )
			. ( '' !== (string) ( $opts['icon'] ?? '' ) ? Icons::svg( (string) $opts['icon'], 12 ) : '' );
		if ( '' !== (string) ( $opts['href'] ?? '' ) ) {
			$link = array(
				'class' => 'rooster-admin-chip__link' . ( $long ? ' rooster-admin-badge__text' : '' ),
				'href'  => (string) $opts['href'],
			);
			if ( '' !== (string) ( $opts['href_label'] ?? '' ) ) {
				$link += array(
					'aria-label'  => (string) $opts['href_label'],
					'data-ra-tip' => (string) $opts['href_label'],
				);
			}
			$html .= '<a' . self::attrs( $link + ( is_array( $opts['link_attrs'] ?? null ) ? $opts['link_attrs'] : array() ) ) . '>' . esc_html( $label ) . '</a>';
		} else {
			$text  = '' !== (string) ( $opts['html'] ?? '' ) ? (string) $opts['html'] : esc_html( $label );
			$html .= $long ? '<span class="rooster-admin-badge__text">' . $text . '</span>' : $text;
		}
		$html .= (string) ( $opts['after'] ?? '' );
		if ( ! empty( $opts['chip'] ) && '' !== (string) ( $opts['remove'] ?? '' ) ) {
			$html .= '<button' . self::attrs(
				array(
					'type'       => 'button',
					'class'      => 'rooster-admin-chip__remove',
					'aria-label' => (string) $opts['remove'],
				) + ( is_array( $opts['remove_attrs'] ?? null ) ? $opts['remove_attrs'] : array() )
			) . '>' . Icons::ui( 'close', 12 ) . '</button>';
		}
		return $html . '</span>';
	}

	public static function notice( string $html, string $tone = 'info', array $opts = array() ): string {
		$tone  = in_array( $tone, array( 'info', 'success', 'warning', 'destructive', 'mono' ), true ) ? $tone : 'info';
		$icons = array(
			'info'        => 'info',
			'success'     => 'circle-check',
			'warning'     => 'triangle-alert',
			'destructive' => 'circle-alert',
			'mono'        => 'message-square',
		);
		$icon  = (string) ( $opts['icon'] ?? $icons[ $tone ] );
		$role  = 'destructive' === $tone || 'warning' === $tone ? 'alert' : 'status';
		$class = 'rooster-admin-notice is-' . $tone . ( ! empty( $opts['inline'] ) ? ' is-inline' : '' );
		$split = self::split_class( $opts['attrs'] ?? null );
		$out   = '<div class="' . esc_attr( $class ) . $split[0] . '" role="' . $role . '"' . ( '' !== (string) ( $opts['id'] ?? '' ) ? ' id="' . esc_attr( (string) $opts['id'] ) . '"' : '' ) . self::attrs( $split[1] ) . '>'
			. ( '' !== $icon ? Icons::svg( $icon, 18, 'rooster-admin-notice__icon' ) : '' ) . '<div class="rooster-admin-notice__body">'
			. ( '' !== (string) ( $opts['title'] ?? '' ) ? '<p class="rooster-admin-notice__title">' . esc_html( (string) $opts['title'] ) . '</p>' : '' )
			. '<p class="rooster-admin-notice__text">' . $html . '</p>'
			. ( '' !== (string) ( $opts['detail'] ?? '' ) ? '<div class="rooster-admin-notice__detail">' . (string) $opts['detail'] . '</div>' : '' )
			. ( '' !== (string) ( $opts['actions'] ?? '' ) ? '<div class="rooster-admin-notice__actions">' . (string) $opts['actions'] . '</div>' : '' ) . '</div>';
		if ( ! empty( $opts['dismissible'] ) ) {
			$out .= '<button type="button" class="rooster-admin-notice__x" data-ra-dismiss="" aria-label="' . esc_attr__( 'Dismiss', 'rooster-lms' ) . '">' . Icons::ui( 'close', 14 ) . '</button>';
		}
		return $out . '</div>';
	}

	public static function tabs( array $tabs, string $active, array $opts = array() ): string {
		$split = self::split_class( $opts['attrs'] ?? null );
		$html  = '<nav class="rooster-admin-tabs' . ( ! empty( $opts['sub'] ) ? ' rooster-admin-tabs--sub' : '' ) . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . esc_attr( (string) $opts['class'] ) : '' ) . $split[0] . '" aria-label="' . esc_attr( (string) ( $opts['label'] ?? __( 'Sections of this page', 'rooster-lms' ) ) ) . '"' . self::attrs( $split[1] ) . '><ul class="rooster-admin-tabs__list">';
		foreach ( $tabs as $tab ) {
			if ( ! is_array( $tab ) || '' === (string) ( $tab['label'] ?? '' ) ) {
				continue;
			}
			$id      = (string) ( $tab['id'] ?? sanitize_title( (string) $tab['label'] ) );
			$current = $id === $active;
			$html   .= '<li class="rooster-admin-tabs__item' . ( ! empty( $tab['end'] ) ? ' is-end' : '' ) . '">'
				. '<a class="rooster-admin-tabs__link' . ( $current ? ' is-current' : '' ) . '" href="' . esc_url( (string) ( $tab['url'] ?? '#' ) ) . '"' . ( $current ? ' aria-current="page"' : '' ) . self::attrs( is_array( $tab['attrs'] ?? null ) ? $tab['attrs'] : array() ) . '>'
				. ( '' !== (string) ( $tab['icon'] ?? '' ) ? Icons::svg( (string) $tab['icon'], 15 ) : '' ) . '<span>' . esc_html( (string) $tab['label'] ) . '</span>'
				. ( isset( $tab['count'] ) && null !== $tab['count'] ? '<span class="rooster-admin-tabs__count">' . esc_html( (string) number_format_i18n( (float) $tab['count'] ) ) . '</span>' : '' ) . '</a>';
			if ( $current && '' !== (string) ( $tab['entry'] ?? '' ) && function_exists( 'rooster_admin_pin_button' ) ) {
				$html .= rooster_admin_pin_button( (string) $tab['entry'] );
			}
			$html .= '</li>';
		}
		return $html . '</ul></nav>';
	}

	public static function tab_panels( array $tabs, string $active, array $opts = array() ): string {
		Library::part( 'tab-panels' );
		$list   = array_values( array_filter( $tabs, static fn( $t ): bool => is_array( $t ) && '' !== (string) ( $t['label'] ?? '' ) ) );
		$ids    = array_map( static fn( array $t ): string => (string) ( $t['id'] ?? sanitize_title( (string) $t['label'] ) ), $list );
		$chosen = in_array( $active, $ids, true ) ? $active : (string) ( $ids[0] ?? '' );
		$prefix = (string) ( $opts['id'] ?? wp_unique_id( 'rooster-admin-tabs-' ) );
		$sub    = ! empty( $opts['sub'] );
		$attrs  = self::merge_attrs(
			array(
				'class'             => 'rooster-admin-tabpanels' . ( $sub ? ' is-sub' : '' ) . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' ),
				'id'                => $prefix,
				'data-ra-tabpanels' => '',
			),
			is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array()
		);
		$html   = '<div' . self::attrs( $attrs ) . '><div class="rooster-admin-tabs is-panels' . ( $sub ? ' rooster-admin-tabs--sub' : '' ) . '">'
			. '<ul class="rooster-admin-tabs__list" role="tablist"' . ( '' !== (string) ( $opts['label'] ?? '' ) ? ' aria-label="' . esc_attr( (string) $opts['label'] ) . '"' : '' ) . '>';
		foreach ( $list as $i => $tab ) {
			$id    = $ids[ $i ];
			$on    = $id === $chosen;
			$html .= '<li class="rooster-admin-tabs__item" role="presentation"><button type="button" class="rooster-admin-tabs__link' . ( $on ? ' is-current' : '' ) . '" role="tab" id="' . esc_attr( $prefix . '-tab-' . $id ) . '" aria-controls="' . esc_attr( $prefix . '-panel-' . $id ) . '" aria-selected="' . ( $on ? 'true' : 'false' ) . '" tabindex="' . ( $on ? '0' : '-1' ) . '" data-ra-tab="' . esc_attr( $id ) . '">'
				. ( '' !== (string) ( $tab['icon'] ?? '' ) ? Icons::svg( (string) $tab['icon'], 15 ) : '' )
				. '<span>' . esc_html( (string) $tab['label'] ) . '</span>'
				. ( isset( $tab['count'] ) && null !== $tab['count'] ? '<span class="rooster-admin-tabs__count">' . esc_html( (string) number_format_i18n( (float) $tab['count'] ) ) . '</span>' : '' )
				. ( '' !== (string) ( $tab['marker'] ?? '' ) ? self::tab_marker( (string) $tab['marker'], (string) ( $tab['marker_label'] ?? '' ) ) : '' )
				. '</button></li>';
		}
		$html .= '</ul></div>';
		foreach ( $list as $i => $tab ) {
			$id    = $ids[ $i ];
			$html .= '<div class="rooster-admin-tabpanels__panel" role="tabpanel" id="' . esc_attr( $prefix . '-panel-' . $id ) . '" aria-labelledby="' . esc_attr( $prefix . '-tab-' . $id ) . '" tabindex="0"' . ( $id !== $chosen ? ' hidden' : '' ) . '>' . (string) ( $tab['panel'] ?? '' ) . '</div>';
		}
		return $html . '</div>';
	}

	private static function tab_marker( string $tone, string $label ): string {
		$tone = in_array( $tone, array( 'primary', 'success', 'warning', 'destructive', 'info', 'mono' ), true ) ? $tone : 'mono';
		return '<span class="rooster-admin-tabs__marker is-' . esc_attr( $tone ) . '" data-ra-marker=""><span class="screen-reader-text">, ' . esc_html( '' !== $label ? $label : __( 'needs attention', 'rooster-lms' ) ) . '</span></span>';
	}

	public static function field_row( array $field ): string {
		$id     = (string) ( $field['id'] ?? '' );
		$label  = (string) ( $field['label'] ?? '' );
		$parts  = is_array( $field['parts'] ?? null ) ? $field['parts'] : array();
		$group  = ! empty( $field['group'] ) || array() !== $parts;
		$error  = (string) ( $field['error'] ?? '' );
		$reason = (string) ( $field['reason'] ?? '' );
		$attrs  = is_array( $field['attrs'] ?? null ) ? $field['attrs'] : array();
		$help   = '' !== (string) ( $field['help_html'] ?? '' ) ? (string) $field['help_html'] : esc_html( (string) ( $field['help'] ?? '' ) );
		$hid    = '' !== $help ? (string) ( $field['help_id'] ?? ( '' !== $id ? $id . '-help' : '' ) ) : '';
		$rid    = '' !== $reason && '' !== $id ? $id . '-reason' : '';
		$tied    = array_values( array_filter( array( '' !== $error && '' !== $id ? $id . '-error' : '', $hid, $rid ) ) );
		$control = array() !== $parts ? Fields::compound(
			$parts,
			array(
				'label'  => $label,
				'joiner' => (string) ( $field['joiner'] ?? '' ),
			)
		) : (string) ( $field['control'] ?? '' );
		$named = '' !== $id && ! $group && false !== strpos( $control, 'aria-labelledby="' . esc_attr( $id ) . '-label' );
		if ( array() !== $tied && $group ) {
			$attrs['aria-describedby'] = implode( ' ', array_unique( array_merge( preg_split( '/\s+/', trim( (string) ( $attrs['aria-describedby'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY ), $tied ) ) );
		} elseif ( array() !== $tied && '' !== $id ) {
			$control = self::describe( $control, $id, $tied );
		}
		$html = '<div class="rooster-admin-field' . ( '' !== $error ? ' is-invalid' : '' ) . ( ! empty( $field['wide'] ) ? ' is-wide' : '' ) . ( '' !== (string) ( $field['class'] ?? '' ) ? ' ' . esc_attr( (string) $field['class'] ) : '' ) . '"' . ( $group && '' !== $id ? ' role="group" aria-labelledby="' . esc_attr( $id ) . '-label"' : '' ) . self::attrs( $attrs ) . '>'
			. '<div class="rooster-admin-field__label">' . ( $group || '' === $id ? '<span' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '-label"' : '' ) . '>' : '<label for="' . esc_attr( $id ) . '"' . ( $named ? ' id="' . esc_attr( $id ) . '-label"' : '' ) . '>' )
			. esc_html( $label ) . ( ! empty( $field['required'] ) ? ' <span class="rooster-admin-field__required" aria-hidden="true">*</span>' : '' )
			. ( $group || '' === $id ? '</span>' : '</label>' ) . '</div>'
			. '<div class="rooster-admin-field__control">' . $control . ( '' !== $reason ? '<p class="rooster-admin-reason is-essential"' . ( '' !== $rid ? ' id="' . esc_attr( $rid ) . '"' : '' ) . '>' . esc_html( $reason ) . '</p>' : '' ) . '</div>'
			. '<div class="rooster-admin-field__pin">' . (string) ( $field['pin'] ?? '' ) . '</div>';
		if ( '' !== $error ) {
			$html .= '<p class="rooster-admin-field__error"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '-error"' : '' ) . '>' . Icons::svg( 'circle-alert', 14 ) . esc_html( $error ) . '</p>';
		}
		if ( '' !== $help ) {
			$html .= '<p class="rooster-admin-field__help"' . ( '' !== $hid ? ' id="' . esc_attr( $hid ) . '"' : '' ) . '>' . $help . '</p>';
		}
		return $html . '</div>';
	}

	public static function describe( string $html, string $id, array $ids ): string {
		$pattern = '/<(?:input|select|textarea|button|[a-z][a-z0-9]*(?=[^>]*\srole="textbox"))\b[^>]*\sid="' . preg_quote( esc_attr( $id ), '/' ) . '"[^>]*>/';
		return (string) preg_replace_callback(
			$pattern,
			static function ( array $m ) use ( $ids ): string {
				$tag = $m[0];
				if ( 1 === preg_match( '/\saria-describedby="([^"]*)"/', $tag, $d ) ) {
					$all = array_unique( array_merge( preg_split( '/\s+/', trim( $d[1] ), -1, PREG_SPLIT_NO_EMPTY ), $ids ) );
					return str_replace( $d[0], ' aria-describedby="' . esc_attr( implode( ' ', $all ) ) . '"', $tag );
				}
				return (string) preg_replace( '/\s*\/?>$/', ' aria-describedby="' . esc_attr( implode( ' ', $ids ) ) . '"$0', $tag, 1 );
			},
			$html,
			1
		);
	}

	public static function filter( string $label, string $control, string $id = '', array $opts = array() ): string {
		$tip = (string) ( $opts['tip'] ?? '' );
		return '<div class="rooster-admin-filters__field"' . ( '' !== $tip ? ' data-ra-tip="' . esc_attr( $tip ) . '"' : '' ) . '>'
			. ( '' !== $id ? '<label class="rooster-admin-filters__label" for="' . esc_attr( $id ) . '">' : '<span class="rooster-admin-filters__label">' )
			. esc_html( $label ) . ( '' !== $id ? '</label>' : '</span>' ) . $control . '</div>';
	}

	private static function control_attrs( string $name, array $opts ): array {
		$id    = (string) ( $opts['id'] ?? $name );
		$attrs = array(
			'id'   => $id,
			'name' => $name,
		);
		if ( '' === $name ) {
			unset( $attrs['name'] );
			if ( '' === $id ) {
				unset( $attrs['id'] );
			}
		}
		foreach ( array( 'placeholder', 'autocomplete', 'min', 'max', 'step', 'maxlength', 'pattern', 'inputmode', 'rows', 'aria-label' ) as $key ) {
			if ( isset( $opts[ $key ] ) && '' !== (string) $opts[ $key ] ) {
				$attrs[ $key ] = (string) $opts[ $key ];
			}
		}
		foreach ( array( 'required', 'disabled', 'readonly' ) as $flag ) {
			if ( ! empty( $opts[ $flag ] ) ) {
				$attrs[ $flag ] = true;
			}
		}
		if ( ! empty( $opts['invalid'] ) ) {
			$attrs['aria-invalid']     = 'true';
			$attrs['aria-describedby'] = $id . '-error';
		} elseif ( ! empty( $opts['help'] ) ) {
			$attrs['aria-describedby'] = $id . '-help';
		}
		return $attrs + ( is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array() );
	}

	public static function input( string $name, string $value = '', array $opts = array() ): string {
		$type  = in_array( $opts['type'] ?? '', array( 'text', 'email', 'url', 'number', 'search', 'password', 'date', 'time', 'tel', 'datetime-local', 'month' ), true ) ? (string) $opts['type'] : 'text';
		$attrs = self::merge_attrs(
			array(
				'type'  => $type,
				'class' => 'rooster-admin-input' . self::width( 'input', $opts ) . ( ! empty( $opts['code'] ) ? ' is-code' : '' ) . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' ),
				'value' => $value,
			),
			self::control_attrs( $name, $opts )
		);
		$input = '<input' . self::attrs( $attrs ) . ' />';
		if ( '' !== (string) ( $opts['icon'] ?? '' ) ) {
			$input = '<span class="rooster-admin-inputwrap">' . Icons::svg( (string) $opts['icon'], 15, 'rooster-admin-inputwrap__icon' ) . $input . '</span>';
		}
		if ( '' !== (string) ( $opts['unit'] ?? '' ) ) {
			$input = '<span class="rooster-admin-unit">' . $input . '<span class="rooster-admin-unit__text">' . esc_html( (string) $opts['unit'] ) . '</span></span>';
		}
		return $input;
	}

	private static function width( string $kind, array $opts ): string {
		foreach ( array( 'xs', 'short', 'medium' ) as $width ) {
			if ( ! empty( $opts[ $width ] ) ) {
				return ' rooster-admin-' . $kind . '--' . $width;
			}
		}
		return '';
	}

	public static function select( string $name, array $options, string $value = '', array $opts = array() ): string {
		$counts = is_array( $opts['counts'] ?? null ) ? $opts['counts'] : array();
		unset( $opts['counts'] );
		$attrs = self::merge_attrs( array( 'class' => 'rooster-admin-select' . self::width( 'select', $opts ) . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' ) ), self::control_attrs( $name, $opts ) );
		$html  = '<select' . self::attrs( $attrs ) . '>';
		foreach ( $options as $key => $label ) {
			if ( is_array( $label ) ) {
				$html .= '<optgroup label="' . esc_attr( (string) $key ) . '">';
				foreach ( $label as $k => $l ) {
					$html .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( (string) $k, $value, false ) . '>' . esc_html( (string) $l ) . '</option>';
				}
				$html .= '</optgroup>';
				continue;
			}
			$html .= '<option value="' . esc_attr( (string) $key ) . '"' . selected( (string) $key, $value, false ) . self::counted( (string) $key, (string) $label, $counts ) . '</option>';
		}
		return $html . '</select>';
	}

	public static function count( int $n ): string {
		return '(' . number_format_i18n( $n ) . ')';
	}

	private static function counted( string $key, string $label, array $counts ): string {
		if ( '' === $key || ! array_key_exists( $key, $counts ) ) {
			return '>' . esc_html( $label );
		}
		$n = (int) $counts[ $key ];
		return ' data-ra-label="' . esc_attr( $label ) . '" data-ra-count="' . $n . '">' . esc_html( $label . ' ' . self::count( $n ) );
	}

	public static function count_tag( string $key, array $counts ): string {
		return '' !== $key && array_key_exists( $key, $counts ) ? '<span class="rooster-admin-count" data-ra-count="' . (int) $counts[ $key ] . '">' . esc_html( self::count( (int) $counts[ $key ] ) ) . '</span>' : '';
	}

	public static function textarea( string $name, string $value = '', array $opts = array() ): string {
		$attrs = self::merge_attrs( array( 'class' => 'rooster-admin-textarea' . ( ! empty( $opts['code'] ) ? ' is-code' : '' ) . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' ) ), self::control_attrs( $name, array( 'rows' => (int) ( $opts['rows'] ?? 4 ) ) + $opts ) );
		return '<textarea' . self::attrs( $attrs ) . '>' . esc_textarea( $value ) . '</textarea>';
	}

	public static function file( string $name, array $opts = array() ): string {
		$attrs = self::merge_attrs(
			array(
				'type'  => 'file',
				'class' => 'rooster-admin-file' . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' ),
			),
			self::control_attrs( $name, $opts )
		);
		foreach ( array( 'accept' => 'accept', 'form' => 'form', 'labelledby' => 'aria-labelledby' ) as $key => $attr ) {
			if ( '' !== (string) ( $opts[ $key ] ?? '' ) ) {
				$attrs[ $attr ] = (string) $opts[ $key ];
			}
		}
		if ( '' !== (string) ( $opts['describedby'] ?? '' ) ) {
			$attrs['aria-describedby'] = trim( (string) ( $attrs['aria-describedby'] ?? '' ) . ' ' . (string) $opts['describedby'] );
		}
		foreach ( array( 'multiple', 'hidden' ) as $flag ) {
			if ( ! empty( $opts[ $flag ] ) ) {
				$attrs[ $flag ] = true;
			}
		}
		return '<input' . self::attrs( $attrs ) . ' />';
	}

	public static function checks( string $name, array $options, array $values = array(), array $opts = array() ): string {
		$radio = 'radio' === ( $opts['type'] ?? '' );
		$html  = '<div class="rooster-admin-checks' . ( ! empty( $opts['inline'] ) ? ' is-inline' : '' ) . ( ! empty( $opts['grid'] ) ? ' is-grid' : '' ) . '">';
		if ( ! $radio && ! empty( $opts['switches'] ) ) {
			foreach ( $options as $value => $label ) {
				$html .= self::toggle(
					$name . '[]',
					in_array( (string) $value, array_map( 'strval', $values ), true ),
					array(
						'id'     => '',
						'value'  => (string) $value,
						'label'  => (string) $label,
						'hidden' => false,
					)
				);
			}
			return $html . '</div>';
		}
		foreach ( $options as $value => $label ) {
			$desc  = (string) ( $opts['descriptions'][ $value ] ?? '' );
			$html .= '<label class="rooster-admin-check"><input type="' . ( $radio ? 'radio' : 'checkbox' ) . '" name="' . esc_attr( $name . ( $radio ? '' : '[]' ) ) . '" value="' . esc_attr( (string) $value ) . '"' . checked( in_array( (string) $value, array_map( 'strval', $values ), true ), true, false ) . ' />'
				. '<span>' . esc_html( (string) $label ) . self::count_tag( (string) $value, is_array( $opts['counts'] ?? null ) ? $opts['counts'] : array() ) . ( '' !== $desc ? '<small class="rooster-admin-check__desc">' . esc_html( $desc ) . '</small>' : '' ) . '</span></label>';
		}
		return $html . '</div>';
	}

	public static function toggle( string $name, bool $on, array $opts = array() ): string {
		$attrs = self::merge_attrs(
			array(
				'type'  => 'checkbox',
				'role'  => 'switch',
				'class' => 'rooster-admin-switch__input',
				'value' => (string) ( $opts['value'] ?? '1' ),
			),
			self::control_attrs( $name, $opts )
		);
		if ( '' === $name ) {
			unset( $attrs['name'] );
		}
		if ( '' === ( $attrs['id'] ?? '' ) ) {
			unset( $attrs['id'] );
		}
		if ( $on ) {
			$attrs['checked'] = true;
		}
		$tip  = (string) ( $opts['tip'] ?? '' );
		$desc = '';
		if ( '' !== $tip && isset( $attrs['id'] ) ) {
			$attrs['aria-describedby'] = $attrs['id'] . '-tip';
			$desc                      = '<span class="screen-reader-text" id="' . esc_attr( $attrs['id'] . '-tip' ) . '">' . esc_html( $tip ) . '</span>';
		}
		$hidden = '' !== $name && false !== ( $opts['hidden'] ?? true ) ? '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />' : '';
		$label  = (string) ( $opts['label'] ?? '' );
		if ( ! empty( $opts['bare'] ) ) {
			$attrs['class']      = 'rooster-admin-switch is-bare';
			$attrs['aria-label'] = $attrs['aria-label'] ?? $label;
			return $hidden . '<input' . self::attrs( $attrs ) . ' />' . $desc;
		}
		return '<label class="rooster-admin-switch"' . ( '' !== $tip ? ' data-ra-tip="' . esc_attr( $tip ) . '"' : '' ) . '>' . $hidden . '<input' . self::attrs( $attrs ) . ' /><span class="rooster-admin-switch__track" aria-hidden="true"><span class="rooster-admin-switch__thumb"></span></span>'
			. ( '' !== $label ? '<span class="rooster-admin-switch__label' . ( ! empty( $opts['label_hidden'] ) ? ' screen-reader-text' : '' ) . '">' . esc_html( $label ) . '</span>' : '' ) . $desc . '</label>';
	}

	public static function editable( string $shown_html, array $opts ): string {
		$type  = (string) ( $opts['type'] ?? 'text' );
		$type  = in_array( $type, array( 'text', 'number', 'date', 'datetime', 'select', 'toggle' ), true ) ? $type : 'text';
		$label = (string) ( $opts['label'] ?? '' );
		$attrs = array(
			'class'         => 'rooster-admin-edit' . ( 'toggle' === $type ? ' is-toggle' : '' ),
			'data-ra-edit'  => $type,
			'data-ra-row'   => (string) ( $opts['row'] ?? '' ),
			'data-ra-key'   => (string) ( $opts['key'] ?? '' ),
			'data-ra-value' => (string) ( $opts['value'] ?? '' ),
			'data-ra-label' => $label,
		);
		if ( 'select' === $type && is_string( $opts['options'] ?? null ) ) {
			$attrs['data-ra-options-ref'] = (string) $opts['options'];
		} elseif ( 'select' === $type ) {
			$attrs['data-ra-options'] = self::pairs( (array) ( $opts['options'] ?? array() ) );
		}
		foreach ( array( 'min', 'max', 'step', 'maxlength', 'pattern' ) as $key ) {
			if ( isset( $opts[ $key ] ) && '' !== (string) $opts[ $key ] ) {
				$attrs[ 'data-ra-' . $key ] = (string) $opts[ $key ];
			}
		}
		if ( ! empty( $opts['required'] ) ) {
			$attrs['data-ra-required'] = '';
		}
		if ( 'date' === $type || 'datetime' === $type ) {
			$default = (string) ( $opts['default_time'] ?? '' );
			if ( 1 === preg_match( '/^\d{2}:\d{2}$/', $default ) ) {
				$attrs['data-ra-default-time'] = $default;
			}
			wp_enqueue_script( Filters::HANDLE );
			wp_enqueue_style( Filters::HANDLE );
		}
		if ( 'toggle' === $type ) {
			wp_enqueue_script( 'rooster-admin-table-edit' );
			unset( $attrs['data-ra-label'] );
			return '<span' . self::attrs( $attrs ) . '>' . self::toggle(
				'',
				'1' === (string) ( $opts['value'] ?? '' ),
				array(
					'id'    => '',
					'label' => $label,
					'bare'  => true,
					'attrs' => array( 'data-ra-edit-toggle' => '' ),
				)
			) . '</span>';
		}
		wp_enqueue_script( 'rooster-admin-table-edit' );
		/* translators: %s: the field with its row, "Title of Hair basics". */
		$name = sprintf( __( 'Edit %s', 'rooster-lms' ), $label );
		return '<span' . self::attrs( $attrs ) . '><span class="rooster-admin-edit__shown">' . $shown_html . '</span>'
			. '<button type="button" class="rooster-admin-edit__open" data-ra-edit-open aria-label="' . esc_attr( $name ) . '" data-ra-tip="' . esc_attr( $name ) . '">' . Icons::ui( 'edit', 14 ) . '</button></span>';
	}

	public static function rows( array $columns, array $rows, array $opts = array() ): string {
		Library::table_engine();
		return self::table_rows( array_values( $columns ), $rows, ! empty( $opts['selectable'] ), ! empty( $opts['details'] ), self::move_conf( $opts['move'] ?? null ), ! empty( $opts['cards'] ) );
	}

	private static function sorts( array $columns ): bool {
		foreach ( $columns as $col ) {
			if ( isset( $col['sort'] ) && '' !== (string) ( $col['sort_url'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function move_conf( $move ): ?array {
		if ( true !== $move && ! is_array( $move ) ) {
			return null;
		}
		$move = is_array( $move ) ? $move : array();
		$save = is_array( $move['save'] ?? null ) && '' !== (string) ( $move['save']['url'] ?? '' ) ? $move['save'] : null;
		return array(
			'name'    => preg_replace( '/[^A-Za-z0-9_\[\]-]/', '', (string) ( $move['name'] ?? '' ) ),
			'save'    => null !== $save ? array(
				'url'   => esc_url_raw( (string) $save['url'] ),
				'nonce' => (string) ( $save['nonce'] ?? '' ),
			) : null,
			'default' => array_values( array_map( 'strval', is_array( $move['default'] ?? null ) ? $move['default'] : array() ) ),
			'label'   => (string) ( $move['label'] ?? '' ),
		);
	}

	private static function move_attrs( ?array $move, string $id ): string {
		if ( null === $move ) {
			return '';
		}
		wp_enqueue_script( 'rooster-admin-board' );
		$words = array(
			'saved'  => __( 'Saved', 'rooster-lms' ),
			/* translators: %s: why it was not saved. */
			'failed' => __( 'Not saved: %s', 'rooster-lms' ),
			'back'   => __( 'The row is back where it was.', 'rooster-lms' ),
			'off'    => __( 'Clear the sort, the filters and the search to change the order.', 'rooster-lms' ),
			'bottom' => __( 'Move to the bottom', 'rooster-lms' ),
			'undo'   => __( 'Undo', 'rooster-lms' ),
			'undone' => __( 'Undone.', 'rooster-lms' ),
		);
		return self::attrs(
			array(
				'data-ra-order'      => $id,
				'data-ra-words'      => (string) wp_json_encode( $words ),
				'data-ra-order-save' => null !== $move['save'] ? (string) wp_json_encode( $move['save'] ) : null,
				'data-ra-default'    => array() !== $move['default'] ? (string) wp_json_encode( $move['default'] ) : null,
				'data-ra-order-name' => '' !== $move['label'] ? $move['label'] : null,
			)
		);
	}

	private static function move_foot( array $move, string $id, string $caption ): array {
		$foot   = '';
		$dialog = '';
		$label  = '' !== $move['label'] ? $move['label'] : ( '' !== $caption ? $caption : __( 'Order', 'rooster-lms' ) );
		if ( array() !== $move['default'] ) {
			$foot  .= self::button(
				__( 'Reset to default', 'rooster-lms' ),
				array(
					'variant' => 'ghost',
					'size'    => 'sm',
					'icon'    => 'rotate-ccw',
					'attrs'   => array( 'data-ra-dialog' => $id . '-reset' ),
				)
			);
			$dialog = self::dialog(
				$id . '-reset',
				/* translators: %s: the list's name. */
				sprintf( __( 'Reset the order of "%s"?', 'rooster-lms' ), $label ),
				'<p>' . esc_html__( 'Every row goes back to its default place. What each row shows is kept.', 'rooster-lms' ) . '</p>',
				array(
					'confirm'      => __( 'Reset to default', 'rooster-lms' ),
					'dialog_attrs' => array( 'data-ra-order-reset' => $id ),
				)
			);
		}
		if ( '' === $move['name'] || '' !== $foot ) {
			$foot .= '<span class="rooster-admin-olist__status" role="status" aria-live="polite" data-ra-order-status=""></span>';
		}
		return array( '' !== $foot ? '<div class="rooster-admin-table__order">' . $foot . '</div>' : '', $dialog );
	}

	public static function answer( array $columns, array $rows, array $meta, array $opts = array() ): array {
		$columns  = array_values( $columns );
		$before   = Icons::used();
		$html     = self::rows( $columns, $rows, $opts );
		$per_page = max( 1, (int) ( $meta['per_page'] ?? count( $rows ) ) );
		$filtered = max( 0, (int) ( $meta['filtered'] ?? $meta['total'] ?? count( $rows ) ) );
		$given    = is_array( $opts['totals'] ?? null ) ? $opts['totals'] : array();
		$totals   = array();
		foreach ( $given as $key => $value ) {
			$totals[ $key ] = Guidance::total( $value );
		}
		$tones = array();
		foreach ( $columns as $col ) {
			$key  = (string) ( $col['key'] ?? '' );
			$cell = '' !== $key ? self::total_cell( $col, $given ) : array(
				'html' => '',
				'tone' => '',
			);
			if ( '' !== $cell['html'] || array_key_exists( $key, $given ) ) {
				$totals[ $key ] = $cell['html'];
			}
			if ( '' !== $key && ! empty( $col['bands'] ) ) {
				$tones[ $key ] = $cell['tone'];
			}
		}
		return array(
			'rows'   => $html,
			'meta'   => array(
				'total'    => max( 0, (int) ( $meta['total'] ?? $filtered ) ),
				'filtered' => $filtered,
				'page'     => max( 1, (int) ( $meta['page'] ?? 1 ) ),
				'per_page' => $per_page,
				'pages'    => max( 1, (int) ceil( $filtered / $per_page ) ),
				'orderby'  => (string) ( $meta['orderby'] ?? '' ),
				'order'    => 'desc' === ( $meta['order'] ?? '' ) ? 'desc' : 'asc',
			),
			'totals' => (object) $totals,
			'tones'  => (object) $tones,
			'icons'  => Icons::symbols( array_merge( array_diff( Icons::used(), $before ), self::answer_icons( $html ) ) ),
			'extra'  => $opts['extra'] ?? null,
		);
	}

	public static function icons_of( string $html ): string {
		return Icons::symbols( self::answer_icons( $html ) );
	}

	private static function answer_icons( string $html ): array {
		preg_match_all( '/href="#rooster-admin-i-([a-z0-9-]+)"/', $html, $m );
		return $m[1];
	}

	private static function edit_attrs( $edit ): string {
		if ( ! is_array( $edit ) || '' === (string) ( $edit['url'] ?? '' ) ) {
			return '';
		}
		wp_enqueue_script( 'rooster-admin-table-edit' );
		return self::attrs(
			array(
				'data-ra-edit-url'     => esc_url_raw( (string) $edit['url'] ),
				'data-ra-edit-nonce'   => (string) ( $edit['nonce'] ?? '' ),
				'data-ra-edit-mode'    => in_array( $edit['open'] ?? '', array( 'dblclick', 'click' ), true ) ? (string) $edit['open'] : 'button',
				'data-ra-edit-context' => 'storefront' === ( $edit['context'] ?? '' ) ? 'storefront' : 'admin',
			)
		);
	}

	public static function choices( string $id, array $options ): string {
		return '<template data-ra-choices="' . esc_attr( $id ) . '" data-ra-options="' . esc_attr( self::pairs( $options ) ) . '"></template>';
	}

	private static function pairs( array $options ): string {
		$pairs = array();
		foreach ( $options as $value => $text ) {
			$pairs[] = array( (string) $value, (string) $text );
		}
		return (string) wp_json_encode( $pairs, JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG );
	}

	public static function screen_icon(): string {
		$registry = Library::registry();
		$product  = null !== $registry ? $registry->current_product() : '';
		if ( '' === $product ) {
			return '';
		}
		$id    = $registry->current_id( $registry->visible( $product ) );
		$entry = '' !== $id ? $registry->get( $id ) : null;
		return null !== $entry ? (string) ( $entry['icon'] ?? '' ) : '';
	}

	public static function pagehead( string $title, array $opts = array() ): string {
		$id      = (string) ( $opts['id'] ?? '' );
		$icon    = (string) ( $opts['icon'] ?? '' );
		$meta    = (string) ( $opts['meta'] ?? '' );
		$desc    = (string) ( $opts['description'] ?? '' );
		$board   = (string) ( $opts['board'] ?? '' );
		$tools   = (string) ( $opts['aside'] ?? '' ) . (string) ( $opts['actions'] ?? '' ) . ( '' !== $board ? Board::edit_button( $board, true ) . Board::reset_button( $board, true ) : '' ) . (string) ( $opts['pin'] ?? '' );
		$class   = trim( 'rooster-admin-card rooster-admin-pagehead' . ( ! empty( $opts['record'] ) ? ' is-record' : '' ) . ' ' . (string) ( $opts['class'] ?? '' ) );
		return '<div class="' . esc_attr( $class ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '><div class="rooster-admin-card__head">'
			. '<h1 class="rooster-admin-pagehead__title"' . ( '' !== $id ? ' id="' . esc_attr( $id . '-title' ) . '"' : '' ) . '>'
			. ( '' !== $icon ? Icons::svg( $icon, 22, 'rooster-admin-pagehead__icon' ) : '' ) . esc_html( $title )
			. ( '' !== $meta ? '<span class="rooster-admin-pagehead__meta">' . $meta . '</span>' : '' ) . '</h1>'
			. ( '' !== $tools ? '<div class="rooster-admin-pagehead__actions">' . $tools . '</div>' : '' ) . '</div>'
			. ( '' !== $desc ? '<div class="rooster-admin-card__body"><p class="rooster-admin-card__desc' . ( ! empty( $opts['essential'] ) ? ' is-essential' : '' ) . '">' . esc_html( $desc ) . '</p></div>' : '' )
			. '</div>';
	}

	public static function text_size( string $key, ?string $product = null ): int {
		$registry = Library::registry();
		$product  = $product ?? ( null !== $registry ? $registry->current_product() : '' );
		$user     = get_current_user_id();
		if ( '' === (string) $product || $user <= 0 ) {
			return 3;
		}
		$level = (int) ( ( (array) Prefs::get( $user, Prefs::TEXT_SIZES, $product, array() ) )[ $key ] ?? 3 );
		return isset( Prefs::TEXT_SIZE_LEVELS[ $level ] ) ? $level : 3;
	}

	public static function text_size_button( string $target, array $opts = array() ): string {
		$registry = Library::registry();
		$product  = (string) ( $opts['product'] ?? ( null !== $registry ? $registry->current_product() : '' ) );
		$key      = (string) ( $opts['key'] ?? $target );
		$level    = self::text_size( $key, $product );
		/* translators: %s: the table's text size, "110 %". */
		$label    = (string) ( $opts['label'] ?? __( 'Text size: %s', 'rooster-lms' ) );
		$attrs    = array(
			'data-ra-text-size-for'   => $target,
			'data-ra-text-size-key'   => $key,
			'data-ra-text-size-label' => $label,
		);
		if ( get_current_user_id() > 0 && '' !== $product ) {
			$attrs += array(
				'data-ra-text-size-rest'    => rest_url( Rest::NAMESPACE . Rest::ROUTE ),
				'data-ra-text-size-nonce'   => wp_create_nonce( 'wp_rest' ),
				'data-ra-text-size-product' => $product,
			);
		}
		wp_enqueue_script( 'rooster-admin-table-size' );
		return self::button(
			sprintf( $label, Prefs::TEXT_SIZE_LEVELS[ $level ] . ' %' ),
			array(
				'size'      => (string) ( $opts['size'] ?? 'sm' ),
				'icon'      => 'a-large-small',
				'icon_only' => true,
				'class'     => 'rooster-admin-table__text-size is-tip-end',
				'attrs'     => $attrs,
			)
		);
	}

	private static array $panel_defaults = array();

	public static function panel_open( string $key, array $opts = array() ): string {
		$default                       = in_array( $opts['default'] ?? '', Prefs::PANEL_LAYOUTS, true ) ? (string) $opts['default'] : 'folded';
		self::$panel_defaults[ $key ] = $default;
		$state                         = self::panel_state( $key );
		$layout                        = $state['layout'];
		$float                         = 'floating' === $layout;
		wp_enqueue_script( 'rooster-admin-panel' );
		$class = 'rooster-admin-split'
			. ( in_array( $layout, array( 'left', 'right' ), true ) ? ' is-docked' : '' )
			. ( 'left' === $layout ? ' is-left' : '' )
			. ( $float ? ' is-floating' : '' )
			. ( $float && $state['min'] ? ' is-collapsed' : '' )
			. ( $float && null !== $state['x'] ? ' is-placing' : '' )
			. ( 'wide' === ( $opts['width'] ?? '' ) ? ' is-wide' : '' )
			. ( 'medium' === ( $opts['width'] ?? '' ) ? ' is-medium' : '' );
		$at    = null !== $state['x'] ? $state['x'] . ',' . $state['y'] . ',' . ( $state['w'] ?? '' ) . ',' . ( $state['h'] ?? '' ) : ( null !== $state['w'] ? ',,' . $state['w'] . ',' . ( $state['h'] ?? '' ) : '' );
		return '<div class="' . esc_attr( $class ) . '" data-ra-panel="' . esc_attr( $key ) . '" data-ra-panel-layout="' . esc_attr( $layout ) . '" data-ra-panel-last="' . esc_attr( $state['last'] ) . '"'
			. ( '' !== $at ? ' data-ra-panel-at="' . esc_attr( $at ) . '"' : '' ) . '><div class="rooster-admin-split__main">';
	}

	public static function panel_side( string $key, string $label, array $opts = array() ): string {
		$bar = false === ( $opts['bar'] ?? true ) ? '' : '<div class="rooster-admin-split__bar">' . self::panel_tools( $key ) . '</div>';
		return '</div><aside class="rooster-admin-split__side" id="' . esc_attr( 'rooster-admin-panel-' . $key ) . '" aria-label="' . esc_attr( $label ) . '" tabindex="-1" data-ra-panel-side="">'
			. $bar . '<div class="rooster-admin-split__body">';
	}

	public static function panel_open_button( string $key, string $label ): string {
		return self::button(
			$label,
			array(
				'variant'   => 'ghost',
				'size'      => 'sm',
				'icon'      => 'panel-right-open',
				'icon_only' => true,
				'class'     => 'rooster-admin-split__open is-tip-end',
				'attrs'     => array(
					'aria-controls'        => 'rooster-admin-panel-' . $key,
					'aria-expanded'        => self::panel_docked( $key ) ? 'true' : 'false',
					'data-ra-panel-toggle' => $key,
				),
			)
		);
	}

	public static function panel_tools( string $key ): string {
		$state = self::panel_state( $key );
		$tool  = static fn( string $label, string $icon, array $attrs ): string => self::button(
			$label,
			array(
				'variant'   => 'ghost',
				'size'      => 'sm',
				'icon'      => $icon,
				'icon_only' => true,
				'class'     => 'rooster-admin-split__tool is-tip-end',
				'attrs'     => $attrs + array( 'aria-controls' => 'rooster-admin-panel-' . $key ),
			)
		);
		$html  = '<span class="rooster-admin-split__float-tools">'
			. $tool( __( 'Move the panel: the arrow keys (Shift and an arrow key resizes it), or drag its head', 'rooster-lms' ), 'grip-vertical', array( 'data-ra-panel-grip' => '' ) )
			. $tool( __( 'Fold the panel to its head', 'rooster-lms' ), 'chevron-up', array( 'data-ra-panel-collapse' => '', 'aria-expanded' => $state['min'] ? 'false' : 'true' ) )
			. $tool( __( 'Put the panel back in its place', 'rooster-lms' ), 'rotate-ccw', array( 'data-ra-panel-reset' => '' ) )
			. '</span><span class="rooster-admin-split__layouts" role="group" aria-label="' . esc_attr__( 'Panel layout', 'rooster-lms' ) . '" data-ra-panel-layouts="">';
		foreach ( array(
			'left'     => array( __( 'Dock at the start', 'rooster-lms' ), 'panel-left' ),
			'right'    => array( __( 'Dock at the end', 'rooster-lms' ), 'panel-right' ),
			'floating' => array( __( 'Float over the page', 'rooster-lms' ), 'picture-in-picture-2' ),
		) as $layout => $words ) {
			$html .= $tool( $words[0], $words[1], array( 'data-ra-panel-to' => $layout, 'aria-pressed' => $layout === $state['layout'] ? 'true' : 'false' ) );
		}
		$html .= '</span>';
		return $html . self::button(
			__( 'Fold the panel away', 'rooster-lms' ),
			array(
				'variant'   => 'ghost',
				'size'      => 'sm',
				'icon'      => 'x',
				'icon_only' => true,
				'class'     => 'rooster-admin-split__close is-tip-end',
				'attrs'     => array(
					'aria-controls'       => 'rooster-admin-panel-' . $key,
					'data-ra-panel-close' => '',
				),
			)
		);
	}

	public static function panel_close(): string {
		return '</div></aside></div>';
	}

	public static function panel_toggle( string $key, string $label ): string {
		return self::toggle(
			'',
			self::panel_docked( $key ),
			array(
				'label' => $label,
				'id'    => 'rooster-admin-panel-toggle-' . $key,
				'attrs' => array(
					'aria-controls'        => 'rooster-admin-panel-' . $key,
					'data-ra-panel-toggle' => $key,
				),
			)
		);
	}

	public static function panel_docked( string $key ): bool {
		return 'folded' !== self::panel_state( $key )['layout'];
	}

	public static function panel_state( string $key, ?string $default = null ): array {
		$default  = $default ?? ( self::$panel_defaults[ $key ] ?? 'folded' );
		$default  = in_array( $default, Prefs::PANEL_LAYOUTS, true ) ? $default : 'folded';
		$out      = array(
			'layout' => $default,
			'last'   => 'folded' === $default ? 'right' : $default,
			'x'      => null,
			'y'      => null,
			'w'      => null,
			'h'      => null,
			'min'    => false,
		);
		$registry = Library::registry();
		$product  = null !== $registry ? $registry->current_product() : '';
		$user     = get_current_user_id();
		if ( '' === $product || $user <= 0 ) {
			return $out;
		}
		$all   = (array) Prefs::get( $user, Prefs::PANEL_STATE, $product, array() );
		$state = isset( $all[ $key ] ) ? Prefs::clean_panel( $all[ $key ] ) : null;
		if ( null !== $state ) {
			return $state;
		}
		if ( in_array( $key, (array) Prefs::get( $user, Prefs::PANELS, $product, array() ), true ) ) {
			$out['layout'] = 'right';
			$out['last']   = 'right';
		}
		return $out;
	}

	public static function windows( string $key, array $windows ): string {
		$slug = '/^[a-z0-9][a-z0-9_-]{0,39}$/';
		if ( 1 !== preg_match( $slug, $key ) ) {
			return '';
		}
		$decl = array();
		$main = '';
		foreach ( $windows as $window ) {
			$name = is_array( $window ) ? (string) ( $window['key'] ?? '' ) : '';
			if ( 1 !== preg_match( $slug, $name ) || isset( $decl[ $name ] ) || count( $decl ) >= Prefs::MAX_WINDOWS ) {
				continue;
			}
			$main           = '' === $main && ! empty( $window['main'] ) ? $name : $main;
			$decl[ $name ] = $window;
		}
		if ( array() === $decl ) {
			return '';
		}
		$saved  = self::windows_saved( $key );
		$order  = array_values( array_intersect( $saved['o'], array_keys( $decl ) ) );
		$order  = array_merge( $order, array_values( array_diff( array_keys( $decl ), $order ) ) );
		$states = array();
		foreach ( $decl as $name => $window ) {
			$default         = in_array( $window['default'] ?? '', Prefs::WINDOW_LAYOUTS, true ) ? (string) $window['default'] : 'docked';
			$states[ $name ] = $saved['s'][ $name ] ?? array(
				'layout' => $default,
				'last'   => 'folded' === $default ? 'docked' : $default,
				'x'      => null,
				'y'      => null,
				'w'      => null,
				'h'      => null,
				'min'    => false,
			);
		}
		$docked = array_values( array_filter( $order, static fn( string $name ): bool => 'docked' === $states[ $name ]['layout'] ) );
		$many   = count( $decl ) > 1;
		wp_enqueue_script( 'rooster-admin-windows' );
		$tray = '';
		$row  = '';
		foreach ( $order as $at => $name ) {
			$window = $decl[ $name ];
			$state  = $states[ $name ];
			$label  = (string) ( $window['label'] ?? $name );
			$id     = 'rooster-admin-window-' . $key . '-' . $name;
			$layout = $state['layout'];
			$float  = 'floating' === $layout;
			$place  = $layout;
			if ( 'docked' === $layout ) {
				$i     = (int) array_search( $name, $docked, true );
				$place = count( $docked ) > 1 ? ( 0 === $i ? 'start' : ( count( $docked ) - 1 === $i ? 'end' : '' ) ) : ( 0 === $at ? 'start' : 'end' );
			}
			$tool   = static fn( string $words, string $icon, array $attrs ): string => self::button(
				$words,
				array(
					'variant'   => 'ghost',
					'size'      => 'sm',
					'icon'      => $icon,
					'icon_only' => true,
					'class'     => 'rooster-admin-window__tool is-tip-end',
					'attrs'     => $attrs + array( 'aria-controls' => $id ),
				)
			);
			/* translators: %s: the window's name. */
			$grip  = $tool( sprintf( __( 'Move %s: drag its head, or use the arrow keys (Shift and an arrow key resizes it while it floats)', 'rooster-lms' ), $label ), 'grip-vertical', array( 'data-ra-window-grip' => '' ) );
			$tools = ( $many ? $grip : '' ) . '<span class="rooster-admin-window__float-tools">' . ( $many ? '' : $grip )
				/* translators: %s: the window's name. */
				. $tool( sprintf( __( 'Fold %s to its head', 'rooster-lms' ), $label ), 'chevron-up', array( 'data-ra-window-collapse' => '', 'aria-expanded' => $state['min'] ? 'false' : 'true' ) )
				/* translators: %s: the window's name. */
				. $tool( sprintf( __( 'Put %s back in its place', 'rooster-lms' ), $label ), 'rotate-ccw', array( 'data-ra-window-reset' => '' ) )
				/* translators: %s: the window's name. */
				. '</span><span class="rooster-admin-window__layouts" role="group" aria-label="' . esc_attr( sprintf( __( 'Layout of %s', 'rooster-lms' ), $label ) ) . '" data-ra-window-layouts="">';
			foreach ( array(
				/* translators: %s: the window's name. */
				'start'    => array( __( 'Dock %s at the start', 'rooster-lms' ), 'panel-left' ),
				/* translators: %s: the window's name. */
				'end'      => array( __( 'Dock %s at the end', 'rooster-lms' ), 'panel-right' ),
				/* translators: %s: the window's name. */
				'floating' => array( __( 'Float %s over the page', 'rooster-lms' ), 'picture-in-picture-2' ),
			) as $to => $words ) {
				$tools .= $tool( sprintf( $words[0], $label ), $words[1], array( 'data-ra-window-to' => $to, 'aria-pressed' => $to === $place ? 'true' : 'false' ) );
			}
			/* translators: %s: the window's name. */
			$tools .= '</span>' . $tool( sprintf( __( 'Fold %s away', 'rooster-lms' ), $label ), 'x', array( 'data-ra-window-close' => '' ) );
			$html   = $window['html'] ?? '';
			$bar    = is_string( $html ) || ! is_callable( $html );
			$html   = $bar ? (string) $html : (string) $html( $tools );
			$class  = 'rooster-admin-window is-' . $layout
				. ( $name === $main ? ' is-main' : '' )
				. ( in_array( $window['width'] ?? '', array( 'wide', 'medium' ), true ) ? ' is-' . $window['width'] : '' )
				. ( $float && $state['min'] ? ' is-collapsed' : '' )
				. ( $float && null !== $state['x'] ? ' is-placing' : '' )
				. ( $bar ? ' has-bar' : '' )
				. ( false !== strpos( $html, 'rooster-admin-window__fill' ) ? ' has-fill' : '' )
				. ( array() !== $docked && end( $docked ) === $name ? ' is-end' : '' );
			$at_px  = null !== $state['x'] ? $state['x'] . ',' . $state['y'] . ',' . ( $state['w'] ?? '' ) . ',' . ( $state['h'] ?? '' ) : ( null !== $state['w'] ? ',,' . $state['w'] . ',' . ( $state['h'] ?? '' ) : '' );
			$row   .= '<div' . self::attrs(
				array(
					'class'               => $class,
					'id'                  => $id,
					'tabindex'            => '-1',
					'data-ra-window'      => $name,
					'data-ra-window-name' => $label,
					'data-ra-window-last' => $state['last'],
					'data-ra-window-at'   => '' !== $at_px ? $at_px : null,
				)
			) . '>' . ( $bar ? '<div class="rooster-admin-window__bar"><span class="rooster-admin-window__title">' . esc_html( $label ) . '</span>' . $tools . '</div>' : '' )
				. '<div class="rooster-admin-window__body">' . $html . '</div></div>';
			$tray .= self::button(
				/* translators: %s: the window's name. */
				sprintf( __( 'Show %s', 'rooster-lms' ), $label ),
				array(
					'variant' => 'ghost',
					'size'    => 'sm',
					'icon'    => 'panel-right-open',
					'class'   => 'rooster-admin-windows__show',
					'attrs'   => array(
						'aria-controls'       => $id,
						'data-ra-window-show' => $name,
						'hidden'              => 'folded' !== $layout,
					),
				)
			) . self::button(
				/* translators: %s: the window's name. */
				sprintf( __( 'Dock %s', 'rooster-lms' ), $label ),
				array(
					'variant' => 'ghost',
					'size'    => 'sm',
					'icon'    => 'panel-left',
					'class'   => 'rooster-admin-windows__show',
					'attrs'   => array(
						'aria-controls'       => $id,
						'data-ra-window-dock' => $name,
						'hidden'              => ! ( $float && array() === $docked ),
					),
				)
			);
		}
		$lined = array() === $docked || in_array( 'folded', array_column( $states, 'layout' ), true );
		$words = array(
			/* translators: 1: the window's name, 2: its place among the docked windows, 3: how many are docked. */
			'moved' => __( '%1$s: place %2$d of %3$d', 'rooster-lms' ),
		);
		return '<div' . self::attrs(
			array(
				'class'            => 'rooster-admin-windows' . ( '' !== $main && 'docked' === $states[ $main ]['layout'] ? ' has-main' : '' ) . ( count( $docked ) > 1 ? ' is-many' : '' ),
				'id'               => 'rooster-admin-windows-' . $key,
				'data-ra-windows'  => $key,
				'data-ra-words'    => (string) wp_json_encode( $words ),
			)
		) . '><div class="rooster-admin-windows__tray"' . ( $lined ? '' : ' hidden' ) . '>' . $tray . '</div><div class="rooster-admin-windows__row">' . $row . '</div></div>';
	}

	private static function windows_saved( string $key ): array {
		$none     = array(
			'o' => array(),
			's' => array(),
		);
		$product = Library::product();
		$user    = get_current_user_id();
		if ( '' === $product || $user <= 0 ) {
			return $none;
		}
		$all = (array) Prefs::get( $user, Prefs::WINDOWS, $product, array() );
		return isset( $all[ $key ] ) ? ( Prefs::clean_windows( $all[ $key ] ) ?? $none ) : $none;
	}

	public static function row_actions( array $items ): string {
		$html = '';
		foreach ( $items as $item ) {
			$label = (string) ( $item['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$attrs = array( 'class' => 'rooster-admin-table__action' . ( ! empty( $item['destructive'] ) ? ' is-destructive' : '' ) ) + ( is_array( $item['attrs'] ?? null ) ? $item['attrs'] : array() );
			$url   = (string) ( $item['url'] ?? '' );
			if ( '' !== $url ) {
				$html .= '<a' . self::attrs( array( 'href' => $url ) + $attrs ) . '>' . esc_html( $label ) . '</a>';
			} elseif ( ! empty( $item['button'] ) ) {
				$html .= '<button' . self::attrs( array( 'type' => 'button' ) + $attrs ) . '>' . esc_html( $label ) . '</button>';
			}
		}
		return '' === $html ? '' : '<div class="rooster-admin-table__actions">' . $html . '</div>';
	}

	public static function row_menu( array $items, array $opts = array() ): string {
		$items = array_values( array_filter( $items, static fn( $item ): bool => is_array( $item ) && '' !== (string) ( $item['label'] ?? '' ) ) );
		if ( array() === $items ) {
			return '';
		}
		usort( $items, static fn( array $a, array $b ): int => (int) ! empty( $a['destructive'] ) <=> (int) ! empty( $b['destructive'] ) );
		$id   = '' !== (string) ( $opts['id'] ?? '' ) ? (string) $opts['id'] : wp_unique_id( 'rooster-admin-rowmenu-' );
		$row  = (string) ( $opts['name'] ?? '' );
		$name = (string) ( $opts['label'] ?? '' );
		if ( '' === $name ) {
			/* translators: %s: what the actions act on (a row's name: "Lesson 3"). */
			$name = '' !== $row ? sprintf( __( 'Actions for %s', 'rooster-lms' ), $row ) : __( 'Actions', 'rooster-lms' );
		}
		$list    = '';
		$dialogs = '';
		$run     = null;
		$grouped = false;
		foreach ( $items as $i => $item ) {
			$group = (string) ( $item['group'] ?? '' );
			$key   = ( ! empty( $item['destructive'] ) ? 'd' : 'n' ) . '|' . $group;
			if ( $key !== $run ) {
				$list   .= ( $grouped ? '</div>' : '' ) . ( null !== $run ? '<div class="rooster-admin-rowmenu__sep" role="separator"></div>' : '' );
				$grouped = '' !== $group;
				$list   .= $grouped ? '<div class="rooster-admin-rowmenu__group" role="group" aria-label="' . esc_attr( $group ) . '"><span class="rooster-admin-rowmenu__head" aria-hidden="true">' . esc_html( $group ) . '</span>' : '';
				$run     = $key;
			}
			$list    .= self::row_menu_item( $item, $id . '-' . $i );
			$dialogs .= (string) ( $item['dialog'] ?? '' );
		}
		$list  .= $grouped ? '</div>' : '';
		$button = self::button(
			$name,
			array(
				'variant'   => 'ghost',
				'size'      => 'sm',
				'icon'      => 'ellipsis-vertical',
				'icon_only' => true,
				'class'     => 'rooster-admin-rowmenu__button',
				'attrs'     => array(
					'popovertarget' => $id,
					'aria-haspopup' => 'menu',
					'aria-expanded' => 'false',
					'aria-controls' => $id,
				),
			)
		);
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( 'rooster-admin-row-menu' );
			wp_enqueue_style( 'rooster-admin-row-menu' );
		}
		return '<div class="rooster-admin-rowmenu" data-ra-rowmenu="">' . $button
			. '<div class="rooster-admin-rowmenu__list" id="' . esc_attr( $id ) . '" popover="auto" role="menu" aria-label="' . esc_attr( $name ) . '">' . $list . '</div>'
			. $dialogs . '</div>';
	}

	private static function row_menu_item( array $item, string $id ): string {
		$reason   = (string) ( $item['reason'] ?? '' );
		$disabled = ! empty( $item['disabled'] ) || '' !== $reason;
		$note     = $disabled && '' !== $reason ? $reason : (string) ( $item['description'] ?? '' );
		$given    = is_array( $item['attrs'] ?? null ) ? $item['attrs'] : array();
		$given    = $disabled ? array_intersect_key( $given, array( 'id' => true ) ) : $given;
		$attrs    = array(
			'class' => 'rooster-admin-rowmenu__item' . ( ! empty( $item['destructive'] ) ? ' is-destructive' : '' ) . ( $disabled ? ' is-disabled' : '' ),
			'role'  => 'menuitem',
		);
		$text     = '<span class="rooster-admin-rowmenu__label">' . esc_html( (string) $item['label'] ) . '</span>';
		if ( '' !== $note ) {
			$attrs['aria-describedby'] = trim( (string) ( $given['aria-describedby'] ?? '' ) . ' ' . $id . '-note' );
			$text                     .= '<span class="rooster-admin-rowmenu__note" id="' . esc_attr( $id . '-note' ) . '" aria-hidden="true">' . esc_html( $note ) . '</span>';
		}
		$attrs += $given;
		$inner  = ( '' !== (string) ( $item['icon'] ?? '' ) ? Icons::svg( (string) $item['icon'], 15, 'rooster-admin-rowmenu__icon' ) : '' ) . '<span class="rooster-admin-rowmenu__text">' . $text . '</span>';
		$url    = (string) ( $item['url'] ?? '' );
		if ( $disabled ) {
			return '<button' . self::attrs( array( 'type' => 'button' ) + $attrs + array( 'aria-disabled' => 'true' ) ) . '>' . $inner . '</button>';
		}
		if ( '' !== $url ) {
			return '<a' . self::attrs( array( 'href' => $url ) + $attrs ) . '>' . $inner . '</a>';
		}
		return '<button' . self::attrs( array( 'type' => 'button' ) + $attrs ) . '>' . $inner . '</button>';
	}

	public static function combo( string $name, array $options, $value = '', array $opts = array() ): string {
		$counts   = is_array( $opts['counts'] ?? null ) ? $opts['counts'] : array();
		unset( $opts['counts'] );
		$multiple = ! empty( $opts['multiple'] );
		$values   = array_map( 'strval', is_array( $value ) ? $value : array( $value ) );
		$attrs    = self::merge_attrs(
			array(
				'class'         => 'rooster-admin-select' . self::width( 'select', $opts ) . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' ),
				'data-ra-combo' => '',
			),
			self::control_attrs( $name, array( 'id' => (string) ( $opts['id'] ?? rtrim( $name, '[]' ) ) ) + $opts )
		);
		if ( $multiple ) {
			$attrs['multiple'] = true;
			if ( '' !== $name ) {
				$attrs['name'] = str_ends_with( $name, '[]' ) ? $name : $name . '[]';
			}
		}
		if ( ! empty( $opts['summary'] ) ) {
			$attrs['data-ra-summary'] = '';
		}
		unset( $attrs['placeholder'] );
		if ( '' !== (string) ( $opts['placeholder'] ?? '' ) ) {
			$attrs['data-placeholder'] = (string) $opts['placeholder'];
		}
		foreach ( array( 'search' => 'data-ra-search', 'method' => 'data-ra-search-method', 'nonce' => 'data-ra-nonce', 'items' => 'data-ra-search-items', 'value_key' => 'data-ra-search-value', 'label_key' => 'data-ra-search-label', 'meta_key' => 'data-ra-search-meta' ) as $key => $attr ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- not a query: the search's data attributes, by option name.
			if ( '' !== (string) ( $opts[ $key ] ?? '' ) ) {
				$attrs[ $attr ] = (string) $opts[ $key ];
			}
		}
		$option = static function ( string $key, string $label ) use ( $values, $counts ): string {
			return '<option value="' . esc_attr( $key ) . '"' . ( in_array( $key, $values, true ) ? ' selected' : '' ) . self::counted( $key, $label, $counts ) . '</option>';
		};
		$html   = '<select' . self::attrs( $attrs ) . '>';
		foreach ( $options as $key => $label ) {
			if ( is_array( $label ) ) {
				$html .= '<optgroup label="' . esc_attr( (string) $key ) . '">';
				foreach ( $label as $k => $l ) {
					$html .= $option( (string) $k, (string) $l );
				}
				$html .= '</optgroup>';
				continue;
			}
			$html .= $option( (string) $key, (string) $label );
		}
		return $html . '</select>';
	}

	public static function dialog( string $id, string $title, string $body, array $opts = array() ): string {
		$destructive = 'destructive' === ( $opts['variant'] ?? '' );
		$confirm     = (string) ( $opts['confirm'] ?? __( 'Confirm', 'rooster-lms' ) );
		$word        = (string) ( $opts['confirm_word'] ?? '' );
		$form        = is_array( $opts['form'] ?? null );
		$hooks       = static fn( string $key ): string => self::attrs( is_array( $opts[ $key ] ?? null ) ? $opts[ $key ] : array() );
		$html        = '<dialog class="rooster-admin-dialog rooster-admin-dialog--kit' . ( ! empty( $opts['wide'] ) ? ' is-wide' : '' ) . ( $destructive ? ' is-destructive' : '' ) . ( ! empty( $opts['sheet'] ) ? ' is-sheet' : '' ) . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . esc_attr( (string) $opts['class'] ) : '' ) . '" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-title"' . $hooks( 'dialog_attrs' ) . '>'
			. ( $form ? '<form method="' . esc_attr( (string) ( $opts['form']['method'] ?? 'post' ) ) . '"' . ( '' !== (string) ( $opts['form']['action'] ?? '' ) ? ' action="' . esc_url( (string) $opts['form']['action'] ) . '"' : '' ) . '>' : '' )
			. '<div class="rooster-admin-dialog__header"><h2 id="' . esc_attr( $id ) . '-title"' . $hooks( 'title_attrs' ) . '>' . esc_html( $title ) . '</h2>'
			. '<button type="button" class="rooster-admin-dialog__x" data-ra-dialog-close="" aria-label="' . esc_attr__( 'Close', 'rooster-lms' ) . '">' . Icons::ui( 'close', 16 ) . '</button></div>'
			. '<div class="rooster-admin-dialog__body">' . $body;
		if ( '' !== $word ) {
			$html .= '<p class="rooster-admin-dialog__confirmword"><label for="' . esc_attr( $id ) . '-word">' . sprintf(
				/* translators: %s: the word to type. */
				esc_html__( 'Type %s to confirm', 'rooster-lms' ),
				'<code>' . esc_html( $word ) . '</code>'
			) . '</label><input type="text" class="rooster-admin-input" id="' . esc_attr( $id ) . '-word" data-ra-confirm-word="' . esc_attr( $word ) . '" autocomplete="off" /></p>';
		}
		$html .= '</div><div class="rooster-admin-dialog__footer">';
		if ( '' !== (string) ( $opts['footer_start'] ?? '' ) ) {
			$html .= '<div class="rooster-admin-dialog__start">' . (string) $opts['footer_start'] . '</div>';
		}
		if ( isset( $opts['footer'] ) ) {
			return $html . (string) $opts['footer'] . '</div>' . ( $form ? '</form>' : '' ) . '</dialog>';
		}
		$html .= self::button( (string) ( $opts['cancel'] ?? __( 'Cancel', 'rooster-lms' ) ), array( 'attrs' => ( is_array( $opts['cancel_attrs'] ?? null ) ? $opts['cancel_attrs'] : array() ) + array( 'data-ra-dialog-close' => '' ) ) );
		if ( '' !== $confirm ) {
			$attrs = ( is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array() ) + array( 'data-ra-dialog-confirm' => '' );
			if ( '' !== $word ) {
				$attrs['disabled'] = true;
			}
			$html .= self::button(
				$confirm,
				array(
					'variant' => $destructive ? 'destructive' : 'primary',
					'type'    => $form ? 'submit' : 'button',
					'attrs'   => $attrs,
				)
			);
		}
		return $html . '</div>' . ( $form ? '</form>' : '' ) . '</dialog>';
	}

	public static function picker( string $id, string $title, array $items, array $opts = array() ): string {
		$name   = (string) ( $opts['name'] ?? $id );
		$form   = (string) ( $opts['form'] ?? '' );
		$source = is_array( $opts['source'] ?? null ) ? self::picker_source( $opts['source'] ) : null;
		$single = ! (bool) ( $opts['multiple'] ?? true );
		$tools     = ! $single && (bool) ( $opts['tools'] ?? true );
		$removable = (bool) ( $opts['removable'] ?? true );
		$island = ! empty( $opts['island'] ) || Library::off_chrome();
		if ( ( $island && Library::island_style() ) || ( ( $tools || $removable ) && function_exists( 'wp_enqueue_style' ) ) ) {
			wp_enqueue_style( 'rooster-admin-picker' );
		}
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( 'rooster-admin-picker' );
		}
		/* translators: 1: how many items the search shows, 2: how many the picker lists. */
		$shown = (string) ( $opts['shown'] ?? __( '%1$s of %2$s shown', 'rooster-lms' ) );
		$attrs = array();
		$none  = '<p class="rooster-admin-picker__none" data-ra-picker-none="" hidden>' . esc_html( (string) ( $opts['none'] ?? __( 'Nothing matches the search.', 'rooster-lms' ) ) ) . '</p>';
		if ( null === $source ) {
			$total = self::picker_total( $items );
			/* translators: %s: how many items the picker lists. */
			$sub   = sprintf( (string) ( $opts['total'] ?? _n( '%s item', '%s items', $total, 'rooster-lms' ) ), number_format_i18n( $total ) );
			$head  = '<p class="rooster-admin-picker__sub" data-ra-picker-total="' . esc_attr( (string) $total ) . '" data-shown="' . esc_attr( $shown ) . '" data-all="' . esc_attr( $sub ) . '">' . esc_html( $sub ) . '</p>';
			$taken = false;
			$body  = self::picker_list( $items, $name, $id, $form, $single, $taken ) . $none;
			$after = '';
		} else {
			$attrs = array(
				'data-ra-picker-source' => (string) wp_json_encode( $source ),
				/* translators: %s: how many results the search has shown so far. */
				'data-loaded'           => (string) ( $opts['loaded'] ?? __( '%s shown', 'rooster-lms' ) ),
				'data-shown'            => $shown,
				'data-searching'        => (string) ( $opts['searching'] ?? __( 'Searching…', 'rooster-lms' ) ),
				'data-failed'           => (string) ( $opts['failed'] ?? __( 'The search failed. Try again.', 'rooster-lms' ) ),
				/* translators: %s: how many results a page holds. */
				'data-capped'           => (string) ( $opts['capped'] ?? __( 'The first %s are shown: type more of a name to narrow the search.', 'rooster-lms' ) ),
				/* translators: %s: how many characters must be typed. */
				'data-type-more'        => (string) ( $opts['type_more'] ?? __( 'Type at least %s characters to search.', 'rooster-lms' ) ),
				/* translators: %s: how many variations. */
				'data-kids-one'         => (string) ( $opts['kids_one'] ?? _n( '%s variation', '%s variations', 1, 'rooster-lms' ) ),
				/* translators: %s: how many variations. */
				'data-kids-many'        => (string) ( $opts['kids_many'] ?? _n( '%s variation', '%s variations', 2, 'rooster-lms' ) ),
			);
			$chosen = '';
			$store  = '';
			foreach ( $items as $item ) {
				$value = is_array( $item ) ? (string) ( $item['value'] ?? '' ) : '';
				if ( '' === $value ) {
					continue;
				}
				if ( $single && '' !== $store ) {
					break;
				}
				$label   = '' !== (string) ( $item['label'] ?? '' ) ? (string) $item['label'] : $value;
				$parent  = (string) ( $item['parent'] ?? '' );
				$chosen .= self::picker_row( $value, $label, $label, $parent, (string) ( $item['note'] ?? '' ), true, false, $single );
				$store  .= '<input' . self::attrs(
					array(
						'type'        => 'hidden',
						'name'        => $name . ( $single ? '' : '[]' ),
						'value'       => $value,
						'data-label'  => $label,
						'data-parent' => '' !== $parent ? $parent : null,
						'form'        => '' !== $form ? $form : null,
					)
				) . ' />';
			}
			$head  = '<p class="rooster-admin-picker__sub" data-ra-picker-sub=""></p>';
			$body  = '<div class="rooster-admin-picker__chosen" data-ra-picker-chosen=""' . ( '' === $chosen ? ' hidden' : '' ) . '><p class="rooster-admin-picker__group" id="' . esc_attr( $id ) . '-chosen">' . esc_html( (string) ( $opts['chosen'] ?? __( 'Chosen', 'rooster-lms' ) ) ) . '</p>'
				. '<ul class="rooster-admin-picker__list" aria-labelledby="' . esc_attr( $id ) . '-chosen">' . $chosen . '</ul></div>'
				. '<ul class="rooster-admin-picker__list" data-ra-picker-results=""></ul>'
				. '<p class="rooster-admin-picker__state" data-ra-picker-state="" role="status" aria-live="polite"></p>'
				. '<div class="rooster-admin-picker__more" data-ra-picker-more="" hidden>' . self::button( (string) ( $opts['more'] ?? __( 'Show more', 'rooster-lms' ) ), array( 'size' => 'sm', 'variant' => 'ghost', 'attrs' => array( 'data-ra-picker-next' => '' ) ) ) . '</div>'
				. '<p class="rooster-admin-picker__capped" data-ra-picker-capped="" hidden></p>' . $none;
			if ( function_exists( 'wp_enqueue_style' ) ) {
				wp_enqueue_style( 'rooster-admin-picker' );
			}
			$after = '<div class="rooster-admin-picker__store" data-ra-picker-store="" data-name="' . esc_attr( $name ) . '"' . ( '' !== $form ? ' data-form="' . esc_attr( $form ) . '"' : '' ) . ' hidden>' . $store . '</div>'
				. '<template data-ra-picker-row="">' . self::picker_row( '', '', '', '', '', false, true, $single ) . '</template>';
		}
		/* translators: %s: the number of items picked. */
		$html = '<dialog class="rooster-admin-dialog rooster-admin-dialog--kit rooster-admin-picker' . ( ! empty( $opts['wide'] ) ? ' is-wide' : '' ) . '" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-title" data-ra-picker="" data-empty="' . esc_attr( (string) ( $opts['empty'] ?? __( 'Nothing picked', 'rooster-lms' ) ) ) . '" data-one="' . esc_attr( (string) ( $opts['one'] ?? __( '%s item selected', 'rooster-lms' ) ) ) . '" data-many="' . esc_attr( (string) ( $opts['many'] ?? __( '%s items selected', 'rooster-lms' ) ) ) . '"' . ( $single ? ' data-ra-picker-single=""' : '' ) . self::attrs( $attrs ) . '>'
			. '<div class="rooster-admin-dialog__header"><h2 id="' . esc_attr( $id ) . '-title">' . esc_html( $title ) . '</h2>' . $head
			. '<button type="button" class="rooster-admin-dialog__x" data-ra-dialog-close="" aria-label="' . esc_attr__( 'Close', 'rooster-lms' ) . '">' . Icons::ui( 'close', 16 ) . '</button></div>'
			. '<div class="rooster-admin-picker__search">' . self::input( $id . '-search', '', array( 'type' => 'search', 'icon' => 'search', 'placeholder' => (string) ( $opts['search'] ?? __( 'Search…', 'rooster-lms' ) ), 'attrs' => array( 'data-ra-picker-search' => '', 'aria-label' => (string) ( $opts['search'] ?? __( 'Search', 'rooster-lms' ) ) ) ) ) . ( $tools ? self::picker_tools( $opts ) : '' ) . '</div>'
			. '<div class="rooster-admin-dialog__body rooster-admin-picker__body">' . $body . '</div>'
			. ( $removable ? '<template data-ra-picker-chip="">' . self::badge(
				'',
				'primary',
				array(
					'chip'         => true,
					'html'         => '<span class="rooster-admin-badge__text"></span>',
					/* translators: %s: a chosen item's name. */
					'remove'       => (string) ( $opts['remove'] ?? __( 'Remove %s', 'rooster-lms' ) ),
					'remove_attrs' => array( 'data-ra-picker-remove' => '' ),
				)
			) . '</template>' : '' )
			/* translators: %s: the number of items picked. */
			. '<div class="rooster-admin-dialog__footer rooster-admin-picker__foot"><span class="rooster-admin-picker__selected" data-ra-picker-count="">' . esc_html( sprintf( (string) ( $opts['many'] ?? __( '%s items selected', 'rooster-lms' ) ), '0' ) ) . '</span>'
			. self::button( (string) ( $opts['cancel'] ?? __( 'Cancel', 'rooster-lms' ) ), array( 'attrs' => array( 'data-ra-dialog-close' => '' ) ) )
			. self::button( (string) ( $opts['done'] ?? __( 'Done', 'rooster-lms' ) ), array( 'variant' => 'primary', 'attrs' => array( 'data-ra-dialog-confirm' => '' ) ) ) . '</div>'
			. $after . '</dialog>';
		return $island ? '<div class="rooster-admin rooster-admin-island">' . $html . '</div>' : $html;
	}

	private static function picker_source( array $source ): array {
		$url  = static function ( $value ): string {
			$value = str_replace( array( '{q}', '%7Bq%7D', '%7bq%7d' ), 'RAPICKERQ', (string) $value );
			return str_replace( 'RAPICKERQ', '{q}', esc_url_raw( $value ) );
		};
		$path = static fn( $value ): string => (string) preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) $value );
		$word = static fn( $value ): string => (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $value );
		$keys = array(
			'value'    => 'id',
			'label'    => 'text',
			'note'     => '',
			'count'    => '',
			'badge'    => '',
			'children' => 'children',
		);
		foreach ( $keys as $key => $default ) {
			if ( isset( $source['keys'][ $key ] ) && is_scalar( $source['keys'][ $key ] ) ) {
				$keys[ $key ] = $path( $source['keys'][ $key ] );
			}
		}
		$params = array();
		foreach ( is_array( $source['params'] ?? null ) ? $source['params'] : array() as $key => $value ) {
			if ( is_scalar( $value ) && '' !== $word( $key ) ) {
				$params[ $word( $key ) ] = is_bool( $value ) ? ( $value ? '1' : '' ) : (string) $value;
			}
		}
		$children = is_array( $source['children'] ?? null ) ? $source['children'] : array();
		return array(
			'url'      => $url( $source['url'] ?? '' ),
			'action'   => $word( $source['action'] ?? '' ),
			'nonce'    => $word( $source['nonce'] ?? '' ),
			'params'   => (object) $params,
			'items'    => $path( $source['items'] ?? 'results' ),
			'keys'     => $keys,
			'more'     => $path( $source['more'] ?? 'more' ),
			'total'    => $path( $source['total'] ?? 'total' ),
			'limit'    => absint( $source['limit'] ?? 0 ),
			'min'      => absint( $source['min'] ?? 0 ),
			'children' => array() !== $children ? array(
				'url'    => '' !== (string) ( $children['url'] ?? '' ) ? $url( $children['url'] ) : '',
				'action' => $word( $children['action'] ?? '' ),
				'param'  => '' !== $word( $children['param'] ?? '' ) ? $word( $children['param'] ) : 'parent',
			) : null,
		);
	}

	private static function picker_tools( array $opts ): string {
		return '<div class="rooster-admin-picker__tools" data-ra-picker-tools="">'
			. self::button( (string) ( $opts['all'] ?? __( 'Select all shown', 'rooster-lms' ) ), array( 'size' => 'sm', 'variant' => 'ghost', 'attrs' => array( 'data-ra-picker-all' => '' ) ) )
			. self::button( (string) ( $opts['clear'] ?? __( 'Clear', 'rooster-lms' ) ), array( 'size' => 'sm', 'variant' => 'ghost', 'attrs' => array( 'data-ra-picker-clear' => '' ) ) )
			. '<span' . self::attrs(
				array(
					'class'               => 'rooster-admin-picker__said',
					'data-ra-picker-said' => '',
					/* translators: %s: how many items "Select all shown" ticked (one). */
					'data-one'            => (string) ( $opts['added_one'] ?? _n( '%s item added.', '%s items added.', 1, 'rooster-lms' ) ),
					/* translators: %s: how many items "Select all shown" ticked (none or several). */
					'data-many'           => (string) ( $opts['added_many'] ?? _n( '%s item added.', '%s items added.', 2, 'rooster-lms' ) ),
					'data-part'           => (string) ( $opts['partial'] ?? __( 'Only those shown: more match the search.', 'rooster-lms' ) ),
					'role'                => 'status',
					'aria-live'           => 'polite',
				)
			) . '></span></div>';
	}

	private static function picker_row( string $value, string $shown, string $label, string $parent, string $note, bool $checked, bool $template = false, bool $single = false ): string {
		$text = implode( '<span class="rooster-admin-picker__sep" aria-hidden="true">›</span>', array_map( 'esc_html', '' !== $shown ? explode( ' › ', $shown ) : array() ) );
		return '<li class="rooster-admin-picker__item"><div class="rooster-admin-picker__row">'
			. ( $template ? '<button type="button" class="rooster-admin-picker__toggle" aria-expanded="false" aria-label="' . esc_attr__( 'Show the variations', 'rooster-lms' ) . '">' . Icons::ui( 'chevron', 14 ) . '</button>' : '' )
			. '<label class="rooster-admin-picker__check"><input' . self::attrs(
				array(
					'type'        => $single ? 'radio' : 'checkbox',
					'value'       => $value,
					'checked'     => $checked,
					'data-label'  => $label,
					'data-parent' => '' !== $parent ? $parent : null,
				)
			) . ' /><span class="rooster-admin-picker__label">' . $text
			. ( '' !== $note ? ' <span class="rooster-admin-picker__note">[' . esc_html( $note ) . ']</span>' : '' ) . '</span></label>'
			. ( $template ? self::badge( '', 'mono', array( 'sm' => true, 'attrs' => array( 'data-ra-picker-badge' => '' ) ) ) . self::badge( '', 'info', array( 'sm' => true, 'attrs' => array( 'data-ra-picker-kids' => '' ) ) ) : '' )
			. '</div>' . ( $template ? '<div class="rooster-admin-picker__children" hidden></div>' : '' ) . '</li>';
	}

	private static function picker_total( array $items ): int {
		$n = 0;
		foreach ( $items as $item ) {
			if ( is_array( $item ) && '' !== (string) ( $item['label'] ?? '' ) ) {
				$n += 1 + ( is_array( $item['children'] ?? null ) ? self::picker_total( $item['children'] ) : 0 );
			}
		}
		return $n;
	}

	private static function picker_list( array $items, string $name, string $id, string $form = '', bool $single = false, bool &$taken = false ): string {
		$html = '<ul class="rooster-admin-picker__list">';
		foreach ( $items as $i => $item ) {
			if ( ! is_array( $item ) || '' === (string) ( $item['label'] ?? '' ) ) {
				continue;
			}
			$children = is_array( $item['children'] ?? null ) ? $item['children'] : array();
			$path     = explode( ' › ', (string) $item['label'] );
			$label    = implode( '<span class="rooster-admin-picker__sep" aria-hidden="true">›</span>', array_map( 'esc_html', $path ) );
			$checked  = ! empty( $item['checked'] ) && ! ( $single && $taken );
			$taken    = $taken || $checked;
			$html    .= '<li class="rooster-admin-picker__item' . ( array() !== $children ? ' has-children' : '' ) . '"><div class="rooster-admin-picker__row">'
				. ( array() !== $children ? '<button type="button" class="rooster-admin-picker__toggle" aria-expanded="false" aria-label="' . esc_attr__( 'Show the variations', 'rooster-lms' ) . '">' . Icons::ui( 'chevron', 14 ) . '</button>' : '' )
				. '<label class="rooster-admin-picker__check"><input type="' . ( $single ? 'radio' : 'checkbox' ) . '" name="' . esc_attr( $name ) . ( $single ? '' : '[]' ) . '" value="' . esc_attr( (string) ( $item['value'] ?? $i ) ) . '"' . ( $checked ? ' checked' : '' ) . ( '' !== $form ? ' form="' . esc_attr( $form ) . '"' : '' ) . ' data-label="' . esc_attr( end( $path ) ) . '" /><span class="rooster-admin-picker__label">' . $label
				. ( '' !== (string) ( $item['note'] ?? '' ) ? ' <span class="rooster-admin-picker__note">[' . esc_html( (string) $item['note'] ) . ']</span>' : '' )
				. ( isset( $item['count'] ) && null !== $item['count'] ? ' <span class="rooster-admin-picker__count">(' . esc_html( (string) $item['count'] ) . ')</span>' : '' ) . '</span></label>'
				/* translators: %s: how many variations. */
				. ( array() !== $children ? self::badge( sprintf( _n( '%s variation', '%s variations', count( $children ), 'rooster-lms' ), number_format_i18n( count( $children ) ) ), 'info', array( 'sm' => true ) ) : '' )
				. '</div>' . ( array() !== $children ? '<div class="rooster-admin-picker__children" hidden>' . self::picker_list( $children, $name, $id, $form, $single, $taken ) . '</div>' : '' ) . '</li>';
		}
		return $html . '</ul>';
	}

	public static function toast_region(): string {
		return '<div class="rooster-admin-toasts" id="rooster-admin-toasts" aria-live="polite" aria-atomic="false"></div>';
	}

	public static function empty_state( string $title, string $text = '', array $opts = array() ): string {
		return '<div class="rooster-admin-empty' . ( ! empty( $opts['compact'] ) ? ' is-compact' : '' ) . '">'
			. '<span class="rooster-admin-empty__icon" aria-hidden="true">' . Icons::svg( (string) ( $opts['icon'] ?? 'inbox' ), 28 ) . '</span>'
			. '<p class="rooster-admin-empty__title">' . esc_html( $title ) . '</p>'
			. ( '' !== $text ? '<p class="rooster-admin-empty__text">' . esc_html( $text ) . '</p>' : '' )
			. ( '' !== (string) ( $opts['action'] ?? '' ) ? '<div class="rooster-admin-empty__action">' . (string) $opts['action'] . '</div>' : '' ) . '</div>';
	}

	public static function pager( int $page, int $pages, $base, array $opts = array() ): string {
		$url  = static fn( int $n ): string => ! is_string( $base ) && is_callable( $base ) ? (string) $base( $n ) : Request::view_url( str_contains( (string) $base, '%d' ) ? sprintf( (string) $base, $n ) : add_query_arg( 'paged', $n, (string) $base ) );
		$page = max( 1, min( $page, max( 1, $pages ) ) );
		$html = '<nav class="rooster-admin-pager" aria-label="' . esc_attr( (string) ( $opts['label'] ?? __( 'Pages', 'rooster-lms' ) ) ) . '">';
		if ( isset( $opts['total'] ) ) {
			/* translators: %s: the number of items. */
			$html .= '<span class="rooster-admin-pager__count">' . esc_html( sprintf( _n( '%s item', '%s items', (int) $opts['total'], 'rooster-lms' ), number_format_i18n( (int) $opts['total'] ) ) ) . '</span>';
		}
		$html .= '<ul class="rooster-admin-pager__list">';
		$link  = static function ( int $n, string $label, bool $current = false, string $class = '', string $name = '' ) use ( $url ): string {
			return '<li><a class="rooster-admin-pager__link' . ( $current ? ' is-current' : '' ) . ( '' !== $class ? ' ' . $class : '' ) . '" href="' . esc_url( $url( $n ) ) . '" data-ra-page="' . (int) $n . '"' . ( '' !== $name ? ' aria-label="' . esc_attr( $name ) . '"' : '' ) . ( $current ? ' aria-current="page"' : '' ) . '>' . $label . '</a></li>';
		};
		if ( $page > 1 ) {
			$html .= $link( $page - 1, Icons::ui( 'chevron', 14 ) . '<span class="screen-reader-text">' . esc_html__( 'Previous page', 'rooster-lms' ) . '</span>', false, 'is-prev' );
		}
		$window = array_unique( array_filter( array( 1, $page - 1, $page, $page + 1, $pages ), static fn( int $n ): bool => $n >= 1 && $n <= $pages ) );
		$last   = 0;
		foreach ( $window as $n ) {
			if ( $n - $last > 1 ) {
				$html .= '<li class="rooster-admin-pager__gap" aria-hidden="true">…</li>';
			}
			/* translators: %s: a page number. */
			$html .= $link( $n, esc_html( number_format_i18n( $n ) ), $n === $page, '', sprintf( __( 'Page %s', 'rooster-lms' ), number_format_i18n( $n ) ) );
			$last  = $n;
		}
		if ( $page < $pages ) {
			$html .= $link( $page + 1, '<span class="screen-reader-text">' . esc_html__( 'Next page', 'rooster-lms' ) . '</span>' . Icons::ui( 'chevron', 14 ), false, 'is-next' );
		}
		return $html . '</ul></nav>';
	}

	public static function pager_links( array $links, array $opts = array() ): string {
		$html = '<nav class="rooster-admin-pager" aria-label="' . esc_attr( (string) ( $opts['label'] ?? __( 'Pages', 'rooster-lms' ) ) ) . '"><ul class="rooster-admin-pager__list">';
		foreach ( $links as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}
			$kind  = (string) ( $link['kind'] ?? '' );
			$label = (string) ( $link['label'] ?? '' );
			$inner = 'prev' === $kind ? Icons::ui( 'chevron', 14 ) . '<span class="screen-reader-text">' . esc_html( $label ) . '</span>'
				: ( 'next' === $kind ? '<span class="screen-reader-text">' . esc_html( $label ) . '</span>' . Icons::ui( 'chevron', 14 ) : esc_html( $label ) );
			$attrs = array( 'class' => 'rooster-admin-pager__link' . ( '' !== $kind ? ' is-' . sanitize_html_class( $kind ) : '' ) ) + ( is_array( $link['attrs'] ?? null ) ? $link['attrs'] : array() );
			if ( '' === (string) ( $link['url'] ?? '' ) ) {
				$html .= '<li><span' . self::attrs( $attrs + array( 'aria-disabled' => 'true', 'aria-label' => $label ) ) . '>' . $inner . '</span></li>';
			} else {
				$html .= '<li><a' . self::attrs( $attrs + array( 'href' => (string) $link['url'], 'aria-label' => $label ) ) . '>' . $inner . '</a></li>';
			}
		}
		return $html . '</ul></nav>';
	}

	public static function facts( array $facts, array $opts = array() ): string {
		$items = array_values( array_filter( $facts, 'is_array' ) );
		$cols  = 2 === (int) ( $opts['columns'] ?? 1 ) ? 2 : 1;
		$count = count( $items );
		$last  = $count - ( 0 === $count % $cols ? $cols : $count % $cols );
		$html  = '';
		foreach ( $items as $i => $fact ) {
			$label = (string) ( $fact['label'] ?? '' );
			$tone  = '' !== (string) ( $fact['tone'] ?? '' ) ? 'is-tone-' . self::tone( (string) $fact['tone'] ) : '';
			$end   = $i >= $last ? 'is-last' : '';
			if ( isset( $fact['html'] ) ) {
				$value = (string) $fact['html'];
			} elseif ( '' !== (string) ( $fact['code'] ?? '' ) ) {
				$value = '<code class="rooster-admin-kv__code">' . esc_html( (string) $fact['code'] ) . '</code>';
			} elseif ( ! isset( $fact['value'] ) || '' === (string) $fact['value'] ) {
				$value = '<span class="rooster-admin-kv__none" aria-hidden="true">–</span><span class="screen-reader-text">' . esc_html__( 'None', 'rooster-lms' ) . '</span>';
			} else {
				$value = esc_html( (string) $fact['value'] );
			}
			$tip   = '' !== (string) ( $fact['tip'] ?? '' ) ? ' ' . Guidance::tip( (string) $fact['tip'], $label ) : '';
			$html .= '<dt' . ( '' !== $end ? ' class="is-last"' : '' ) . '>' . esc_html( $label ) . $tip . '</dt><dd' . ( '' !== trim( $end . ' ' . $tone ) ? ' class="' . esc_attr( trim( $end . ' ' . $tone ) ) . '"' : '' ) . '>' . $value . '</dd>';
		}
		$dl = '<dl class="rooster-admin-kv' . ( 2 === $cols ? ' is-cols-2' : '' ) . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . esc_attr( (string) $opts['class'] ) : '' ) . '">' . $html . '</dl>';
		if ( ! empty( $opts['island'] ) || Library::off_chrome() ) {
			Library::island_style();
			return '<div class="rooster-admin rooster-admin-island">' . $dl . '</div>';
		}
		return $dl;
	}

	private static function figure( array $col ): ?array {
		$total  = $col['total'] ?? 'sum';
		$format = $col['format'] ?? null;
		$fig    = array();
		$how    = 'given' === $total ? 'given' : 'sum';
		if ( 'none' === $total ) {
			return array( 'how' => 'none' );
		}
		if ( is_array( $total ) && is_array( $total['ratio'] ?? null ) && 2 === count( $total['ratio'] ) ) {
			$fig = array(
				'how'     => 'ratio',
				'of'      => array_values( array_map( 'strval', $total['ratio'] ) ),
				'percent' => ! empty( $total['percent'] ),
			);
			if ( isset( $total['decimals'] ) ) {
				$fig['decimals'] = (int) $total['decimals'];
			}
			if ( $fig['percent'] ) {
				$fig['suffix'] = ' %';
			}
		}
		if ( 'money' === $format && function_exists( 'get_woocommerce_currency_symbol' ) ) {
			$symbol = html_entity_decode( (string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
			$pos    = (string) get_option( 'woocommerce_currency_pos', 'left' );
			$fig   += array(
				'prefix'    => in_array( $pos, array( 'left', 'left_space' ), true ) ? $symbol . ( 'left_space' === $pos ? "\u{00a0}" : '' ) : '',
				'suffix'    => in_array( $pos, array( 'right', 'right_space' ), true ) ? ( 'right_space' === $pos ? "\u{00a0}" : '' ) . $symbol : '',
				'decimals'  => function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2,
				'point'     => function_exists( 'wc_get_price_decimal_separator' ) ? (string) wc_get_price_decimal_separator() : '',
				'thousands' => function_exists( 'wc_get_price_thousand_separator' ) ? (string) wc_get_price_thousand_separator() : '',
			);
		} elseif ( is_array( $format ) ) {
			$fig = array_merge(
				$fig,
				array_filter(
					array(
						'prefix'    => (string) ( $format['prefix'] ?? '' ),
						'suffix'    => (string) ( $format['suffix'] ?? ( $fig['suffix'] ?? '' ) ),
						'decimals'  => isset( $format['decimals'] ) ? (int) $format['decimals'] : null,
						'point'     => (string) ( $format['point'] ?? '' ),
						'thousands' => (string) ( $format['thousands'] ?? '' ),
					),
					static fn( $v ): bool => null !== $v && '' !== $v
				)
			);
		}
		$bands = self::bands( $col );
		if ( array() !== $bands ) {
			$fig['bands'] = $bands;
		}
		return array() === $fig && 'sum' === $how ? null : $fig + array( 'how' => $how );
	}

	private static function figure_text( float $n, array $fig, int $d ): string {
		$d    = isset( $fig['decimals'] ) ? (int) $fig['decimals'] : $d;
		$text = '' !== (string) ( $fig['point'] ?? '' ) ? number_format( $n, $d, (string) $fig['point'], (string) ( $fig['thousands'] ?? '' ) ) : number_format_i18n( $n, $d );
		return esc_html( (string) ( $fig['prefix'] ?? '' ) . $text . (string) ( $fig['suffix'] ?? '' ) );
	}

	private static function total_html( array $col, array $totals ): string {
		return self::total_cell( $col, $totals )['html'];
	}

	private static function total_cell( array $col, array $totals ): array {
		$key = (string) ( $col['key'] ?? '' );
		$fig = self::figure( $col );
		$n   = null;
		if ( null !== $fig && 'none' === $fig['how'] ) {
			return array(
				'html' => '',
				'tone' => '',
			);
		}
		$html = '';
		if ( array_key_exists( $key, $totals ) ) {
			$value = $totals[ $key ];
			$n     = is_int( $value ) || is_float( $value ) ? (float) $value : null;
			$html  = null !== $fig && null !== $n ? self::figure_text( $n, $fig, is_int( $value ) ? 0 : (int) ( $col['decimals'] ?? 2 ) ) : Guidance::total( $value, (int) ( $col['decimals'] ?? 2 ) );
		} elseif ( null !== $fig && 'ratio' === $fig['how'] ) {
			$a = $totals[ $fig['of'][0] ] ?? null;
			$b = $totals[ $fig['of'][1] ] ?? null;
			if ( is_numeric( $a ) && is_numeric( $b ) && 0.0 !== (float) $b ) {
				$n    = (float) $a / (float) $b * ( $fig['percent'] ? 100 : 1 );
				$html = self::figure_text( $n, $fig, 2 );
			}
		}
		$hit = null !== $n && '' !== $html ? self::band( $n, self::bands( $col ) ) : null;
		return array(
			'html' => $html . ( null !== $hit && '' !== $hit['label'] ? '<span class="screen-reader-text">, ' . esc_html( $hit['label'] ) . '</span>' : '' ),
			'tone' => null !== $hit ? $hit['tone'] : '',
		);
	}

	private static function bands( array $col ): array {
		$out = array();
		foreach ( is_array( $col['bands'] ?? null ) ? $col['bands'] : array() as $band ) {
			if ( ! is_array( $band ) ) {
				continue;
			}
			$tone = 'danger' === ( $band['tone'] ?? '' ) ? 'destructive' : (string) ( $band['tone'] ?? '' );
			$one  = array(
				'tone'  => '' === $tone ? '' : self::tone( $tone ),
				'label' => (string) ( $band['label'] ?? '' ),
			);
			if ( is_numeric( $band['below'] ?? null ) ) {
				$out[] = array( 'below' => (float) $band['below'] ) + $one;
				continue;
			}
			$out[] = $one;
			break;
		}
		return $out;
	}

	private static function band( float $n, array $bands ): ?array {
		foreach ( $bands as $band ) {
			if ( ! isset( $band['below'] ) || $n < $band['below'] ) {
				return $band;
			}
		}
		return null;
	}

	private static function band_value( array $row, string $key, $cell ): ?float {
		$sort = $row['_attrs']['data-ra-s'] ?? null;
		$sort = is_string( $sort ) ? json_decode( $sort, true ) : $sort;
		if ( is_array( $sort ) && is_numeric( $sort[ $key ] ?? null ) ) {
			return (float) $sort[ $key ];
		}
		if ( is_int( $cell ) || is_float( $cell ) || ( is_string( $cell ) && is_numeric( $cell ) ) ) {
			return (float) $cell;
		}
		return is_array( $cell ) && is_numeric( $cell['value'] ?? null ) ? (float) $cell['value'] : null;
	}

	public static function table( array $columns, array $rows, array $opts = array() ): string {
		$id      = (string) ( $opts['id'] ?? '' );
		$columns = array_values( $columns );
		$select  = ! empty( $opts['selectable'] );
		$move    = self::move_conf( $opts['move'] ?? null );
		$lead    = ( null !== $move ? 1 : 0 ) + ( $select ? 1 : 0 ) + ( ! empty( $opts['details'] ) ? 1 : 0 );
		$chooser = $opts['chooser'] ?? null;
		$choose  = '' !== $id && ( true === $chooser || is_array( $chooser ) );
		$hide    = '';
		$hidden  = array();
		$aside   = '';
		$picker  = '';
		$visible = array();
		if ( $choose ) {
			$default = is_array( $chooser ) && is_array( $chooser['shown'] ?? null ) ? $chooser['shown'] : null;
			$shown   = Guidance::shown( $id, $columns, $default );
			foreach ( $columns as $i => $col ) {
				$place = $i + 1 + $lead;
				if ( $i > 0 && empty( $col['always'] ) && $place <= Guidance::HIDE_MAX && ! in_array( (string) ( $col['key'] ?? '' ), $shown, true ) ) {
					$hide            .= ' is-hide-' . $place;
					$hidden[ $place ] = true;
				} else {
					$visible[] = (string) ( $col['key'] ?? '' );
				}
			}
			$picker = Guidance::columns(
				$id,
				$columns,
				array(
					'shown'   => $shown,
					'default' => null === $default ? array_column( $columns, 'key' ) : $default,
					'offset'  => $lead,
				)
			);
		}
		if ( is_array( $opts['export'] ?? null ) ) {
			$conf   = is_array( $opts['remote'] ?? null ) && '' !== (string) ( $opts['remote']['url'] ?? '' ) ? $opts['remote'] : ( is_array( $opts['local'] ?? null ) ? $opts['local'] : array() );
			$aside .= Guidance::export( $opts['export'] + array( 'prefix' => (string) ( $conf['prefix'] ?? '' ) ) + ( $choose && count( $visible ) < count( $columns ) ? array( 'shown' => $visible ) : array() ) );
		}
		$aside .= $picker;
		$drop   = array();
		foreach ( $columns as $i => $col ) {
			$place = $i + 1 + $lead;
			if ( $i > 0 && 'low' === (string) ( $col['priority'] ?? '' ) && empty( $col['always'] ) && $place <= Guidance::HIDE_MAX ) {
				$drop[] = $place;
			}
		}
		$scale  = '' !== $id && ! empty( $opts['text_size'] ) ? self::text_size( $id ) : 0;
		$scaler = $scale > 0 ? '<div class="rooster-admin-table__scale">' . self::text_size_button( $id ) . '</div>' : '';
		$stick  = ! empty( $opts['sticky_first'] );
		$cards  = ! empty( $opts['cards'] );
		$region = $opts['scroll'] ?? ( $stick || $choose );
		$far    = is_array( $opts['remote'] ?? null ) && '' !== (string) ( $opts['remote']['url'] ?? '' );
		if ( $far ) {
			$opts['local'] = $opts['remote'];
			unset( $opts['rows_template'] );
		}
		$live = true === ( $opts['local'] ?? null ) || is_array( $opts['local'] ?? null );
		$grid = $live && is_array( $opts['local'] ?? null ) && ! empty( $opts['local']['form'] ) && ! $far;
		$decl = is_array( $opts['filters'] ?? null ) ? $opts['filters'] : array();
		$pre  = is_array( $opts['local'] ?? null ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $opts['local']['prefix'] ?? '' ) ) : '';
		$fval = array();
		if ( array() !== $decl ) {
			$fval  = is_array( $opts['filter_values'] ?? null ) ? $opts['filter_values'] : Filters::values( $decl, $pre );
			$skey  = is_array( $opts['local'] ?? null ) && '' !== (string) ( $opts['local']['keys']['s'] ?? '' ) ? (string) $opts['local']['keys']['s'] : $pre . 's';
			$typed = isset( $opts['typed'] ) ? (string) $opts['typed'] : (string) Request::text( $skey );
			$opts['toolbar'] = Filters::bar(
				'' !== $id ? $id : 'rooster-admin-table',
				$decl,
				$fval,
				array(
					'prefix'  => $pre,
					'search'  => $opts['search'] ?? false,
					'typed'   => $typed,
					'keys'     => array( 's' => $skey ),
					'caption'  => (string) ( $opts['caption'] ?? '' ),
					'detached' => $grid,
					'live'     => $live,
				)
			) . (string) ( $opts['toolbar'] ?? '' );
		}
		$details = ! empty( $opts['details'] );
		if ( $live && ! $far && ! $grid && ! isset( $opts['rows_template'] ) ) {
			$opts['rows_template'] = true;
		}
		Library::table_engine();
		if ( $live ) {
			wp_enqueue_script( 'rooster-admin-table-local' );
		}
		if ( $cards ) {
			wp_enqueue_style( 'rooster-admin-table-cards' );
		}
		$sizer = '';
		$lconf = is_array( $opts['local'] ?? null ) ? $opts['local'] : array();
		$sizes = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $lconf['sizes'] ?? array() ) ), static fn( int $n ): bool => $n > 0 ) ) );
		if ( $live && count( $sizes ) > 1 && false === strpos( (string) ( $opts['toolbar'] ?? '' ), 'data-ra-size' ) ) {
			$pkey  = '' !== (string) ( $lconf['keys']['per_page'] ?? '' ) ? (string) $lconf['keys']['per_page'] : $pre . 'per_page';
			$asked = isset( $lconf['asked'] ) ? (int) $lconf['asked'] : Request::number( $pkey );
			$given = (int) ( $lconf['size'] ?? 0 );
			$size  = in_array( $asked, $sizes, true ) ? $asked : ( $given > 0 ? $given : $sizes[0] );
			$sid   = ( '' !== $id ? $id : 'rooster-admin-table' ) . '-size';
			$sizer = '<span class="rooster-admin-table__size"><label for="' . esc_attr( $sid ) . '">' . esc_html__( 'Rows a page', 'rooster-lms' ) . '</label>'
				. self::select(
					'',
					array_combine( array_map( 'strval', $sizes ), array_map( 'number_format_i18n', $sizes ) ),
					(string) $size,
					array(
						'id'    => $sid,
						'xs'    => true,
						'attrs' => array( 'data-ra-size' => '' ),
					)
				) . '</span>';
		}
		$island = ! empty( $opts['island'] ) || Library::off_chrome();
		if ( $island ) {
			Library::table_assets( array_keys( array_filter( array( 'local' => $live, 'move' => null !== $move, 'cards' => $cards ) ) ) );
		}
		$caption = (string) ( $opts['caption'] ?? '' );
		$name    = (string) ( $opts['region_label'] ?? '' );
		$name    = '' !== $name ? $name : ( is_string( $region ) && '' !== $region ? $region : '' );
		/* translators: %s: the table's caption. */
		$name = '' !== $name || '' === $caption ? $name : sprintf( __( 'Scrollable table: %s', 'rooster-lms' ), $caption );
		$html   = '<div class="rooster-admin-table' . ( ! empty( $opts['striped'] ) ? ' is-striped' : '' ) . ( ! empty( $opts['dense'] ) ? ' is-dense' : '' ) . ( ! empty( $opts['sticky'] ) ? ' is-sticky' : '' ) . ( $stick ? ' is-sticky-first' : '' ) . ( $cards ? ' is-cards' : '' ) . $hide . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ( array() !== $drop ? ' data-ra-drop="' . esc_attr( implode( ',', $drop ) ) . '"' : '' ) . ( $scale > 0 ? ' data-ra-text-size="' . $scale . '"' : '' ) . ( $live ? ' data-ra-local="' . esc_attr( (string) wp_json_encode( self::local_config( is_array( $opts['local'] ) ? $opts['local'] : array(), $far, $decl, (string) ( $opts['caption'] ?? '' ) ) ) ) . '"' : '' ) . self::edit_attrs( $opts['edit'] ?? null ) . self::move_attrs( $move, '' !== $id ? $id : 'rooster-admin-table' ) . self::row_attrs( $opts['attrs'] ?? null ) . '>';
		if ( '' !== (string) ( $opts['toolbar'] ?? '' ) || '' !== (string) ( $opts['bulk'] ?? '' ) || '' !== $aside || '' !== $scaler ) {
			$html .= '<div class="rooster-admin-table__toolbar">' . (string) ( $opts['toolbar'] ?? '' ) . $scaler . ( '' !== (string) ( $opts['bulk'] ?? '' ) ? '<div class="rooster-admin-table__bulk">' . (string) $opts['bulk'] . '</div>' : '' )
				. ( '' !== $aside ? '<div class="rooster-admin-table__aside">' . $aside . '</div>' : '' ) . '</div>';
		}
		if ( array() !== $decl ) {
			/* translators: the row of chips that shows the active filters. */
			$html .= '<div class="rooster-admin-table__chips" data-ra-chips="" role="group" aria-label="' . esc_attr__( 'Active filters', 'rooster-lms' ) . '">' . Filters::chips( $decl, $fval, $pre ) . '</div>';
		}
		$scroll = $region ? ' tabindex="0" role="region" aria-label="' . esc_attr( '' !== $name ? $name : __( 'Table', 'rooster-lms' ) ) . '" data-ra-region=""' : ( '' !== $name ? ' data-ra-region-name="' . esc_attr( $name ) . '"' : '' );
		$html  .= '<div class="rooster-admin-table__scroll"' . $scroll . '><table class="rooster-admin-table__table">' . ( '' !== (string) ( $opts['caption'] ?? '' ) ? '<caption class="screen-reader-text">' . esc_html( (string) $opts['caption'] ) . '</caption>' : '' ) . '<thead>' . self::group_row( $columns, array( 'move' => null !== $move, 'check' => $select, 'detail' => $details ), $hidden, $stick ) . '<tr' . ( $cards && self::sorts( $columns ) ? ' data-ra-sort-label="' . esc_attr__( 'Sort by', 'rooster-lms' ) . '"' : '' ) . '>';
		if ( null !== $move ) {
			$html .= '<th class="rooster-admin-table__th is-move" scope="col"><span class="screen-reader-text">' . esc_html__( 'Order', 'rooster-lms' ) . '</span></th>';
		}
		if ( ! empty( $opts['selectable'] ) ) {
			$html .= '<th class="rooster-admin-table__th is-check" scope="col"><input type="checkbox" aria-label="' . esc_attr__( 'Select all', 'rooster-lms' ) . '" data-ra-select-all="" /></th>';
		}
		if ( $details ) {
			$html .= '<th class="rooster-admin-table__th is-detail" scope="col"><span class="screen-reader-text">' . esc_html__( 'Details', 'rooster-lms' ) . '</span></th>';
		}
		foreach ( $columns as $i => $col ) {
			$type  = (string) ( $col['type'] ?? 'text' );
			$sort  = (string) ( $col['sort'] ?? '' );
			$label = (string) ( $col['label'] ?? '' );
			$sr    = '' === $label ? (string) ( $col['sr_label'] ?? '' ) : '';
			$said  = '' !== $sr ? '<span class="screen-reader-text">' . esc_html( $sr ) . '</span>' : esc_html( $label );
			$html .= '<th class="rooster-admin-table__th is-' . esc_attr( $type ) . ( $stick && 0 === $i ? ' is-first' : '' ) . self::col_classes( $col ) . '" scope="col"' . ( '' !== $sort && 'none' !== $sort ? ' aria-sort="' . ( 'asc' === $sort ? 'ascending' : 'descending' ) . '"' : '' ) . '>';
			if ( isset( $col['sort'] ) && '' !== (string) ( $col['sort_url'] ?? '' ) ) {
				$html .= '<a class="rooster-admin-table__sort' . ( '' !== $sort && 'none' !== $sort ? ' is-on' : '' ) . '" href="' . esc_url( (string) $col['sort_url'] ) . '" data-ra-sort="' . esc_attr( (string) ( $col['key'] ?? '' ) ) . '" data-ra-sort-type="' . esc_attr( self::sort_type( $col ) ) . '">' . $said . Icons::ui( 'caret', 12 ) . '</a>';
			} elseif ( 'actions' === $type ) {
				$html .= '<span class="screen-reader-text">' . esc_html( '' !== $label ? $label : __( 'Actions', 'rooster-lms' ) ) . '</span>';
			} else {
				$html .= $said;
			}
			$html .= ( '' !== (string) ( $col['tip'] ?? '' ) ? ' ' . Guidance::tip( (string) $col['tip'], '' !== $label ? $label : $sr ) : '' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		if ( array() === $rows ) {
			$html .= '<tr><td class="rooster-admin-table__empty" colspan="' . ( count( $columns ) + $lead ) . '"><div class="rooster-admin-table__empty-in">' . ( '' !== (string) ( $opts['empty'] ?? '' ) ? (string) $opts['empty'] : esc_html__( 'Nothing here yet.', 'rooster-lms' ) ) . '</div></td></tr>';
		}
		$html .= self::table_rows( $columns, $rows, $select, $details, $move, $cards );
		$html .= '</tbody>';
		if ( is_array( $opts['totals'] ?? null ) && array() !== $columns ) {
			if ( $live ) {
				wp_enqueue_script( 'rooster-admin-table-totals' );
			}
			$totals = $opts['totals'];
			$html  .= '<tfoot><tr class="rooster-admin-table__row is-total">' . ( null !== $move ? '<td class="rooster-admin-table__td is-move"></td>' : '' ) . ( $select ? '<td class="rooster-admin-table__td is-check"></td>' : '' ) . ( $details ? '<td class="rooster-admin-table__td is-detail"></td>' : '' );
			foreach ( $columns as $i => $col ) {
				$key   = (string) ( $col['key'] ?? '' );
				$type  = esc_attr( (string) ( $col['type'] ?? 'text' ) );
				$cell  = self::total_cell( $col, $totals );
				$value = $cell['html'];
				$fig   = $live ? self::figure( $col ) : null;
				$html .= 0 === $i
					? '<th class="rooster-admin-table__td is-' . $type . ' is-first" scope="row">' . ( '' !== $value ? $value : esc_html( (string) ( $opts['totals_label'] ?? __( 'Total', 'rooster-lms' ) ) ) ) . '</th>'
					: '<td class="rooster-admin-table__td is-' . $type . ( '' !== $cell['tone'] ? ' is-tone-' . $cell['tone'] : '' ) . '"' . ( $cards && 'actions' !== $type ? ' data-ra-label="' . esc_attr( (string) ( $col['label'] ?? '' ) ) . '"' : '' ) . ' data-ra-total="' . esc_attr( $key ) . '"' . ( $live ? ' data-ra-decimals="' . (int) ( $col['decimals'] ?? 2 ) . '"' : '' ) . ( null !== $fig ? ' data-ra-figure="' . esc_attr( (string) wp_json_encode( $fig ) ) . '"' : '' ) . '>' . $value . '</td>';
			}
			$html .= '</tr></tfoot>';
		}
		$html .= '</table></div>';
		$after = '';
		if ( null !== $move ) {
			[ $foot, $after ] = self::move_foot( $move, '' !== $id ? $id : 'rooster-admin-table', (string) ( $opts['caption'] ?? '' ) );
			$html            .= $foot;
		}
		$capped = is_array( $opts['capped'] ?? null ) ? $opts['capped'] : null;
		$whole  = null !== $capped && (int) ( $capped['total'] ?? 0 ) > 0;
		if ( null !== $capped && ( $whole ? (int) $capped['total'] > (int) ( $capped['shown'] ?? 0 ) : (int) ( $capped['shown'] ?? 0 ) > 0 ) ) {
			$words = '' !== (string) ( $capped['text'] ?? '' ) ? (string) $capped['text'] : ( $whole ? sprintf(
				/* translators: 1: the rows shown, 2: every row. */
				__( 'Showing the first %1$s of %2$s rows. Narrow the search or the filters to see the others.', 'rooster-lms' ),
				number_format_i18n( (int) $capped['shown'] ),
				number_format_i18n( (int) $capped['total'] )
			) : sprintf(
				/* translators: %s: the rows shown. */
				__( 'Showing the first %s rows. Narrow the search or the filters to see the others.', 'rooster-lms' ),
				number_format_i18n( (int) $capped['shown'] )
			) );
			$html .= '<p class="rooster-admin-table__capped" role="note">' . Icons::ui( 'info', 14 ) . esc_html( $words ) . '</p>';
		}
		$local = $opts['rows_template'] ?? false;
		if ( true === $local || is_array( $local ) ) {
			$html .= '<template data-ra-rows="">' . self::table_rows( $columns, is_array( $local ) ? $local : $rows, $select, $details, $move, $cards ) . '</template>';
		}
		foreach ( is_array( $opts['choices'] ?? null ) ? $opts['choices'] : array() as $list => $options ) {
			$html .= self::choices( (string) $list, (array) $options );
		}
		if ( $live ) {
			$none  = is_array( $opts['local'] ) && '' !== (string) ( $opts['local']['none'] ?? '' ) ? (string) $opts['local']['none'] : States::state(
				'no-results',
				array(
					'compact' => true,
					'text'    => __( 'Try other words or fewer filters.', 'rooster-lms' ),
					'action'  => self::button(
						__( 'Clear filters', 'rooster-lms' ),
						array(
							'icon'  => 'x',
							'attrs' => array( 'data-ra-clear' => '' ),
						)
					),
				)
			);
			$html .= '<template data-ra-none="">' . $none . '</template>';
		}
		if ( $far ) {
			$html .= '<template data-ra-failed="">' . States::state(
				'failed',
				array(
					'compact' => true,
					'verb'    => __( 'load the rows', 'rooster-lms' ),
					'text'    => __( 'Try again in a moment.', 'rooster-lms' ),
					'action'  => self::button(
						__( 'Try again', 'rooster-lms' ),
						array(
							'icon'  => 'refresh-cw',
							'attrs' => array( 'data-ra-retry' => '' ),
						)
					),
				)
			) . '</template>';
		}
		$foot = $sizer . (string) ( $opts['footer'] ?? '' );
		if ( '' !== $foot ) {
			$html .= '<div class="rooster-admin-table__footer">' . $foot . '</div>';
		}
		return $island ? '<div class="rooster-admin rooster-admin-island">' . $html . '</div>' . $after . '</div>' : $html . '</div>' . $after;
	}

	private static function table_rows( array $columns, array $rows, bool $select, bool $details = false, ?array $move = null, bool $cards = false ): string {
		$html  = '';
		$width = count( $columns ) + ( $select ? 1 : 0 ) + ( $details ? 1 : 0 ) + ( null !== $move ? 1 : 0 );
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( isset( $row['_span'] ) ) {
				$label = 'label' === ( $row['_span_kind'] ?? '' );
				$html .= '<tr class="rooster-admin-table__detail is-span' . ( $label ? ' is-label' : '' ) . '"' . self::row_attrs( $row['_attrs'] ?? null ) . '><td class="rooster-admin-table__td is-span" colspan="' . $width . '">' . (string) $row['_span'] . '</td></tr>';
				continue;
			}
			if ( '' !== (string) ( $row['_group'] ?? '' ) ) {
				$html .= '<tr class="rooster-admin-table__row is-group is-depth-' . (int) ( $row['_depth'] ?? 0 ) . '"' . self::row_attrs( $row['_attrs'] ?? null ) . '><td class="rooster-admin-table__td is-group" colspan="' . $width . '">' . Icons::ui( 'caret', 14 ) . esc_html( (string) $row['_group'] ) . ( '' !== (string) ( $row['_note'] ?? '' ) ? ' <span class="rooster-admin-table__sub">' . esc_html( (string) $row['_note'] ) . '</span>' : '' ) . '</td></tr>';
				continue;
			}
			$key    = (string) ( $row['_id'] ?? '' );
			$locked = null !== $move ? (string) ( $row['_locked'] ?? '' ) : '';
			$item   = null !== $move && '' !== $key ? array(
				'data-ra-item'   => $key,
				'data-ra-locked' => '' !== $locked ? '' : null,
				'data-ra-zone'   => '' !== (string) ( $row['_zone'] ?? '' ) ? (string) $row['_zone'] : null,
				'data-ra-name'   => self::row_name( $row, $columns ),
			) : array();
			$html .= '<tr class="rooster-admin-table__row' . ( ! empty( $row['_selected'] ) ? ' is-selected' : '' ) . ( '' !== $locked ? ' is-locked' : '' ) . ( isset( $row['_depth'] ) ? ' is-depth-' . (int) $row['_depth'] : '' ) . ( '' !== (string) ( $row['_tone'] ?? '' ) ? ' is-' . esc_attr( self::tone( (string) $row['_tone'] ) ) : '' ) . '"' . ( '' !== $key ? ' data-ra-row="' . esc_attr( $key ) . '"' : '' ) . self::attrs( $item ) . self::row_attrs( $row['_attrs'] ?? null ) . '>';
			if ( null !== $move ) {
				$html .= '<td class="rooster-admin-table__td is-move">' . ( array() === $item ? '' : ( '' !== $locked
					? '<span class="rooster-admin-grip is-locked" role="img" tabindex="0" aria-label="' . esc_attr( $locked ) . '" data-ra-tip="' . esc_attr( $locked ) . '">' . Icons::svg( 'lock', 15 ) . '</span>'
					/* translators: %s: the row's name. */
					: Fields::item_grip( sprintf( __( 'Move "%s": drag it, use the arrow keys, or press Enter for the Move menu', 'rooster-lms' ), self::row_name( $row, $columns ) ) ) )
					. ( '' !== $move['name'] ? '<input type="hidden" name="' . esc_attr( $move['name'] ) . '[]" value="' . esc_attr( $key ) . '" />' : '' ) ) . '</td>';
			}
			if ( $select ) {
				$html .= '<td class="rooster-admin-table__td is-check"><input type="checkbox" name="ids[]" value="' . esc_attr( (string) ( $row['_id'] ?? '' ) ) . '" aria-label="' . esc_attr__( 'Select this row', 'rooster-lms' ) . '"' . ( ! empty( $row['_selected'] ) ? ' checked' : '' ) . ' /></td>';
			}
			$panel = $details && '' !== (string) ( $row['_detail'] ?? '' ) ? wp_unique_id( 'rooster-admin-detail-' ) : '';
			if ( $details ) {
				/* translators: %s: the row's name. */
				$html .= '<td class="rooster-admin-table__td is-detail">' . ( '' !== $panel ? '<button type="button" class="rooster-admin-table__expand" aria-expanded="false" aria-controls="' . esc_attr( $panel ) . '" data-ra-detail="" aria-label="' . esc_attr( sprintf( __( 'Details of %s', 'rooster-lms' ), self::row_name( $row, $columns ) ) ) . '">' . Icons::ui( 'chevron', 14 ) . '</button>' : '' ) . '</td>';
			}
			$first   = true;
			$covered = 0;
			foreach ( $columns as $col ) {
				if ( $covered > 0 ) {
					--$covered;
					continue;
				}
				$key   = (string) ( $col['key'] ?? '' );
				$type  = (string) ( $col['type'] ?? 'text' );
				$cell  = $row[ $key ] ?? '';
				$span  = is_array( $cell ) && (int) ( $cell['colspan'] ?? 1 ) > 1 ? (int) $cell['colspan'] : 1;
				$covered = $span - 1;
				if ( 'actions' === $type && is_array( $cell ) && isset( $cell[0] ) ) {
					$cell = Guidance::row_buttons( $cell, self::row_name( $row, $columns ) );
				}
				$tone  = is_array( $cell ) && 'status' !== $type && '' !== (string) ( $cell['tone'] ?? '' ) ? ' is-tone-' . self::tone( (string) $cell['tone'] ) : '';
				$said  = '';
				if ( '' === $tone && ! empty( $col['bands'] ) ) {
					$at  = self::band_value( $row, $key, $cell );
					$hit = null !== $at ? self::band( $at, self::bands( $col ) ) : null;
					if ( null !== $hit ) {
						$tone = '' !== $hit['tone'] ? ' is-tone-' . $hit['tone'] : '';
						$said = '' !== $hit['label'] ? '<span class="screen-reader-text">, ' . esc_html( $hit['label'] ) . '</span>' : '';
					}
				}
				if ( 'image' === $type && ! ( is_array( $cell ) && isset( $cell['html'] ) ) ) {
					$cell = array( 'html' => self::thumb( $cell, $col, $row, $columns ) );
				}
				if ( 'radio' === $type && is_array( $cell ) && ! isset( $cell['html'] ) ) {
					/* translators: %s: the row's name. */
					$said = '' !== (string) ( $cell['label'] ?? '' ) ? (string) $cell['label'] : sprintf( __( 'Choose %s', 'rooster-lms' ), self::row_name( $row, $columns ) );
					$cell = array( 'html' => '<label class="rooster-admin-check is-bare"><input type="radio" name="' . esc_attr( (string) ( $cell['name'] ?? '' ) ) . '" value="' . esc_attr( (string) ( $cell['value'] ?? '' ) ) . '"' . ( ! empty( $cell['checked'] ) ? ' checked' : '' ) . ( ! empty( $cell['disabled'] ) ? ' disabled' : '' ) . ' /><span class="screen-reader-text">' . esc_html( $said ) . '</span></label>' );
				}
				$tip   = is_array( $cell ) && '' !== (string) ( $cell['tip'] ?? '' ) ? ' ' . Guidance::tip( (string) $cell['tip'], sprintf( /* translators: 1: a column, 2: a row. */ __( '%1$s of %2$s', 'rooster-lms' ), (string) ( $col['label'] ?? '' ), self::row_name( $row, $columns ) ) ) : '';
				$html .= '<td class="rooster-admin-table__td is-' . esc_attr( $type ) . ( $first ? ' is-first' : '' ) . self::col_classes( $col ) . $tone . '"' . ( $cards && ! $first && 'actions' !== $type ? ' data-ra-label="' . esc_attr( (string) ( $col['label'] ?? '' ) ) . '"' : '' ) . ( $span > 1 ? ' colspan="' . $span . '"' : '' ) . '>' . self::cell( $type, $cell ) . $said . $tip;
				if ( $first && '' !== (string) ( $row['_actions'] ?? '' ) ) {
					$actions = (string) $row['_actions'];
					$html   .= str_starts_with( $actions, '<div class="rooster-admin-table__actions">' ) ? $actions : '<div class="rooster-admin-table__actions">' . $actions . '</div>';
				}
				$html .= '</td>';
				$first = false;
			}
			$html .= '</tr>';
			if ( '' !== $panel ) {
				$html .= '<tr class="rooster-admin-table__detail" id="' . esc_attr( $panel ) . '" hidden><td class="rooster-admin-table__td is-panel" colspan="' . $width . '">' . (string) $row['_detail'] . '</td></tr>';
			}
		}
		return $html;
	}

	private static function row_attrs( $attrs ): string {
		if ( ! is_array( $attrs ) ) {
			return '';
		}
		$keep = array();
		foreach ( $attrs as $name => $value ) {
			$name = strtolower( (string) $name );
			if ( 'data-ra-row' === $name || 1 !== preg_match( '/^data-[a-z0-9][a-z0-9_.-]*$/', $name ) ) {
				continue;
			}
			$keep[ $name ] = is_array( $value ) || is_object( $value ) ? (string) wp_json_encode( $value ) : ( is_scalar( $value ) && ! is_bool( $value ) ? (string) $value : $value );
		}
		return self::attrs( $keep );
	}

	private static function col_classes( array $col ): string {
		$width = (string) ( $col['width'] ?? '' );
		$align = (string) ( $col['align'] ?? '' );
		return ( 'min' === $width ? ' is-min' : ( in_array( $width, array( 'xs', 'sm', 'md', 'lg' ), true ) ? ' is-w-' . $width : '' ) )
			. ( in_array( $align, array( 'start', 'center', 'end' ), true ) ? ' is-' . $align : '' );
	}

	private static function group_row( array $columns, array $lead, array $hidden, bool $stick ): string {
		$any = false;
		foreach ( $columns as $col ) {
			if ( '' !== (string) ( $col['group'] ?? '' ) ) {
				$any = true;
				break;
			}
		}
		if ( ! $any ) {
			return '';
		}
		$html  = '<tr class="rooster-admin-table__groups">';
		$place = 0;
		foreach ( $lead as $kind => $on ) {
			if ( $on ) {
				++$place;
				$html .= '<td class="rooster-admin-table__th is-groupgap is-' . $kind . '" data-ra-places="' . $place . '"' . ( isset( $hidden[ $place ] ) ? ' hidden' : '' ) . '></td>';
			}
		}
		$n = count( $columns );
		for ( $i = 0; $i < $n; $i++ ) {
			$group = (string) ( $columns[ $i ]['group'] ?? '' );
			if ( '' === $group || 0 === $i ) {
				++$place;
				$html .= '<td class="rooster-admin-table__th is-groupgap' . ( $stick && 0 === $i ? ' is-first' : '' ) . '" data-ra-places="' . $place . '"' . ( isset( $hidden[ $place ] ) ? ' hidden' : '' ) . '></td>';
				continue;
			}
			$places = array();
			$j      = $i;
			while ( $j < $n && $group === (string) ( $columns[ $j ]['group'] ?? '' ) ) {
				$places[] = ++$place;
				++$j;
			}
			$shown = count( array_filter( $places, static fn( int $p ): bool => ! isset( $hidden[ $p ] ) ) );
			$html .= '<th class="rooster-admin-table__th is-grouphead" scope="colgroup" colspan="' . max( 1, $shown ) . '" data-ra-places="' . implode( ',', $places ) . '"' . ( 0 === $shown ? ' hidden' : '' ) . '>' . esc_html( $group ) . '</th>';
			$i     = $j - 1;
		}
		return $html . '</tr>';
	}

	private static function sort_type( array $col ): string {
		$type = (string) ( $col['sort_type'] ?? '' );
		if ( in_array( $type, array( 'number', 'date', 'text' ), true ) ) {
			return $type;
		}
		$type = (string) ( $col['type'] ?? 'text' );
		return 'num' === $type ? 'number' : ( 'date' === $type ? 'date' : 'text' );
	}

	private static function local_config( array $local, bool $far = false, array $decl = array(), string $caption = '' ): array {
		$sort = is_array( $local['sort'] ?? null ) && '' !== (string) ( $local['sort']['key'] ?? '' ) ? array(
			'key' => (string) $local['sort']['key'],
			'dir' => 'desc' === ( $local['sort']['dir'] ?? '' ) ? 'desc' : 'asc',
		) : null;
		$keys = array();
		foreach ( array( 's', 'orderby', 'order', 'paged', 'per_page' ) as $key ) {
			if ( '' !== (string) ( $local['keys'][ $key ] ?? '' ) ) {
				$keys[ $key ] = (string) $local['keys'][ $key ];
			}
		}
		$sizes = array_values( array_filter( array_map( 'intval', (array) ( $local['sizes'] ?? array() ) ), static fn( int $n ): bool => $n > 0 ) );
		return array(
			'form'    => ! $far && ! empty( $local['form'] ),
			'remote'  => $far ? array(
				'url'     => esc_url_raw( (string) $local['url'] ),
				'nonce'   => (string) ( $local['nonce'] ?? '' ),
				'scope'   => (object) array_map( 'strval', array_filter( (array) ( $local['scope'] ?? array() ), 'is_scalar' ) ),
				'context' => 'storefront' === ( $local['context'] ?? '' ) ? 'storefront' : 'admin',
				'options' => esc_url_raw( (string) ( $local['options'] ?? '' ) ),
				'current' => ! empty( $local['options_current'] ),
				'lazy'    => ! empty( $local['options_lazy'] ),
			) : null,
			'prefix'  => preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $local['prefix'] ?? '' ) ),
			'total'   => max( 0, (int) ( $local['total'] ?? 0 ) ),
			'sizes'   => $sizes,
			'size'    => max( 0, (int) ( $local['size'] ?? ( $sizes[0] ?? 0 ) ) ),
			'words'   => ! empty( $local['words'] ),
			'tie'     => in_array( $local['tie'] ?? '', array( 'dir', 'asc' ), true ) ? (string) $local['tie'] : '',
			'sort'    => $sort,
			'paged'   => max( 1, (int) ( $local['paged'] ?? 1 ) ),
			'keys'    => (object) $keys,
			'labels'  => array(
				/* translators: %s: the number of items. */
				'one'      => _n( '%s item', '%s items', 1, 'rooster-lms' ),
				/* translators: %s: the number of items. */
				'many'     => _n( '%s item', '%s items', 2, 'rooster-lms' ),
				/* translators: %s: the table's caption. */
				'pages'    => (string) ( $local['label'] ?? ( '' !== $caption ? sprintf( __( 'Pages of %s', 'rooster-lms' ), $caption ) : __( 'Pages', 'rooster-lms' ) ) ),
				'prev'     => __( 'Previous page', 'rooster-lms' ),
				'next'     => __( 'Next page', 'rooster-lms' ),
				/* translators: %s: a page number. */
				'page'     => __( 'Page %s', 'rooster-lms' ),
				/* translators: %s: the number of rows ticked (one). */
				'chosen'   => _n( '%s item selected', '%s items selected', 1, 'rooster-lms' ),
				/* translators: %s: the number of rows ticked (none or several). */
				'selected' => _n( '%s item selected', '%s items selected', 2, 'rooster-lms' ),
				'tick'     => __( 'Tick rows first', 'rooster-lms' ),
				/* translators: %s: how many rows match the search and the filters. */
				'all'      => __( 'Select all %s', 'rooster-lms' ),
				/* translators: %s: how many rows match the search and the filters. */
				'every'    => __( 'All %s selected', 'rooster-lms' ),
				'loading'  => __( 'Loading…', 'rooster-lms' ),
				/* translators: 1: a filter, 2: its value ("Status: Low"). */
				'chip'     => __( '%1$s: %2$s', 'rooster-lms' ),
				/* translators: %s: an active filter, "Status: Low". */
				'remove'   => __( 'Remove %s', 'rooster-lms' ),
				'clear'    => __( 'Clear filters', 'rooster-lms' ),
				/* translators: %s: a range's start. */
				'from'     => __( 'from %s', 'rooster-lms' ),
				/* translators: %s: a range's end. */
				'to'       => __( 'to %s', 'rooster-lms' ),
			),
			'filters' => (object) Filters::specs( $decl ),
			'dates'   => Filters::date_conf( $decl ),
			'close'   => array() !== $decl ? Icons::ui( 'close', 12 ) : '',
			'chevron' => Icons::ui( 'chevron', 14 ),
		);
	}

	private static function thumb( $cell, array $col, array $row, array $columns ): string {
		$sizes = array(
			'sm' => 32,
			'md' => 40,
			'lg' => 56,
			'xl' => 80,
		);
		$size  = isset( $sizes[ $col['size'] ?? '' ] ) ? (string) $col['size'] : 'md';
		$px    = $sizes[ $size ];
		$data  = is_array( $cell ) ? $cell : ( is_int( $cell ) || ( is_string( $cell ) && ctype_digit( $cell ) && '' !== $cell ) ? array( 'id' => (int) $cell ) : array( 'src' => (string) $cell ) );
		$src   = (string) ( $data['src'] ?? '' );
		if ( '' === $src && (int) ( $data['id'] ?? 0 ) > 0 ) {
			$found = wp_get_attachment_image_src( (int) $data['id'], $px > 56 ? 'medium' : 'thumbnail' );
			$src   = is_array( $found ) ? (string) $found[0] : '';
		}
		$alt  = (string) ( $data['alt'] ?? ( '' !== (string) ( $col['alt'] ?? '' ) ? ( $row[ (string) $col['alt'] ] ?? '' ) : '' ) );
		$url  = (string) ( $data['url'] ?? ( '' !== (string) ( $col['link'] ?? '' ) ? ( $row[ (string) $col['link'] ] ?? '' ) : '' ) );
		$box  = '<span class="rooster-admin-table__thumb is-' . $size . '">' . Icons::ui( 'image', $px > 40 ? 20 : 16 )
			. ( '' !== $src ? '<img class="rooster-admin-table__img" src="' . esc_url( $src ) . '" alt="' . esc_attr( $alt ) . '" width="' . $px . '" height="' . $px . '" loading="lazy" decoding="async" />' : '' ) . '</span>';
		$who  = '' !== $alt ? $alt : self::row_name( $row, $columns );
		$who  = '' !== $who ? $who : __( 'Image', 'rooster-lms' );
		$act  = is_array( $data['action'] ?? null ) ? $data['action'] : ( is_array( $col['action'] ?? null ) ? $col['action'] : null );
		if ( null !== $act ) {
			$attrs = is_array( $act['attrs'] ?? null ) ? $act['attrs'] : array();
			unset( $attrs['class'], $attrs['type'], $attrs['aria-label'] );
			return '<button type="button" class="rooster-admin-table__thumblink" aria-label="' . esc_attr( '' !== (string) ( $act['label'] ?? '' ) ? (string) $act['label'] : $who ) . '"' . self::attrs( $attrs ) . '>' . $box . '</button>';
		}
		$big = $data['preview'] ?? ( $col['preview'] ?? null );
		if ( is_string( $big ) && '' !== $big && ! isset( $data['preview'] ) ) {
			$big = (string) ( $row[ $big ] ?? '' );
		}
		if ( true === $big ) {
			$big = (int) ( $data['id'] ?? 0 ) > 0 ? (string) wp_get_attachment_image_url( (int) $data['id'], 'large' ) : $src;
		}
		if ( is_string( $big ) && '' !== $big && '' !== $src ) {
			/* translators: %s: the image's description, or its row's name. */
			$name = sprintf( __( 'Preview %s', 'rooster-lms' ), $who );
			return '<button type="button" class="rooster-admin-table__thumblink" aria-label="' . esc_attr( $name ) . '" aria-haspopup="dialog" data-ra-preview="' . esc_url( $big ) . '" data-ra-preview-alt="' . esc_attr( '' !== $alt ? $alt : $who ) . '" data-ra-preview-close="' . esc_attr__( 'Close', 'rooster-lms' ) . '">' . $box . '</button>';
		}
		if ( '' === $url ) {
			return $box;
		}
		return '' === $alt
			? '<a class="rooster-admin-table__thumblink" href="' . esc_url( $url ) . '" tabindex="-1" aria-hidden="true">' . $box . '</a>'
			: '<a class="rooster-admin-table__thumblink" href="' . esc_url( $url ) . '">' . $box . '</a>';
	}

	private static function row_name( array $row, array $columns ): string {
		if ( '' !== (string) ( $row['_name'] ?? '' ) ) {
			return (string) $row['_name'];
		}
		foreach ( $columns as $col ) {
			if ( in_array( (string) ( $col['type'] ?? 'text' ), array( 'image', 'boolean', 'progress', 'check', 'actions', 'radio' ), true ) ) {
				continue;
			}
			$cell = $row[ (string) ( $col['key'] ?? '' ) ] ?? '';
			$html = 'html' === (string) ( $col['type'] ?? 'text' );
			if ( is_array( $cell ) ) {
				$html = isset( $cell['html'] ) && ! isset( $cell['title'] );
				$cell = isset( $cell['title'] ) ? (string) $cell['title'] : (string) ( $cell['html'] ?? '' );
			}
			$name = trim( $html ? html_entity_decode( wp_strip_all_tags( (string) $cell ), ENT_QUOTES, 'UTF-8' ) : (string) $cell );
			if ( '' !== $name ) {
				return $name;
			}
		}
		return '';
	}

	private static function cell( string $type, $cell ): string {
		if ( is_array( $cell ) && isset( $cell['html'] ) ) {
			return (string) $cell['html'];
		}
		switch ( $type ) {
			case 'status':
				$label = is_array( $cell ) ? (string) ( $cell['label'] ?? '' ) : (string) $cell;
				return '' === $label ? '' : self::badge( $label, is_array( $cell ) ? (string) ( $cell['tone'] ?? 'mono' ) : 'mono', array( 'dot' => true ) );
			case 'progress':
				$value = is_array( $cell ) ? (float) ( $cell['value'] ?? 0 ) : (float) $cell;
				return self::progress( $value, 100, array( 'label' => is_array( $cell ) ? (string) ( $cell['label'] ?? '' ) : '' ) );
			case 'num':
			case 'date':
				return is_array( $cell ) ? esc_html( (string) ( $cell['title'] ?? $cell['value'] ?? '' ) ) : esc_html( (string) $cell );
			case 'code':
				$text = is_array( $cell ) ? (string) ( $cell['title'] ?? $cell['value'] ?? '' ) : (string) $cell;
				return '' === $text ? '' : '<code class="rooster-admin-table__code">' . esc_html( $text ) . '</code>';
			case 'boolean':
				$value = is_array( $cell ) ? ( $cell['value'] ?? null ) : $cell;
				if ( null === $value || '' === $value ) {
					return '';
				}
				$yes  = ! in_array( is_string( $value ) ? strtolower( trim( $value ) ) : $value, array( false, 0, '0', 'no', 'off', 'false' ), true );
				$word = is_array( $cell ) && '' !== (string) ( $cell['label'] ?? '' ) ? (string) $cell['label'] : ( $yes ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ) );
				return '<span class="rooster-admin-table__bool is-' . ( $yes ? 'yes' : 'no' ) . '">' . Icons::ui( $yes ? 'check' : 'minus', 14 ) . '<span class="screen-reader-text">' . esc_html( $word ) . '</span></span>';
			case 'html':
			case 'actions':
				return (string) $cell;
			default:
				if ( is_array( $cell ) ) {
					$title = esc_html( (string) ( $cell['title'] ?? '' ) );
					$icon  = '' !== (string) ( $cell['icon'] ?? '' ) ? Icons::svg( (string) $cell['icon'], 15, 'rooster-admin-table__icon' ) : '';
					$html  = '' !== (string) ( $cell['url'] ?? '' ) ? '<a class="rooster-admin-table__title" href="' . esc_url( (string) $cell['url'] ) . '">' . $icon . $title . '</a>' : '<span class="rooster-admin-table__title">' . $icon . $title . '</span>';
					if ( '' !== (string) ( $cell['avatar'] ?? '' ) ) {
						$html = '<span class="rooster-admin-table__person"><span class="rooster-admin-table__avatar" aria-hidden="true">' . esc_html( (string) $cell['avatar'] ) . '</span><span>' . $html . ( '' !== (string) ( $cell['sub'] ?? '' ) ? '<span class="rooster-admin-table__sub">' . esc_html( (string) $cell['sub'] ) . '</span>' : '' ) . '</span></span>';
						return $html;
					}
					return $html . ( '' !== (string) ( $cell['sub'] ?? '' ) ? '<span class="rooster-admin-table__sub">' . esc_html( (string) $cell['sub'] ) . '</span>' : '' );
				}
				return esc_html( (string) $cell );
		}
	}

	public static function progress( float $value, float $max = 100, array $opts = array() ): string {
		$max   = $max > 0 ? $max : 100;
		$value = max( 0, min( $value, $max ) );
		$pct   = (int) round( 100 * $value / $max );
		$id    = (string) ( $opts['id'] ?? '' );
		return '<span class="rooster-admin-progress is-' . esc_attr( self::tone( (string) ( $opts['tone'] ?? 'primary' ), 'primary' ) ) . '">'
			. ( '' !== (string) ( $opts['label'] ?? '' ) ? '<span class="rooster-admin-progress__label"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '-label"' : '' ) . '>' . esc_html( (string) $opts['label'] ) . '</span>' : '' )
			. '<progress class="rooster-admin-progress__bar" value="' . esc_attr( (string) $value ) . '" max="' . esc_attr( (string) $max ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' . ( '' !== (string) ( $opts['label'] ?? '' ) ? ' aria-labelledby="' . esc_attr( $id ) . '-label"' : '' ) : ' aria-label="' . esc_attr( '' !== (string) ( $opts['label'] ?? '' ) ? (string) $opts['label'] : __( 'Progress', 'rooster-lms' ) ) . '"' ) . '>' . esc_html( (string) $pct ) . '%</progress>'
			. ( empty( $opts['show_value'] ) ? '' : '<span class="rooster-admin-progress__value">' . esc_html( (string) $pct ) . ' %</span>' ) . '</span>';
	}

	public static function steps( array $steps, int $current, array $opts = array() ): string {
		$html    = '<ol class="rooster-admin-steps" aria-label="' . esc_attr( (string) ( $opts['label'] ?? __( 'Steps', 'rooster-lms' ) ) ) . '">';
		$n       = 0;
		$buttons = ! empty( $opts['buttons'] );
		$reached = $buttons ? max( 0, (int) ( $opts['reached'] ?? 0 ) ) : 0;
		foreach ( $steps as $step ) {
			++$n;
			$label = is_array( $step ) ? (string) ( $step['label'] ?? '' ) : (string) $step;
			$url   = is_array( $step ) && $n < $current ? (string) ( $step['url'] ?? '' ) : '';
			$state = $n < $current ? 'is-done' : ( $n === $current ? 'is-current' : '' );
			$inner = '<span class="rooster-admin-steps__num" aria-hidden="true">' . ( $n < $current ? Icons::ui( 'check', 12 ) : esc_html( (string) $n ) ) . '</span><span class="rooster-admin-steps__label">' . esc_html( $label ) . '</span>';
			if ( $buttons && $n !== $current && ( $n < $current || $n <= $reached ) ) {
				$inner = '<button type="button" class="rooster-admin-steps__link" data-ra-wizard-to="' . $n . '">' . $inner . '</button>';
			} elseif ( '' !== $url ) {
				$inner = '<a class="rooster-admin-steps__link" href="' . esc_url( $url ) . '">' . $inner . '</a>';
			}
			$html .= '<li class="rooster-admin-steps__step' . ( '' !== $state ? ' ' . $state : '' ) . '"' . ( $n === $current ? ' aria-current="step"' : '' ) . '>' . $inner . '</li>';
		}
		return $html . '</ol>';
	}

	public static function stars( int $value, array $opts = array() ): string {
		$max   = max( 1, (int) ( $opts['max'] ?? 5 ) );
		$value = max( 0, min( $value, $max ) );
		$input = ! empty( $opts['input'] );
		$html  = '<span class="rooster-admin-stars' . ( ! empty( $opts['sm'] ) ? ' is-sm' : '' ) . '" role="' . ( $input ? 'group' : 'img' ) . '" aria-label="' . esc_attr( (string) ( $opts['label'] ?? sprintf(
			/* translators: 1: the rating, 2: the maximum. */
			__( '%1$d out of %2$d', 'rooster-lms' ),
			$value,
			$max
		) ) ) . '">';
		for ( $i = 1; $i <= $max; $i++ ) {
			$on = $i <= $value;
			if ( $input ) {
				/* translators: 1: the rating, 2: the maximum. */
				$html .= '<button type="button" class="rooster-admin-stars__star' . ( $on ? ' is-on' : '' ) . '" data-v="' . $i . '" aria-pressed="' . ( $on ? 'true' : 'false' ) . '" aria-label="' . esc_attr( sprintf( __( '%1$d out of %2$d', 'rooster-lms' ), $i, $max ) ) . '">' . Icons::ui( 'star', 18 ) . '</button>';
			} else {
				$html .= '<span class="rooster-admin-stars__star' . ( $on ? ' is-on' : '' ) . '" aria-hidden="true">' . Icons::ui( 'star', 16 ) . '</span>';
			}
		}
		if ( $input && '' !== (string) ( $opts['name'] ?? '' ) ) {
			$html .= '<input type="hidden" name="' . esc_attr( (string) $opts['name'] ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		return $html . '</span>';
	}

	public static function stat( string $label, string $value, array $opts = array() ): string {
		$direction = in_array( $opts['direction'] ?? '', array( 'up', 'down', 'flat' ), true ) ? (string) $opts['direction'] : '';
		$tone      = self::tone( (string) ( $opts['tone'] ?? ( 'up' === $direction ? 'success' : ( 'down' === $direction ? 'destructive' : 'mono' ) ) ) );
		$tip       = (string) ( $opts['tip'] ?? '' );
		$html      = '<div' . self::attrs( self::merge_attrs( array( 'class' => 'rooster-admin-stat' ), $opts['attrs'] ?? null ) ) . '>'
			. '<div class="rooster-admin-stat__head">' . ( '' !== (string) ( $opts['icon'] ?? '' ) ? Icons::svg( (string) $opts['icon'], 16, 'rooster-admin-stat__icon' ) : '' ) . '<span class="rooster-admin-stat__label">' . esc_html( $label ) . '</span>'
			. ( '' !== $tip ? Guidance::tip( $tip, $label ) : '' ) . '</div>'
			. '<div class="rooster-admin-stat__row"><span class="rooster-admin-stat__value">' . esc_html( $value ) . '</span>';
		if ( '' !== (string) ( $opts['delta'] ?? '' ) ) {
			$html .= '<span class="rooster-admin-stat__delta is-' . esc_attr( $tone ) . '">' . ( 'up' === $direction ? Icons::svg( 'trending-up', 14 ) : ( 'down' === $direction ? Icons::svg( 'trending-down', 14 ) : '' ) ) . esc_html( (string) $opts['delta'] ) . '</span>';
		}
		$html .= '</div>';
		if ( is_array( $opts['spark'] ?? null ) && count( $opts['spark'] ) > 1 ) {
			$html .= self::chart_svg(
				array(
					'type'   => 'spark',
					'series' => array(
						array(
							'values' => $opts['spark'],
							'tone'   => $tone,
						),
					),
					'label'  => sprintf(
						/* translators: %s: the stat's label. */
						__( 'Trend of %s', 'rooster-lms' ),
						$label
					),
				)
			);
		}
		if ( '' !== (string) ( $opts['hint'] ?? '' ) ) {
			$html .= '<p class="rooster-admin-stat__hint">' . esc_html( (string) $opts['hint'] ) . '</p>';
		}
		return $html . '</div>';
	}

	public static function chart_svg( array $spec ): string {
		$type   = in_array( $spec['type'] ?? '', array( 'bar', 'line', 'donut', 'spark', 'funnel' ), true ) ? (string) $spec['type'] : 'bar';
		$series = array();
		$n      = 0;
		foreach ( is_array( $spec['series'] ?? null ) ? $spec['series'] : array() as $s ) {
			if ( ! is_array( $s ) || ! is_array( $s['values'] ?? null ) ) {
				continue;
			}
			++$n;
			$series[] = array(
				'label'  => (string) ( $s['label'] ?? '' ),
				'values' => array_values( array_map( static fn( $v ): ?float => null === $v ? null : (float) $v, $s['values'] ) ),
				'tone'   => self::tone( (string) ( $s['tone'] ?? '' ), '' ),
				'n'      => $n,
			);
		}
		$labels = array_values( array_map( 'strval', is_array( $spec['labels'] ?? null ) ? $spec['labels'] : array() ) );
		$name   = (string) ( $spec['label'] ?? __( 'Chart', 'rooster-lms' ) );
		$format = (string) ( $spec['format'] ?? '%s' );
		$fmt    = static fn( float $v ): string => sprintf( $format, number_format_i18n( $v, floor( $v ) === $v ? 0 : 1 ) );
		$class  = static fn( array $s ): string => 'rooster-admin-chart__series is-s' . ( (int) $s['n'] ) . ( '' !== $s['tone'] ? ' is-' . $s['tone'] : '' );
		if ( 'funnel' === $type ) {
			return self::funnel( $series[0] ?? null, $labels, $name, $fmt, $class, ! empty( $spec['legend'] ) );
		}
		$show   = ! empty( $spec['legend'] ) && 'spark' !== $type;
		$legend = '';
		if ( $show ) {
			foreach ( $series as $i => $s ) {
				$legend .= '<li class="' . esc_attr( $class( $s ) ) . '"><span class="rooster-admin-chart__swatch" aria-hidden="true"></span>' . esc_html( '' !== $s['label'] ? $s['label'] : ( $labels[ $i ] ?? '' ) ) . '</li>';
			}
		}
		$body = '';
		if ( 'donut' === $type ) {
			$values = array();
			foreach ( $series as $s ) {
				$values[] = (float) ( $s['values'][0] ?? 0 );
			}
			$total = array_sum( $values );
			$r     = 40;
			$c     = 2 * M_PI * $r;
			$off   = 0.0;
			$body  = '<svg class="rooster-admin-chart__svg" viewBox="0 0 100 100" role="img" aria-label="' . esc_attr( $name ) . '"><title>' . esc_html( $name ) . '</title>';
			foreach ( $series as $i => $s ) {
				$v     = $total > 0 ? $values[ $i ] / $total : 0;
				$body .= '<circle class="' . esc_attr( $class( $s ) ) . '" cx="50" cy="50" r="' . $r . '" fill="none" stroke="currentColor" stroke-width="12" stroke-dasharray="' . esc_attr( number_format( $v * $c, 3, '.', '' ) . ' ' . number_format( $c, 3, '.', '' ) ) . '" stroke-dashoffset="' . esc_attr( number_format( -$off * $c, 3, '.', '' ) ) . '" transform="rotate(-90 50 50)"><title>' . esc_html( $s['label'] . ': ' . $fmt( $values[ $i ] ) ) . '</title></circle>';
				$off  += $v;
			}
			$body .= '<text class="rooster-admin-chart__total" x="50" y="50" text-anchor="middle" dominant-baseline="central">' . esc_html( $fmt( $total ) ) . '</text></svg>';
			return '<figure class="rooster-admin-chart is-donut">' . $body . ( $show ? '<ul class="rooster-admin-chart__legend">' . $legend . '</ul>' : '' ) . '</figure>';
		}
		$w      = 'spark' === $type ? 120 : 600;
		$h      = (int) ( $spec['height'] ?? ( 'spark' === $type ? 32 : 220 ) );
		$padl   = 'spark' === $type ? 0 : 44;
		$padb   = 'spark' === $type ? 0 : 24;
		$padt   = 'spark' === $type ? 2 : 10;
		$max    = (float) ( $spec['max'] ?? 0 );
		$count  = 0;
		foreach ( $series as $s ) {
			$known = array_filter( $s['values'], static fn( $v ): bool => null !== $v );
			$max   = max( $max, array() !== $known ? max( $known ) : 0 );
			$count = max( $count, count( $s['values'] ) );
		}
		$max   = $max > 0 ? $max : 1;
		$plotw = $w - $padl - ( 'spark' === $type ? 0 : 8 );
		$ploth = $h - $padt - $padb;
		$x     = static fn( int $i ) => $count > 1 ? $padl + $plotw * $i / ( $count - 1 ) : $padl + $plotw / 2;
		$y     = static fn( float $v ) => $padt + $ploth - $ploth * $v / $max;
		$body  = '<svg class="rooster-admin-chart__svg" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . esc_attr( $name ) . '"' . ( 'spark' === $type ? ' preserveAspectRatio="none"' : '' ) . '><title>' . esc_html( $name ) . '</title>';
		$keys = array();
		if ( 'spark' !== $type && $count > 0 ) {
			$named = static fn( int $i ): string => (string) ( $labels[ $i ] ?? number_format_i18n( $i + 1 ) );
			$step  = 'bar' === $type ? $plotw / $count : ( $count > 1 ? $plotw / ( $count - 1 ) : $plotw );
			foreach ( is_array( $spec['bands'] ?? null ) ? $spec['bands'] : array() as $band ) {
				if ( ! is_array( $band ) || ! is_numeric( $band['from'] ?? null ) ) {
					continue;
				}
				$from = (int) $band['from'];
				$to   = is_numeric( $band['to'] ?? null ) ? (int) $band['to'] : $from;
				if ( $to < $from ) {
					list( $from, $to ) = array( $to, $from );
				}
				if ( $to < 0 || $from >= $count ) {
					continue;
				}
				$from  = max( 0, $from );
				$to    = min( $count - 1, $to );
				$tone  = self::tone( (string) ( $band['tone'] ?? '' ), 'warning' );
				$label = (string) ( $band['label'] ?? '' );
				/* translators: 1: the first category of a band, 2: its last ("3 Dec to 5 Dec"). */
				$range = $from === $to ? $named( $from ) : sprintf( __( '%1$s to %2$s', 'rooster-lms' ), $named( $from ), $named( $to ) );
				$x1    = 'bar' === $type ? $padl + $step * $from : max( (float) $padl, $x( $from ) - $step / 2 );
				$x2    = 'bar' === $type ? $padl + $step * ( $to + 1 ) : min( (float) ( $padl + $plotw ), $x( $to ) + $step / 2 );
				if ( 'line' === $type && 1 === $count ) {
					$x1 = $padl;
					$x2 = $padl + $plotw;
				}
				$body .= '<rect class="rooster-admin-chart__band rooster-admin-chart__series is-' . $tone . '" x="' . number_format( $x1, 1, '.', '' ) . '" y="' . $padt . '" width="' . number_format( max( 1, $x2 - $x1 ), 1, '.', '' ) . '" height="' . $ploth . '" fill="currentColor" opacity="0.14"><title>' . esc_html( '' !== $label ? $label . ': ' . $range : $range ) . '</title></rect>';
				$key   = $tone . '|' . $label;
				$keys[ $key ] = array( $tone, $label, array_merge( $keys[ $key ][2] ?? array(), array( $range ) ) );
			}
		}
		if ( 'spark' !== $type ) {
			for ( $g = 0; $g <= 4; $g++ ) {
				$gy    = $padt + $ploth * $g / 4;
				$body .= '<line class="rooster-admin-chart__grid" x1="' . $padl . '" y1="' . number_format( $gy, 1, '.', '' ) . '" x2="' . ( $w - 8 ) . '" y2="' . number_format( $gy, 1, '.', '' ) . '" stroke="currentColor" />'
					. '<text class="rooster-admin-chart__axis" x="' . ( $padl - 6 ) . '" y="' . number_format( $gy, 1, '.', '' ) . '" text-anchor="end" dominant-baseline="central">' . esc_html( $fmt( $max * ( 4 - $g ) / 4 ) ) . '</text>';
			}
			$every = max( 1, (int) ( $spec['label_every'] ?? 1 ) );
			$final = min( count( $labels ), $count ) - 1;
			foreach ( $labels as $i => $label ) {
				if ( $i >= $count ) {
					break;
				}
				if ( 0 !== $i % $every && $i !== $final ) {
					continue;
				}
				$lx    = 'bar' === $type ? $padl + $plotw * ( $i + 0.5 ) / max( 1, $count ) : $x( (int) $i );
				$end   = 'line' === $type && $count > 1 && $i === $count - 1;
				$body .= '<text class="rooster-admin-chart__axis" x="' . number_format( $lx, 1, '.', '' ) . '" y="' . ( $h - 6 ) . '" text-anchor="' . ( $end ? 'end' : 'middle' ) . '">' . esc_html( $label ) . '</text>';
			}
		}
		if ( 'bar' === $type ) {
			$groups = max( 1, $count );
			$gw     = $plotw / $groups;
			$bw     = $gw * 0.7 / max( 1, count( $series ) );
			foreach ( $series as $si => $s ) {
				foreach ( $s['values'] as $i => $v ) {
					if ( null === $v ) {
						continue;
					}
					$bx    = $padl + $gw * $i + $gw * 0.15 + $bw * $si;
					$body .= '<rect class="' . esc_attr( $class( $s ) ) . '" x="' . number_format( $bx, 1, '.', '' ) . '" y="' . number_format( $y( $v ), 1, '.', '' ) . '" width="' . number_format( max( 1, $bw - 2 ), 1, '.', '' ) . '" height="' . number_format( max( 0, $padt + $ploth - $y( $v ) ), 1, '.', '' ) . '" rx="2" fill="currentColor"><title>' . esc_html( ( $labels[ $i ] ?? '' ) . ( '' !== $s['label'] ? ' · ' . $s['label'] : '' ) . ': ' . $fmt( $v ) ) . '</title></rect>';
				}
			}
		} else {
			$base = number_format( $padt + $ploth, 1, '.', '' );
			foreach ( $series as $s ) {
				$runs = array( array() );
				foreach ( $s['values'] as $i => $v ) {
					if ( null === $v ) {
						$runs[] = array();
						continue;
					}
					$runs[ count( $runs ) - 1 ][] = number_format( $x( (int) $i ), 1, '.', '' ) . ',' . number_format( $y( $v ), 1, '.', '' );
				}
				foreach ( $runs as $points ) {
					if ( count( $points ) < 2 ) {
						continue;
					}
					$first = explode( ',', $points[0] )[0];
					$last  = explode( ',', $points[ count( $points ) - 1 ] )[0];
					$body .= '<path class="' . esc_attr( $class( $s ) ) . ' is-area" d="M' . $first . ',' . $base . ' L' . implode( ' L', $points ) . ' L' . $last . ',' . $base . ' Z" fill="currentColor" opacity="0.12" />'
						. '<polyline class="' . esc_attr( $class( $s ) ) . '" points="' . esc_attr( implode( ' ', $points ) ) . '" fill="none" stroke="currentColor" stroke-width="' . ( 'spark' === $type ? 2 : 2.5 ) . '" stroke-linecap="round" stroke-linejoin="round"><title>' . esc_html( $s['label'] ) . '</title></polyline>';
				}
				if ( 'spark' !== $type ) {
					foreach ( $s['values'] as $i => $v ) {
						if ( null === $v ) {
							continue;
						}
						$body .= '<circle class="' . esc_attr( $class( $s ) ) . '" cx="' . number_format( $x( (int) $i ), 1, '.', '' ) . '" cy="' . number_format( $y( $v ), 1, '.', '' ) . '" r="3" fill="currentColor"><title>' . esc_html( ( $labels[ $i ] ?? '' ) . ( '' !== $s['label'] ? ' · ' . $s['label'] : '' ) . ': ' . $fmt( $v ) ) . '</title></circle>';
					}
				}
			}
		}
		$body .= '</svg>';
		foreach ( $keys as $key ) {
			$legend .= '<li class="rooster-admin-chart__series is-band is-' . $key[0] . '"><span class="rooster-admin-chart__swatch" aria-hidden="true"></span>' . esc_html( ( '' !== $key[1] ? $key[1] . ': ' : '' ) . implode( ', ', $key[2] ) ) . '</li>';
		}
		return '<figure class="rooster-admin-chart is-' . $type . '">' . $body . ( $show || array() !== $keys ? '<ul class="rooster-admin-chart__legend">' . $legend . '</ul>' : '' ) . '</figure>';
	}

	private static function funnel( ?array $series, array $labels, string $name, callable $fmt, callable $class, bool $legend ): string {
		$series = $series ?? array(
			'label'  => '',
			'values' => array(),
			'tone'   => '',
			'n'      => 1,
		);
		$values = $series['values'];
		$first  = (float) ( $values[0] ?? 0 );
		$count  = max( count( $labels ), count( $values ) );
		$share  = static function ( float $part, float $whole ): string {
			$pct = 100 * $part / $whole;
			if ( $pct < 0.1 ) {
				return '< ' . number_format_i18n( 0.1, 1 ) . ' %';
			}
			return number_format_i18n( $pct, $pct >= 10 || floor( $pct ) === $pct ? 0 : 1 ) . ' %';
		};
		$items  = '';
		for ( $i = 0; $i < $count; $i++ ) {
			$v      = (float) ( $values[ $i ] ?? 0 );
			$before = (float) ( $values[ $i - 1 ] ?? 0 );
			$width  = $first > 0 ? max( 0.0, min( 100.0, 100 * $v / $first ) ) : 0.0;
			$shares = array();
			if ( $i > 0 && $v > 0 && $before > 0 ) {
				/* translators: %s: a share, "62 %". */
				$shares[] = sprintf( __( '%s of the step before', 'rooster-lms' ), $share( $v, $before ) );
			}
			if ( $i > 1 && $v > 0 && $first > 0 ) {
				/* translators: %s: a share, "37 %". */
				$shares[] = sprintf( __( '%s of the first step', 'rooster-lms' ), $share( $v, $first ) );
			}
			$text = array();
			foreach ( $shares as $s ) {
				$text[] = '<span class="rooster-admin-funnel__share">' . esc_html( $s ) . '</span>';
			}
			$items .= '<li class="rooster-admin-funnel__step' . ( $v > 0 ? '' : ' is-zero' ) . '">'
				. '<span class="rooster-admin-funnel__label">' . esc_html( (string) ( $labels[ $i ] ?? '' ) ) . '</span>'
				. '<span class="rooster-admin-funnel__count">' . esc_html( $fmt( $v ) ) . '</span>'
				. '<svg class="rooster-admin-funnel__bar" viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
				. ( $width > 0 ? '<rect class="' . esc_attr( $class( $series ) ) . '" x="0" y="0" width="' . number_format( max( 0.5, $width ), 2, '.', '' ) . '" height="8" fill="currentColor" />' : '' ) . '</svg>'
				. ( $i > 0 ? '<span class="rooster-admin-funnel__shares">' . ( array() !== $text ? implode( '<span class="rooster-admin-funnel__sep" aria-hidden="true">·</span><span class="screen-reader-text">, </span>', $text ) : '<span class="rooster-admin-funnel__share is-none" aria-hidden="true">—</span>' ) . '</span>' : '' )
				. '</li>';
		}
		$key = $legend && '' !== (string) $series['label'] ? '<ul class="rooster-admin-chart__legend"><li class="' . esc_attr( $class( $series ) ) . '"><span class="rooster-admin-chart__swatch" aria-hidden="true"></span>' . esc_html( (string) $series['label'] ) . '</li></ul>' : '';
		return '<figure class="rooster-admin-chart is-funnel"><ol class="rooster-admin-funnel" aria-label="' . esc_attr( $name ) . '">' . $items . '</ol>' . $key . '</figure>';
	}

	public static function chart( string $kind, array $series, array $opts = array() ): string {
		$kind   = sanitize_key( $kind );
		$kind   = '' !== $kind ? $kind : 'line';
		$height = in_array( $opts['height'] ?? '', array( 'sm', 'md', 'lg', 'xl' ), true ) ? (string) $opts['height'] : 'md';
		$label  = (string) ( $opts['label'] ?? __( 'Chart', 'rooster-lms' ) );
		$data   = array(
			'kind'   => $kind,
			'series' => self::json_clean( array_values( $series ) ),
			'labels' => array_values( array_map( 'strval', is_array( $opts['labels'] ?? null ) ? $opts['labels'] : array() ) ),
			'label'  => $label,
			'config' => self::json_clean( is_array( $opts['config'] ?? null ) ? $opts['config'] : array() ),
		);
		$attrs  = array( 'class' => 'rooster-admin-chart is-container is-' . $kind . ' is-h-' . $height . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' ) );
		if ( '' !== (string) ( $opts['id'] ?? '' ) ) {
			$attrs['id'] = (string) $opts['id'];
		}
		$attrs['data-ra-chart'] = (string) wp_json_encode( $data );
		$attrs                  = self::merge_attrs( $attrs, $opts['attrs'] ?? null );
		$summary                = (string) ( $opts['summary'] ?? '' );
		return '<figure' . self::attrs( $attrs ) . '><div class="rooster-admin-chart__stage" role="img" aria-label="' . esc_attr( $label ) . '"></div>'
			. ( '' !== $summary ? '<figcaption class="rooster-admin-chart__summary">' . esc_html( $summary ) . '</figcaption>' : '' ) . '</figure>';
	}

	private static function json_clean( $value ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $key => $item ) {
				if ( is_scalar( $item ) || null === $item || is_array( $item ) ) {
					$out[ $key ] = self::json_clean( $item );
				}
			}
			return $out;
		}
		return is_scalar( $value ) ? $value : null;
	}

	private static function anchored_pin( string $dom ): string {
		if ( '' === $dom || ! class_exists( Library::class, false ) ) {
			return '';
		}
		$registry = Library::registry();
		$entry    = null !== $registry && '' !== $registry->current_product() ? $registry->anchored( $dom ) : null;
		return null !== $entry ? Chrome::pin_button( $entry ) : '';
	}

	public static function card_open( string $title, array $opts = array() ): string {
		$dom   = (string) ( $opts['id'] ?? '' );
		$pin   = isset( $opts['pin'] ) ? (string) $opts['pin'] : self::anchored_pin( $dom );
		$entry = (string) ( $opts['entry'] ?? '' );
		$class = 'rooster-admin-card' . ( '' !== (string) ( $opts['section'] ?? '' ) ? ' ' . (string) $opts['section'] : '' ) . ( ! empty( $opts['flush'] ) ? ' is-flush' : '' ) . ( isset( $opts['class'] ) && '' !== (string) $opts['class'] ? ' ' . esc_attr( (string) $opts['class'] ) : '' );
		$icon  = (string) ( $opts['icon'] ?? '' );
		$meta  = isset( $opts['meta'] ) && '' !== (string) $opts['meta'] ? '<span class="rooster-admin-card__meta">' . (string) $opts['meta'] . '</span>' : '';
		$tools = isset( $opts['tools'] ) && '' !== (string) $opts['tools'] ? '<div class="rooster-admin-card__tools">' . (string) $opts['tools'] . '</div>' : '';
		$h     = 3 === (int) ( $opts['level'] ?? 2 ) ? 'h3' : 'h2';
		$body  = 'rooster-admin-card__body' . ( ! empty( $opts['hosted'] ) ? ' is-hosted' : '' ) . ( isset( $opts['body_class'] ) && '' !== (string) $opts['body_class'] ? ' ' . (string) $opts['body_class'] : '' );
		$split = self::split_class( $opts['attrs'] ?? null );
		return '<section class="' . esc_attr( $class ) . $split[0] . '"' . ( '' !== $dom ? ' id="' . esc_attr( $dom ) . '" aria-labelledby="' . esc_attr( $dom ) . '-title"' : '' ) . ( '' !== $entry ? ' data-ra-card="' . esc_attr( $entry ) . '"' : '' ) . self::attrs( $split[1] ) . '>'
			. '<header class="rooster-admin-card__head">' . ( '' !== $icon ? Icons::svg( $icon, 18, 'rooster-admin-card__icon' ) : '' ) . '<' . $h . ' class="rooster-admin-card__title"' . ( '' !== $dom ? ' id="' . esc_attr( $dom ) . '-title"' : '' ) . '>' . esc_html( $title ) . '</' . $h . '>' . $meta . $tools . (string) ( $opts['dismiss'] ?? '' ) . $pin . '</header>'
			. '<div class="' . esc_attr( $body ) . '">' . ( isset( $opts['description'] ) && '' !== (string) $opts['description'] ? '<p class="rooster-admin-card__desc' . ( ! empty( $opts['essential'] ) ? ' is-essential' : '' ) . '">' . esc_html( (string) $opts['description'] ) . '</p>' : '' );
	}

	public static function card_section( string $title = '', array $opts = array() ): string {
		$id = (string) ( $opts['id'] ?? '' );
		return '</div><div class="rooster-admin-card__body is-section"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' . ( '' !== $title ? ' role="group" aria-labelledby="' . esc_attr( $id ) . '-title"' : '' ) : '' ) . '>'
			. ( '' !== $title ? '<h3 class="rooster-admin-card__subtitle"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '-title"' : '' ) . '>' . esc_html( $title ) . '</h3>' : '' )
			. ( '' !== (string) ( $opts['description'] ?? '' ) ? '<p class="rooster-admin-card__desc">' . esc_html( (string) $opts['description'] ) . '</p>' : '' );
	}

	public static function card_footer( array $opts = array() ): string {
		if ( empty( $opts['sticky'] ) ) {
			return '</div><div class="rooster-admin-card__footer">';
		}
		$text = (string) ( $opts['text'] ?? __( 'Unsaved changes', 'rooster-lms' ) );
		return '</div><div class="rooster-admin-card__footer is-sticky" data-ra-dirty-footer hidden><span class="rooster-admin-card__dirty" role="status" data-ra-dirty-text>' . esc_html( $text ) . '</span>';
	}

	public static function card_close(): string {
		return '</div></section>';
	}

	public static function fold( string $title, string $body, array $opts = array() ): string {
		$attrs = array(
			'class' => trim( 'rooster-admin-fold ' . (string) ( $opts['class'] ?? '' ) ),
			'id'    => '' !== (string) ( $opts['id'] ?? '' ) ? (string) $opts['id'] : null,
			'open'  => ! empty( $opts['open'] ),
		);
		$icon  = (string) ( $opts['icon'] ?? '' );
		return '<details' . self::attrs( self::merge_attrs( $attrs, $opts['attrs'] ?? null ) ) . '><summary class="rooster-admin-fold__summary">'
			. ( '' !== $icon ? Icons::svg( $icon, 16 ) : '' ) . '<span>' . esc_html( $title ) . '</span>' . (string) ( $opts['meta'] ?? '' )
			. Icons::svg( 'chevron-right', 16, 'rooster-admin-icon rooster-admin-icon--chevron' ) . '</summary>' . $body . '</details>';
	}

	public static function quote( string $text, array $opts = array() ): string {
		$body = '' !== (string) ( $opts['html'] ?? '' ) ? (string) $opts['html'] : implode( '', array_map( static fn( string $p ): string => '<p>' . nl2br( esc_html( trim( $p ) ) ) . '</p>', array_filter( (array) preg_split( '/\R\s*\R/', trim( $text ) ), static fn( $p ): bool => '' !== trim( (string) $p ) ) ) );
		$cite = (string) ( $opts['cite'] ?? '' );
		$attrs = self::merge_attrs(
			array(
				'class' => 'rooster-admin-quote',
				'id'    => '' !== (string) ( $opts['id'] ?? '' ) ? (string) $opts['id'] : null,
			),
			$opts['attrs'] ?? null
		);
		return '<blockquote' . self::attrs( $attrs ) . '>' . $body . ( '' !== $cite ? '<footer class="rooster-admin-quote__cite">' . esc_html( $cite ) . '</footer>' : '' ) . '</blockquote>';
	}

	public static function card( string $title, string $body, array $opts = array() ): string {
		$footer = isset( $opts['footer'] ) && '' !== (string) $opts['footer'] ? self::card_footer( is_array( $opts['footer_opts'] ?? null ) ? $opts['footer_opts'] : array() ) . (string) $opts['footer'] : '';
		return self::card_open( $title, $opts ) . $body . $footer . self::card_close();
	}

	public static function app( string $ui, string $body, array $opts = array() ): string {
		$ui    = strtolower( trim( $ui ) );
		$ui    = 1 === preg_match( '#^[a-z0-9][a-z0-9_-]*/[a-z0-9][a-z0-9_/-]*$#', $ui ) ? $ui : 'rooster-admin/screen';
		$tag   = in_array( $opts['tag'] ?? '', array( 'main', 'section', 'article' ), true ) ? (string) $opts['tag'] : 'div';
		$attrs = array( 'class' => 'rooster-admin rooster-admin-app' . ( '' !== (string) ( $opts['class'] ?? '' ) ? ' ' . (string) $opts['class'] : '' ) );
		if ( '' !== (string) ( $opts['id'] ?? '' ) ) {
			$attrs['id'] = (string) $opts['id'];
		}
		$attrs['data-rooster-ui'] = $ui;
		$attrs                    = self::merge_attrs( $attrs, $opts['attrs'] ?? null );
		return '<' . $tag . self::attrs( $attrs ) . '>' . $body . '</' . $tag . '>';
	}

	public static function meter( float $value, array $opts = array() ): string {
		$min   = (float) ( $opts['min'] ?? 0 );
		$max   = (float) ( $opts['max'] ?? 100 );
		$max   = $max > $min ? $max : $min + 100;
		$value = max( $min, min( $value, $max ) );
		$id    = (string) ( $opts['id'] ?? '' );
		$label = (string) ( $opts['label'] ?? '' );
		$text  = (string) ( $opts['value_text'] ?? ( (string) (int) round( 100 * ( $value - $min ) / ( $max - $min ) ) . ' %' ) );
		$attrs = array(
			'class' => 'rooster-admin-meter__bar',
			'value' => (string) $value,
			'min'   => (string) $min,
			'max'   => (string) $max,
		);
		foreach ( array( 'low', 'high', 'optimum' ) as $key ) {
			if ( isset( $opts[ $key ] ) ) {
				$attrs[ $key ] = (string) (float) $opts[ $key ];
			}
		}
		if ( '' !== $id ) {
			$attrs['id'] = $id;
			if ( '' !== $label ) {
				$attrs['aria-labelledby'] = $id . '-label';
			}
		}
		return '<span class="rooster-admin-meter">'
			. ( '' !== $label ? '<span class="rooster-admin-meter__label"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '-label"' : '' ) . '>' . esc_html( $label ) . '</span>' : '' )
			. '<meter' . self::attrs( $attrs ) . '>' . esc_html( $text ) . '</meter>'
			. '<span class="rooster-admin-meter__value">' . esc_html( $text ) . '</span></span>';
	}

	public static function wizard( string $id, array $steps, int $current, array $opts = array() ): string {
		$count   = count( $steps );
		$current = max( 1, min( $current, max( 1, $count ) ) );
		$reached = isset( $opts['reached'] ) ? max( $current, min( (int) $opts['reached'], max( 1, $count ) ) ) : 0;
		$next    = (string) ( $opts['next'] ?? __( 'Next', 'rooster-lms' ) );
		$finish  = (string) ( $opts['finish'] ?? __( 'Finish', 'rooster-lms' ) );
		$footer  = ! empty( $opts['footer'] );
		$labels  = array();
		foreach ( $steps as $step ) {
			$labels[] = (string) ( $step['label'] ?? '' );
		}
		$html = '<div' . self::attrs(
			array(
				'class'                  => 'rooster-admin-wizard',
				'id'                     => $id,
				'data-ra-wizard'         => (string) $current,
				'data-ra-wizard-reached' => $reached > 0 ? (string) $reached : null,
				'data-ra-wizard-problem' => $reached > 0 ? (string) ( $opts['problem'] ?? __( 'This step has a problem', 'rooster-lms' ) ) : null,
				'data-ra-wizard-next'    => $next,
				'data-ra-wizard-finish'  => $finish,
				'data-ra-wizard-submit'  => ! empty( $opts['submit'] ) ? '' : null,
			)
		) . '>' . self::steps(
			$labels,
			$current,
			array(
				'label'   => (string) ( $opts['label'] ?? __( 'Steps', 'rooster-lms' ) ),
				'buttons' => true,
				'reached' => $reached,
			)
		) . '<div class="rooster-admin-wizard__panels">';
		$n    = 0;
		foreach ( $steps as $step ) {
			++$n;
			/* translators: 1: the step's number, 2: its label. */
			$name  = sprintf( __( 'Step %1$d: %2$s', 'rooster-lms' ), $n, (string) ( $step['label'] ?? '' ) );
			$html .= '<section class="rooster-admin-wizard__panel" data-ra-wizard-panel="' . $n . '" aria-label="' . esc_attr( $name ) . '"' . ( $n === $current ? '' : ' hidden inert' ) . '>' . (string) ( $step['body'] ?? '' ) . '</section>';
		}
		$last    = $current === $count;
		$for     = $footer ? array( 'data-ra-wizard-for' => $id ) : array();
		$buttons = self::button( (string) ( $opts['back'] ?? __( 'Back', 'rooster-lms' ) ), array( 'disabled' => 1 === $current, 'attrs' => array( 'data-ra-wizard-back' => '' ) + $for ) )
			. self::button( $last ? $finish : $next, array( 'variant' => 'primary', 'type' => $last && ! empty( $opts['submit'] ) ? 'submit' : 'button', 'attrs' => array( 'data-ra-wizard-next' => '' ) + $for ) )
			. (string) ( $opts['actions'] ?? '' );
		if ( $footer ) {
			return $html . '</div></div>' . self::card_footer() . $buttons;
		}
		return $html . '</div><div class="rooster-admin-actions rooster-admin-wizard__actions">' . $buttons . '</div></div>';
	}

	public static function timeline_assets(): void {
		if ( class_exists( Library::class, false ) && Library::island_style() ) {
			wp_enqueue_style( 'rooster-admin-timeline' );
		}
	}

	public static function timeline( array $args ): string {
		self::timeline_assets();
		$id      = '' !== (string) ( $args['id'] ?? '' ) ? (string) $args['id'] : wp_unique_id( 'rooster-admin-timeline-' );
		$caption = (string) ( $args['caption'] ?? __( 'Calendar', 'rooster-lms' ) );
		$utc     = new \DateTimeZone( 'UTC' );
		$date    = static fn( string $format, int $ts ): string => (string) wp_date( $format, $ts, $utc );
		$days    = array();
		foreach ( is_array( $args['days'] ?? null ) ? $args['days'] : array() as $day ) {
			$ts = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $day ) ? self::timeline_time( (string) $day, false ) : null;
			if ( null !== $ts ) {
				$days[ (string) $day ] = $ts;
			}
		}
		asort( $days );
		$attrs = self::merge_attrs(
			array(
				'class' => trim( 'rooster-admin-timeline ' . (string) ( $args['class'] ?? '' ) ),
				'id'    => $id,
			),
			$args['attrs'] ?? null
		);
		$html  = '<div' . self::attrs( $attrs ) . '>';
		$range = (string) ( $args['range_label'] ?? '' );
		$prev  = (string) ( $args['prev_href'] ?? '' );
		$next  = (string) ( $args['next_href'] ?? '' );
		if ( '' !== $range || '' !== $prev || '' !== $next ) {
			$html .= '<div class="rooster-admin-timeline__head">' . ( '' !== $range ? '<p class="rooster-admin-timeline__range">' . esc_html( $range ) . '</p>' : '' )
				. ( '' !== $prev || '' !== $next ? self::pager_links(
					array(
						array(
							'label' => (string) ( $args['prev_label'] ?? __( 'Earlier weeks', 'rooster-lms' ) ),
							'url'   => $prev,
							'kind'  => 'prev',
						),
						array(
							'label' => (string) ( $args['next_label'] ?? __( 'Later weeks', 'rooster-lms' ) ),
							'url'   => $next,
							'kind'  => 'next',
						),
					),
					/* translators: %s: the timeline's caption. */
					array( 'label' => sprintf( __( '%s: other weeks', 'rooster-lms' ), $caption ) )
				) : '' ) . '</div>';
		}
		$rows = array_values( array_filter( is_array( $args['rows'] ?? null ) ? $args['rows'] : array(), 'is_array' ) );
		if ( array() === $rows || array() === $days ) {
			return $html . self::empty_state( (string) ( $args['empty'] ?? __( 'Nothing in these weeks', 'rooster-lms' ) ), (string) ( $args['empty_text'] ?? '' ), array( 'icon' => 'calendar-range', 'compact' => true ) ) . '</div>';
		}
		$today = (string) ( $args['today'] ?? '' );
		$start = (int) get_option( 'start_of_week', 1 );
		$long  = 'l, ' . (string) get_option( 'date_format', 'j F Y' );
		$clock = (string) get_option( 'time_format', 'H:i' );
		$words = array(
			'draft'     => __( 'Draft', 'rooster-lms' ),
			'scheduled' => __( 'Scheduled', 'rooster-lms' ),
			'running'   => __( 'Running', 'rooster-lms' ),
			'paused'    => __( 'Paused', 'rooster-lms' ),
			'exhausted' => __( 'Limit reached', 'rooster-lms' ),
			'ended'     => __( 'Ended', 'rooster-lms' ),
			'archived'  => __( 'Archived', 'rooster-lms' ),
		);
		foreach ( is_array( $args['words'] ?? null ) ? $args['words'] : array() as $key => $word ) {
			$words[ (string) $key ] = (string) $word;
		}
		$marked = array();
		$weeks  = array();
		$before = null;
		foreach ( $days as $day => $ts ) {
			$first = (int) gmdate( 'w', $ts ) === $start;
			if ( null === $before || $first || $ts - $before !== DAY_IN_SECONDS ) {
				$weeks[] = array( $ts, 0 );
			}
			++$weeks[ count( $weeks ) - 1 ][1];
			$marked[ $day ] = ( $first ? ' is-week-start' : '' ) . ( $day === $today ? ' is-today' : '' );
			$before         = $ts;
		}
		$head = '<tr class="rooster-admin-timeline__weeks"><td class="rooster-admin-timeline__corner"></td>';
		foreach ( $weeks as $week ) {
			/* translators: %s: a week's first day shown ("16 November 2026"). */
			$whole = sprintf( __( 'Week of %s', 'rooster-lms' ), $date( (string) get_option( 'date_format', 'j F Y' ), $week[0] ) );
			$head .= '<th scope="colgroup" colspan="' . $week[1] . '" class="rooster-admin-timeline__week">' . ( $week[1] > 1 ? '<span aria-hidden="true">' . esc_html( $date( 'j M', $week[0] ) ) . '</span>' : '' ) . '<span class="screen-reader-text">' . esc_html( $whole ) . '</span></th>';
		}
		$head .= '</tr><tr><th scope="col" class="rooster-admin-timeline__corner">' . esc_html( (string) ( $args['heading'] ?? __( 'Name', 'rooster-lms' ) ) ) . '</th>';
		foreach ( $days as $day => $ts ) {
			$whole = $date( $long, $ts ) . ( $day === $today ? ', ' . __( 'today', 'rooster-lms' ) : '' );
			$head .= '<th scope="col" class="rooster-admin-timeline__day' . $marked[ $day ] . '"><span class="rooster-admin-timeline__dow" aria-hidden="true">' . esc_html( $date( 'D', $ts ) ) . '</span><span class="rooster-admin-timeline__num" aria-hidden="true">' . esc_html( $date( 'j', $ts ) ) . '</span><span class="screen-reader-text">' . esc_html( $whole ) . '</span></th>';
		}
		$head .= '</tr>';
		$used  = array();
		$part  = false;
		$signs = false;
		$body  = '';
		$hour  = static fn( int $ts ): string => $date( $clock, $ts );
		foreach ( $rows as $row ) {
			$label = (string) ( $row['label'] ?? '' );
			$href  = (string) ( $row['href'] ?? '' );
			$note  = (string) ( $row['note'] ?? '' );
			$key   = (string) ( $row['key'] ?? '' );
			$bars  = array();
			foreach ( is_array( $row['bars'] ?? null ) ? $row['bars'] : array() as $bar ) {
				if ( ! is_array( $bar ) ) {
					continue;
				}
				$from = '' === trim( (string) ( $bar['from'] ?? '' ) ) ? PHP_INT_MIN : self::timeline_time( (string) $bar['from'], false );
				$to   = '' === trim( (string) ( $bar['to'] ?? '' ) ) ? PHP_INT_MAX : self::timeline_time( (string) $bar['to'], true );
				if ( null === $from || null === $to || $to <= $from ) {
					continue;
				}
				$tone   = (string) ( $bar['tone'] ?? '' );
				$tone   = isset( self::TIMELINE_STATES[ $tone ] ) || in_array( $tone, self::TONES, true ) ? $tone : 'mono';
				$bars[] = array( $from, $to, $tone, (string) ( $bar['label'] ?? '' ) );
			}
			$marks = array();
			foreach ( is_array( $row['marks'] ?? null ) ? $row['marks'] : array() as $mark ) {
				if ( is_array( $mark ) && isset( $days[ (string) ( $mark['day'] ?? '' ) ] ) ) {
					$marks[ (string) $mark['day'] ][] = $mark;
				}
			}
			$body .= '<tr' . ( '' !== $key ? ' data-ra-row="' . esc_attr( $key ) . '"' : '' ) . '><th scope="row" class="rooster-admin-timeline__name"><span class="rooster-admin-timeline__who">'
				. ( '' !== $href ? '<a class="rooster-admin-timeline__link" href="' . esc_url( $href ) . '">' . esc_html( $label ) . '</a>' : '<span class="rooster-admin-timeline__label">' . esc_html( $label ) . '</span>' )
				. ( '' !== $note ? '<span class="rooster-admin-timeline__note" title="' . esc_attr( $note ) . '">' . esc_html( $note ) . '</span>' : '' ) . '</span></th>';
			foreach ( $days as $day => $ts ) {
				$end  = $ts + DAY_IN_SECONDS;
				$cell = '';
				$said = array();
				foreach ( $bars as $bar ) {
					list( $from, $to, $tone, $name ) = $bar;
					if ( $from >= $end || $to <= $ts ) {
						continue;
					}
					$used[ $tone ] = true;
					$q_from        = $from > $ts ? max( 1, min( 3, (int) round( ( $from - $ts ) / 21600 ) ) ) : 0;
					$q_to          = $to < $end ? max( 1, min( 3, (int) round( ( $to - $ts ) / 21600 ) ) ) : 0;
					if ( $q_from > 0 && $q_to > 0 && $q_to <= $q_from ) {
						$q_from = min( $q_from, 2 );
						$q_to   = $q_from + 1;
					}
					$part = $part || $q_from > 0 || $q_to > 0;
					$word = (string) ( $words[ $tone ] ?? '' );
					/* translators: 1: a state ("Running"), 2: what runs ("Brush week"). */
					$text = '' !== $word && '' !== $name ? sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $word, $name ) : ( '' !== $word ? $word : ( '' !== $name ? $name : $label ) );
					if ( $from > $ts && $to < $end ) {
						/* translators: 1: what runs, 2: the hour it starts, 3: the hour it stops. */
						$text = sprintf( __( '%1$s, from %2$s until %3$s', 'rooster-lms' ), $text, $hour( $from ), $hour( $to ) );
					} elseif ( $from > $ts ) {
						/* translators: 1: what runs, 2: the hour it starts. */
						$text = sprintf( __( '%1$s, from %2$s', 'rooster-lms' ), $text, $hour( $from ) );
					} elseif ( $to < $end ) {
						/* translators: 1: what runs, 2: the hour it stops. */
						$text = sprintf( __( '%1$s, until %2$s', 'rooster-lms' ), $text, $hour( $to ) );
					}
					$state  = isset( self::TIMELINE_STATES[ $tone ] ) ? self::TIMELINE_STATES[ $tone ] : $tone;
					$cell  .= '<span class="rooster-admin-timeline__bar is-' . $state . ( 'draft' === $tone ? ' is-draft' : '' ) . ( $from >= $ts ? ' is-start' : '' ) . ( $to <= $end ? ' is-end' : '' ) . ( $q_from > 0 ? ' is-from-' . $q_from : '' ) . ( $q_to > 0 ? ' is-to-' . $q_to : '' ) . '" title="' . esc_attr( $text ) . '" aria-hidden="true"></span>';
					$said[] = $text;
				}
				if ( isset( $marks[ $day ] ) ) {
					$signs  = true;
					$shared = array();
					$tone   = '';
					$links  = '';
					foreach ( $marks[ $day ] as $mark ) {
						$mtone = in_array( $mark['tone'] ?? '', self::TONES, true ) ? (string) $mark['tone'] : 'warning';
						$title = (string) ( $mark['title'] ?? '' );
						$title = '' !== $title ? $title : (string) ( $args['mark_word'] ?? __( 'A note on this day', 'rooster-lms' ) );
						if ( '' !== (string) ( $mark['href'] ?? '' ) ) {
							$links .= '<a class="rooster-admin-timeline__mark is-' . $mtone . '" href="' . esc_url( (string) $mark['href'] ) . '" title="' . esc_attr( $title ) . '">' . Icons::svg( self::mark_icon( $mtone ), 12 ) . '<span class="screen-reader-text">' . esc_html( $title ) . '</span></a>';
							continue;
						}
						$shared[] = $title;
						$grave    = array(
							'destructive' => 3,
							'warning'     => 2,
						);
						$tone     = ( $grave[ $mtone ] ?? 1 ) > ( $grave[ $tone ] ?? ( '' === $tone ? 0 : 1 ) ) ? $mtone : $tone;
					}
					$cell .= '<span class="rooster-admin-timeline__marks">' . ( array() !== $shared ? '<span class="rooster-admin-timeline__mark is-' . $tone . '" title="' . esc_attr( implode( '; ', $shared ) ) . '" aria-hidden="true">' . Icons::svg( self::mark_icon( $tone ), 12 ) . '</span>' : '' ) . $links . '</span>';
					$said  = array_merge( $said, $shared );
				}
				$body .= '<td class="rooster-admin-timeline__cell' . $marked[ $day ] . '">' . $cell . ( array() !== $said ? '<span class="screen-reader-text">' . esc_html( implode( '; ', $said ) ) . '</span>' : '' ) . '</td>';
			}
			$body .= '</tr>';
		}
		$html .= '<div class="rooster-admin-timeline__scroll" tabindex="0" role="region" aria-labelledby="' . esc_attr( $id ) . '-caption"><table class="rooster-admin-timeline__table"><caption class="screen-reader-text" id="' . esc_attr( $id ) . '-caption">' . esc_html( $caption ) . '</caption>'
			. '<thead>' . $head . '</thead><tbody>' . $body . '</tbody></table></div>';
		if ( ! array_key_exists( 'legend', $args ) || ! empty( $args['legend'] ) ) {
			$items = '';
			foreach ( array_merge( array_keys( self::TIMELINE_STATES ), self::TONES ) as $tone ) {
				if ( isset( $used[ $tone ] ) && '' !== (string) ( $words[ $tone ] ?? '' ) ) {
					$items .= '<li><span class="rooster-admin-timeline__swatch is-' . ( self::TIMELINE_STATES[ $tone ] ?? $tone ) . ( 'draft' === $tone ? ' is-draft' : '' ) . '" aria-hidden="true"></span>' . esc_html( (string) $words[ $tone ] ) . '</li>';
				}
			}
			if ( $part ) {
				$items .= '<li><span class="rooster-admin-timeline__swatch is-part" aria-hidden="true"></span>' . esc_html__( 'Part of a day', 'rooster-lms' ) . '</li>';
			}
			if ( $signs ) {
				$items .= '<li><span class="rooster-admin-timeline__mark is-warning" aria-hidden="true">' . Icons::svg( 'triangle-alert', 12 ) . '</span>' . esc_html( (string) ( $args['mark_word'] ?? __( 'A note on this day', 'rooster-lms' ) ) ) . '</li>';
			}
			if ( isset( $days[ $today ] ) ) {
				$items .= '<li><span class="rooster-admin-timeline__swatch is-today" aria-hidden="true"></span>' . esc_html__( 'Today', 'rooster-lms' ) . '</li>';
			}
			if ( '' !== $items ) {
				/* translators: %s: the timeline's caption. */
				$html .= '<ul class="rooster-admin-chart__legend rooster-admin-timeline__legend" aria-label="' . esc_attr( sprintf( __( 'Legend of %s', 'rooster-lms' ), $caption ) ) . '">' . $items . '</ul>';
			}
		}
		return $html . '</div>';
	}

	private static function timeline_time( string $value, bool $end ): ?int {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', trim( $value ), $m ) ) {
			return null;
		}
		$timed = isset( $m[4] ) && '' !== $m[4];
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || ( $timed && ( (int) $m[4] > 23 || (int) $m[5] > 59 ) ) ) {
			return null;
		}
		$ts = gmmktime( $timed ? (int) $m[4] : 0, $timed ? (int) $m[5] : 0, isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0, (int) $m[2], (int) $m[3], (int) $m[1] );
		return $timed || ! $end ? $ts : $ts + DAY_IN_SECONDS;
	}

	private static function mark_icon( string $tone ): string {
		return in_array( $tone, array( 'warning', 'destructive' ), true ) ? 'triangle-alert' : 'info';
	}
}
