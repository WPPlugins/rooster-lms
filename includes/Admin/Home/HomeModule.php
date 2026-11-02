<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Admin\AdminMenuSections;
use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\CourseBuilder\EditorToggle;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class HomeModule {

	public const HANDLE = 'rooster-lms-on-chrome';

	public const PRODUCT = 'rooster-lms';

	private const LIB = '/lib/rooster-admin';

	private static bool $registered = false;

	private static bool $library = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		self::library();
		add_action( 'admin_menu', array( $this, 'admin_menu' ), 9 );
		add_action( 'admin_menu', array( self::class, 'menu_lens' ), AdminMenuSections::PRIORITY + 1 );
		add_action( 'admin_init', array( self::class, 'migrate_prefs' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		AccountHandler::register();
		DemoCard::register();
		\RoosterLMS\Account\Signup::register();
	}

	public static function library(): void {
		if ( self::$library ) {
			return;
		}
		$dir = dirname( ROOSTER_LMS_FILE ) . self::LIB;
		if ( ! is_file( $dir . '/rooster-admin.php' ) ) {
			return;
		}
		self::$library = true;
		require_once $dir . '/rooster-admin.php';
		rooster_admin_register( $dir, '', plugins_url( 'lib/rooster-admin', ROOSTER_LMS_FILE ) );
		add_action( 'rooster/admin/register', array( self::class, 'register_product' ) );
		add_filter( 'rooster/admin/status_rows', array( self::class, 'status_rows' ), 10, 2 );
		add_filter( 'rooster/admin/ai_chat_url', array( self::class, 'ai_chat_url' ), 10, 2 );
		add_filter( 'rooster/admin/current_product', array( self::class, 'current_product' ) );
		add_filter( 'rooster/admin/current_id', array( self::class, 'current_id' ), 10, 2 );
		add_filter( 'rooster/admin/menubar_tools', array( self::class, 'menubar_tools' ), 10, 2 );
	}

	public static function register_product( \Rooster\Admin\Registry $registry ): void {
		\Rooster\Admin\Adapters\RoosterLms::register_product( $registry );
		$registry->register_home_card( self::PRODUCT, 'after_hero', array( DemoCard::class, 'html' ), 10 );
		$registry->register_home_card( self::PRODUCT, 'after_catalogue', static fn(): string => TrialCard::html( Registry::visible() ), 10 );
		$registry->register_home_card( self::PRODUCT, 'after_catalogue', array( MoreCard::class, 'html' ), 20 );
	}

	public static function status_rows( array $rows, string $product ): array {
		if ( self::PRODUCT !== $product ) {
			return $rows;
		}
		foreach ( StatusRows::rows() as $row ) {
			$rows[ (string) $row['id'] ] = $row;
		}
		return $rows;
	}

	public static function ai_chat_url( string $url, string $product ): string {
		return self::PRODUCT === $product ? Chrome::ai_chat_url() : $url;
	}

	public static function current_product( string $product ): string {
		return '' === $product && Chrome::is_ours() ? self::PRODUCT : $product;
	}

	public static function current_id( string $id, array $visible ): string {
		if ( '' !== $id ) {
			return $id;
		}
		$page = \Rooster\Admin\Registry::current_page();
		if ( \RoosterLMS\Admin\Courses\CoursesPage::SLUG === $page || \RoosterLMS\Admin\CourseLearners\CourseLearnersPage::SLUG === $page ) {
			return self::PRODUCT . '/courses';
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && PostTypes::QUIZ === $screen->post_type && in_array( $screen->base, array( 'edit', 'post' ), true ) ) {
			return self::PRODUCT . '/quizzes';
		}
		return '';
	}

	public static function menubar_tools( string $html, string $product ): string {
		if ( self::PRODUCT !== $product ) {
			return $html;
		}
		$user = get_current_user_id();
		return $html . '<div class="rooster-lms-admin rooster-lms-menubar-tools">' . EditorToggle::html( $user ) . LanguageToggle::html( $user ) . '</div>';
	}

	public static function migrate_prefs(): void {
		$user = get_current_user_id();
		if ( $user > 0 && class_exists( '\Rooster\Admin\Adapters\RoosterLms' ) ) {
			\Rooster\Admin\Adapters\RoosterLms::migrate_prefs( $user );
		}
	}

	public static function menu_lens(): void {
		global $submenu;
		$selected = Personas::selected( get_current_user_id() );
		if ( array() === $selected || ! isset( $submenu[ AdminModule::PARENT ] ) || ! is_array( $submenu[ AdminModule::PARENT ] ) ) {
			return;
		}
		$visible = Registry::visible();
		if ( array() === Personas::sections( $visible, $selected )['folded'] && ! self::any_hidden( $visible, $selected ) ) {
			return;
		}
		$previous = '';
		foreach ( $submenu[ AdminModule::PARENT ] as $i => $item ) {
			if ( ! is_array( $item ) || ! isset( $item[2] ) ) {
				continue;
			}
			$classes = array_diff( preg_split( '/\s+/', (string) ( $item[4] ?? '' ) ), array( '', 'rooster-lms-menu-start', 'rooster-lms-lens-off' ) );
			$off     = HomePage::SLUG !== $item[2] && false === Personas::slug_matches( (string) $item[2], $visible, $selected );
			if ( $off ) {
				$classes[] = 'rooster-lms-lens-off';
			} elseif ( ! in_array( AdminMenuSections::SIDE_OFF, $classes, true ) && current_user_can( (string) ( $item[1] ?? '' ) ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the item's own capability.
				$section = '';
				foreach ( $classes as $class ) {
					if ( str_starts_with( $class, 'rooster-lms-menu-' ) && 'rooster-lms-menu-item' !== $class ) {
						$section = $class;
					}
				}
				if ( '' !== $previous && $previous !== $section ) {
					$classes[] = 'rooster-lms-menu-start';
				}
				$previous = $section;
			}
			$submenu[ AdminModule::PARENT ][ $i ][4] = implode( ' ', $classes ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- our own menu's classes.
		}
	}

	private static function any_hidden( array $visible, array $selected ): bool {
		foreach ( $visible as $entry ) {
			if ( ! Personas::matches( (array) $entry['audiences'], $selected ) ) {
				return true;
			}
		}
		return false;
	}

	public function admin_menu(): void {
		if ( ! CreatePage::exists() ) {
			return;
		}
		add_submenu_page( AdminModule::PARENT, _x( 'Create', 'the Create page title', 'rooster-lms' ), _x( 'Create', 'the side menu item of the Create page', 'rooster-lms' ), 'read', CreatePage::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( new CreatePage(), 'render' ) ) );
	}

	public function body_class( $classes ): string {
		$classes = is_string( $classes ) ? $classes : '';
		if ( ! Chrome::is_ours() ) {
			return $classes;
		}
		return $classes . ' rooster-lms-has-chrome' . ( Chrome::is_terms() ? ' rooster-lms-terms' : '' );
	}

	public function enqueue(): void {
		if ( ! Chrome::is_ours() ) {
			return;
		}
		Assets::enqueue_admin();
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/admin/on-chrome.css', ROOSTER_LMS_FILE ), array( Assets::UI ), ROOSTER_LMS_VERSION );
		if ( Chrome::is_terms() ) {
			wp_enqueue_style( 'rooster-lms-terms', plugins_url( 'assets/admin/terms.css', ROOSTER_LMS_FILE ), array( self::HANDLE ), Assets::ver( '../admin/terms.css' ) );
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/admin/on-chrome.js', ROOSTER_LMS_FILE ),
			array(),
			ROOSTER_LMS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script( self::HANDLE, 'var roosterLmsOnChrome = ' . wp_json_encode( self::script_data(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	public static function script_data(): array {
		return array(
			'rest'   => esc_url_raw( rest_url( 'rooster-lms/v1/admin/ui-prefs' ) ),
			'signup' => esc_url_raw( rest_url( 'rooster-lms/v1/admin/account/signup-poll' ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'l10n'   => array(
				'failed' => __( 'That was not saved. Reload the page and try again.', 'rooster-lms' ),
			),
		);
	}
}
