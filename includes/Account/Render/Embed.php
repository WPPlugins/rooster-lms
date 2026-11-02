<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Blocks\BlockRegistry;

defined( 'ABSPATH' ) || exit;

final class Embed {

	public static function block( string $name, array $attrs = array() ): string {
		if ( BlockRegistry::is_registered( $name ) ) {
			return render_block(
				array(
					'blockName'    => 'rooster-lms/' . $name,
					'attrs'        => $attrs,
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				)
			);
		}
		$class = BlockRegistry::BLOCKS[ $name ] ?? '';
		return '' === $class ? '' : (string) $class::render( $attrs );
	}
}
