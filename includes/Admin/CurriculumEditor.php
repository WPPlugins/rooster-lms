<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CurriculumEditor {

	public const HANDLE = 'rooster-lms-curriculum';

	public function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		if ( null === $screen || 'post' !== $screen->base || ! $post instanceof \WP_Post || PostTypes::COURSE !== $post->post_type || PostTypes::COURSE !== $screen->post_type
			|| ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$dir  = CategoryTreePage::build_dir();
		$root = untrailingslashit( wp_normalize_path( ROOSTER_LMS_DIR ) );
		if ( '' === $dir || ! str_starts_with( $dir . '/', $root . '/' ) || ! is_readable( $dir . '/curriculum.js' ) || ! is_readable( $dir . '/curriculum.asset.php' ) ) {
			return;
		}
		$meta    = include $dir . '/curriculum.asset.php';
		$meta    = is_array( $meta ) ? $meta : array();
		$version = is_string( $meta['version'] ?? null ) ? $meta['version'] : ROOSTER_LMS_VERSION;
		$url     = plugins_url( ltrim( substr( $dir, strlen( $root ) ), '/' ) . '/', ROOSTER_LMS_FILE );
		wp_enqueue_script( self::HANDLE, $url . 'curriculum.js', array_values( array_filter( (array) ( $meta['dependencies'] ?? array() ), 'is_string' ) ), $version, array( 'in_footer' => true ) );
		if ( is_readable( $dir . '/curriculum.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'curriculum.css', array( 'wp-components' ), $version );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
		wp_set_script_translations( self::HANDLE, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		wp_add_inline_script( self::HANDLE, 'window.roosterLmsCurriculum = ' . wp_json_encode( self::settings( (int) $post->ID ) ) . ';', 'before' );
	}

	public static function settings( int $post_id ): array {
		$lesson = get_post_type_object( PostTypes::LESSON );
		$quiz   = get_post_type_object( PostTypes::QUIZ );
		$can    = static function ( ?\WP_Post_Type $type ): bool {
			$cap = null === $type ? '' : (string) ( $type->cap->create_posts ?? $type->cap->edit_posts );
			return '' !== $cap && current_user_can( $cap ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the lesson or quiz post type's create capability.
		};
		return array(
			'courseId'         => Services::course_repo()->id_for_post( $post_id ),
			'postId'           => $post_id,
			'lessonRestBase'   => null === $lesson ? PostTypes::LESSON : (string) ( is_string( $lesson->rest_base ) && '' !== $lesson->rest_base ? $lesson->rest_base : $lesson->name ),
			'quizRestBase'     => null === $quiz ? PostTypes::QUIZ : (string) ( is_string( $quiz->rest_base ) && '' !== $quiz->rest_base ? $quiz->rest_base : $quiz->name ),
			'canCreateLessons' => $can( $lesson ),
			'canCreateQuizzes' => $can( $quiz ),
			'picker'           => \RoosterLMS\CourseBuilder\Lessons\Kinds::picker( get_current_user_id(), false ),
			'textLang'         => NameFields::edits_stored() ? '' : NameFields::language(),
		);
	}
}
