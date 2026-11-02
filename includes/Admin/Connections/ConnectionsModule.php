<?php

namespace RoosterLMS\Admin\Connections;

use RoosterLMS\Content\PostTypes;

defined( 'ABSPATH' ) || exit;

final class ConnectionsModule {

	public const STYLE = 'rooster-lms-connections';

	public const ANCHOR_SCRIPT  = 'rooster-lms-editor-anchor';
	public const REFRESH_SCRIPT = 'rooster-lms-connections';

	private const POST_TYPES = array( PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ, PostTypes::CERTIFICATE_TPL );

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		( new CourseConnectionsBox() )->register();
		( new CertificateTemplateCoursesBox() )->register();
		( new CertificateDesignBox() )->register();
		( new LessonLiveBox() )->register();
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor' ) );
	}

	public static function register_anchor_script(): void {
		if ( ! wp_script_is( self::ANCHOR_SCRIPT, 'registered' ) ) {
			wp_register_script( self::ANCHOR_SCRIPT, plugins_url( 'assets/admin/editor-anchor.js', ROOSTER_LMS_FILE ), array( 'wp-data', 'wp-dom-ready', 'wp-preferences' ), ROOSTER_LMS_VERSION, array( 'in_footer' => true ) );
		}
	}

	public function enqueue_editor(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || 'post' !== $screen->base || ! in_array( $screen->post_type, self::POST_TYPES, true ) ) {
			return;
		}
		self::register_anchor_script();
		wp_enqueue_script( self::ANCHOR_SCRIPT );
		$boxes = array_values(
			array_filter(
				array(
					PostTypes::COURSE === $screen->post_type ? CourseConnectionsBox::ID : '',
					PostTypes::CERTIFICATE_TPL === $screen->post_type ? CertificateTemplateCoursesBox::ID : '',
				)
			)
		);
		if ( array() === $boxes ) {
			return;
		}
		wp_enqueue_script( self::REFRESH_SCRIPT, plugins_url( 'assets/admin/connections.js', ROOSTER_LMS_FILE ), array( 'wp-data', 'wp-editor', 'wp-edit-post' ), ROOSTER_LMS_VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script(
			self::REFRESH_SCRIPT,
			'window.roosterLmsConnections = ' . wp_json_encode(
				array(
					'boxes' => $boxes,
					'arg'   => BoxResult::REFRESH_ARG,
				)
			) . ';',
			'before'
		);
	}

	public function enqueue( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( null === $screen || ! in_array( $screen->post_type, self::POST_TYPES, true ) ) {
			return;
		}
		\RoosterLMS\UI\Assets::enqueue_admin();
		wp_enqueue_style( self::STYLE, plugins_url( 'assets/admin/connections.css', ROOSTER_LMS_FILE ), array( \RoosterLMS\UI\Assets::UI ), ROOSTER_LMS_VERSION );
	}
}
