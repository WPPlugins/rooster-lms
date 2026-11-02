<?php

namespace RoosterLMS\CourseBuilder\Portal;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Content\Course;
use RoosterLMS\CourseBuilder\Access;
use RoosterLMS\CourseBuilder\Boot;
use RoosterLMS\CourseBuilder\Script;
use RoosterLMS\CourseBuilder\Tabs;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\AdminGuard;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PortalMount {

	public const SURFACE = 'portal';

	public const CONTENT_EDITOR_HOOK = 'rooster_lms.courseBuilder.portalContentEditor';

	private static int $booted = 0;

	public static function reset(): void {
		self::$booted = 0;
		StyleShield::reset();
	}

	public static function booted(): int {
		return self::$booted;
	}

	public static function enqueue_early(): void {
		if ( ! Teaching::requested() || ! is_page() ) {
			return;
		}
		$route = Teaching::route();
		$user  = get_current_user_id();
		if ( $route['course'] <= 0 || $user <= 0 ) {
			return;
		}
		$course = Access::course( $route['course'], $user );
		if ( null !== $course ) {
			self::enqueue( $course, $route['tab'], $user );
		}
	}

	public static function enqueue( Course $course, string $tab, int $user ): bool {
		if ( self::$booted === $course->id ) {
			return true;
		}
		Assets::enqueue_styles();
		if ( '' === Script::register() ) {
			return false;
		}
		Assets::enqueue_select();
		wp_enqueue_media();
		wp_enqueue_script( Script::HANDLE );
		if ( wp_style_is( Script::HANDLE, 'registered' ) ) {
			wp_enqueue_style( Script::HANDLE );
			StyleShield::activate();
		}
		$lesson = Request::int( 'lesson' );
		$boot   = self::boot( $course, $lesson > 0 ? 'curriculum' : $tab, Request::text( 'lang', 20 ), $user );
		if ( \RoosterLMS\CourseBuilder\PortalEditor::prepare() ) {
			$boot['portal']['content_editor'] = 'portal';
		}
		Script::boot( $boot + array( 'lesson' => $lesson ) );
		self::$booted = $course->id;
		return true;
	}

	public static function boot( Course $course, string $tab, string $lang, int $user ): array {
		$boot    = Boot::build( $course, $tab, $lang, $user, self::SURFACE );
		$guarded = AdminGuard::is_guarded( $user );
		$links   = is_array( $boot['links'] ?? null ) ? $boot['links'] : array();
		$links['builder']        = Teaching::course_url( $course->id );
		$links['teaching']       = Teaching::list_url();
		$links['courses']        = $guarded ? Teaching::list_url() : (string) ( $links['courses'] ?? '' );
		$links['course_pattern'] = Teaching::url( 'courses/' . Teaching::COURSE_PLACEHOLDER );
		$boot['links']           = $links;
		$boot['route']           = array( 'pattern' => Teaching::course_url( $course->id, Teaching::TAB_PLACEHOLDER ) );
		$boot['portal']          = array(
			'content_editor' => $guarded ? 'none' : 'link',
			'content_hook'   => self::CONTENT_EDITOR_HOOK,
			'admin'          => ! $guarded,
		);
		if ( $guarded && is_array( $boot['course'] ?? null ) ) {
			$boot['course']['edit_url'] = '';
		}
		return $boot;
	}

	public static function render( AccountViewer $viewer, int $course_id, string $tab ): string {
		$back     = '<p class="rooster-lms-teaching__back"><a href="' . esc_url( Teaching::list_url() ) . '">' . esc_html__( 'My courses', 'rooster-lms' ) . '</a></p>';
		$decision = Access::check( $course_id, $viewer->id() );
		$course   = Access::OK === $decision ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course ) {
			return $back . Ui::notice( __( 'This course does not exist, or you may not edit it.', 'rooster-lms' ), 'warning' );
		}
		$tab = '' !== Tabs::canonical( $tab ) ? Tabs::canonical( $tab ) : Tabs::DEFAULT_TAB;
		if ( ! self::enqueue( $course, $tab, $viewer->id() ) ) {
			return $back . Ui::notice( __( 'The Designer is not built on this site.', 'rooster-lms' ), 'warning' );
		}
		$fallback = '<div class="rl-cb-skeleton" aria-hidden="true"><span class="rl-cb-skeleton__bar"></span><span class="rl-cb-skeleton__tabs"></span><span class="rl-cb-skeleton__body"></span></div>'
			. '<noscript><p>' . esc_html__( 'The Designer needs JavaScript.', 'rooster-lms' ) . '</p></noscript>';
		$mount    = Script::mount_html( $course->id, $tab, $fallback );
		$mount = preg_replace( '/^<div class="' . preg_quote( Script::MOUNT_CLASS, '/' ) . '"/', '<div class="' . esc_attr( Script::MOUNT_CLASS . ' ' . Script::MOUNT_CLASS . '--portal' ) . '" data-surface="' . esc_attr( self::SURFACE ) . '"', $mount, 1 );
		return $back . (string) $mount;
	}
}
