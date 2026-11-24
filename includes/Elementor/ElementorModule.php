<?php

namespace RoosterLMS\Elementor;

use RoosterLMS\Blocks\BlockRegistry;

defined( 'ABSPATH' ) || exit;

final class ElementorModule {

	public const NO_WIDGET = array( 'question', 'stimulus', 'account-menu' );

	public const ICONS = array(
		'breadcrumbs'             => 'eicon-navigation-horizontal',
		'category-grid'           => 'eicon-gallery-grid',
		'category-list'           => 'eicon-bullet-list',
		'certificate-verify'      => 'eicon-check-circle',
		'course-grid'             => 'eicon-posts-grid',
		'course-outline'          => 'eicon-toggle',
		'enrol-button'            => 'eicon-button',
		'grading-queue'           => 'eicon-check',
		'mark-complete'           => 'eicon-check-circle-o',
		'my-certificates'         => 'eicon-document-file',
		'my-courses'              => 'eicon-library-open',
		'progress-bar'            => 'eicon-skill-bar',
		'quiz'                    => 'eicon-form-horizontal',
		'org-portal'              => 'eicon-tabs',
		'org-dashboard'           => 'eicon-dashboard',
		'org-members'             => 'eicon-person',
		'org-progress'            => 'eicon-table',
		'org-quiz-results'        => 'eicon-table',
		'org-catalogue'           => 'eicon-folder',
		'org-matrix'              => 'eicon-table',
		'org-enroller'            => 'eicon-user-preferences',
		'org-job-roles'           => 'eicon-tags',
		'org-locations'           => 'eicon-map-pin',
		'org-structure'           => 'eicon-sitemap',
		'org-branding'            => 'eicon-paint-brush',
		'org-registration-fields' => 'eicon-form-horizontal',
		'org-assessments'         => 'eicon-countdown',
		'feedback'                => 'eicon-rating',
		'live-session'            => 'eicon-video-camera',
		'live-sessions'           => 'eicon-calendar',
		'persons'                 => 'eicon-person',
		'person-groups'           => 'eicon-users',
		'person'                  => 'eicon-user-circle-o',
		'course-header'           => 'eicon-info-box',
		'course-intro'            => 'eicon-youtube',
		'course-points'           => 'eicon-bullet-list',
		'course-text'             => 'eicon-text',
		'course-files'            => 'eicon-download-button',
		'faq'                     => 'eicon-accordion',
		'course-reviews'          => 'eicon-rating',
		'course-coming-soon'      => 'eicon-countdown',
		'my-points'               => 'eicon-number-field',
		'points-leaderboard'      => 'eicon-table',
		'catalogue-masthead'      => 'eicon-header',
		'learning-path'           => 'eicon-flow',
		'continue-learning'       => 'eicon-arrow-right',
		'certificate-preview'     => 'eicon-document-file',
		'enrol-form'              => 'eicon-form-horizontal',
	);

	public const TABLE_BLOCKS = array( 'org-members', 'org-progress', 'org-quiz-results', 'org-catalogue', 'org-dashboard', 'org-locations', 'org-structure', 'org-matrix', 'my-certificates', 'grading-queue', 'org-portal', 'org-assessments', 'my-points', 'points-leaderboard' );

	public const RENDERERS = array( 'course-field', 'course-search', 'account-links', 'menu' );

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'init', array( self::class, 'factory' ) );
		if ( did_action( 'elementor/loaded' ) ) {
			$this->boot();
			return;
		}
		add_action( 'elementor/loaded', array( $this, 'boot' ) );
	}

	public function boot(): void {
		add_action( 'elementor/widgets/register', array( $this, 'widgets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'import_map' ), 20 );
	}

	public static function factory(): void {
		if ( ! function_exists( 'rooster_blocks_elementor' ) ) {
			return;
		}
		$blocks = array();
		foreach ( self::blocks() as $name ) {
			$blocks[ 'rooster-lms/' . $name ] = array( 'eicon' => self::ICONS[ $name ] ?? '' );
		}
		rooster_blocks_elementor()?->register( 'rooster-lms', __( 'Rooster LMS', 'rooster-lms' ), $blocks, ControlMap::rules() );
	}

	public function import_map(): void {
		if ( ! is_singular() || ! function_exists( 'rooster_blocks_load' ) || '' === rooster_blocks_load() ) {
			return;
		}
		$names = array();
		foreach ( array_merge( self::blocks(), self::RENDERERS ) as $name ) {
			$names[] = 'rooster-lms/' . $name;
		}
		if ( \Rooster\Blocks\Elementor\Factory::post_has( (int) get_queried_object_id(), $names ) ) {
			wp_enqueue_script_module( \RoosterLMS\UI\Assets::ROUTER );
		}
	}

	public static function blocks(): array {
		$blocks = apply_filters( 'rooster_lms_elementor_blocks', array_values( array_diff( array_keys( BlockRegistry::BLOCKS ), self::NO_WIDGET ) ) );
		$blocks = array_filter( is_array( $blocks ) ? $blocks : array(), static fn( $name ): bool => is_string( $name ) && 1 === preg_match( '/^[a-z0-9-]+$/', $name ) );
		return array_values( array_diff( array_unique( $blocks ), self::NO_WIDGET ) );
	}

	public function widgets( $manager ): void {
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'register' ) || ! class_exists( '\\Elementor\\Widget_Base' ) ) {
			return;
		}
		foreach ( array_keys( RendererWidget::KINDS ) as $kind ) {
			$manager->register( new RendererWidget( array(), array( 'rooster_widget' => $kind ) ) );
		}
	}
}
