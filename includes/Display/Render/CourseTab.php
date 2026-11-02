<?php

namespace RoosterLMS\Display\Render;

defined( 'ABSPATH' ) || exit;

final class CourseTab {

	public const NAME      = 'course-tab';
	public const SHORTCODE = '';

	public const SHORTCODE_ATTRS = array();

	public const KEYS = array( 'description', 'curriculum', 'faq', 'reviews', 'announcement', 'other' );

	public static function attributes( array $raw ): array {
		return array(
			'key'   => self::key( $raw ),
			'label' => isset( $raw['label'] ) && is_scalar( $raw['label'] ) ? trim( sanitize_text_field( (string) $raw['label'] ) ) : '',
		);
	}

	public static function key( array $raw ): string {
		$key = isset( $raw['key'] ) && is_string( $raw['key'] ) ? $raw['key'] : 'other';
		return in_array( $key, self::KEYS, true ) ? $key : 'other';
	}

	public static function label( array $raw ): string {
		$label = self::attributes( $raw )['label'];
		if ( '' !== $label ) {
			return $label;
		}
		return match ( self::key( $raw ) ) {
			'description' => _x( 'Description', 'course page tab', 'rooster-lms' ),
			'curriculum' => _x( 'Curriculum', 'course page tab', 'rooster-lms' ),
			'faq' => _x( 'FAQ', 'course page tab', 'rooster-lms' ),
			'reviews' => _x( 'Reviews', 'course page tab', 'rooster-lms' ),
			'announcement' => _x( 'Announcement', 'course page tab', 'rooster-lms' ),
			default => _x( 'More', 'course page tab', 'rooster-lms' ),
		};
	}

	public const OPEN = '<!-- rooster-lms-tab ';

	public const CLOSE = '<!-- /rooster-lms-tab -->';

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $block );
		$head = bin2hex( (string) wp_json_encode( array( self::key( $attributes ), self::label( $attributes ) ) ) );
		return self::OPEN . $head . ' -->' . $content . self::CLOSE;
	}

	public static function split( string $content ): array {
		$out = array();
		if ( ! preg_match_all( '/' . preg_quote( self::OPEN, '/' ) . '([0-9a-f]+) -->(.*?)' . preg_quote( self::CLOSE, '/' ) . '/s', $content, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $tab ) {
			$head = 0 === strlen( $tab[1] ) % 2 ? json_decode( (string) hex2bin( $tab[1] ), true ) : null;
			if ( is_array( $head ) && isset( $head[0], $head[1] ) ) {
				$out[] = array( (string) $head[0], (string) $head[1], $tab[2] );
			}
		}
		return $out;
	}

	public static function shortcode( $atts = array() ): string {
		unset( $atts );
		return '';
	}
}
