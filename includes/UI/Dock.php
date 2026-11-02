<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class Dock {

	public const FLOATING = 'floating';

	public const NAV   = 'nav';
	public const LEFT  = 'left';
	public const RIGHT = 'right';

	public const THEMED = 'rooster-lms-theme-docks';

	public static function attributes( string $key ): array {
		Assets::enqueue_dock();
		$layout = self::layout( $key );
		$mode   = self::FLOATING === $layout ? 'floating' : 'fixed';
		$side   = self::LEFT === $layout ? self::LEFT : self::RIGHT;
		return array(
			'class'               => 'rooster-lms-dock rooster-lms-dock--' . $mode . ' rooster-lms-dock--' . $side,
			'data-rl-dock'        => sanitize_key( $key ),
			'data-rl-dock-mode'   => $mode,
			'data-rl-dock-side'   => $side,
			'data-rl-dock-layout' => $layout,
		);
	}

	public static function layout( string $key ): string {
		$name   = 'rooster_lms_dock_' . sanitize_key( $key );
		$layout = isset( $_COOKIE[ $name ] ) ? sanitize_key( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		return in_array( $layout, array( self::FLOATING, self::LEFT, self::RIGHT ), true ) ? $layout : self::RIGHT;
	}

	public static function at( string $key ): array {
		$name  = 'rooster_lms_dock_' . sanitize_key( $key ) . '_at';
		$value = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		if ( 1 !== preg_match( '/^(\d{1,5})?\.(\d{1,5})?\.([01])(?:\.(\d{3,4})\.(\d{2,4}))?$/', $value, $m ) ) {
			return array(
				'x'      => null,
				'y'      => null,
				'folded' => false,
				'w'      => null,
				'h'      => null,
			);
		}
		$placed = '' !== $m[1] && '' !== $m[2];
		return array(
			'x'      => $placed ? (int) $m[1] : null,
			'y'      => $placed ? (int) $m[2] : null,
			'folded' => '1' === $m[3],
			'w'      => isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : null,
			'h'      => isset( $m[5] ) && '' !== $m[5] ? (int) $m[5] : null,
		);
	}

	public static function panel_attributes( string $key, string $classes ): string {
		$state = self::panel_state( $key );
		return 'class="' . esc_attr( trim( $classes . ' ' . implode( ' ', $state['classes'] ) ) ) . '" data-rl-dock-panel'
			. ( '' !== $state['style'] ? ' style="' . esc_attr( $state['style'] ) . '"' : '' );
	}

	public static function panel_state( string $key ): array {
		$classes = array( 'rooster-lms-dock__panel' );
		$style   = '';
		$folded  = false;
		if ( self::FLOATING === self::layout( $key ) ) {
			$at = self::at( $key );
			if ( null !== $at['x'] ) {
				$classes[] = 'is-pinned';
				$style     = 'left:' . (int) $at['x'] . 'px;top:' . (int) $at['y'] . 'px';
			}
			if ( $at['folded'] ) {
				$classes[] = 'is-folded';
				$folded    = true;
			}
			if ( null !== $at['w'] && null !== $at['h'] ) {
				$style .= ( '' !== $style ? ';' : '' ) . 'width:' . (int) $at['w'] . 'px' . ( $folded ? '' : ';height:' . (int) $at['h'] . 'px' );
			}
		}
		return array(
			'classes' => $classes,
			'style'   => $style,
			'folded'  => $folded,
		);
	}

	public static function head( string $title, string $layout = self::FLOATING, bool $folded = false ): string {
		$icon    = static fn( string $path ): string => '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="' . $path . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
		$button  = static fn( string $attr, string $label, string $path, string $extra = '' ): string => '<button type="button" class="rooster-lms-dock__btn" ' . $attr . ' title="' . esc_attr( $label ) . '" aria-label="' . esc_attr( $label ) . '"' . $extra . '>' . $icon( $path ) . '</button>';
		$layouts = array(
			self::FLOATING => array( __( 'Float over the page (full-width content)', 'rooster-lms' ), 'M3 4h18v16H3zM13 7h5v6h-5' ),
			self::LEFT     => array( __( 'Dock on the left', 'rooster-lms' ), 'M3 4h18v16H3zM9 4v16' ),
			self::RIGHT    => array( __( 'Dock on the right', 'rooster-lms' ), 'M3 4h18v16H3zM15 4v16' ),
		);
		$themed = function_exists( 'rooster_icon' ) && Theme::declares( 'C11' );
		if ( $themed ) {
			$layouts = array(
				self::LEFT     => array( __( 'Dock at the start', 'rooster-lms' ), 'panel-left' ),
				self::RIGHT    => array( __( 'Dock at the end', 'rooster-lms' ), 'panel-right' ),
				self::FLOATING => array( __( 'Undock (drag to move, drag the corner to resize)', 'rooster-lms' ), 'panel-float' ),
			);
			$icon = static fn( string $slug ): string => (string) rooster_icon(
				$slug,
				array(
					'width'  => 18,
					'height' => 18,
				)
			);
			$button = static fn( string $attr, string $label, string $slug, string $extra = '' ): string => '<button type="button" class="rooster-lms-dock__btn" ' . $attr . ' title="' . esc_attr( $label ) . '" aria-label="' . esc_attr( $label ) . '"' . $extra . '>' . ( str_starts_with( $slug, 'M' ) ? '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="' . $slug . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>' : $icon( $slug ) ) . '</button>';
		}
		$html    = '<div class="rooster-lms-dock__head" data-rl-dock-handle>'
			. '<button type="button" class="rooster-lms-dock__grip" data-rl-dock-grip title="' . esc_attr__( 'Drag to move, or use the arrow keys', 'rooster-lms' ) . '">'
			. '<span class="screen-reader-text">' . esc_html__( 'Move the menu with the arrow keys', 'rooster-lms' ) . '</span></button>'
			. '<span class="rooster-lms-dock__title">' . esc_html( $title ) . '</span>'
			. $button( 'data-rl-dock-reset', __( 'Reset to the default position', 'rooster-lms' ), 'M3 12a9 9 0 1 0 3-6.7M3 4v5h5' )
			. $button( 'data-rl-dock-fold', __( 'Fold or unfold the menu', 'rooster-lms' ), 'M6 15l6-6 6 6', ' aria-expanded="' . ( $folded ? 'false' : 'true' ) . '"' )
			. '<span class="rooster-lms-dock__layouts" role="group" aria-label="' . esc_attr__( 'Menu layout', 'rooster-lms' ) . '">';
		foreach ( $layouts as $value => $parts ) {
			$html .= $button( 'data-rl-dock-set="' . esc_attr( $value ) . '"', $parts[0], $parts[1], ' aria-pressed="' . ( $value === $layout ? 'true' : 'false' ) . '"' );
		}
		return $html . '</span></div>';
	}
}
