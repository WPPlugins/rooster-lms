<?php

namespace RoosterLMS\Blocks\Render;

defined( 'ABSPATH' ) || exit;

final class Stimulus {

	public static function render( array $attributes = array(), string $content = '', ?\WP_Block $block = null ): string {
		unset( $attributes, $content, $block );
		return '';
	}
}
