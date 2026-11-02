<?php

namespace RoosterLMS\MA;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Learn\AssignmentView;
use RoosterLMS\Learn\CompletionGuard;
use RoosterLMS\Learn\Front;
use RoosterLMS\Learn\LessonExtras;
use RoosterLMS\Learn\MediaPlayer;
use RoosterLMS\Learn\QaView;
use RoosterLMS\Learn\ReviewForm;
use RoosterLMS\OnlineTests\OnlineTestView;

defined( 'ABSPATH' ) || exit;

final class MapModule {

	public const BLOCKS = array(
		MediaPlayer::NAME    => MediaPlayer::class,
		QaView::NAME         => QaView::class,
		ReviewForm::NAME     => ReviewForm::class,
		AssignmentView::NAME => AssignmentView::class,
		OnlineTestView::NAME => OnlineTestView::class,
	);

	public const SHORTCODES = array(
		MediaPlayer::SHORTCODE    => array( MediaPlayer::NAME, array( 'lesson' => 'lessonPost' ) ),
		QaView::SHORTCODE         => array( QaView::NAME, array( 'lesson' => 'lessonPost' ) ),
		ReviewForm::SHORTCODE     => array( ReviewForm::NAME, array( 'course' => 'coursePost' ) ),
		AssignmentView::SHORTCODE => array( AssignmentView::NAME, array( 'lesson' => 'lessonPost' ) ),
		OnlineTestView::SHORTCODE => array( OnlineTestView::NAME, array( 'quiz' => 'quizPost' ) ),
	);

	public function register(): void {
		if ( false !== has_filter( 'the_content', array( LessonExtras::class, 'content' ) ) ) {
			return;
		}
		add_action( 'init', array( self::class, 'register_blocks' ), 20 );
		add_action( 'init', array( self::class, 'add_shortcodes' ) );
		add_filter( 'rooster_lms_elementor_blocks', array( self::class, 'elementor_blocks' ) );
		add_filter( 'the_content', array( LessonExtras::class, 'content' ), 8, 1 );
		add_filter( 'render_block_rooster-lms/mark-complete', array( CompletionGuard::class, 'filter' ), 10, 3 );
		add_filter( 'rooster_lms_account_sections', array( ReviewForm::class, 'account' ) );
		add_filter( 'mime_types', array( self::class, 'mime_types' ) );
		add_action( 'rooster_lms_media_changed', array( LessonExtras::class, 'media_changed' ), 10, 4 );
		add_filter( 'rooster_lms_intro_player', array( MediaPlayer::class, 'intro' ), 10, 3 );
		add_filter( 'rooster/defer/is_deferred', array( QaView::class, 'deferred' ), 10, 2 );
	}

	public static function mime_types( $types ) {
		if ( is_array( $types ) && ! isset( $types['weba'] ) ) {
			$types['weba'] = 'audio/webm';
		}
		return $types;
	}

	public static function register_blocks(): void {
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( self::BLOCKS as $name => $class ) {
			$dir = BlockRegistry::build_dir() . $name;
			if ( ! is_file( $dir . '/block.json' ) || $registry->is_registered( 'rooster-lms/' . $name ) ) {
				continue;
			}
			$type = register_block_type( $dir, array( 'render_callback' => array( $class, 'render' ) ) );
			if ( false === $type ) {
				continue;
			}
			Front::remember( $name, array_values( array_map( 'strval', (array) $type->view_script_handles ) ), array_values( array_map( 'strval', (array) $type->style_handles ) ) );
			$type->view_script_handles = array();
			$handle                    = generate_block_asset_handle( 'rooster-lms/' . $name, 'editorScript' );
			if ( wp_script_is( $handle, 'registered' ) ) {
				wp_set_script_translations( $handle, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
			}
			foreach ( Front::handles( $name ) as $view ) {
				wp_set_script_translations( $view, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
			}
		}
	}

	public static function add_shortcodes(): void {
		foreach ( array_keys( self::SHORTCODES ) as $tag ) {
			add_shortcode( $tag, array( self::class, 'shortcode' ) );
		}
	}

	public static function shortcode( $atts = array(), $content = '', $tag = '' ): string {
		unset( $content );
		$spec = self::SHORTCODES[ (string) $tag ] ?? null;
		if ( null === $spec ) {
			return '';
		}
		$atts  = is_array( $atts ) ? $atts : array();
		$attrs = array();
		foreach ( $spec[1] as $key => $attr ) {
			if ( isset( $atts[ $key ] ) && is_scalar( $atts[ $key ] ) ) {
				$attrs[ $attr ] = max( 0, (int) $atts[ $key ] );
			}
		}
		if ( BlockRegistry::is_registered( $spec[0] ) ) {
			return render_block(
				array(
					'blockName'    => 'rooster-lms/' . $spec[0],
					'attrs'        => $attrs,
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				)
			);
		}
		return (string) call_user_func( array( self::BLOCKS[ $spec[0] ], 'render' ), $attrs );
	}

	public static function elementor_blocks( $blocks ) {
		if ( is_array( $blocks ) ) {
			foreach ( array_keys( self::BLOCKS ) as $name ) {
				$blocks[] = $name;
			}
		}
		return $blocks;
	}
}
