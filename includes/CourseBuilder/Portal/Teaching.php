<?php

namespace RoosterLMS\CourseBuilder\Portal;

use RoosterLMS\Account\AccountMode;
use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\Section;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\CourseBuilder\Access;
use RoosterLMS\CourseBuilder\Tabs;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class Teaching {

	public const SLUG = 'teaching';

	public const QUERY_VAR = 'rooster_lms_teaching';

	public const NEW_FIELD = 'rooster_lms_teaching_new';

	public const NONCE = 'rooster_lms_teaching_new';

	public const TAB_PLACEHOLDER = '__tab__';

	public const COURSE_PLACEHOLDER = '__course__';

	public const ORDER = 18;

	private static bool $registered = false;

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'init', array( self::class, 'add_endpoint' ), 4 );
		add_filter( 'rooster_lms_account_sections', array( self::class, 'sections' ) );
		add_action( 'template_redirect', array( self::class, 'create_course' ), 4 );
		add_action( 'wp_enqueue_scripts', array( PortalMount::class, 'enqueue_early' ), 20 );
	}

	public static function add_endpoint(): void {
		add_rewrite_endpoint( self::SLUG, EP_PAGES, self::QUERY_VAR );
	}

	public static function sections( $sections ) {
		if ( ! is_array( $sections ) ) {
			return $sections;
		}
		$render     = static fn( AccountViewer $v ): string => self::render( $v );
		$sections[] = new Section( self::SLUG, __( 'Teaching', 'rooster-lms' ), 'main', 'staff', self::ORDER, static fn( AccountViewer $v ): bool => self::teaches( $v ), $render, null, 'pencil' );
		$sections[] = new Section( self::SLUG, __( 'Teaching', 'rooster-lms' ), 'main', 'learner', self::ORDER, static fn( AccountViewer $v ): bool => self::teaches( $v ) && ! $v->is_staff(), $render, null, 'pencil' );
		return $sections;
	}

	public static function teaches( AccountViewer $viewer ): bool {
		return array() !== $viewer->staff_courses || $viewer->can( Access::PAGE_CAP );
	}

	public static function can_create( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, InstructorCaps::CREATE_COURSES ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's create_posts capability.
	}

	public static function requested(): bool {
		global $wp;
		if ( $wp instanceof \WP && isset( $wp->query_vars[ self::QUERY_VAR ] ) ) {
			return true;
		}
		return \RoosterLMS\Blocks\Request::has( self::QUERY_VAR );
	}

	public static function route(): array {
		$out = array(
			'course' => 0,
			'tab'    => '',
		);
		if ( ! self::requested() ) {
			return $out;
		}
		return self::parse( self::raw() );
	}

	public static function parse( string $value ): array {
		$out = array(
			'course' => 0,
			'tab'    => '',
		);
		if ( 1 === preg_match( '#^courses/(\d{1,19})(?:/([a-z][a-z0-9_-]{0,31}))?/?$#', trim( $value, '/' ) . '/', $m ) ) {
			$out['course'] = (int) $m[1];
			$tab           = (string) ( $m[2] ?? '' );
			$out['tab']    = Tabs::canonical( $tab );
		}
		return $out;
	}

	private static function raw(): string {
		global $wp;
		if ( $wp instanceof \WP && isset( $wp->query_vars[ self::QUERY_VAR ] ) ) {
			$value = $wp->query_vars[ self::QUERY_VAR ];
		} else {
			$value = \RoosterLMS\Blocks\Request::text( self::QUERY_VAR, 80 );
		}
		return is_scalar( $value ) ? substr( sanitize_text_field( (string) $value ), 0, 80 ) : '';
	}

	public static function prepare( AccountViewer $viewer, bool $mode_asked ): string {
		if ( ! self::requested() ) {
			return '';
		}
		if ( ! $mode_asked && $viewer->is_staff() ) {
			AccountViewer::request_mode( AccountMode::STAFF );
		}
		return self::SLUG;
	}

	public static function render( AccountViewer $viewer ): string {
		$route = self::route();
		if ( $route['course'] > 0 ) {
			return PortalMount::render( $viewer, $route['course'], $route['tab'] );
		}
		return TeachingList::render( $viewer );
	}

	public static function url( string $path = '' ): string {
		$base = AccountUrls::page_url();
		if ( '' === $base && is_page() ) {
			$link = get_permalink( (int) get_queried_object_id() );
			$base = is_string( $link ) ? $link : '';
		}
		if ( '' === $base ) {
			return '';
		}
		$path = trim( $path, '/' );
		if ( $GLOBALS['wp_rewrite'] instanceof \WP_Rewrite && $GLOBALS['wp_rewrite']->using_permalinks() && ! str_contains( $base, '?' ) ) {
			return user_trailingslashit( trailingslashit( $base ) . self::SLUG . ( '' !== $path ? '/' . $path : '' ) );
		}
		return add_query_arg( self::QUERY_VAR, $path, $base );
	}

	public static function list_url(): string {
		return self::url();
	}

	public static function course_url( int $course_id, string $tab = '' ): string {
		return self::url( 'courses/' . $course_id . ( '' !== $tab ? '/' . $tab : '' ) );
	}

	public static function create_course(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' !== $method || ! self::requested() ) {
			return;
		}
		$user = get_current_user_id();
		if ( ! \RoosterLMS\Admin\Request::posted_nonce_valid( '_wpnonce', self::NONCE ) || ! \RoosterLMS\Admin\Request::posted_has( self::NEW_FIELD ) || ! self::can_create( $user ) ) {
			return;
		}
		$title     = \RoosterLMS\Admin\Request::posted_text( 'title', 200 );
		$course_id = self::new_course( $title, $user );
		if ( $course_id <= 0 ) {
			return;
		}
		$url = self::course_url( $course_id );
		if ( '' !== $url && wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ), 303 ) ) {
			exit;
		}
	}

	public static function new_course( string $title, int $user ): int {
		$title   = trim( $title );
		$title   = '' !== $title ? mb_substr( $title, 0, 200 ) : __( 'New course', 'rooster-lms' );
		$post_id = (int) Switcher::with(
			Names::default_language(),
			static fn() => wp_insert_post(
				array(
					'post_type'   => PostTypes::COURSE,
					'post_title'  => $title,
					'post_status' => 'draft',
					'post_author' => $user,
				),
				false,
				true
			),
			false
		);
		return $post_id > 0 ? Services::courses()->ensure_course_for_post( $post_id ) : 0;
	}
}
