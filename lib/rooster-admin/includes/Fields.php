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
		$field    = $multiple ? $name . '[]' : $name;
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
			$rows .= self::media_row( $aid, $title, $src, (string) ( $item['note'] ?? '' ), $field );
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
		return '<div' . Ui::attrs(
			array(
				'class'         => 'rooster-admin-media',
				'id'            => $id,
				'data-ra-order' => $id,
				'data-ra-media' => $multiple ? 'multiple' : 'single',
				'data-ra-name'  => $field,
				'data-ra-type'  => (string) ( $opts['type'] ?? 'image' ),
				'data-ra-title' => (string) ( $opts['title'] ?? $label ),
				'data-ra-words' => (string) wp_json_encode( $words ),
			)
		) . '><ol class="rooster-admin-media__list" aria-label="' . esc_attr( $label ) . '" data-ra-axis="x">' . $rows
			. '<li class="rooster-admin-media__empty"' . ( $count > 0 ? ' hidden' : '' ) . ' data-ra-media-empty="">' . esc_html( $empty ) . '</li></ol>'
			. '<template data-ra-media-row="">' . self::media_row( '', '', '', '', $field ) . '</template>'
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

	private static function media_row( string $aid, string $title, string $src, string $note, string $field ): string {
		/* translators: %s: a file's title. */
		$move = sprintf( __( 'Move "%s": drag it, use the arrow keys, or press Enter for the Move menu', 'rooster-lms' ), $title );
		return '<li class="rooster-admin-media__item" data-ra-item="' . esc_attr( $aid ) . '">'
			. self::item_grip( $move )
			. ( '' !== $src ? '<img class="rooster-admin-media__thumb" src="' . esc_url( $src ) . '" alt="" />' : '<span class="rooster-admin-media__thumb is-empty" aria-hidden="true">' . Icons::svg( 'image', 18 ) . '</span>' )
			. '<span class="rooster-admin-media__label"><span class="rooster-admin-media__title">' . esc_html( $title ) . '</span>' . ( '' !== $note ? '<small class="rooster-admin-media__note">' . esc_html( $note ) . '</small>' : '' ) . '</span>'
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
			. '<input type="hidden" name="' . esc_attr( $field ) . '" value="' . esc_attr( $aid ) . '" /></li>';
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
}
