<?php

namespace RoosterLMS\UI\Admin;

defined( 'ABSPATH' ) || exit;

final class Field {

	public const LAYOUTS = array( 'inline', 'wide', 'grid', 'check' );

	public static function row( string $label, string $control_html, string|array $help = '', array $opts = array() ): string {
		$for     = is_string( $opts['for'] ?? null ) ? $opts['for'] : '';
		$layout  = in_array( $opts['layout'] ?? '', self::LAYOUTS, true ) ? (string) $opts['layout'] : 'inline';
		$row_id  = is_string( $opts['id'] ?? null ) && '' !== $opts['id'] ? $opts['id'] : ( '' !== $for ? $for . '-row' : '' );
		$help_id = is_string( $opts['help_id'] ?? null ) && '' !== $opts['help_id'] ? $opts['help_id'] : ( '' !== $for ? $for . '-help' : '' );
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			$control = 'grid' === $layout ? \RoosterLMS\UI\Ui::checks( $control_html, array( 'grid' => true ) ) : $control_html;
			if ( is_string( $opts['unit'] ?? null ) && '' !== $opts['unit'] ) {
				$control = \RoosterLMS\UI\Ui::with_unit( $control, $opts['unit'] );
			}
			$paragraphs = array();
			foreach ( is_array( $help ) ? $help : array( $help ) as $paragraph ) {
				$paragraph = (string) $paragraph;
				if ( '' !== $paragraph ) {
					$paragraphs[] = ! empty( $opts['help_html'] ) ? $paragraph : esc_html( $paragraph );
				}
			}
			$field = array(
				'id'        => '' !== $for ? $for : ( '' !== $row_id ? $row_id : wp_unique_id( 'rooster-lms-field-' ) ),
				'label'     => $label,
				'control'   => $control,
				'help_html' => implode( '<br />', $paragraphs ),
				'required'  => ! empty( $opts['required'] ),
				'group'     => '' === $for || 'check' === $layout,
				'class'     => 'inline' !== $layout ? 'is-' . $layout : '',
			);
			if ( '' !== $row_id ) {
				$field['attrs'] = array( 'id' => $row_id );
			}
			$html = \Rooster\Admin\Ui::field_row( $field );
			$named = $field['id'] . '-help';
			if ( array() !== $paragraphs && '' !== $help_id && $help_id !== $named ) {
				$html = str_replace( '<p class="rooster-admin-field__help" id="' . esc_attr( $named ) . '">', '<p class="rooster-admin-field__help" id="' . esc_attr( $help_id ) . '">', $html );
			}
			return $html;
		}
		$classes = 'rooster-lms-fieldrow' . ( 'inline' !== $layout ? ' rooster-lms-fieldrow--' . $layout : '' );
		$req     = ! empty( $opts['required'] ) ? '<span class="rooster-lms-fieldrow__req" aria-hidden="true">*</span>' : '';
		if ( '' !== $for ) {
			$attrs      = '';
			$label_html = '<label for="' . esc_attr( $for ) . '">' . esc_html( $label ) . $req . '</label>';
		} else {
			$label_id   = ( '' !== $row_id ? $row_id : wp_unique_id( 'rooster-lms-field-' ) ) . '-label';
			$attrs      = ' role="group" aria-labelledby="' . esc_attr( $label_id ) . '"';
			$label_html = '<span id="' . esc_attr( $label_id ) . '">' . esc_html( $label ) . $req . '</span>';
		}
		$control = 'grid' === $layout ? '<div class="rooster-lms-field__grid">' . $control_html . '</div>' : $control_html;
		if ( is_string( $opts['unit'] ?? null ) && '' !== $opts['unit'] ) {
			$control .= '<span class="rooster-lms-field__unit">' . esc_html( $opts['unit'] ) . '</span>';
		}
		$first = true;
		foreach ( is_array( $help ) ? $help : array( $help ) as $paragraph ) {
			$paragraph = (string) $paragraph;
			if ( '' === $paragraph ) {
				continue;
			}
			$control .= '<p class="rooster-lms-field__help"' . ( $first && '' !== $help_id ? ' id="' . esc_attr( $help_id ) . '"' : '' ) . '>' . ( ! empty( $opts['help_html'] ) ? $paragraph : esc_html( $paragraph ) ) . '</p>';
			$first    = false;
		}
		return '<div class="' . esc_attr( $classes ) . '"' . ( '' !== $row_id ? ' id="' . esc_attr( $row_id ) . '"' : '' ) . $attrs . '>'
			. '<div class="rooster-lms-fieldrow__label">' . $label_html . '</div>'
			. '<div class="rooster-lms-fieldrow__control">' . $control . '</div></div>';
	}
}
