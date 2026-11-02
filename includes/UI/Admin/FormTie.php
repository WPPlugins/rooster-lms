<?php

namespace RoosterLMS\UI\Admin;

defined( 'ABSPATH' ) || exit;

final class FormTie {

	public static function tie( string $html, string $form ): string {
		$html = (string) preg_replace( '/<(input|select|textarea)\b(?![^>]*\bform=)/', '<$1 form="' . esc_attr( $form ) . '"', $html );
		return (string) preg_replace( '/<button\b(?=[^>]*\btype="submit")(?![^>]*\bform=)/', '<button form="' . esc_attr( $form ) . '"', $html );
	}

	public static function editor( string $form, string $content, string $id, array $settings ): void {
		$tie = static fn( $html ): string => self::tie( (string) $html, $form );
		add_filter( 'the_editor', $tie );
		wp_editor( $content, $id, $settings );
		remove_filter( 'the_editor', $tie );
	}

	public static function with_id( string $form_html, string $form, bool $hidden = false ): string {
		$html = (string) preg_replace( '/^<form\b(?![^>]*\bid=)/', '<form id="' . esc_attr( $form ) . '"', $form_html );
		return $hidden ? (string) preg_replace( '/^<form\b/', '<form hidden', $html ) : $html;
	}
}
