<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Connections\LessonPersonsBox;
use RoosterLMS\Admin\Connections\PersonsTile;
use RoosterLMS\Admin\Tables\PersonsTable;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Persons\PersonsModule;

defined( 'ABSPATH' ) || exit;

final class AdminHooks {

	public const SCRIPT = 'rooster-lms-persons-admin';

	public const TABLES = array(
		PersonsTable::ID          => PersonsTable::class,
		GroupsTable::ID           => GroupsTable::class,
		PersonRolesTable::ID      => PersonRolesTable::class,
		PersonTagsTable::ID       => PersonTagsTable::class,
		PersonGroupTypesTable::ID => PersonGroupTypesTable::class,
	);

	public const HANDLERS = array(
		PersonsPage::class,
		PersonPage::class,
		GroupPage::class,
		VocabularyTab::class,
		OrgPersonsTab::class,
	);

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_data_tables', array( self::class, 'tables' ) );
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'admin_menu' ) );
		foreach ( self::HANDLERS as $class ) {
			$page = new $class();
			foreach ( $class::ACTIONS as $action => $method ) {
				add_action( 'admin_post_' . $action, array( $page, $method ) );
			}
		}
		add_filter( 'rooster_lms_connections_tiles', array( PersonsTile::class, 'tiles' ), 10, 3 );
		add_filter( 'rooster_lms_connections_parts', array( PersonsTile::class, 'parts' ), 10, 4 );
		add_action( 'save_post_' . PostTypes::COURSE, array( PersonsTile::class, 'save_post' ), 24, 1 );
		add_filter( 'redirect_post_location', array( PersonsTile::class, 'redirect_location' ), 10, 2 );
		add_action( 'add_meta_boxes_' . PostTypes::LESSON, array( LessonPersonsBox::class, 'add' ), 12, 0 );
		add_action( 'save_post_' . PostTypes::LESSON, array( LessonPersonsBox::class, 'save' ), 27, 1 );
		add_filter( 'redirect_post_location', array( LessonPersonsBox::class, 'redirect_location' ), 10, 2 );
		CategoryPersons::register();
		add_filter( 'rooster_lms_org_admin_tabs', array( OrgPersonsTab::class, 'tabs' ) );
		add_action( 'rooster_lms_org_admin_tab_' . OrgPersonsTab::TAB, array( OrgPersonsTab::class, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
	}

	public static function tables( $tables ) {
		return is_array( $tables ) ? array_merge( $tables, self::TABLES ) : $tables;
	}

	public static function admin_menu(): void {
		add_submenu_page( AdminModule::PARENT, _x( 'Persons', 'post type general name', 'rooster-lms' ), _x( 'Persons', 'post type general name', 'rooster-lms' ), PersonsPage::CAP, PersonsModule::ADMIN_SLUG, \RoosterLMS\UI\Admin\Page::screen( array( new PersonsPage(), 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
	}

	public static function wants_assets( string $hook_suffix ): bool {
		if ( AdminModule::is_page( $hook_suffix, PersonsModule::ADMIN_SLUG ) ) {
			return true;
		}
		if ( AdminModule::is_page( $hook_suffix, AdminModule::ORGS_SLUG ) ) {
			return OrgPersonsTab::TAB === \RoosterLMS\Admin\Request::key( 'tab' );
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen ) {
			return false;
		}
		if ( in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return in_array( $screen->post_type, array( PostTypes::COURSE, PostTypes::LESSON ), true );
		}
		return 'term.php' === $hook_suffix && null !== CategoryTaxonomy::from_taxonomy( (string) $screen->taxonomy );
	}

	public static function enqueue( $hook_suffix ): void {
		$hook_suffix = is_string( $hook_suffix ) ? $hook_suffix : '';
		if ( ! self::wants_assets( $hook_suffix ) || ! current_user_can( PersonsPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			return;
		}
		if ( AdminModule::is_page( $hook_suffix, PersonsModule::ADMIN_SLUG ) ) {
			wp_enqueue_style( 'rooster-lms-admin', plugins_url( 'assets/admin/admin.css', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION );
			\RoosterLMS\UI\Assets::enqueue_admin();
			wp_enqueue_script(
				'rooster-lms-admin',
				plugins_url( 'assets/admin/admin.js', ROOSTER_LMS_FILE ),
				array(),
				ROOSTER_LMS_VERSION,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			if ( current_user_can( 'upload_files' ) ) {
				wp_enqueue_media();
			}
		}
		$dir   = \RoosterLMS\Admin\CategoryTreePage::build_dir();
		$asset = $dir . '/persons.asset.php';
		if ( ! is_readable( $asset ) || ! is_readable( $dir . '/persons.js' ) ) {
			return;
		}
		$meta = include $asset;
		$meta = is_array( $meta ) ? $meta : array();
		$ver  = is_string( $meta['version'] ?? null ) ? $meta['version'] : ROOSTER_LMS_VERSION;
		wp_enqueue_script( self::SCRIPT, plugins_url( 'build/admin/persons.js', ROOSTER_LMS_FILE ), array_values( array_filter( (array) ( $meta['dependencies'] ?? array() ), 'is_string' ) ), $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( self::SCRIPT, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		foreach ( array( 'persons', 'style-persons' ) as $css ) {
			if ( is_readable( $dir . '/' . $css . '.css' ) ) {
				wp_enqueue_style( self::SCRIPT, plugins_url( 'build/admin/' . $css . '.css', ROOSTER_LMS_FILE ), array(), $ver );
				if ( is_readable( $dir . '/' . $css . '-rtl.css' ) ) {
					wp_style_add_data( self::SCRIPT, 'rtl', 'replace' );
				}
				break;
			}
		}
	}
}
