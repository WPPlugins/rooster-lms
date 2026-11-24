<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Fields {

	public const SEGMENT_MAX = 20;

	public const MASK = '••••••••••••';

	public static function color( string $name, string $value = '', array $opts = array() ): string {
		if ( ! empty( $opts['alpha'] ) ) {
			return self::color_alpha( $name, $value, $opts );
		}
		$id     = (string) ( $opts['id'] ?? $name );
		$hex    = self::hex( $value );
		$label  = (string) ( $opts['label'] ?? '' );
		$swatch = '' !== $hex ? $hex : ( '' !== self::hex( (string) ( $opts['default'] ?? '' ) ) ? self::hex( (string) $opts['default'] ) : '#000000' );
		wp_enqueue_script( 'rooster-admin-fields' );
		$picker = array(
			'type'                  => 'color',
			'class'                 => 'rooster-admin-colour__swatch',
			'value'                 => 4 === strlen( $swatch ) ? '#' . $swatch[1] . $swatch[1] . $swatch[2] . $swatch[2] . $swatch[3] . $swatch[3] : $swatch,
			/* translators: %s: the colour field's name. */
			'aria-label'            => '' !== $label ? sprintf( __( '%s, colour picker', 'rooster-lms' ), $label ) : __( 'Colour picker', 'rooster-lms' ),
			'disabled'              => ! empty( $opts['disabled'] ),
			'aria-hidden'           => ! empty( $opts['disabled'] ) ? 'true' : null,
			'data-ra-colour-swatch' => '',
		);
		$text   = Ui::input(
			$name,
			$value,
			array(
				'id'           => $id,
				'code'         => true,
				'class'        => trim( 'rooster-admin-colour__hex ' . (string) ( $opts['class'] ?? '' ) ),
				'maxlength'    => 7,
				'pattern'      => '#?([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})',
				'placeholder'  => (string) ( $opts['placeholder'] ?? '' ),
				'required'     => ! empty( $opts['required'] ),
				'disabled'     => ! empty( $opts['disabled'] ),
				'aria-label'   => (string) ( $opts['aria-label'] ?? '' ),
				'autocomplete' => 'off',
				'attrs'        => array(
					'spellcheck'         => 'false',
					'data-ra-colour-hex' => '',
				) + ( is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array() ),
			)
		);
		return '<span class="rooster-admin-colour' . ( '' === $hex ? ' is-empty' : '' ) . '" data-ra-colour=""><input' . Ui::attrs( $picker ) . ' />' . $text . '</span>';
	}

	public static function range( string $name, $value, array $opts = array() ): string {
		$id   = (string) ( $opts['id'] ?? $name );
		$min  = is_numeric( $opts['min'] ?? null ) ? (float) $opts['min'] : 0.0;
		$max  = is_numeric( $opts['max'] ?? null ) ? (float) $opts['max'] : 100.0;
		$step = is_numeric( $opts['step'] ?? null ) && (float) $opts['step'] > 0 ? (float) $opts['step'] : 1.0;
		$now  = max( $min, min( $max, is_numeric( $value ) ? (float) $value : $min ) );
		$unit = (string) ( $opts['unit'] ?? '' );
		$num  = static fn( float $n ): string => rtrim( rtrim( number_format( $n, 4, '.', '' ), '0' ), '.' );
		wp_enqueue_script( 'rooster-admin-fields' );
		$slider = array(
			'type'             => 'range',
			'class'            => 'rooster-admin-range__input',
			'id'               => '' !== $id ? $id : null,
			'name'             => '' !== $name ? $name : null,
			'min'              => $num( $min ),
			'max'              => $num( $max ),
			'step'             => $num( $step ),
			'value'            => $num( $now ),
			'aria-label'       => '' !== (string) ( $opts['aria-label'] ?? '' ) ? (string) $opts['aria-label'] : null,
			'aria-describedby' => ! empty( $opts['help'] ) ? $id . '-help' : null,
			'disabled'         => ! empty( $opts['disabled'] ),
			'data-ra-range'    => '',
		);
		$slider = Ui::merge_attrs( $slider, $opts['attrs'] ?? null );
		return '<span class="rooster-admin-range"><input' . Ui::attrs( $slider ) . ' /><output class="rooster-admin-range__value"' . ( '' !== $id ? ' for="' . esc_attr( $id ) . '"' : '' ) . ' data-ra-range-unit="' . esc_attr( $unit ) . '">' . esc_html( $num( $now ) . $unit ) . '</output></span>';
	}

	public static function hex( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = '' !== $value && '#' !== $value[0] ? '#' . $value : $value;
		return 1 === preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $value ) ? $value : '';
	}

	private static function color_alpha( string $name, string $value, array $opts ): string {
		$id      = (string) ( $opts['id'] ?? $name );
		$label   = (string) ( $opts['label'] ?? '' );
		$value   = trim( $value );
		$default = trim( (string) ( $opts['default'] ?? '' ) );
		$shown   = '' !== $value ? $value : $default;
		$paint   = self::paint( $shown );
		wp_enqueue_script( 'rooster-admin-fields' );
		$picker = array(
			'type'                  => 'color',
			'class'                 => 'rooster-admin-colour__swatch',
			'value'                 => self::rgb( $shown ),
			/* translators: %s: the colour field's name. */
			'aria-label'            => '' !== $label ? sprintf( __( '%s, colour picker', 'rooster-lms' ), $label ) : __( 'Colour picker', 'rooster-lms' ),
			'disabled'              => ! empty( $opts['disabled'] ),
			'aria-hidden'           => ! empty( $opts['disabled'] ) ? 'true' : null,
			'data-ra-colour-swatch' => '',
		);
		$text   = Ui::input(
			$name,
			$value,
			array(
				'id'           => $id,
				'code'         => true,
				'class'        => trim( 'rooster-admin-colour__hex ' . (string) ( $opts['class'] ?? '' ) ),
				'placeholder'  => (string) ( $opts['placeholder'] ?? '' ),
				'required'     => ! empty( $opts['required'] ),
				'disabled'     => ! empty( $opts['disabled'] ),
				'aria-label'   => (string) ( $opts['aria-label'] ?? '' ),
				'autocomplete' => 'off',
				'attrs'        => array(
					'spellcheck'         => 'false',
					'data-ra-colour-hex' => '',
				) + ( is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array() ),
			)
		);
		$words  = array(
			'invalid' => __( 'Not a colour. Use a hex code (#1d2327, or #1d232780 with transparency), rgb(), rgba() or transparent.', 'rooster-lms' ),
		);
		return '<span' . Ui::attrs(
			array(
				'class'                  => 'rooster-admin-colour is-alpha' . ( '' === $value ? ' is-empty' : '' ),
				'data-ra-colour'         => 'alpha',
				'data-ra-colour-default' => '' !== $default ? $default : null,
				'data-ra-words'          => (string) wp_json_encode( $words ),
			)
		) . '><span class="rooster-admin-colour__chip"><svg class="rooster-admin-colour__paint" viewBox="0 0 1 1" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
			. '<rect width="1" height="1" fill="' . esc_attr( '' !== $paint ? $paint : 'none' ) . '" data-ra-colour-paint="" /></svg><input' . Ui::attrs( $picker ) . ' /></span>' . $text . '</span>';
	}

	private static function paint( string $value ): string {
		$value = strtolower( trim( $value ) );
		return 1 === preg_match( '/^(?:#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|[a-z]+|(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\([0-9a-z.,%\s\/+-]*\))$/', $value ) ? $value : '';
	}

	private static function rgb( string $value ): string {
		$value = strtolower( trim( $value ) );
		if ( 1 === preg_match( '/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value, $m ) ) {
			$h = strlen( $m[1] ) <= 4 ? $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2] : substr( $m[1], 0, 6 );
			return '#' . $h;
		}
		if ( 1 === preg_match( '/^rgba?\(\s*([\d.]+%?)[\s,]+([\d.]+%?)[\s,]+([\d.]+%?)/', $value, $m ) ) {
			$hex = '#';
			foreach ( array( $m[1], $m[2], $m[3] ) as $c ) {
				$n    = str_ends_with( $c, '%' ) ? (float) $c * 255 / 100 : (float) $c;
				$hex .= sprintf( '%02x', max( 0, min( 255, (int) round( $n ) ) ) );
			}
			return $hex;
		}
		return '#000000';
	}

	public static function segmented( string $name, array $options, string $value = '', array $opts = array() ): string {
		$id     = (string) ( $opts['id'] ?? '' );
		$radios = ! empty( $opts['radios'] );
		foreach ( $options as $label ) {
			$radios = $radios || mb_strlen( (string) $label ) > self::SEGMENT_MAX;
		}
		$attrs = array(
			'class'             => 'rooster-admin-segmented is-choice' . ( $radios ? ' is-radios' : '' ),
			'role'              => 'radiogroup',
			'id'                => '' !== $id ? $id : null,
			'aria-label'        => '' !== (string) ( $opts['label'] ?? '' ) && '' === (string) ( $opts['labelledby'] ?? '' ) ? (string) $opts['label'] : null,
			'aria-labelledby'   => '' !== (string) ( $opts['labelledby'] ?? '' ) ? (string) $opts['labelledby'] : null,
			'aria-disabled'     => ! empty( $opts['disabled'] ) ? 'true' : null,
			'data-ra-segmented' => $radios ? 'radios' : '',
		);
		$attrs = Ui::merge_attrs( $attrs, $opts['attrs'] ?? null );
		$html  = '<span' . Ui::attrs( $attrs ) . '>';
		foreach ( $options as $key => $label ) {
			$radio = array(
				'type'     => 'radio',
				'id'       => '' !== $id ? $id . '-' . sanitize_html_class( (string) $key ) : null,
				'name'     => '' !== $name ? $name : null,
				'value'    => (string) $key,
				'checked'  => (string) $key === $value,
				'disabled' => ! empty( $opts['disabled'] ),
			);
			$html .= '<label class="rooster-admin-segmented__option"><input' . Ui::attrs( $radio ) . ' /><span class="rooster-admin-segmented__text">' . esc_html( (string) $label ) . Ui::count_tag( (string) $key, is_array( $opts['counts'] ?? null ) ? $opts['counts'] : array() ) . '</span></label>';
		}
		wp_enqueue_script( 'rooster-admin-fields' );
		return $html . '</span>';
	}

	public static function calendar( string $id, string $name, $value = array(
		'from' => '',
		'to'   => '',
	), array $opts = array() ): string {
		$single   = 'single' === ( $opts['mode'] ?? 'range' );
		$time     = ! empty( $opts['time'] );
		$months   = in_array( (int) ( $opts['months'] ?? 0 ), array( 1, 2 ), true ) ? (int) $opts['months'] : ( $single ? 1 : 2 );
		$label    = (string) ( $opts['label'] ?? '' );
		$by       = array_key_exists( 'labelledby', $opts ) ? (string) $opts['labelledby'] : $id . '-label';
		$any      = (string) ( $opts['any'] ?? __( 'Not set', 'rooster-lms' ) );
		$required = ! empty( $opts['required'] );
		$disabled = ! empty( $opts['disabled'] );
		$open     = ! $single && (bool) ( $opts['open'] ?? true );
		$presets  = Filters::presets_of( is_array( $opts['presets'] ?? null ) ? $opts['presets'] : array(), $single ? 'single' : 'range' );
		$ymd      = static fn( $v ): string => is_string( $v ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
		$hm       = static fn( $v ): string => is_string( $v ) && 1 === preg_match( '/^\d{2}:\d{2}$/', $v ) ? $v : '';
		$whose    = '' !== $label ? $label : __( 'Date', 'rooster-lms' );
		$conf     = array(
			'today'       => Filters::today_ymd(),
			'week'        => max( 0, min( 6, (int) get_option( 'start_of_week', 1 ) ) ),
			'presets'     => array_keys( $presets ),
			'words'       => array( 'any' => $any ) + Filters::calendar_words(),
			'mode'        => $single ? 'single' : 'range',
			'months'      => $months,
			'time'        => $time,
			'open'        => $open,
			'field'       => true,
			'defaultTime' => $hm( $opts['default_time'] ?? '' ),
		);
		$side     = '';
		foreach ( $presets as $preset => $words ) {
			$side .= '<button type="button" class="rooster-admin-fc__preset" data-ra-fc-preset="' . esc_attr( (string) $preset ) . '" aria-pressed="false">' . esc_html( $words ) . '</button>';
		}
		$nav    = static fn( string $words, string $dir ): string => Ui::button(
			$words,
			array(
				'variant'   => 'ghost',
				'size'      => 'sm',
				'icon'      => 'chevron-right',
				'icon_only' => true,
				'class'     => 'rooster-admin-fc__nav is-' . ( '-1' === $dir ? 'prev' : 'next' ),
				'attrs'     => array( 'data-ra-fc-nav' => $dir ),
			)
		);
		$small  = static fn( string $words, array $attrs ): string => Ui::button(
			$words,
			array(
				'variant' => 'ghost',
				'size'    => 'sm',
				'attrs'   => $attrs + array( 'hidden' => true ),
			)
		);
		$after  = '';
		$typing = '';
		if ( $single ) {
			$raw    = is_string( $value ) ? trim( $value ) : '';
			$day    = $ymd( substr( $raw, 0, 10 ) );
			$at     = '' !== $day ? $hm( trim( substr( $raw, 10 ) ) ) : '';
			$typing = Ui::input(
				$name,
				'' !== $day ? $day . ( '' !== $at ? ' ' . $at : '' ) : '',
				array(
					'id'          => $id . '-day',
					'type'        => $time ? 'text' : 'date',
					'short'       => $time,
					'required'    => $required,
					'disabled'    => $disabled,
					'pattern'     => $time ? '\d{4}-\d{2}-\d{2}( \d{2}:\d{2})?' : '',
					'placeholder' => $time ? 'YYYY-MM-DD HH:MM' : '',
					'aria-label'  => $whose,
					'attrs'       => array( 'data-ra-range' => 'day' ),
				)
			);
			if ( $time ) {
				$after = Ui::input(
					'',
					$at,
					array(
						'id'         => $id . '-time',
						'type'       => 'time',
						'disabled'   => $disabled,
						/* translators: %s: a date field's name ("Ends, time"). */
						'aria-label' => sprintf( __( '%s, time', 'rooster-lms' ), $whose ),
						'attrs'      => array(
							'data-ra-fc-time' => 'day',
							'hidden'          => true,
						),
					)
				);
			}
		} else {
			$range  = is_array( $value ) ? $value : array();
			$names  = array(
				'from' => (string) ( $opts['from_name'] ?? $name . '[from]' ),
				'to'   => (string) ( $opts['to_name'] ?? $name . '[to]' ),
			);
			$part   = static function ( string $end, string $sub ) use ( $id, $names, $range, $ymd, $required, $disabled, $open ): array {
				return array(
					'label'   => $sub,
					'id'      => $id . '-' . $end,
					'control' => Ui::input(
						$names[ $end ],
						$ymd( $range[ $end ] ?? '' ),
						array(
							'id'       => $id . '-' . $end,
							'type'     => 'date',
							'required' => $required && ( 'from' === $end || ! $open ),
							'disabled' => $disabled,
							'attrs'    => array( 'data-ra-range' => $end ),
						)
					),
				);
			};
			$typing = self::compound(
				array( $part( 'from', __( 'From', 'rooster-lms' ) ), $part( 'to', __( 'To', 'rooster-lms' ) ) ),
				array(
					'label'  => $whose,
					'joiner' => '–',
				)
			);
			if ( $open ) {
				$typing .= $small( __( 'No end date', 'rooster-lms' ), array( 'data-ra-fc-open' => 'end' ) ) . $small( __( 'No start date', 'rooster-lms' ), array( 'data-ra-fc-open' => 'start' ) );
			}
			if ( $time ) {
				$times = array(
					/* translators: %s: a date range's name ("Runs, start time"). */
					'from' => sprintf( __( '%s, start time', 'rooster-lms' ), $whose ),
					/* translators: %s: a date range's name ("Runs, end time"). */
					'to'   => sprintf( __( '%s, end time', 'rooster-lms' ), $whose ),
				);
				foreach ( $times as $end => $words ) {
					$after .= Ui::input(
						(string) ( $opts[ $end . '_time_name' ] ?? $name . '[' . $end . '_time]' ),
						$hm( $range[ $end . '_time' ] ?? '' ),
						array(
							'id'         => $id . '-' . $end . '-time',
							'type'       => 'time',
							'disabled'   => $disabled,
							'aria-label' => $words,
							'attrs'      => array( 'data-ra-fc-time' => $end ),
						)
					);
				}
			}
		}
		$button = array(
			'type'            => 'button',
			'class'           => 'rooster-admin-fc__button',
			'id'              => $id,
			'aria-haspopup'   => 'dialog',
			'aria-expanded'   => 'false',
			'aria-controls'   => $id . '-pop',
			'aria-labelledby' => '' !== $by ? $by . ' ' . $id . '-text' : null,
			'aria-invalid'    => ! empty( $opts['invalid'] ) ? 'true' : null,
			'disabled'        => $disabled,
			'hidden'          => true,
		);
		$shown = $any;
		if ( $disabled ) {
			$button['hidden'] = false;
			$after            = '';
			unset( $button['aria-haspopup'], $button['aria-expanded'], $button['aria-controls'] );
			$words            = Filters::calendar_words();
			if ( $single ) {
				$raw   = is_string( $value ) ? trim( $value ) : '';
				$day   = $ymd( substr( $raw, 0, 10 ) );
				$shown = '' !== $day ? trim( Filters::date_words( $day ) . ' ' . ( $time ? $hm( trim( substr( $raw, 10 ) ) ) : '' ) ) : $any;
			} else {
				$range = is_array( $value ) ? $value : array();
				$end   = static fn( string $key ): string => '' !== $ymd( $range[ $key ] ?? '' ) ? trim( Filters::date_words( (string) $range[ $key ] ) . ' ' . ( $time ? $hm( $range[ $key . '_time' ] ?? '' ) : '' ) ) : '';
				$from  = $end( 'from' );
				$to    = $end( 'to' );
				$shown = '' !== $from && '' !== $to ? $from . ' – ' . $to : ( '' !== $from ? sprintf( $words['from'], $from ) : ( '' !== $to ? sprintf( $words['to'], $to ) : $any ) );
			}
		}
		wp_enqueue_script( Filters::HANDLE );
		wp_enqueue_style( Filters::HANDLE );
		$box = Ui::merge_attrs(
			array(
				'class'           => 'rooster-admin-fc is-calendar is-field' . ( $single ? ' is-single' : '' ) . ( $time ? ' has-time' : '' ),
				'data-ra-fc'      => 'calendar',
				'data-ra-fc-conf' => (string) wp_json_encode( $conf ),
			),
			$opts['attrs'] ?? null
		);
		return '<div' . Ui::attrs( $box ) . '>'
			. '<span class="rooster-admin-fc__line"><button' . Ui::attrs( array_filter( $button, static fn( $v ): bool => null !== $v && false !== $v ) ) . '>'
			. Icons::svg( 'calendar-range', 16, 'rooster-admin-fc__icon' ) . ( '' === $by && '' !== $label ? '<span class="screen-reader-text">' . esc_html( $label ) . ': </span>' : '' )
			. '<span class="rooster-admin-fc__text" id="' . esc_attr( $id ) . '-text" data-ra-fc-text="">' . esc_html( $shown ) . '</span></button>' . $after . '</span>'
			. ( $disabled ? '</div>' : '<div class="rooster-admin-fc__pop" id="' . esc_attr( $id ) . '-pop" role="group" aria-label="' . esc_attr( $whose ) . '" data-ra-fc-pop="">'
			. ( '' !== $side ? '<div class="rooster-admin-fc__side" role="group" aria-label="' . esc_attr__( 'Presets', 'rooster-lms' ) . '" data-ra-fc-presets="" hidden>' . $side . '</div>' : '' )
			. '<div class="rooster-admin-fc__months' . ( 1 === $months ? ' is-one' : '' ) . '" data-ra-fc-months="" hidden><div class="rooster-admin-fc__head">' . $nav( __( 'Previous month', 'rooster-lms' ), '-1' ) . $nav( __( 'Next month', 'rooster-lms' ), '1' ) . '</div></div>'
			. '<div class="rooster-admin-fc__foot">' . $typing . ( $required ? '' : $small( __( 'Clear', 'rooster-lms' ), array( 'data-ra-fc-clear' => '' ) ) ) . '</div></div>'
			. '<span class="screen-reader-text" data-ra-fc-said="" aria-live="polite"></span></div>' );
	}

	public static function compound( array $parts, array $opts = array() ): string {
		$row    = (string) ( $opts['label'] ?? '' );
		$joiner = (string) ( $opts['joiner'] ?? '' );
		$html   = '<span class="rooster-admin-compound">';
		$n      = 0;
		foreach ( $parts as $part ) {
			if ( ! is_array( $part ) ) {
				continue;
			}
			$sub     = (string) ( $part['label'] ?? '' );
			$control = (string) ( $part['control'] ?? '' );
			$id      = (string) ( $part['id'] ?? '' );
			$name    = trim( $row . ( '' !== $row && '' !== $sub ? ', ' : '' ) . $sub );
			$label   = '';
			if ( '' !== $sub && '' !== $id ) {
				$label = '<label class="rooster-admin-compound__label" for="' . esc_attr( $id ) . '">' . ( '' !== $row ? '<span class="screen-reader-text">' . esc_html( $row ) . ', </span>' : '' ) . esc_html( $sub ) . '</label>';
			} elseif ( '' !== $sub ) {
				$label   = '<span class="rooster-admin-compound__label" aria-hidden="true">' . esc_html( $sub ) . '</span>';
				$control = self::name_first( $control, $name );
			}
			$html .= ( $n > 0 && '' !== $joiner ? '<span class="rooster-admin-compound__join" aria-hidden="true">' . esc_html( $joiner ) . '</span>' : '' )
				. '<span' . Ui::attrs( Ui::merge_attrs( array( 'class' => 'rooster-admin-compound__part' . ( '' === $sub ? ' is-bare' : '' ) ), $part['attrs'] ?? null ) ) . '>' . $label . $control . '</span>';
			++$n;
		}
		return $html . '</span>';
	}

	private static function name_first( string $html, string $name ): string {
		if ( '' === $name || 1 === preg_match( '/\srole="(?:radio)?group"/', $html ) || 1 !== preg_match( '/<(?:input(?![^>]*\btype="(?:hidden|radio|checkbox)")|select|textarea)\b[^>]*>/', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$tag = (string) $m[0][0];
		if ( 1 === preg_match( '/\saria-label(?:ledby)?="/', $tag ) ) {
			return $html;
		}
		$named = (string) preg_replace( '/^<(input|select|textarea)\b/', '<$1 aria-label="' . esc_attr( $name ) . '"', $tag );
		return substr_replace( $html, $named, (int) $m[0][1], strlen( $tag ) );
	}

	public static function media_picker( string $name, array $items, array $opts = array() ): string {
		$id       = (string) ( $opts['id'] ?? sanitize_html_class( str_replace( array( '[', ']' ), '-', $name ) ) . '-media' );
		$multiple = false !== ( $opts['multiple'] ?? true );
		$label    = (string) ( $opts['label'] ?? __( 'Chosen files', 'rooster-lms' ) );
		$defs     = self::row_fields( $opts['fields'] ?? array() );
		$field    = array() !== $defs ? $name : ( $multiple ? $name . '[]' : $name );
		$rows     = '';
		$count    = 0;
		foreach ( $items as $item ) {
			$item = is_array( $item ) ? $item : array( 'id' => $item );
			$aid  = (string) ( $item['id'] ?? '' );
			if ( '' === $aid || ( ! $multiple && $count > 0 ) ) {
				continue;
			}
			$src   = (string) ( $item['src'] ?? ( is_numeric( $aid ) ? (string) wp_get_attachment_image_url( (int) $aid, 'thumbnail' ) : '' ) );
			$title = (string) ( $item['label'] ?? ( is_numeric( $aid ) ? get_the_title( (int) $aid ) : '' ) );
			$title = '' !== $title ? $title : $aid;
			$own   = array() !== $defs ? array( $id, $multiple ? $name . '[' . $count . ']' : $name, 'm' . $count, $item, $defs ) : array();
			$rows .= self::media_row( $aid, $title, $src, (string) ( $item['note'] ?? '' ), $field, $own );
			++$count;
		}
		$empty  = (string) ( $opts['empty'] ?? __( 'Nothing chosen yet.', 'rooster-lms' ) );
		$words  = array(
			/* translators: %s: a file's title. */
			'grip'    => __( 'Move "%s": drag it, use the arrow keys, or press Enter for the Move menu', 'rooster-lms' ),
			/* translators: %s: a file's title. */
			'remove'  => __( 'Remove %s', 'rooster-lms' ),
			/* translators: %s: a file's title. */
			'removed' => __( 'Removed %s', 'rooster-lms' ),
			'start'   => __( 'Move to the start', 'rooster-lms' ),
		);
		$button = (string) ( $opts['button'] ?? ( $multiple ? __( 'Choose from the Media Library', 'rooster-lms' ) : __( 'Choose a file', 'rooster-lms' ) ) );
		if ( function_exists( 'wp_enqueue_media' ) ) {
			wp_enqueue_media();
		}
		wp_enqueue_script( 'rooster-admin-board' );
		wp_enqueue_script( 'rooster-admin-fields' );
		if ( array() !== $defs ) {
			Library::part( 'repeater' );
		}
		return '<div' . Ui::attrs(
			array(
				'class'          => 'rooster-admin-media' . ( array() !== $defs ? ' has-fields' : '' ),
				'id'             => $id,
				'data-ra-order'  => $id,
				'data-ra-media'  => $multiple ? 'multiple' : 'single',
				'data-ra-name'   => $field,
				'data-ra-fields' => array() !== $defs ? '' : null,
				'data-ra-type'   => (string) ( $opts['type'] ?? 'image' ),
				'data-ra-title'  => (string) ( $opts['title'] ?? $label ),
				'data-ra-words'  => (string) wp_json_encode( $words ),
			)
		) . '><ol class="rooster-admin-media__list" aria-label="' . esc_attr( $label ) . '"' . ( array() !== $defs ? '' : ' data-ra-axis="x"' ) . '>' . $rows
			. '<li class="rooster-admin-media__empty"' . ( $count > 0 ? ' hidden' : '' ) . ' data-ra-media-empty="">' . esc_html( $empty ) . '</li></ol>'
			. '<template data-ra-media-row="">' . self::media_row( '', '', '', '', $field, array() !== $defs ? array( $id, $multiple ? $name . '[__i__]' : $name, '__row__', array(), $defs ) : array() ) . '</template>'
			. self::icon_templates( $defs )
			. Ui::button(
				$button,
				array(
					'variant' => 'outline',
					'size'    => 'sm',
					'icon'    => 'image',
					'attrs'   => array(
						'data-ra-media-choose' => '',
						'aria-controls'        => $id,
					),
				)
			) . '</div>';
	}

	private static function media_row( string $aid, string $title, string $src, string $note, string $field, array $own = array() ): string {
		/* translators: %s: a file's title. */
		$move   = sprintf( __( 'Move "%s": drag it, use the arrow keys, or press Enter for the Move menu', 'rooster-lms' ), $title );
		$label  = '<span class="rooster-admin-media__label"><span class="rooster-admin-media__title">' . esc_html( $title ) . '</span>' . ( '' !== $note ? '<small class="rooster-admin-media__note">' . esc_html( $note ) . '</small>' : '' ) . '</span>';
		$hidden = '<input type="hidden" name="' . esc_attr( $field ) . '" value="' . esc_attr( $aid ) . '" />';
		if ( array() !== $own ) {
			list( $list, $prefix, $key, $values, $defs ) = $own;
			$label  = '<div class="rooster-admin-media__body">' . $label . '<fieldset class="rooster-admin-media__fields"><legend class="screen-reader-text" data-ra-media-legend="">' . esc_html( $title ) . '</legend>'
				. self::row_controls( $list, $prefix, $key, is_array( $values ) ? $values : array(), $defs ) . '</fieldset></div>';
			$hidden = '<input type="hidden" name="' . esc_attr( $prefix . '[id]' ) . '" value="' . esc_attr( $aid ) . '" data-ra-field="id" />';
		}
		return '<li class="rooster-admin-media__item" data-ra-item="' . esc_attr( $aid ) . '">'
			. self::item_grip( $move )
			. ( '' !== $src ? '<img class="rooster-admin-media__thumb" src="' . esc_url( $src ) . '" alt="" />' : '<span class="rooster-admin-media__thumb is-empty" aria-hidden="true">' . Icons::svg( 'image', 18 ) . '</span>' )
			. $label
			. Ui::button(
				/* translators: %s: a file's title. */
				sprintf( __( 'Remove %s', 'rooster-lms' ), $title ),
				array(
					'variant'   => 'ghost',
					'size'      => 'sm',
					'icon'      => 'trash-2',
					'icon_only' => true,
					'attrs'     => array( 'data-ra-media-remove' => '' ),
				)
			)
			. $hidden . '</li>';
	}

	public static function item_grip( string $label ): string {
		return '<button type="button" class="rooster-admin-grip" data-ra-item-grip="" aria-haspopup="menu" aria-expanded="false" aria-label="' . esc_attr( $label ) . '" data-ra-tip="' . esc_attr__( 'Drag to move, or click for the Move menu', 'rooster-lms' ) . '">' . Icons::ui( 'grip', 16 ) . '</button>';
	}

	public static function ordered_list( array $rows, array $opts = array() ): string {
		$id    = (string) ( $opts['id'] ?? 'rooster-admin-olist-' . wp_unique_id() );
		$name  = (string) ( $opts['name'] ?? '' );
		$label = (string) ( $opts['label'] ?? __( 'Order', 'rooster-lms' ) );
		$items = '';
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || '' === (string) ( $row['key'] ?? '' ) ) {
				continue;
			}
			$key    = (string) $row['key'];
			$text   = (string) ( $row['label'] ?? $key );
			$locked = (string) ( $row['locked'] ?? '' );
			$grip   = '' !== $locked
				? '<span class="rooster-admin-grip is-locked" role="img" tabindex="0" aria-label="' . esc_attr( $locked ) . '" data-ra-tip="' . esc_attr( $locked ) . '">' . Icons::svg( 'lock', 15 ) . '</span>'
				/* translators: %s: a row's label. */
				: self::item_grip( sprintf( __( 'Move "%s": drag it, use the arrow keys, or press Enter for the Move menu', 'rooster-lms' ), $text ) );
			$items .= '<li' . Ui::attrs(
				array(
					'class'          => 'rooster-admin-olist__row' . ( '' !== $locked ? ' is-locked' : '' ),
					'data-ra-item'   => $key,
					'data-ra-locked' => '' !== $locked ? '' : null,
					'data-ra-zone'   => '' !== (string) ( $row['zone'] ?? '' ) ? (string) $row['zone'] : null,
				)
			) . '>' . $grip;
			if ( array_key_exists( 'show', $row ) && null !== $row['show'] ) {
				$items .= Ui::toggle(
					(string) ( $row['show_name'] ?? '' ),
					(bool) $row['show'],
					array(
						'id'           => $id . '-show-' . sanitize_html_class( $key ),
						/* translators: %s: a row's label. */
						'label'        => sprintf( __( 'Show %s', 'rooster-lms' ), $text ),
						'label_hidden' => true,
						'hidden'       => false,
					)
				);
			}
			$items .= '<span class="rooster-admin-olist__label">' . esc_html( $text ) . '</span>'
				. ( '' !== (string) ( $row['origin'] ?? '' ) ? Ui::badge( (string) $row['origin'], 'mono', array( 'sm' => true ) ) : '' );
			$end    = (string) ( $row['control'] ?? '' ) . (string) ( $row['action'] ?? '' );
			$state  = is_array( $row['state'] ?? null ) ? $row['state'] : array();
			$end   .= array() !== $state && '' !== (string) ( $state[0] ?? '' ) ? Ui::badge( (string) $state[0], (string) ( $state[1] ?? 'mono' ), array( 'dot' => true, 'sm' => true ) ) : '';
			$items .= ( '' !== $end ? '<span class="rooster-admin-olist__end">' . $end . '</span>' : '' )
				. ( '' !== $name ? '<input type="hidden" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $key ) . '" />' : '' ) . '</li>';
		}
		$default = array_values( array_map( 'strval', is_array( $opts['default'] ?? null ) ? $opts['default'] : array() ) );
		$foot    = '';
		$dialog  = '';
		if ( array() !== $default ) {
			$foot  .= Ui::button(
				__( 'Reset to default', 'rooster-lms' ),
				array(
					'variant' => 'ghost',
					'size'    => 'sm',
					'icon'    => 'rotate-ccw',
					'attrs'   => array( 'data-ra-dialog' => $id . '-reset' ),
				)
			);
			$dialog = Ui::dialog(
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
		if ( '' === $name || '' !== $foot ) {
			$foot .= '<span class="rooster-admin-olist__status" role="status" aria-live="polite" data-ra-order-status=""></span>';
		}
		wp_enqueue_script( 'rooster-admin-board' );
		$words = array(
			'saved'  => (string) ( $opts['saved'] ?? __( 'Saved', 'rooster-lms' ) ),
			/* translators: %s: why it was not saved. */
			'failed' => __( 'Not saved: %s', 'rooster-lms' ),
		);
		return '<div' . Ui::attrs(
			array(
				'class'           => trim( 'rooster-admin-olist ' . (string) ( $opts['class'] ?? '' ) ),
				'id'              => $id,
				'data-ra-order'   => $id,
				'data-ra-default' => array() !== $default ? (string) wp_json_encode( $default ) : null,
				'data-ra-words'   => (string) wp_json_encode( $words ),
			)
		) . '><ol class="rooster-admin-olist__list" aria-label="' . esc_attr( $label ) . '">' . $items . '</ol>'
			. ( '' !== $foot ? '<div class="rooster-admin-olist__foot">' . $foot . '</div>' : '' ) . '</div>' . $dialog;
	}

	public const ROW_TYPES = array( 'text', 'textarea', 'number', 'select', 'icon' );

	public static function repeater( string $name, array $rows, array $opts = array() ): string {
		$id    = (string) ( $opts['id'] ?? sanitize_html_class( str_replace( array( '[', ']' ), '-', $name ) ) . '-repeater' );
		$label = (string) ( $opts['label'] ?? __( 'Rows', 'rooster-lms' ) );
		/* translators: %d: a row's number. */
		$item  = (string) ( $opts['item'] ?? __( 'Row %d', 'rooster-lms' ) );
		$defs  = self::row_fields( $opts['fields'] ?? array() );
		$max   = max( 0, (int) ( $opts['max'] ?? 0 ) );
		$html  = '';
		$count = 0;
		foreach ( array_values( $rows ) as $row ) {
			if ( ! is_array( $row ) || ( $max > 0 && $count >= $max ) ) {
				continue;
			}
			$html .= self::repeater_row( $id, $name, (string) $count, 'r' . $count, self::numbered( $item, $count + 1 ), $row, $defs );
			++$count;
		}
		$full   = $max > 0 && $count >= $max;
		$reason = $id . '-full';
		$words  = array(
			'item'    => $item,
			/* translators: %s: a row's title. */
			'grip'    => __( 'Move "%s": drag it, use the arrow keys, or press Enter for the Move menu', 'rooster-lms' ),
			/* translators: %s: a row's title. */
			'remove'  => __( 'Remove %s', 'rooster-lms' ),
			/* translators: %s: what was added. */
			'added'   => __( 'Added %s', 'rooster-lms' ),
			/* translators: %s: what was removed. */
			'removed' => __( 'Removed %s', 'rooster-lms' ),
		);
		$noun  = is_array( $opts['noun'] ?? null ) && array() !== $opts['noun'] ? array_values( array_map( 'strval', $opts['noun'] ) ) : array( __( 'item', 'rooster-lms' ), __( 'items', 'rooster-lms' ) );
		/* translators: 1: how many at most, 2: what they are ("steps"). */
		$limit = sprintf( __( 'Up to %1$d %2$s', 'rooster-lms' ), $max, 1 === $max ? $noun[0] : ( $noun[1] ?? $noun[0] ) );
		$attrs  = array(
			'data-ra-repeater-add' => '',
			'aria-controls'        => $id,
		);
		if ( $full ) {
			$attrs['aria-describedby'] = $reason;
		}
		wp_enqueue_script( 'rooster-admin-board' );
		wp_enqueue_script( 'rooster-admin-fields' );
		Library::part( 'repeater' );
		return '<div' . Ui::attrs(
			array(
				'class'            => trim( 'rooster-admin-repeater ' . (string) ( $opts['class'] ?? '' ) ),
				'id'               => $id,
				'data-ra-order'    => $id,
				'data-ra-repeater' => '',
				'data-ra-name'     => $name,
				'data-ra-max'      => $max > 0 ? (string) $max : null,
				'data-ra-words'    => (string) wp_json_encode( $words ),
			)
		) . '><ol class="rooster-admin-repeater__list" aria-label="' . esc_attr( $label ) . '">' . $html
			. '<li class="rooster-admin-repeater__empty"' . ( $count > 0 ? ' hidden' : '' ) . ' data-ra-repeater-empty="">' . esc_html( (string) ( $opts['empty'] ?? __( 'No rows yet.', 'rooster-lms' ) ) ) . '</li></ol>'
			. '<template data-ra-repeater-row="">' . self::repeater_row( $id, $name, '__i__', '__row__', self::numbered( $item, 0 ), array(), $defs ) . '</template>'
			. self::icon_templates( $defs )
			. '<div class="rooster-admin-repeater__foot">'
			. Ui::button(
				(string) ( $opts['add'] ?? __( 'Add a row', 'rooster-lms' ) ),
				array(
					'size'     => 'sm',
					'icon'     => 'plus',
					'disabled' => $full,
					'attrs'    => $attrs,
				)
			)
			. '<span class="rooster-admin-reason" id="' . esc_attr( $reason ) . '" data-ra-repeater-full=""' . ( $full ? '' : ' hidden' ) . '>' . esc_html( $limit ) . '</span>'
			. '<span class="screen-reader-text" role="status" aria-live="polite" data-ra-repeater-live=""></span></div></div>';
	}

	public static function repeater_rows( $posted, array $fields, array $opts = array() ): array {
		$defs  = self::row_fields( $fields );
		$media = ! empty( $opts['media'] );
		$max   = max( 0, (int) ( $opts['max'] ?? 0 ) );
		$out   = array();
		foreach ( is_array( $posted ) ? $posted : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$clean  = array();
			$filled = false;
			if ( $media ) {
				$aid = is_scalar( $row['id'] ?? null ) ? trim( (string) $row['id'] ) : '';
				if ( '' === $aid ) {
					continue;
				}
				$clean['id'] = ctype_digit( $aid ) ? (int) $aid : sanitize_text_field( $aid );
				$filled      = true;
			}
			foreach ( $defs as $key => $def ) {
				$clean[ $key ] = self::row_value( $def, $row[ $key ] ?? '' );
				$filled        = $filled || '' !== $clean[ $key ];
			}
			if ( $filled ) {
				$out[] = $clean;
			}
			if ( $max > 0 && count( $out ) >= $max ) {
				break;
			}
		}
		return $out;
	}

	private static function row_fields( $fields ): array {
		$out = array();
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			$key = is_array( $field ) ? sanitize_key( (string) ( $field['key'] ?? '' ) ) : '';
			if ( '' === $key || 'id' === $key ) {
				continue;
			}
			$type        = (string) ( $field['type'] ?? 'text' );
			$type        = in_array( $type, self::ROW_TYPES, true ) ? $type : 'text';
			$out[ $key ] = array(
				'key'  => $key,
				'type' => $type,
			) + $field + array( 'label' => $key );
		}
		return $out;
	}

	private static function row_value( array $def, $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		switch ( $def['type'] ) {
			case 'textarea':
				return sanitize_textarea_field( $value );
			case 'number':
				$value = trim( $value );
				if ( '' === $value || ! is_numeric( $value ) ) {
					return '';
				}
				$number = (float) $value;
				if ( isset( $def['min'] ) && is_numeric( $def['min'] ) ) {
					$number = max( (float) $def['min'], $number );
				}
				if ( isset( $def['max'] ) && is_numeric( $def['max'] ) ) {
					$number = min( (float) $def['max'], $number );
				}
				$step = (string) ( $def['step'] ?? '1' );
				return ( 'any' !== $step && floor( (float) $step ) === (float) $step ) ? (int) round( $number ) : $number;
			case 'select':
			case 'icon':
				return array_key_exists( $value, self::row_options( $def ) ) ? $value : '';
			default:
				return sanitize_text_field( $value );
		}
	}

	private static function row_options( array $def ): array {
		$options = array();
		foreach ( is_array( $def['options'] ?? null ) ? $def['options'] : array() as $value => $text ) {
			$options[ (string) $value ] = (string) $text;
		}
		if ( 'icon' === $def['type'] && empty( $def['required'] ) && ! array_key_exists( '', $options ) ) {
			$options = array( '' => (string) ( $def['none'] ?? __( 'No icon', 'rooster-lms' ) ) ) + $options;
		}
		return $options;
	}

	private static function numbered( string $pattern, int $n ): string {
		return str_replace( '%d', (string) $n, $pattern );
	}

	private static function repeater_row( string $list, string $name, string $index, string $key, string $title, array $row, array $defs ): string {
		/* translators: %s: a row's title. */
		$remove = sprintf( __( 'Remove %s', 'rooster-lms' ), $title );
		return '<li class="rooster-admin-repeater__row" data-ra-item="' . esc_attr( $key ) . '">'
			/* translators: %s: a row's title. */
			. self::item_grip( sprintf( __( 'Move "%s": drag it, use the arrow keys, or press Enter for the Move menu', 'rooster-lms' ), $title ) )
			. '<fieldset class="rooster-admin-repeater__set"><legend class="rooster-admin-repeater__title" data-ra-repeater-title="">' . esc_html( $title ) . '</legend>'
			. '<div class="rooster-admin-repeater__fields">' . self::row_controls( $list, $name . '[' . $index . ']', $key, $row, $defs ) . '</div></fieldset>'
			. Ui::button(
				$remove,
				array(
					'variant'   => 'ghost',
					'size'      => 'sm',
					'icon'      => 'trash-2',
					'icon_only' => true,
					'attrs'     => array( 'data-ra-repeater-remove' => '' ),
				)
			) . '</li>';
	}

	private static function row_controls( string $list, string $prefix, string $key, array $row, array $defs ): string {
		$html = '';
		foreach ( $defs as $field => $def ) {
			$id      = $list . '-' . $key . '-' . $field;
			$name    = $prefix . '[' . $field . ']';
			$value   = array_key_exists( $field, $row ) ? $row[ $field ] : ( $def['default'] ?? '' );
			$value   = is_scalar( $value ) ? (string) $value : '';
			$width   = in_array( $def['width'] ?? '', array( 'xs', 'short', 'medium' ), true ) ? (string) $def['width'] : '';
			$base    = array(
				'id'       => $id,
				'required' => ! empty( $def['required'] ),
				'attrs'    => array( 'data-ra-field' => $field ),
			);
			$wide    = ! empty( $def['wide'] ) || 'textarea' === $def['type'];
			switch ( $def['type'] ) {
				case 'textarea':
					$control = Ui::textarea( $name, $value, $base + array( 'rows' => (int) ( $def['rows'] ?? 2 ), 'placeholder' => (string) ( $def['placeholder'] ?? '' ) ) );
					break;
				case 'number':
					$control = Ui::input(
						$name,
						$value,
						$base + array(
							'type'        => 'number',
							( '' !== $width ? $width : 'xs' ) => true,
							'min'         => (string) ( $def['min'] ?? '' ),
							'max'         => (string) ( $def['max'] ?? '' ),
							'step'        => (string) ( $def['step'] ?? '' ),
							'unit'        => (string) ( $def['unit'] ?? '' ),
							'placeholder' => (string) ( $def['placeholder'] ?? '' ),
						)
					);
					break;
				case 'select':
					$control = Ui::select( $name, self::row_options( $def ), $value, $base + ( '' !== $width ? array( $width => true ) : array() ) );
					break;
				case 'icon':
					$base['attrs'] += array( 'data-ra-icon-select' => '' );
					$control        = '<span class="rooster-admin-iconfield"><span class="rooster-admin-iconfield__preview" data-ra-icon-preview="">' . self::icon_of( $def, $value ) . '</span>'
						. Ui::select( $name, self::row_options( $def ), $value, $base + ( '' !== $width ? array( $width => true ) : array() ) ) . '</span>';
					break;
				default:
					$control = Ui::input( $name, $value, $base + array( ( '' !== $width ? $width : 'medium' ) => true, 'placeholder' => (string) ( $def['placeholder'] ?? '' ) ) );
			}
			$html .= '<div class="rooster-admin-repeater__field' . ( $wide ? ' is-wide' : '' ) . '"><label class="rooster-admin-repeater__label" for="' . esc_attr( $id ) . '">' . esc_html( (string) $def['label'] ) . '</label>' . $control . '</div>';
		}
		return $html;
	}

	private static function icon_of( array $def, string $value ): string {
		if ( '' === $value ) {
			return '';
		}
		$own = is_array( $def['icons'] ?? null ) ? $def['icons'] : array();
		return array_key_exists( $value, $own ) ? (string) $own[ $value ] : Icons::svg( $value, 18 );
	}

	private static function icon_templates( array $defs ): string {
		$html = '';
		foreach ( $defs as $field => $def ) {
			if ( 'icon' !== $def['type'] ) {
				continue;
			}
			$html .= '<template data-ra-icons="' . esc_attr( $field ) . '">';
			foreach ( array_keys( self::row_options( $def ) ) as $value ) {
				$svg   = self::icon_of( $def, (string) $value );
				$html .= '' !== $svg ? '<span data-ra-icon-of="' . esc_attr( (string) $value ) . '">' . $svg . '</span>' : '';
			}
			$html .= '</template>';
		}
		return $html;
	}

	public static function change_row( string $value_html, array $opts = array() ): string {
		$title = (string) ( $opts['title'] ?? '' );
		$url   = (string) ( $opts['url'] ?? '' );
		$entry = (string) ( $opts['entry'] ?? '' );
		if ( '' !== $entry && null !== Library::registry() ) {
			$row = Library::registry()->get( $entry );
			if ( null !== $row ) {
				$title = '' !== $title ? $title : trim( ( '' !== (string) ( $row['page'] ?? '' ) ? (string) $row['page'] . ' › ' : '' ) . (string) $row['title'] );
				$url   = isset( Library::registry()->visible( null )[ $entry ] ) ? (string) $row['url'] : '';
			}
		}
		/* translators: %s: the owner's catalogue title, "Rooster One Pro › AI models". */
		$change = sprintf( __( 'Change in %s', 'rooster-lms' ), $title );
		return '<span class="rooster-admin-change"><span class="rooster-admin-change__value">' . $value_html . '</span>'
			. ( '' !== $title ? '<span class="rooster-admin-change__sep" aria-hidden="true">·</span>' . ( '' !== $url ? '<a class="rooster-admin-change__link" href="' . esc_url( $url ) . '">' . esc_html( $change ) . '</a>' : '<span class="rooster-admin-change__link">' . esc_html( $change ) . '</span>' ) : '' )
			. '</span>';
	}

	public static function secret( string $name, bool $saved, array $opts = array() ): string {
		$id    = (string) ( $opts['id'] ?? $name );
		$label = (string) ( $opts['label'] ?? '' );
		$attrs = is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array();
		if ( ! $saved ) {
			return '<span class="rooster-admin-secret">' . Ui::input(
				$name,
				'',
				array(
					'type'         => 'password',
					'id'           => $id,
					'code'         => true,
					'placeholder'  => (string) ( $opts['placeholder'] ?? '' ),
					'autocomplete' => (string) ( $opts['autocomplete'] ?? 'new-password' ),
					'attrs'        => array( 'spellcheck' => 'false' ) + $attrs,
				)
			) . '</span>';
		}
		wp_enqueue_script( 'rooster-admin-fields' );
		$box = Ui::input(
			'',
			self::MASK,
			array(
				'id'           => $id,
				'code'         => true,
				'readonly'     => true,
				'autocomplete' => 'off',
				'attrs'        => array(
					'spellcheck'          => 'false',
					'data-ra-secret-name' => $name,
					'data-ra-secret-mask' => self::MASK,
				) + $attrs,
			)
		);
		/* translators: %s: the field's name, "API key". */
		$replace = '' !== $label ? sprintf( __( 'Replace %s', 'rooster-lms' ), $label ) : __( 'Replace', 'rooster-lms' );
		return '<span class="rooster-admin-secret is-saved" data-ra-secret="">' . $box
			. Ui::button(
				__( 'Replace', 'rooster-lms' ),
				array(
					'icon'  => 'key',
					'attrs' => array(
						'data-ra-secret-replace' => '',
						'aria-label'             => $replace,
						'aria-controls'          => $id,
					),
				)
			)
			. Ui::button(
				__( 'Keep the saved one', 'rooster-lms' ),
				array(
					'variant' => 'ghost',
					'attrs'   => array(
						'data-ra-secret-keep' => '',
						'hidden'              => true,
					),
				)
			) . '</span>';
	}

	public static function chips( string $name, array $values, array $opts = array() ): string {
		Library::part( 'chips' );
		$tidy    = static fn( $v ): string => trim( (string) preg_replace( '/\s+/u', ' ', (string) $v ) );
		$base    = (string) preg_replace( '/\[\]$/', '', $name );
		$id      = (string) ( $opts['id'] ?? preg_replace( '/[^A-Za-z0-9_-]+/', '-', $base ) );
		$list    = array_values( array_filter( array_map( $tidy, $values ), static fn( string $v ): bool => '' !== $v ) );
		$max     = max( 0, (int) ( $opts['max'] ?? 0 ) );
		$given   = is_array( $opts['noun'] ?? null ) && array() !== $opts['noun'];
		$noun    = $given ? array_values( array_map( 'strval', $opts['noun'] ) ) : array( __( 'item', 'rooster-lms' ), __( 'items', 'rooster-lms' ) );
		$full    = $max > 0 && count( $list ) >= $max;
		$off     = ! empty( $opts['disabled'] );
		/* translators: 1: the most chips allowed, 2: what they are, in the plural ("keywords"). */
		$reason  = $off ? (string) ( $opts['reason'] ?? '' ) : ( $full ? sprintf( __( 'Up to %1$d %2$s', 'rooster-lms' ), $max, $noun[1] ?? $noun[0] ) : '' );
		$suggest = array_values( array_filter( array_map( $tidy, is_array( $opts['suggestions'] ?? null ) ? $opts['suggestions'] : array() ), static fn( string $v ): bool => '' !== $v ) );
		$sep     = (string) ( $opts['separator'] ?? ',' );
		$json    = static fn( array $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$label   = (string) ( $opts['label'] ?? '' );
		$field   = Ui::merge_attrs(
			array(
				'class'                   => 'rooster-admin-chips' . ( ! empty( $opts['invalid'] ) ? ' is-invalid' : '' ),
				'data-ra-chips'           => '',
				'data-ra-chips-max'       => $max > 0 ? (string) $max : null,
				'data-ra-chips-off'       => $off ? '' : null,
				'data-ra-chips-unique'    => false === ( $opts['unique'] ?? true ) ? '0' : null,
				'data-ra-chips-separator' => '' !== $sep && ',' !== $sep ? $sep : null,
				'data-ra-chips-noun'      => $given ? $json( $noun ) : null,
				'data-ra-chips-suggest'   => array() !== $suggest ? $json( $suggest ) : null,
			),
			$opts['attrs'] ?? null
		);
		$chips   = '';
		foreach ( $list as $value ) {
			/* translators: %s: the value a chip holds. */
			$chips .= '<li class="rooster-admin-combo__chip" data-ra-chip="' . esc_attr( $value ) . '"><span class="rooster-admin-combo__chip-text">' . esc_html( $value ) . '</span><button type="button" class="rooster-admin-combo__chip-remove" tabindex="-1" aria-label="' . esc_attr( sprintf( __( 'Remove %s', 'rooster-lms' ), $value ) ) . '">' . Icons::svg( 'x', 12 ) . '</button></li>';
		}
		$described = implode( ' ', array_filter( array( ! empty( $opts['invalid'] ) ? $id . '-error' : '', ! empty( $opts['help'] ) ? $id . '-help' : '', $id . '-count', '' !== $reason ? $id . '-reason' : '' ) ) );
		$input     = array(
			'type'             => 'text',
			'class'            => 'rooster-admin-chips__input',
			'id'               => $id,
			'autocomplete'     => 'off',
			'spellcheck'       => 'false',
			'placeholder'      => '' !== (string) ( $opts['placeholder'] ?? '' ) ? (string) $opts['placeholder'] : null,
			'aria-label'       => '' !== $label && empty( $opts['labelled'] ) ? $label : null,
			'aria-describedby' => $described,
			'aria-invalid'     => ! empty( $opts['invalid'] ) ? 'true' : null,
			'required'         => ! empty( $opts['required'] ) && array() === $list ? true : null,
			'disabled'         => $off || $full ? true : null,
		);
		if ( array() !== $suggest ) {
			$input += array(
				'role'              => 'combobox',
				'aria-autocomplete' => 'list',
				'aria-expanded'     => 'false',
				'aria-controls'     => $id . '-list',
				'aria-haspopup'     => 'listbox',
			);
		}
		$store = '';
		foreach ( $list as $value ) {
			$store .= '<option value="' . esc_attr( $value ) . '" selected>' . esc_html( $value ) . '</option>';
		}
		$n = count( $list );
		return '<div' . Ui::attrs( $field ) . '><div class="rooster-admin-chips__box"><ul class="rooster-admin-combo__chips rooster-admin-chips__list"' . ( '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' ) . '>' . $chips . '</ul>'
			. '<input' . Ui::attrs( $input ) . ' /></div>'
			. '<select class="rooster-admin-chips__store" name="' . esc_attr( $base . '[]' ) . '" id="' . esc_attr( $id . '-store' ) . '" multiple hidden tabindex="-1" aria-hidden="true"' . ( '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' ) . '>' . $store . '</select>'
			. '<p class="rooster-admin-chips__count" id="' . esc_attr( $id . '-count' ) . '">' . esc_html( $n . ' ' . ( 1 === $n ? $noun[0] : ( $noun[1] ?? $noun[0] ) ) ) . '</p>'
			. ( '' !== $reason ? '<p class="rooster-admin-reason is-essential" id="' . esc_attr( $id . '-reason' ) . '"' . ( $off ? '' : ' data-ra-chips-full' ) . '>' . esc_html( $reason ) . '</p>' : '' )
			. ( array() !== $suggest ? '<ul class="rooster-admin-combo__list rooster-admin-chips__suggest" id="' . esc_attr( $id . '-list' ) . '" role="listbox" hidden></ul>' : '' )
			. '</div>';
	}
}
