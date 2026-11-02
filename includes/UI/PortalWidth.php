<?php

namespace RoosterLMS\UI;

use RoosterLMS\Admin\Home\Prefs;

defined( 'ABSPATH' ) || exit;

final class PortalWidth {

	public const CLASS_NAME = 'rooster-lms-full-width';

	public const PAD     = 32;
	public const PAD_MAX = 160;

	public const MODULE = 'rooster-lms-portal-width';

	public static function of( int $user_id ): array {
		$value = $user_id > 0 ? self::clean( Prefs::get( $user_id, Prefs::PORTAL_WIDTH ) ) : null;
		return $value ?? array(
			'full' => true,
			'pad'  => self::PAD,
		);
	}

	public static function clean( $value ): ?array {
		if ( ! is_array( $value ) || array() !== array_diff( array_keys( $value ), array( 'full', 'pad' ) ) || ! is_bool( $value['full'] ?? null ) ) {
			return null;
		}
		$pad = $value['pad'] ?? self::PAD;
		if ( ! is_numeric( $pad ) || (int) $pad < 0 || (int) $pad > self::PAD_MAX ) {
			return null;
		}
		return array(
			'full' => $value['full'],
			'pad'  => (int) $pad,
		);
	}

	public static function merge( array $extra, int $user_id ): array {
		$width = self::of( $user_id );
		if ( self::row() ) {
			$extra['class'] = trim( ( $extra['class'] ?? '' ) . ' alignwide' );
			return $extra;
		}
		if ( $width['full'] ) {
			$extra['class'] = trim( ( $extra['class'] ?? '' ) . ' ' . self::CLASS_NAME . ' alignfull' );
		}
		$style          = rtrim( trim( (string) ( $extra['style'] ?? '' ) ), ';' );
		$extra['style'] = ( '' !== $style ? $style . ';' : '' ) . '--rl-full-pad:' . $width['pad'] . 'px';
		return $extra;
	}

	public static function row(): bool {
		return Theme::designs();
	}

	public static function toggle( int $user_id ): string {
		if ( $user_id <= 0 || self::row() ) {
			return '';
		}
		wp_enqueue_script_module( self::MODULE, plugins_url( 'assets/ui/portal-width.js', ROOSTER_LMS_FILE ), array(), Assets::ver( 'portal-width.js' ) );
		$label = __( 'Full width', 'rooster-lms' );
		return '<button type="button" class="rooster-lms-org-portal__width" data-rl-portal-width data-rl-rest="' . esc_url( rest_url( 'rooster-lms/v1/me/layout' ) ) . '" data-rl-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '" aria-pressed="' . ( self::of( $user_id )['full'] ? 'true' : 'false' ) . '" title="' . esc_attr( $label ) . '">'
			. '<svg class="rooster-lms-org-portal__width-on" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3M3 16v3a2 2 0 0 0 2 2h3m8 0h3a2 2 0 0 0 2-2v-3" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>'
			. '<svg class="rooster-lms-org-portal__width-off" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M8 3v3a2 2 0 0 1-2 2H3m18 0h-3a2 2 0 0 1-2-2V3M3 16h3a2 2 0 0 1 2 2v3m8 0v-3a2 2 0 0 1 2-2h3" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>'
			. '<span class="screen-reader-text">' . esc_html( $label ) . '</span></button>';
	}
}
