<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Home\Chrome;
use RoosterLMS\Admin\Home\CreatePage;
use RoosterLMS\Admin\Home\HomePage;
use RoosterLMS\Admin\Home\Personas;
use RoosterLMS\Admin\Home\Registry;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class AdminMenuSections {

	public const PRIORITY = PHP_INT_MAX - 10;

	public const BAR_PRIORITY = 74;

	public const BRAND = 'Rooster LMS';

	public const ROOSTER_ONE = 'ai-eshop-optimizer';

	public const STYLE = 'rooster-lms-menu';

	public const NODE = 'rooster-lms';

	private const PRO = '\RoosterLMSPro\Admin\AdminModule';

	private const LTI = '\RoosterLTI\Admin\AdminModule';

	public const LTI_SLUGS = array( 'rooster-lti-tools', 'rooster-lti-placements', 'rooster-lti-accounts', 'rooster-lti-ledger', 'rooster-lti-usage', 'rooster-lti-launches', 'rooster-lti-settings' );

	public const PRO_PAGES = array(
		'rooster-lms-pro-engagement'      => 'rooster_lms_pro_view_engagement',
		'rooster-lms-pro-packages'        => 'rooster_lms_pro_manage_packages|rooster_lms_pro_edit_section_names',
		'rooster-lms-pro-convert'         => 'rooster_lms_pro_convert',
		'rooster-lms-pro-lrs'             => 'rooster_lms_pro_manage_lrs',
		'rooster-lms-pro-statements'      => 'rooster_lms_pro_view_statements',
		'rooster-lms-pro-admissions'      => 'rooster_lms_pro_review_admissions',
		'rooster-lms-pro-revenue'         => 'manage_woocommerce',
		'rooster-lms-pro-plan-bulk'       => 'rooster_lms_manage_plans',
		'rooster-lms-pro-zoom-attendance' => 'edit_rooster_courses',
		'rooster-lms-pro-newsletter'      => 'manage_options',
	);

	public const S1_PAGES = array(
		'rooster-lms-venues'       => AdminModule::SETTINGS_CAP,
		'rooster-lms-plans'        => 'rooster_lms_manage_plans',
		'rooster-lms-sales'        => 'manage_woocommerce',
		'rooster-lms-registration' => AdminModule::SETTINGS_CAP,
	);

	public const PE_PAGES = array(
		'rooster-lms-persons' => 'rooster_lms_pick_persons',
	);

	public const KEYS = array( 'create', 'content', 'assessment', 'orgs', 'progress', 'packages', 'tools' );

	private const CORE_SLUGS = array(
		AdminModule::PARENT,
		'post-new.php?post_type=' . PostTypes::COURSE,
		'edit-tags.php?taxonomy=' . Taxonomies::COURSE_CATEGORY . '&amp;post_type=' . PostTypes::COURSE,
		'edit-tags.php?taxonomy=' . Taxonomies::COURSE_TAG . '&amp;post_type=' . PostTypes::COURSE,
		'edit.php?post_type=' . PostTypes::LESSON,
		'edit.php?post_type=' . PostTypes::QUIZ,
		'edit.php?post_type=' . PostTypes::CERTIFICATE_TPL,
	);

	public const LAST = 'tools';

	private static ?array $slugs = null;

	private static array $groups = array();

	public const SIDE_OFF = 'rooster-lms-side-off';

	private static ?array $off = null;

	public static function forget(): void {
		self::$slugs  = null;
		self::$groups = array();
		self::$off    = null;
	}

	public static function item_slug( array $entry ): string {
		return $entry['menu'] ? Registry::menu_slug( $entry ) : (string) $entry['slug'];
	}

	public static function side_off(): array {
		if ( null !== self::$off ) {
			return self::$off;
		}
		$entries = Registry::entries();
		$off     = array();
		$kept    = array();
		foreach ( $entries as $entry ) {
			if ( Registry::CREATE === $entry['section'] ) {
				continue;
			}
			$slug = self::item_slug( $entry );
			if ( $entry['side'] ) {
				$kept[ $slug ] = true;
			} elseif ( ! isset( $off[ $slug ] ) && isset( $entries[ (string) $entry['main'] ] ) ) {
				$off[ $slug ] = self::item_slug( $entries[ (string) $entry['main'] ] );
			}
		}
		$off = array_diff_key( $off, $kept );
		if ( ! Registry::building() ) {
			self::$off = $off;
		}
		return $off;
	}

	public static function slugs(): array {
		if ( null !== self::$slugs ) {
			return self::$slugs;
		}
		$out                       = array_fill_keys( self::KEYS, array() );
		$groups                    = array();
		$seen                      = array( CreatePage::SLUG => true );
		$out[ Registry::CREATE ][] = CreatePage::SLUG;
		foreach ( Registry::entries() as $entry ) {
			$section = (string) $entry['section'];
			if ( Registry::CREATE === $section ) {
				continue;
			}
			$slug = self::item_slug( $entry );
			if ( isset( $seen[ $slug ] ) ) {
				continue;
			}
			$seen[ $slug ]     = true;
			$out[ $section ][] = $slug;
			$groups[ $slug ]   = (string) $entry['group'];
		}
		foreach ( self::addon_pages() as $slug => $page ) {
			if ( ! isset( $seen[ $slug ] ) ) {
				$seen[ $slug ]             = true;
				$out[ $page['section'] ][] = $slug;
				$groups[ $slug ]           = Registry::last_group( $page['section'] );
			}
		}
		if ( Registry::building() ) {
			return $out;
		}
		self::$slugs  = $out;
		self::$groups = $groups;
		return $out;
	}

	public static function group_of( string $slug, string $section ): string {
		self::slugs();
		return self::$groups[ $slug ] ?? Registry::last_group( $section );
	}

	public const HOME = 'home';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_action( 'admin_menu', array( $this, 'admin_menu' ), self::PRIORITY );
		add_action( 'admin_menu', array( self::class, 'release_hidden' ), PHP_INT_MAX );
		add_filter( 'parent_file', array( self::class, 'parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'submenu_file' ) );
		add_filter( 'custom_menu_order', array( $this, 'custom_menu_order' ) );
		add_filter( 'menu_order', array( $this, 'menu_order' ), 20 );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), self::BAR_PRIORITY );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public static function labels(): array {
		return array(
			'create'     => _x( 'Create', 'the menu section of the add screens', 'rooster-lms' ),
			'content'    => __( 'Courses', 'rooster-lms' ),
			'assessment' => __( 'Assessment', 'rooster-lms' ),
			'orgs'       => __( 'Organisations', 'rooster-lms' ),
			'progress'   => __( 'Progress', 'rooster-lms' ),
			'packages'   => __( 'Packages and AI', 'rooster-lms' ),
			'tools'      => __( 'Settings', 'rooster-lms' ),
		);
	}

	public static function ranks(): array {
		$out  = array( HomePage::SLUG => array( self::HOME, -1 ) );
		$rank = 0;
		foreach ( self::slugs() as $key => $slugs ) {
			foreach ( $slugs as $slug ) {
				$out[ $slug ] = array( $key, $rank++ );
			}
		}
		return $out;
	}

	public static function addon_pages(): array {
		$pages = apply_filters( 'rooster_lms_admin_addon_pages', array() );
		if ( ! is_array( $pages ) || array() === $pages ) {
			return array();
		}
		$taken = array_fill_keys( array_merge( self::CORE_SLUGS, AdminModule::PAGES, array_keys( self::PRO_PAGES ), array_keys( self::S1_PAGES ), array_keys( self::PE_PAGES ), self::LTI_SLUGS, array( HomePage::SLUG, CreatePage::SLUG ) ), true );
		$out   = array();
		foreach ( $pages as $slug => $page ) {
			if ( ! is_string( $slug ) || 1 !== preg_match( '/^[a-z0-9_-]{1,100}$/', $slug ) || isset( $taken[ $slug ] ) || ! is_array( $page ) ) {
				continue;
			}
			$cap   = is_string( $page['cap'] ?? null ) ? trim( $page['cap'] ) : '';
			$label = is_string( $page['label'] ?? null ) ? trim( wp_strip_all_tags( $page['label'] ) ) : '';
			if ( '' === $cap || '' === $label ) {
				continue;
			}
			$section      = is_string( $page['section'] ?? null ) && in_array( $page['section'], self::KEYS, true ) && Registry::CREATE !== $page['section'] ? $page['section'] : self::LAST;
			$out[ $slug ] = array(
				'cap'     => $cap,
				'section' => $section,
				'label'   => $label,
			);
		}
		return $out;
	}

	public static function section_of( string $slug ): string {
		return self::ranks()[ $slug ][0] ?? self::LAST;
	}

	public static function wordmark( string $label ): string {
		if ( self::BRAND !== $label ) {
			return esc_html( $label );
		}
		return '<span class="rooster-lms-wordmark"><span class="rooster-lms-wm-0">Rooster</span> <span class="rooster-lms-wm-4">LMS</span></span>';
	}

	public function admin_menu(): void {
		global $submenu, $menu;
		if ( isset( $submenu[ AdminModule::PARENT ] ) && is_array( $submenu[ AdminModule::PARENT ] ) ) {
			$submenu[ AdminModule::PARENT ] = self::badges( self::sort( array_merge( $submenu[ AdminModule::PARENT ], self::menu_items( $submenu[ AdminModule::PARENT ] ) ) ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reordering our own menu is the point.
		}
		foreach ( (array) $menu as $key => $item ) {
			if ( is_array( $item ) && AdminModule::PARENT === ( $item[2] ?? '' ) && is_string( $item[0] ?? null ) ) {
				$menu[ $key ][0] = self::wordmark( html_entity_decode( $item[0], ENT_QUOTES, 'UTF-8' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- our own menu title.
			}
		}
	}

	private static ?array $waiting = null;

	public static function waiting(): array {
		if ( null === self::$waiting ) {
			$user          = get_current_user_id();
			$scope         = GradingPage::scope( $user );
			self::$waiting = $scope->is_empty() ? array(
				'quizzes'     => 0,
				'assignments' => 0,
			) : Services::grading_queue()->waiting_counts( $scope, $user );
		}
		return self::$waiting;
	}

	public static function forget_waiting(): void {
		self::$waiting = null;
	}

	private static function badges( array $entries ): array {
		foreach ( $entries as $i => $entry ) {
			if ( Reports\ReportsPage::SLUG === (string) ( $entry[2] ?? '' ) ) {
				$open = \RoosterLMS\Domain\Services::quiz_reports()->open_count( get_current_user_id() );
				if ( $open > 0 ) {
					$entries[ $i ][0] = $entry[0] . ' ' . self::bubble( $open );
				}
				continue;
			}
			if ( AdminModule::GRADING_SLUG !== (string) ( $entry[2] ?? '' ) ) {
				continue;
			}
			$waiting = self::waiting();
			$n       = $waiting['quizzes'] + $waiting['assignments'];
			if ( $n > 0 ) {
				$entries[ $i ][0] = $entry[0] . ' ' . self::bubble( $n );
			}
		}
		return $entries;
	}

	public static function bubble( int $n ): string {
		return '<span class="awaiting-mod count-' . absint( $n ) . '"><span class="pending-count">' . esc_html( number_format_i18n( $n ) ) . '</span></span>';
	}

	private static function menu_items( array $entries ): array {
		$caps = array();
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && isset( $entry[1], $entry[2] ) ) {
				$caps[ (string) $entry[2] ] = (string) $entry[1];
			}
		}
		$out = array();
		foreach ( Registry::entries() as $entry ) {
			if ( ! $entry['menu'] || Registry::CREATE === $entry['section'] ) {
				continue;
			}
			$slug = Registry::menu_slug( $entry );
			if ( ! isset( $caps[ (string) $entry['slug'] ] ) || isset( $caps[ $slug ] ) || ! Registry::plugin_active( (string) $entry['plugin'] ) || ! Registry::can( $entry ) ) {
				continue;
			}
			$caps[ $slug ] = $caps[ (string) $entry['slug'] ];
			$out[]         = array( (string) $entry['title'], $caps[ $slug ], $slug, (string) $entry['title'] );
		}
		return $out;
	}

	public function submenu_file( $file ) {
		$page   = (string) ( $GLOBALS['plugin_page'] ?? '' );
		$hidden = self::hidden_pages();
		if ( isset( $hidden[ $page ] ) ) {
			$file = $hidden[ $page ];
		}
		$current = self::menu_entry_item( $page );
		$item    = '' !== $current ? $current : ( is_string( $file ) && '' !== $file ? $file : $page );
		if ( '' === $item ) {
			return $file;
		}
		$off = self::side_off();
		if ( isset( $off[ $item ] ) && self::hidden_item( $item ) ) {
			return $off[ $item ];
		}
		return '' !== $current ? $current : $file;
	}

	public static function hidden_pages(): array {
		return array(
			Courses\CoursesPage::SLUG                        => AdminModule::PARENT,
			\RoosterLMS\CourseBuilder\BuilderPage::SLUG      => AdminModule::PARENT,
			CourseLearners\CourseLearnersPage::SLUG          => AdminModule::PARENT,
			\RoosterLMS\Import\Amelia\Admin\AmeliaPage::SLUG => AdminModule::IMPORT_SLUG,
			\RoosterLMS\Import\ERoom\Admin\ERoomPage::SLUG   => AdminModule::IMPORT_SLUG,
			\RoosterLMS\Import\Posts\PersonsPage::SLUG       => Persons\PersonsPage::SLUG,
			\RoosterLMS\Live\Lesson\AttendancePage::SLUG     => AdminModule::LIVE_SLUG,
		);
	}

	public static function release_hidden(): void {
		global $submenu;
		if ( ! isset( $submenu[''] ) || ! is_array( $submenu[''] ) ) {
			return;
		}
		$ours = self::hidden_pages();
		$page = (string) ( $GLOBALS['plugin_page'] ?? '' );
		foreach ( $submenu[''] as $i => $item ) {
			$slug = is_array( $item ) ? (string) ( $item[2] ?? '' ) : '';
			if ( ! isset( $ours[ $slug ] ) ) {
				continue;
			}
			if ( $slug === $page && empty( $GLOBALS['title'] ) ) {
				$GLOBALS['title'] = (string) ( $item[3] ?? $item[0] ?? '' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the screen title WordPress reads (get_admin_page_title()).
			}
			unset( $submenu[''][ $i ] );
		}
		if ( array() === $submenu[''] ) {
			unset( $submenu[''] );
		}
	}

	public static function parent_file( $file ) {
		$page = (string) ( $GLOBALS['plugin_page'] ?? '' );
		if ( '' === $page || ! isset( self::hidden_pages()[ $page ] ) ) {
			return $file;
		}
		return (string) ( $GLOBALS['_wp_real_parent_file'][ AdminModule::PARENT ] ?? AdminModule::PARENT );
	}

	private static function menu_entry_item( string $page ): string {
		if ( '' === $page ) {
			return '';
		}
		foreach ( Registry::entries() as $entry ) {
			if ( ! $entry['menu'] || (string) $entry['slug'] !== $page ) {
				continue;
			}
			foreach ( (array) $entry['args'] as $name => $value ) {
				if ( Request::key( (string) $name ) !== (string) $value ) {
					continue 2;
				}
			}
			return Registry::menu_slug( $entry );
		}
		return '';
	}

	private static function hidden_item( string $slug ): bool {
		$parent = (string) ( $GLOBALS['_wp_real_parent_file'][ AdminModule::PARENT ] ?? AdminModule::PARENT );
		foreach ( (array) ( $GLOBALS['submenu'][ $parent ] ?? array() ) as $item ) {
			if ( is_array( $item ) && (string) ( $item[2] ?? '' ) === $slug ) {
				return in_array( self::SIDE_OFF, explode( ' ', (string) ( $item[4] ?? '' ) ), true );
			}
		}
		return false;
	}

	public static function sort( array $entries ): array {
		$ranks   = self::ranks();
		$known   = array();
		$unknown = array();
		$open    = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry[2] ) ) {
				continue;
			}
			$slug = (string) $entry[2];
			if ( isset( $ranks[ $slug ] ) ) {
				$known[ $ranks[ $slug ][1] ][] = $entry;
			} else {
				$unknown[] = $entry;
			}
			if ( current_user_can( (string) ( $entry[1] ?? '' ) ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the entry's own capability.
				$open[ $slug ] = true;
			}
		}
		ksort( $known );
		$off      = self::side_off();
		$out      = array();
		$previous = '';
		foreach ( array_merge( array_merge( ...array_values( $known ) ), $unknown ) as $entry ) {
			$slug    = (string) $entry[2];
			$section = $ranks[ $slug ][0] ?? self::LAST;
			$classes = 'rooster-lms-menu-item rooster-lms-menu-' . $section;
			if ( isset( $off[ $slug ], $open[ $off[ $slug ] ] ) ) {
				$classes .= ' ' . self::SIDE_OFF;
			} elseif ( isset( $open[ $slug ] ) ) {
				$classes .= '' !== $previous && $previous !== $section ? ' rooster-lms-menu-start' : '';
				$previous = $section;
			}
			$entry[3] = $entry[3] ?? $entry[0];
			$entry[4] = trim( ( is_string( $entry[4] ?? null ) ? $entry[4] : '' ) . ' ' . $classes );
			$out[]    = $entry;
		}
		return $out;
	}

	public function custom_menu_order( $custom ): bool {
		unset( $custom );
		return true;
	}

	public function menu_order( $order ) {
		if ( ! is_array( $order ) ) {
			return $order;
		}
		$ours  = (string) ( $GLOBALS['_wp_real_parent_file'][ AdminModule::PARENT ] ?? AdminModule::PARENT );
		$index = array_search( $ours, $order, true );
		if ( false === $index || ! in_array( self::ROOSTER_ONE, $order, true ) ) {
			return $order;
		}
		unset( $order[ $index ] );
		$order = array_values( $order );
		array_splice( $order, (int) array_search( self::ROOSTER_ONE, $order, true ), 0, array( $ours ) );
		return $order;
	}

	public static function sections( bool $lens = false ): array {
		$items = self::items();
		return self::group( $lens ? self::lens( $items ) : $items );
	}

	private static function items(): array {
		return is_admin() && is_array( $GLOBALS['submenu'] ?? null ) ? self::from_menu() : self::from_catalogue();
	}

	private static function group( array $items ): array {
		$out = array();
		foreach ( $items as $slug => $label ) {
			if ( HomePage::SLUG !== (string) $slug && CreatePage::SLUG !== (string) $slug ) {
				$out[ self::section_of( (string) $slug ) ][] = array( $label, self::url( (string) $slug ), (string) $slug );
			}
		}
		return array_filter( array_replace( array_fill_keys( self::KEYS, array() ), $out ) );
	}

	private static function lens( array $items ): array {
		if ( array() === $items ) {
			return $items;
		}
		$selected = Personas::selected( get_current_user_id() );
		if ( array() === $selected ) {
			return $items;
		}
		$visible = Registry::visible();
		$out     = array();
		foreach ( $items as $slug => $label ) {
			if ( false !== Personas::slug_matches( (string) $slug, $visible, $selected ) ) {
				$out[ $slug ] = $label;
			}
		}
		return $out;
	}

	private static function from_menu(): array {
		$parent = (string) ( $GLOBALS['_wp_real_parent_file'][ AdminModule::PARENT ] ?? AdminModule::PARENT );
		$out    = array();
		foreach ( (array) ( $GLOBALS['submenu'][ $parent ] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && isset( $entry[0], $entry[2] ) && current_user_can( (string) ( $entry[1] ?? '' ) ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the entry's own capability.
				$out[ (string) $entry[2] ] = trim( wp_strip_all_tags( (string) preg_replace( '#\s*<span class="awaiting-mod.*$#s', '', (string) $entry[0] ) ) );
			}
		}
		return $out;
	}

	private static function from_catalogue(): array {
		$catalogue = self::catalogue();
		$allowed   = array();
		foreach ( $catalogue as $slug => $row ) {
			if ( HomePage::SLUG !== $slug && AdminModule::GRADING_SLUG !== $slug && Reports\ReportsPage::SLUG !== $slug && self::can_any( $row[1] ) ) {
				$allowed[ $slug ] = true;
			}
		}
		if ( array() === $allowed ) {
			return array();
		}
		if ( isset( $catalogue[ AdminModule::GRADING_SLUG ] ) && GradingPage::visible() ) {
			$allowed[ AdminModule::GRADING_SLUG ] = true;
		}
		if ( isset( $catalogue[ Reports\ReportsPage::SLUG ] ) && Reports\ReportsPage::visible() ) {
			$allowed[ Reports\ReportsPage::SLUG ] = true;
		}
		$known = array_fill_keys( array_merge( array_keys( self::PRO_PAGES ), array_keys( self::S1_PAGES ), self::LTI_SLUGS, Chrome::HIDDEN_PAGES, array( HomePage::SLUG, CreatePage::SLUG ) ), true );
		$out   = array();
		foreach ( array_keys( self::ranks() ) as $slug ) {
			if ( isset( $allowed[ $slug ] ) ) {
				$out[ $slug ] = esc_html( $catalogue[ $slug ][0] );
			} elseif ( ! isset( $catalogue[ $slug ] ) && ! isset( $known[ $slug ] ) ) {
				$entry = self::registry_item( $slug );
				if ( null !== $entry ) {
					$out[ $slug ] = esc_html( (string) $entry['title'] );
				}
			}
		}
		return $out;
	}

	private static function registry_item( string $slug ): ?array {
		foreach ( Registry::entries() as $entry ) {
			if ( Registry::CREATE === $entry['section'] ) {
				continue;
			}
			if ( self::item_slug( $entry ) === $slug ) {
				return Registry::plugin_active( (string) $entry['plugin'] ) && Registry::can( $entry ) ? $entry : null;
			}
		}
		return null;
	}

	private static function can_any( string $caps ): bool {
		foreach ( explode( '|', $caps ) as $cap ) {
			if ( '' !== $cap && current_user_can( $cap ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the item's own capability.
				return true;
			}
		}
		return false;
	}

	public static function pro_labels(): array {
		return array(
			'rooster-lms-pro-engagement'      => __( 'Engagement', 'rooster-lms' ),
			'rooster-lms-pro-packages'        => __( 'SCORM and cmi5 packages', 'rooster-lms' ),
			'rooster-lms-pro-convert'         => __( 'SCORM to cmi5 conversions', 'rooster-lms' ),
			'rooster-lms-pro-lrs'             => __( 'xAPI endpoint and relay', 'rooster-lms' ),
			'rooster-lms-pro-statements'      => __( 'xAPI statements', 'rooster-lms' ),
			'rooster-lms-pro-admissions'      => __( 'Admissions', 'rooster-lms' ),
			'rooster-lms-pro-revenue'         => __( 'Revenue', 'rooster-lms' ),
			'rooster-lms-pro-plan-bulk'       => __( 'Apply plan', 'rooster-lms' ),
			'rooster-lms-pro-zoom-attendance' => __( 'Zoom attendance', 'rooster-lms' ),
			'rooster-lms-pro-newsletter'      => __( 'Newsletter sync', 'rooster-lms' ),
		);
	}

	private static function catalogue(): array {
		$out    = array();
		$course = get_post_type_object( PostTypes::COURSE );
		if ( null !== $course && $course->show_ui ) {
			$out[ AdminModule::PARENT ]                           = array( (string) $course->labels->all_items, (string) $course->cap->edit_posts );
			$out[ 'post-new.php?post_type=' . PostTypes::COURSE ] = array( (string) $course->labels->add_new_item, (string) $course->cap->create_posts );
		}
		foreach ( array( PostTypes::LESSON, PostTypes::QUIZ ) as $type ) {
			if ( PostTypes::LESSON === $type ) {
				continue;
			}
			$object = get_post_type_object( $type );
			if ( null !== $object && $object->show_ui && false !== $object->show_in_menu ) {
				$out[ 'edit.php?post_type=' . $type ] = array( (string) $object->labels->all_items, (string) $object->cap->edit_posts );
			}
		}
		foreach ( array( Taxonomies::COURSE_CATEGORY, Taxonomies::COURSE_TAG ) as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			if ( false !== $object && $object->show_ui && $object->show_in_menu ) {
				$out[ 'edit-tags.php?taxonomy=' . $taxonomy . '&amp;post_type=' . PostTypes::COURSE ] = array( (string) $object->labels->menu_name, (string) $object->cap->manage_terms );
			}
		}
		foreach ( AdminModule::menu_pages() as $slug => $page ) {
			$out[ $slug ] = array( $page[1], $page[2] );
		}
		$s1 = array(
			'rooster-lms-venues'       => __( 'Venues', 'rooster-lms' ),
			'rooster-lms-plans'        => __( 'Plans', 'rooster-lms' ),
			'rooster-lms-sales'        => __( 'Sales', 'rooster-lms' ),
			'rooster-lms-registration' => __( 'Registration', 'rooster-lms' ),
		);
		foreach ( self::S1_PAGES as $slug => $cap ) {
			if ( 'rooster-lms-sales' !== $slug || class_exists( 'WooCommerce' ) ) {
				$out[ $slug ] = array( $s1[ $slug ], $cap );
			}
		}
		foreach ( self::PE_PAGES as $slug => $cap ) {
			$out[ $slug ] = array( _x( 'Persons', 'post type general name', 'rooster-lms' ), $cap );
		}
		if ( class_exists( self::PRO ) ) {
			$labels = self::pro_labels();
			foreach ( self::PRO_PAGES as $slug => $cap ) {
				$out[ $slug ] = array( $labels[ $slug ] ?? $slug, $cap );
			}
		}
		foreach ( self::addon_pages() as $slug => $page ) {
			$out[ $slug ] = array( $page['label'], $page['cap'] );
		}
		$lti = self::lti_page();
		if ( '' !== $lti ) {
			$out[ $lti ] = array( __( 'AI agents - LTI', 'rooster-lms' ), 'read' );
		}
		return $out;
	}

	private static function lti_page(): string {
		if ( ! class_exists( self::LTI ) || ! is_callable( array( self::LTI, 'under_rooster_lms' ) ) || ! is_callable( array( self::LTI, 'first_page' ) ) ) {
			return '';
		}
		if ( ! call_user_func( array( self::LTI, 'under_rooster_lms' ) ) ) {
			return '';
		}
		$slug = call_user_func( array( self::LTI, 'first_page' ) );
		return is_string( $slug ) && in_array( $slug, self::LTI_SLUGS, true ) ? $slug : '';
	}

	private static function url( string $slug ): string {
		$slug = str_replace( '&amp;', '&', $slug );
		return 1 === preg_match( '/^[a-z0-9_-]+\.php(\?|$)/i', $slug ) ? admin_url( $slug ) : AdminModule::page_url( $slug );
	}

	public function admin_bar( $bar ): void {
		if ( ! $bar instanceof \WP_Admin_Bar || ! is_user_logged_in() ) {
			return;
		}
		$items = self::items();
		if ( array() === self::group( $items ) ) {
			return;
		}
		$sections = self::group( self::lens( $items ) );
		$labels   = self::labels();
		$create   = self::create_entries();
		$bar->add_node(
			array(
				'id'    => self::NODE,
				'title' => '<span class="ab-icon" aria-hidden="true"></span>' . self::wordmark( __( 'Rooster LMS', 'rooster-lms' ) ),
				'href'  => ! is_admin() || HomePage::exists() || array() === $sections ? HomePage::url() : reset( $sections )[0][1],
			)
		);
		if ( array() !== $create ) {
			self::create_node( $bar, $create, $labels[ Registry::CREATE ] );
		}
		foreach ( $sections as $key => $items ) {
			$id = self::NODE . '-' . $key;
			$bar->add_node(
				array(
					'id'     => $id,
					'parent' => self::NODE,
					'title'  => esc_html( $labels[ $key ] ),
					'href'   => $items[0][1],
					'meta'   => array( 'class' => 'rooster-lms-bar-section rooster-lms-menu-' . $key ),
				)
			);
			$parents = array();
			foreach ( Registry::group_keys( $key ) as $group ) {
				$members = array_keys( array_filter( $items, static fn( array $item ): bool => self::group_of( (string) $item[2], $key ) === $group ) );
				if ( array() === $members ) {
					continue;
				}
				$bar->add_group(
					array(
						'id'     => $id . '-' . $group,
						'parent' => $id,
						'meta'   => array( 'class' => 'rooster-lms-bar-group' ),
					)
				);
				foreach ( $members as $n ) {
					$parents[ $n ] = $id . '-' . $group;
				}
			}
			foreach ( $items as $n => $item ) {
				$bar->add_node(
					array(
						'id'     => $id . '-' . $n,
						'parent' => $parents[ $n ] ?? $id,
						'title'  => $item[0],
						'href'   => $item[1],
					)
				);
			}
		}
	}

	private static function create_entries(): array {
		$entries = array();
		foreach ( Registry::entries() as $id => $entry ) {
			if ( Registry::CREATE === $entry['section'] && Registry::plugin_active( (string) $entry['plugin'] ) && Registry::can( $entry ) && Registry::registered( $entry ) ) {
				$entries[ $id ] = $entry + array( 'url' => Registry::page_url( $entry ) );
			}
		}
		if ( array() === $entries ) {
			return array();
		}
		$selected = Personas::selected( get_current_user_id() );
		$shown    = array_filter( $entries, static fn( array $e ): bool => Personas::matches( (array) $e['audiences'], $selected ) );
		return Registry::by_group( Registry::CREATE, array() === $shown ? $entries : $shown );
	}

	private static function create_node( \WP_Admin_Bar $bar, array $create, string $label ): void {
		$id = self::NODE . '-' . Registry::CREATE;
		$bar->add_node(
			array(
				'id'     => $id,
				'parent' => self::NODE,
				'title'  => esc_html( $label ),
				'href'   => CreatePage::url(),
				'meta'   => array( 'class' => 'rooster-lms-bar-section rooster-lms-menu-' . Registry::CREATE ),
			)
		);
		foreach ( $create as $group => $entries ) {
			$group_id = $id . '-' . $group;
			$bar->add_group(
				array(
					'id'     => $group_id,
					'parent' => $id,
					'meta'   => array( 'class' => 'rooster-lms-bar-group rooster-lms-menu-' . self::section_of_group( (string) $group ) ),
				)
			);
			foreach ( $entries as $entry ) {
				$bar->add_node(
					array(
						'id'     => $id . '-' . $entry['id'],
						'parent' => $group_id,
						'title'  => esc_html( (string) $entry['title'] ),
						'href'   => (string) $entry['url'],
					)
				);
			}
		}
	}

	public static function section_of_group( string $group ): string {
		foreach ( self::KEYS as $key ) {
			if ( Registry::CREATE !== $key && in_array( $group, Registry::group_keys( $key ), true ) ) {
				return $key;
			}
		}
		return Registry::CREATE !== $group && in_array( $group, self::KEYS, true ) ? $group : Registry::CREATE;
	}

	public function enqueue(): void {
		if ( ! is_admin() && ! is_admin_bar_showing() ) {
			return;
		}
		if ( ! is_user_logged_in() || array() === self::sections() ) {
			return;
		}
		wp_enqueue_style( self::STYLE, plugins_url( 'assets/admin/menu.css', ROOSTER_LMS_FILE ), is_admin() ? array() : array( 'admin-bar' ), ROOSTER_LMS_VERSION );
	}
}
