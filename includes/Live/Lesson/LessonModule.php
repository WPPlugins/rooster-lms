<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\LiveContent;

defined( 'ABSPATH' ) || exit;

final class LessonModule {

	public const BLOCK = 'live-lesson';

	public const SHORTCODE = 'rooster_lms_live_lesson';

	public function register(): void {
		add_action( 'init', array( self::class, 'blocks' ), 20 );
		add_action( 'init', array( self::class, 'replace_content_filter' ), 99 );
		add_filter( 'rooster_lms_elementor_blocks', array( self::class, 'elementor' ), 10, 1 );
	}

	public static function blocks(): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'rooster-lms/' . RosterBlock::NAME ) ) {
			register_block_type(
				'rooster-lms/' . RosterBlock::NAME,
				array(
					'render_callback' => array( RosterBlock::class, 'render' ),
					'attributes'      => array(
						'orgId' => array(
							'type'    => 'number',
							'default' => 0,
						),
					),
					'style_handles'   => array( 'rooster-lms-ui' ),
				)
			);
		}
	}

	public static function elementor( $blocks ) {
		if ( is_array( $blocks ) && ! in_array( self::BLOCK, $blocks, true ) ) {
			$blocks[] = self::BLOCK;
		}
		return $blocks;
	}

	public static function replace_content_filter(): void {
		if ( false !== has_filter( 'the_content', array( LiveContent::class, 'content' ) ) ) {
			remove_filter( 'the_content', array( LiveContent::class, 'content' ), 8 );
		}
		if ( false === has_filter( 'the_content', array( self::class, 'content' ) ) ) {
			add_filter( 'the_content', array( self::class, 'content' ), 8, 1 );
		}
	}

	public static function content( $content ) {
		if ( ! is_string( $content ) ) {
			return $content;
		}
		if ( has_block( 'rooster-lms/' . self::BLOCK, $content ) || has_shortcode( $content, self::SHORTCODE ) ) {
			return $content;
		}
		$out = LiveContent::content( $content );
		if ( ! is_string( $out ) || $out === $content || ! str_starts_with( $out, $content ) ) {
			return $out;
		}
		return $content . ( BlockRegistry::is_registered( self::BLOCK )
			? "\n<!-- wp:rooster-lms/" . self::BLOCK . " /-->\n"
			: LessonView::render( array() ) );
	}
}
