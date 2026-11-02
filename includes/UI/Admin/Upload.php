<?php

namespace RoosterLMS\UI\Admin;

use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class Upload {

	public static function field( string $name, array $opts = array() ): void {
		echo wp_kses( self::field_html( $name, $opts ), Kses::admin() );
	}

	public static function field_html( string $name, array $opts = array() ): string {
		$id       = is_string( $opts['id'] ?? null ) && '' !== $opts['id'] ? $opts['id'] : 'rooster-lms-upload-' . sanitize_html_class( $name );
		$accept   = is_string( $opts['accept'] ?? null ) ? trim( $opts['accept'] ) : '';
		$types    = is_string( $opts['types'] ?? null ) ? $opts['types'] : '';
		$max      = isset( $opts['max'] ) ? max( 0, (int) $opts['max'] ) : (int) wp_max_upload_size();
		$label    = is_string( $opts['label'] ?? null ) ? $opts['label'] : '';
		$disabled = ! empty( $opts['disabled'] );
		$more     = is_string( $opts['describedby'] ?? null ) ? trim( $opts['describedby'] ) : '';
		$aria     = is_string( $opts['aria_label'] ?? null ) ? $opts['aria_label'] : '';
		$size     = $max > 0 ? (string) size_format( $max ) : '';
		$hint_id  = $id . '-hint';
		$stat_id  = $id . '-status';

		$root = '<div class="rooster-lms-upload' . ( $disabled ? ' is-disabled' : '' ) . '" data-rl-upload=""'
			. ( '' !== $accept ? ' data-rl-accept="' . esc_attr( $accept ) . '"' : '' )
			. ( $max > 0 ? ' data-rl-max="' . esc_attr( (string) $max ) . '"' : '' )
			. ' data-rl-msg-type="' . esc_attr( self::type_message( $types ) ) . '"'
			. ( $max > 0 ? ' data-rl-msg-size="' . esc_attr( self::size_message( $size ) ) . '"' : '' ) . '>';
		if ( '' !== $label ) {
			$root .= '<label class="rooster-lms-upload__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		}
		$describedby = trim( $hint_id . ' ' . $more . ' ' . $stat_id );
		$root       .= '<input type="file" class="rooster-lms-upload__input" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"'
			. ( '' !== $accept ? ' accept="' . esc_attr( $accept ) . '"' : '' )
			. ( ! empty( $opts['required'] ) ? ' required' : '' )
			. ( $disabled ? ' disabled' : '' )
			. ( '' !== $aria ? ' aria-label="' . esc_attr( $aria ) . '"' : '' )
			. ' aria-describedby="' . esc_attr( (string) preg_replace( '/\s+/', ' ', $describedby ) ) . '" />'
			. '<p class="rooster-lms-upload__hint" id="' . esc_attr( $hint_id ) . '">' . esc_html( self::hint( $types, $size ) ) . '</p>'
			. '<p class="rooster-lms-upload__status" id="' . esc_attr( $stat_id ) . '" aria-live="polite" hidden></p>'
			. '</div>';
		return $root;
	}

	public static function hint( string $types, string $size ): string {
		if ( '' !== $types && '' !== $size ) {
			/* translators: 1: the accepted type of file, e.g. "JSON" or "Excel or CSV"; 2: the largest size, e.g. "256 KB". */
			return sprintf( __( '%1$s file, up to %2$s. You can also drop it on the field.', 'rooster-lms' ), $types, $size );
		}
		if ( '' !== $size ) {
			/* translators: %s: the largest size of the file, e.g. "256 KB". */
			return sprintf( __( 'Up to %s. You can also drop the file on the field.', 'rooster-lms' ), $size );
		}
		if ( '' !== $types ) {
			/* translators: %s: the accepted type of file, e.g. "JSON" or "ZIP". */
			return sprintf( __( '%s file. You can also drop it on the field.', 'rooster-lms' ), $types );
		}
		return __( 'You can also drop the file on the field.', 'rooster-lms' );
	}

	public static function type_message( string $types ): string {
		if ( '' !== $types ) {
			/* translators: %s: the accepted type of file, e.g. "JSON" or "ZIP". */
			return sprintf( __( 'This is not a %s file.', 'rooster-lms' ), $types );
		}
		return __( 'This type of file is not accepted.', 'rooster-lms' );
	}

	public static function size_message( string $size ): string {
		/* translators: %s: the largest size of the file, e.g. "256 KB". */
		return sprintf( __( 'This file is larger than %s.', 'rooster-lms' ), $size );
	}
}
