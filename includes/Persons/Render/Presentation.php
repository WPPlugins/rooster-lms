<?php

namespace RoosterLMS\Persons\Render;

use RoosterLMS\Persons\Person;

defined( 'ABSPATH' ) || exit;

final class Presentation {

	public const SIZES = array(
		's' => 64,
		'm' => 120,
		'l' => 200,
	);

	public const DEFAULT_PHOTO = 120;

	public static function wrapper( string $base, array $a, array $raw = array() ): array {
		$classes = array();
		$vars    = array();
		$c       = static function ( string $key, $default_value, string $class_name ) use ( $a, &$classes ): void {
			if ( isset( $a[ $key ] ) && $default_value !== $a[ $key ] ) {
				$classes[] = $class_name;
			}
		};
		if ( isset( $a['layout'] ) && 'grid' !== $a['layout'] ) {
			$classes[] = $base . '--' . $a['layout'];
		}
		$own = in_array( $a['layout'] ?? '', array( 'lead', 'board' ), true );
		if ( ! $own && isset( $a['cardLayout'] ) && 'side' === $a['cardLayout'] ) {
			$classes[] = $base . '--side';
			$classes[] = $base . '--stack-' . (int) ( $a['stackBelow'] ?? 768 );
		}
		$c( 'verticalAlign', 'center', $base . '--valign-top' );
		if ( isset( $a['cardStyle'] ) && 'flat' !== $a['cardStyle'] ) {
			$classes[] = $base . '--card-' . $a['cardStyle'];
		}
		$c( 'textAlign', 'center', $base . '--align-start' );
		if ( ! empty( $a['equalHeights'] ) ) {
			$classes[] = $base . '--equal';
		}
		if ( ! $own && ! empty( $a['centerLastRow'] ) ) {
			$classes[] = $base . '--center-last';
		}
		if ( isset( $a['gap'] ) && 'm' !== $a['gap'] ) {
			$classes[] = $base . '--gap-' . $a['gap'];
		}
		if ( isset( $a['photoShape'] ) && 'circle' !== $a['photoShape'] ) {
			$classes[] = $base . '--shape-' . $a['photoShape'];
		}
		if ( isset( $a['photoRatio'] ) && '1:1' !== $a['photoRatio'] ) {
			$classes[] = $base . '--ratio-' . str_replace( ':', '-', (string) $a['photoRatio'] );
		}
		$themed = \RoosterLMS\UI\Theme::designs();
		if ( ! $themed && isset( $a['photoShadow'] ) && 'none' !== $a['photoShadow'] ) {
			$classes[] = $base . '--photo-' . $a['photoShadow'];
		}
		if ( isset( $a['photoHover'] ) && 'none' !== $a['photoHover'] ) {
			$classes[] = $base . '--hover-' . $a['photoHover'];
		}
		foreach ( array(
			'columns'       => array( 2, 'columns' ),
			'columnsTablet' => array( 2, 'columns-tablet' ),
			'columnsPhone'  => array( 1, 'columns-phone' ),
		) as $key => [ $default_value, $name ] ) {
			if ( isset( $a[ $key ] ) && $default_value !== (int) $a[ $key ] ) {
				$vars[ '--rl-persons-' . $name ] = (string) (int) $a[ $key ];
			}
		}
		if ( 'lead' === ( $a['layout'] ?? '' ) ) {
			$span = (int) ceil( max( 1, (int) ( $a['columns'] ?? 2 ) ) / 2 );
			if ( 2 !== $span ) {
				$vars['--rl-persons-lead-span'] = (string) $span;
			}
		}
		if ( isset( $a['photoSize'] ) ) {
			$px = self::photo_px( (string) $a['photoSize'] );
			if ( self::DEFAULT_PHOTO !== $px ) {
				$vars['--rl-persons-photo'] = $px . 'px';
			}
		}
		if ( ! $themed && isset( $a['photoShape'] ) && 'rounded' === $a['photoShape'] && 12 !== (int) ( $a['photoRadius'] ?? 12 ) ) {
			$vars['--rl-persons-photo-radius'] = (int) $a['photoRadius'] . 'px';
		}
		if ( ! $themed && (int) ( $a['photoBorderWidth'] ?? 0 ) > 0 ) {
			$vars['--rl-persons-photo-border'] = (int) $a['photoBorderWidth'] . 'px ' . ( $a['photoBorderStyle'] ?? 'solid' ) . ' ' . ( '' !== (string) ( $a['photoBorderColor'] ?? '' ) ? self::color( (string) $a['photoBorderColor'] ) : 'var(--rl-border)' );
		}
		if ( ! $themed && '' !== (string) ( $a['roleColor'] ?? '' ) ) {
			$vars['--rl-persons-role-color'] = self::color( (string) $a['roleColor'] );
		}
		if ( ! $themed ) {
			$vars += self::card_border( $raw );
		}
		$vars += self::block_gap( $raw );
		$style = '';
		foreach ( $vars as $name => $value ) {
			$style .= $name . ':' . $value . ';';
		}
		return array(
			'class' => implode( ' ', $classes ),
			'style' => rtrim( $style, ';' ),
		);
	}

	public static function card_border( array $raw ): array {
		$border = is_array( $raw['style']['border'] ?? null ) ? $raw['style']['border'] : array();
		$out    = array();
		$length = static fn( $v ): string => is_string( $v ) && 1 === preg_match( '/^\d{1,3}(\.\d{1,3})?(px|em|rem|%)$/', $v ) ? $v : '';
		if ( '' !== $length( $border['width'] ?? null ) ) {
			$out['--rl-persons-card-border-width'] = $length( $border['width'] );
		}
		if ( is_string( $border['style'] ?? null ) && in_array( $border['style'], array( 'solid', 'dashed', 'dotted', 'double', 'none' ), true ) ) {
			$out['--rl-persons-card-border-style'] = $border['style'];
		}
		$color = '';
		if ( is_string( $raw['borderColor'] ?? null ) && '' !== $raw['borderColor'] ) {
			$color = self::color( (string) $raw['borderColor'] );
		} elseif ( is_string( $border['color'] ?? null ) ) {
			$value = (string) $border['color'];
			$color = str_starts_with( $value, 'var:preset|color|' ) ? self::color( substr( $value, strlen( 'var:preset|color|' ) ) ) : self::color( $value );
		}
		if ( '' !== $color ) {
			$out['--rl-persons-card-border-color'] = $color;
		}
		if ( '' !== $length( $border['radius'] ?? null ) ) {
			$out['--rl-persons-card-radius'] = $length( $border['radius'] );
		}
		return $out;
	}

	public static function block_gap( array $raw ): array {
		$gap = $raw['style']['spacing']['blockGap'] ?? null;
		if ( null === $gap || '' === $gap ) {
			return array();
		}
		$css = static function ( $value ): string {
			if ( ! is_string( $value ) ) {
				return '';
			}
			$value = trim( $value );
			if ( 1 === preg_match( '/^var:preset\|spacing\|([a-z0-9-]+)$/', $value, $m ) ) {
				return 'var(--wp--preset--spacing--' . $m[1] . ')';
			}
			return '0' === $value || 1 === preg_match( '/^\d{1,4}(\.\d{1,3})?(px|em|rem|%|vw|vh)$/', $value ) ? $value : '';
		};
		$row = is_array( $gap ) ? $css( $gap['top'] ?? null ) : $css( $gap );
		$col = is_array( $gap ) ? $css( $gap['left'] ?? null ) : $row;
		$out = array();
		if ( '' !== $row ) {
			$out['--rl-persons-gap-row'] = $row;
		}
		if ( '' !== $col ) {
			$out['--rl-persons-gap-col'] = $col;
		}
		return $out;
	}

	public static function color( string $value ): string {
		$value = Attributes::color( $value );
		if ( '' === $value || str_starts_with( $value, '#' ) || str_starts_with( $value, 'var(' ) ) {
			return $value;
		}
		return 'var(--wp--preset--color--' . $value . ')';
	}

	public static function photo_px( string $size ): int {
		return self::SIZES[ $size ] ?? ( is_numeric( $size ) ? max( 48, min( 320, (int) $size ) ) : self::DEFAULT_PHOTO );
	}

	public static function image_size( array $a, int $px ): string {
		$asked = (string) ( $a['imageSize'] ?? '' );
		if ( '' !== $asked && in_array( $asked, get_intermediate_image_sizes(), true ) ) {
			return $asked;
		}
		if ( 'full' === $asked ) {
			return 'full';
		}
		$want = 2 * $px;
		if ( '1:1' === ( $a['photoRatio'] ?? '1:1' ) && $want <= 150 ) {
			return 'thumbnail';
		}
		if ( $want <= 300 ) {
			return 'medium';
		}
		return $want <= 768 ? 'medium_large' : 'large';
	}

	public static function photo( Person $person, array $a, string $initials, string $base ): string {
		if ( 'none' === ( $a['photoShape'] ?? 'circle' ) ) {
			return '';
		}
		$px    = self::photo_px( (string) ( $a['photoSize'] ?? 'm' ) );
		$size  = self::image_size( $a, $px );
		$sizes = $px . 'px';
		if ( 'lead' === ( $a['layout'] ?? '' ) ) {
			$lead  = ! empty( $a['@lead'] );
			$px    = $lead ? 640 : 320;
			$size  = '' !== (string) ( $a['imageSize'] ?? '' ) ? $size : ( $lead ? 'large' : 'medium_large' );
			$sizes = $lead ? '(min-width: 1024px) 50vw, 100vw' : '(min-width: 1024px) 25vw, (min-width: 600px) 50vw, 100vw';
		}
		$img = '';
		if ( null !== $person->photo_id ) {
			$img = (string) wp_get_attachment_image(
				$person->photo_id,
				$size,
				false,
				array(
					'alt'     => '',
					'class'   => $base . '__img',
					'loading' => 'lazy',
					'sizes'   => $sizes,
				)
			);
		}
		if ( '' === $img && null !== $person->user_id && get_option( 'show_avatars' ) ) {
			$local = \RoosterLMS\UI\Avatar::local_url( (int) $person->user_id, $px );
			$img   = '' === $local ? '' : '<img alt="" src="' . esc_url( $local ) . '" class="' . esc_attr( $base . '__img' ) . '" loading="lazy" decoding="async" />';
		}
		if ( '' !== $img ) {
			return '<span class="' . esc_attr( $base . '__photo' ) . '">' . $img . '</span>';
		}
		$placeholder = (string) ( $a['placeholder'] ?? 'initials' );
		if ( 'none' === $placeholder ) {
			return '';
		}
		$inner = 'silhouette' === $placeholder || '' === $initials
			? '<svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor" focusable="false" aria-hidden="true"><path d="M12 12a5 5 0 1 0 0-10a5 5 0 0 0 0 10zm0 2c-4.4 0-9 2.2-9 5.5V22h18v-2.5c0-3.3-4.6-5.5-9-5.5z"/></svg>'
			: esc_html( $initials );
		return '<span class="' . esc_attr( $base . '__photo ' . $base . '__photo--placeholder' ) . '" aria-hidden="true">' . $inner . '</span>';
	}

	public static function initials( string $given, string $family ): string {
		$out = '';
		foreach ( array( $given, $family ) as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			$letter = mb_substr( $part, 0, 1 );
			if ( class_exists( '\\Normalizer' ) ) {
				$decomposed = \Normalizer::normalize( $letter, \Normalizer::FORM_D );
				$letter     = is_string( $decomposed ) ? (string) preg_replace( '/\p{Mn}+/u', '', $decomposed ) : $letter;
			}
			$out .= mb_strtoupper( $letter );
		}
		return $out;
	}

	public static function name_tag( string $name_tag, int $nearest ): string {
		if ( 'auto' !== $name_tag && in_array( $name_tag, array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div' ), true ) ) {
			return $name_tag;
		}
		return 'h' . ( $nearest > 0 ? min( 6, $nearest + 1 ) : 3 );
	}

	public static function is_editor_preview(): bool {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		$rest = wp_is_serving_rest_request();
		return $rest || self::elementor_editing();
	}

	private static function elementor_editing(): bool {
		if ( ! class_exists( '\\Elementor\\Plugin' ) || ! isset( \Elementor\Plugin::$instance ) ) {
			return false;
		}
		$plugin = \Elementor\Plugin::$instance;
		$editor = $plugin->editor ?? null;
		$view   = $plugin->preview ?? null;
		return ( is_object( $editor ) && method_exists( $editor, 'is_edit_mode' ) && $editor->is_edit_mode() )
			|| ( is_object( $view ) && method_exists( $view, 'is_preview_mode' ) && $view->is_preview_mode() );
	}

	public static function editor_notice( string $message ): string {
		return self::is_editor_preview() ? '<p class="rooster-lms-notice rooster-lms-persons__notice">' . esc_html( $message ) . '</p>' : '';
	}
}
