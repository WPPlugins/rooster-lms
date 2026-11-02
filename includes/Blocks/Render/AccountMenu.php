<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Elementor\AccountLinks;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class AccountMenu {

	public static function attributes( array $attributes ): array {
		return array(
			'showButtonText' => ! isset( $attributes['showButtonText'] ) || (bool) $attributes['showButtonText'],
			'loginLabel'     => isset( $attributes['loginLabel'] ) && is_string( $attributes['loginLabel'] ) ? sanitize_text_field( $attributes['loginLabel'] ) : '',
		);
	}

	public static function render( array $attributes = array(), string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		Assets::enqueue_front();
		Assets::enqueue_front_part( 'account' );
		return '<div ' . Markup::wrapper( 'account-menu', $block ) . '>' . AccountLinks::render(
			array(
				'mode'           => 'icon',
				'showButtonText' => $attributes['showButtonText'],
				'loginLabel'     => $attributes['loginLabel'],
				'action'         => true,
			)
		) . '</div>';
	}

	public static function header_action( $content, $block ) {
		unset( $block );
		if ( ! is_string( $content ) || ! str_contains( $content, 'rooster-lms-account__caret' ) || ! str_contains( $content, 'rooster-action--account' ) ) {
			return $content;
		}
		return str_replace( '<span class="rooster-lms-account__caret" aria-hidden="true"></span>', '', $content );
	}
}
