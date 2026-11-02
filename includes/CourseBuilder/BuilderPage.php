<?php

namespace RoosterLMS\CourseBuilder;

use RoosterLMS\Admin\Request;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class BuilderPage {

	public const SLUG = 'rooster-lms-course';

	public const PAGE = 'course_builder';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		NewItem::register();
	}

	public static function body_class( $classes ): string {
		$classes = (string) $classes;
		if ( self::SLUG !== (string) ( $GLOBALS['plugin_page'] ?? '' ) || true !== \RoosterLMS\Core\Settings::get( EditorSettings::FOLD ) ) {
			return $classes;
		}
		return preg_match( '/(^|\s)folded(\s|$)/', $classes ) ? $classes . ' rooster-lms-designer-folded' : $classes . ' folded rooster-lms-designer-folded';
	}

	public function menu(): void {
		add_submenu_page( '', __( 'Rooster LMS Designer', 'rooster-lms' ), __( 'Designer', 'rooster-lms' ), Access::PAGE_CAP, self::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( $this, 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive (Core\Capabilities).
	}

	public static function url( int $course_id, string $tab = '', string $lang = '' ): string {
		$args = array(
			'page'   => self::SLUG,
			'course' => $course_id,
		);
		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}
		if ( '' !== $lang ) {
			$args['lang'] = $lang;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	public static function is_current(): bool {
		return is_admin() && self::SLUG === ( $GLOBALS['plugin_page'] ?? '' );
	}

	private static function request(): array {
		$tab = Tabs::canonical( Request::key( 'tab' ) );
		return array(
			'course' => Request::int( 'course' ),
			'tab'    => '' !== $tab ? $tab : Tabs::DEFAULT_TAB,
			'lang'   => Boot::language( Request::text( 'lang', 20 ) ),
		);
	}

	public static function enqueue(): void {
		if ( ! self::is_current() ) {
			return;
		}
		$req = self::request();
		$new = NewItem::kind( Request::key( NewItem::ARG ) );
		if ( '' !== $new ) {
			Assets::enqueue_admin();
			NewItem::enqueue( $new );
			return;
		}
		if ( Request::int( 'lesson' ) > 0 && $req['course'] <= 0 ) {
			Lessons\LessonPage::enqueue( Request::int( 'lesson' ), $req['lang'] );
			return;
		}
		if ( $req['course'] <= 0 ) {
			Assets::enqueue_admin();
			return;
		}
		$user   = get_current_user_id();
		$course = Access::course( $req['course'], $user );
		if ( null === $course || '' === Script::register() ) {
			return;
		}
		Assets::enqueue_admin();
		Assets::enqueue_select();
		wp_enqueue_media();
		wp_enqueue_script( Script::HANDLE );
		wp_enqueue_style( Script::HANDLE );
		if ( function_exists( 'rooster_admin_table_assets' ) ) {
			rooster_admin_table_assets( array( 'twin', 'cards' ) );
		}
		wp_enqueue_style( Assets::DOCK );
		\RoosterLMS\Admin\Questions\QuestionPreview::enqueue_styles();
		Script::boot( Boot::build( $course, Request::int( 'lesson' ) > 0 ? 'curriculum' : $req['tab'], $req['lang'], $user ) + array( 'lesson' => Request::int( 'lesson' ) ) );
	}

	public function render(): void {
		$req = self::request();
		$new = NewItem::kind( Request::key( NewItem::ARG ) );
		if ( '' !== $new ) {
			Page::open( self::PAGE, array( 'pin' => false ) );
			echo wp_kses( NewItem::html( $new, get_current_user_id() ), Kses::admin() );
			Page::close();
			return;
		}
		if ( Request::int( 'lesson' ) > 0 && $req['course'] <= 0 ) {
			Lessons\LessonPage::render( Request::int( 'lesson' ) );
			return;
		}
		$user = get_current_user_id();
		if ( $req['course'] <= 0 ) {
			Page::open( self::PAGE, array( 'pin' => false ) );
			echo wp_kses( CoursePicker::html( $user ), Kses::admin() );
			Page::close();
			return;
		}
		$decision = Access::check( $req['course'], $user );
		$course   = Access::OK === $decision ? Services::course_repo()->get( $req['course'] ) : null;
		if ( null === $course ) {
			Page::open(
				self::PAGE,
				array(
					'pin'   => false,
					'board' => false,
				)
			);
			echo wp_kses(
				Ui::notice(
					__( 'This course does not exist, or you may not edit it.', 'rooster-lms' ),
					'warning'
				) . '<p>' . Ui::button(
					__( 'All courses', 'rooster-lms' ),
					'outline',
					array(
						'href' => admin_url( 'edit.php?post_type=' . PostTypes::COURSE ),
						'size' => 'sm',
					)
				) . '</p>',
				Kses::admin()
			);
			Page::close();
			return;
		}
		$shown = (int) ( \RoosterLMS\Domain\Services::posts()->for_objects( \RoosterLMS\Content\ObjectType::COURSE, array( $course->id ), $req['lang'] )[ $course->id ] ?? 0 );
		$post  = get_post( $shown > 0 ? $shown : $course->home_post_id );
		$title = null === $post ? '' : trim( wp_strip_all_tags( $post->post_title ) );
		$home   = get_post( $course->home_post_id );
		$status = null === $home ? 'draft' : (string) $home->post_status;
		Page::open(
			self::PAGE,
			array(
				'record' => '' !== $title ? $title : __( '(no title)', 'rooster-lms' ),
				'meta'   => self::status_badge( $status ),
				'pin'    => false,
				'desc'   => '',
				'class'  => 'rooster-lms-course-builder',
				'board'  => false,
			)
		);
		echo wp_kses( Script::mount_html( $course->id, $req['tab'], self::fallback( (int) $course->home_post_id ) ), Kses::admin() );
		Page::close();
	}

	public static function status_badge( string $status ): string {
		$tone = array(
			'publish' => 'success',
			'pending' => 'warning',
			'future'  => 'info',
		)[ $status ] ?? 'secondary';
		return Ui::badge( \RoosterLMS\Admin\Courses\CoursesTree::status_label( $status ), $tone, array( 'attrs' => array( 'id' => 'rl-cb-status' ) ) );
	}

	private static function fallback( int $post_id ): string {
		$html = '<div class="rl-cb-skeleton" aria-hidden="true"><span class="rl-cb-skeleton__bar"></span><span class="rl-cb-skeleton__tabs"></span><span class="rl-cb-skeleton__body"></span></div>';
		if ( '' === Script::register() ) {
			$html .= Ui::notice( __( 'The Designer is not built on this site. Edit the course in the block editor meanwhile.', 'rooster-lms' ), 'warning' );
		}
		$html .= '<noscript><p>' . esc_html__( 'The Designer needs JavaScript.', 'rooster-lms' ) . ' <a href="' . esc_url( (string) get_edit_post_link( $post_id, 'raw' ) ) . '">' . esc_html__( 'Edit the course in the block editor', 'rooster-lms' ) . '</a></p></noscript>';
		return $html;
	}
}
