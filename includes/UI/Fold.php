<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class Fold {

	public static function html( string $title, string $body, array $opts = array() ): string {
		$attrs = is_array( $opts['attrs'] ?? null ) ? $opts['attrs'] : array();
		if ( Ui::kit_markup() && method_exists( '\Rooster\Admin\Ui', 'fold' ) ) {
			return \Rooster\Admin\Ui::fold(
				$title,
				$body,
				array(
					'open'  => ! empty( $opts['open'] ),
					'id'    => (string) ( $opts['id'] ?? '' ),
					'meta'  => '' !== (string) ( $opts['meta'] ?? '' ) ? ' ' . (string) $opts['meta'] : '',
					'attrs' => $attrs,
				)
			);
		}
		Assets::enqueue_part( Assets::UI_ACCORDION );
		$html = '<details class="' . esc_attr( trim( 'rooster-lms-acc rooster-lms-acc--lines ' . (string) ( $opts['class'] ?? '' ) ) ) . '"'
			. ( '' !== (string) ( $opts['id'] ?? '' ) ? ' id="' . esc_attr( (string) $opts['id'] ) . '"' : '' )
			. ( ! empty( $opts['open'] ) ? ' open' : '' );
		foreach ( $attrs as $name => $value ) {
			if ( is_string( $name ) && 1 === preg_match( '/^[a-z][a-z0-9-]*$/', $name ) && is_scalar( $value ) ) {
				$html .= ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
			}
		}
		$meta = (string) ( $opts['meta'] ?? '' );
		return $html . '><summary>' . ( '' !== $meta ? '<span>' . esc_html( $title ) . ' ' . $meta . '</span>' : esc_html( $title ) ) . '</summary>' . $body . '</details>';
	}
}
