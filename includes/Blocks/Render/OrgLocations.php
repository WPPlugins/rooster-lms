<?php

namespace RoosterLMS\Blocks\Render;

defined( 'ABSPATH' ) || exit;

final class OrgLocations {

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		return OrgStructure::render( $attributes, $content, $block );
	}
}
