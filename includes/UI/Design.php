<?php

namespace RoosterLMS\UI;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;

defined( 'ABSPATH' ) || exit;

final class Design {

	public const KINDS = array( 'courses', 'course', 'lesson', 'events', 'account' );

	public const DESIGNS = array( 'prospectus' );

	public const SHEETS = array(
		'account-page'       => true,
		'breadcrumbs'        => true,
		'catalogue-masthead' => true,
		'continue-learning'  => true,
		'course-details'     => true,
		'course-grid'        => true,
		'course-header'      => true,
		'course-outline'     => true,
		'enrol-button'       => true,
		'events'             => true,
		'learning-path'      => true,
		'lesson-media'       => true,
		'live-sessions'      => true,
		'mark-complete'      => true,
		'my-certificates'    => true,
		'my-courses'         => true,
		'persons'            => true,
		'progress-bar'       => true,
	);

	public const HOME = array(
		'account-page'       => 'account',
		'catalogue-masthead' => 'courses',
		'continue-learning'  => 'courses',
		'events'             => 'events',
		'learning-path'      => 'courses',
		'live-sessions'      => 'account',
		'my-certificates'    => 'account',
		'my-courses'         => 'account',
	);

	public const TEMPLATES = array(
		'archive-rooster_course'           => 'courses',
		'taxonomy-rooster_course_category' => 'courses',
		'single-rooster_course'            => 'course',
		'single-rooster_lesson'            => 'lesson',
		'single-rooster_quiz'              => 'lesson',
	);

	private const PAGE_BLOCKS = array(
		'rooster-lms/account'         => 'account',
		'rooster-lms/my-courses'      => 'account',
		'rooster-lms/my-certificates' => 'account',
		'rooster-lms/events'          => 'events',
	);

	private const OUR_PAGES = array(
		'course-grid' => true,
	);

	private static ?string $kind = null;

	public static function of( string $kind ): string {
		if ( '' === $kind || ! function_exists( 'rooster_design' ) || ! in_array( $kind, self::KINDS, true ) ) {
			return '';
		}
		$design = rooster_design( $kind );
		return is_string( $design ) && in_array( $design, self::DESIGNS, true ) ? $design : '';
	}

	public static function page_kind(): string {
		if ( null !== self::$kind ) {
			return self::$kind;
		}
		$kind = '';
		if ( is_post_type_archive( PostTypes::COURSE ) || is_tax( Taxonomies::COURSE_CATEGORY ) ) {
			$kind = 'courses';
		} elseif ( is_singular( PostTypes::COURSE ) ) {
			$kind = 'course';
		} elseif ( is_singular( array( PostTypes::LESSON, PostTypes::QUIZ ) ) ) {
			$kind = 'lesson';
		} elseif ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof \WP_Post && '' !== $post->post_content ) {
				foreach ( self::PAGE_BLOCKS as $name => $block_kind ) {
					if ( has_block( $name, $post ) ) {
						$kind = $block_kind;
						break;
					}
				}
			}
		}
		if ( did_action( 'wp' ) ) {
			self::$kind = $kind;
		}
		return $kind;
	}

	public static function block( string $name ): string {
		$kind = self::page_kind();
		if ( isset( self::OUR_PAGES[ $name ] ) ) {
			return in_array( $kind, self::TEMPLATES, true ) ? self::of( $kind ) : '';
		}
		return self::of( '' !== $kind ? $kind : ( self::HOME[ $name ] ?? '' ) );
	}

	public static function decorate( string $name, array $extra ): array {
		if ( ! isset( self::SHEETS[ $name ] ) ) {
			return $extra;
		}
		$design = self::block( $name );
		if ( '' === $design ) {
			return $extra;
		}
		self::enqueue( $design, $name );
		$extra['class'] = trim( ( isset( $extra['class'] ) ? (string) $extra['class'] : '' ) . ' is-design-' . $design );
		return $extra;
	}

	public static function handle( string $design, string $name ): string {
		return 'rooster-lms-' . $design . '-' . $name;
	}

	public static function enqueue( string $design, string $name ): void {
		if ( ! in_array( $design, self::DESIGNS, true ) || ! isset( self::SHEETS[ $name ] ) ) {
			return;
		}
		$handle = self::handle( $design, $name );
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			$rel  = 'assets/ui/' . $design . '/' . $name . '.css';
			$own  = generate_block_asset_handle( 'rooster-lms/' . $name, 'style' );
			$deps = wp_style_is( $own, 'registered' ) ? array( $own ) : array();
			wp_register_style( $handle, plugins_url( $rel, ROOSTER_LMS_FILE ), $deps, Assets::ver( $design . '/' . $name . '.css' ) );
			$file = ROOSTER_LMS_DIR . Assets::min( $rel );
			if ( is_readable( $file ) ) {
				wp_style_add_data( $handle, 'path', $file );
			}
		}
		wp_enqueue_style( $handle );
	}

	public static function template( string $name ): string {
		return self::of( self::TEMPLATES[ $name ] ?? '' );
	}

	public static function reset(): void {
		self::$kind = null;
	}
}
