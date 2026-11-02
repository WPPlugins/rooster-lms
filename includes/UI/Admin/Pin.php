<?php

namespace RoosterLMS\UI\Admin;

use RoosterLMS\Admin\Home\Chrome;

defined( 'ABSPATH' ) || exit;

final class Pin {

	public const KINDS = array( 'page', 'card', 'tab' );

	public static function button_html( string $kind, string $id, string $describedby ): string {
		unset( $kind, $describedby );
		if ( '' === $id || ! Chrome::is_ours() || ! function_exists( 'rooster_admin_pin_button' ) || ! class_exists( '\Rooster\Admin\Adapters\RoosterLms' ) ) {
			return '';
		}
		return rooster_admin_pin_button( \Rooster\Admin\Adapters\RoosterLms::id_of( $id ) );
	}

	public static function labels( string $kind ): array {
		return match ( $kind ) {
			'page' => array( __( 'Pin this page', 'rooster-lms' ), __( 'Unpin this page', 'rooster-lms' ) ),
			'tab' => array( __( 'Pin this tab', 'rooster-lms' ), __( 'Unpin this tab', 'rooster-lms' ) ),
			default => array( __( 'Pin this card', 'rooster-lms' ), __( 'Unpin this card', 'rooster-lms' ) ),
		};
	}
}
