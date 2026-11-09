<?php

namespace RoosterLMS\S1b;

use RoosterLMS\Account\Render\Notifications;
use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\CourseLinksBox;
use RoosterLMS\Admin\CourseScheduleBox;
use RoosterLMS\Admin\Plans\OrgPlanTab;
use RoosterLMS\Admin\Plans\PlanHandlers;
use RoosterLMS\Admin\Plans\PlansPage;
use RoosterLMS\Admin\Venues\VenuesPage;
use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Render\Plans;
use RoosterLMS\Blocks\Render\PlansData;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Plans\PlansModule;
use RoosterLMS\Plans\PlanService;
use RoosterLMS\Rest\AccountNotificationsController;
use RoosterLMS\Rest\PlansController;

defined( 'ABSPATH' ) || exit;

final class Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_action( 'rest_api_init', array( self::class, 'routes' ) );

		add_action( 'init', array( self::class, 'register_block' ), 20 );
		add_action( 'init', array( self::class, 'add_shortcode' ) );
		add_filter( 'rooster_lms_elementor_blocks', array( self::class, 'elementor_blocks' ) );
		add_action( 'rooster_lms_plan_changed', array( PlansData::class, 'flush' ), 10, 0 );
		add_action( 'save_post_' . PlansModule::POST_TYPE, array( PlansData::class, 'on_post' ), 30, 1 );
		add_action( 'deleted_post', array( self::class, 'deleted_post' ), 30, 2 );

		add_action( 'rooster_lms_plan_expiring', array( PlanNotices::class, 'on_expiring' ), 10, 4 );
		add_action( 'rooster_lms_plan_status_changed', array( PlanNotices::class, 'on_status' ), 10, 4 );
		add_action( 'rooster_lms_plan_status_changed', array( PortalPlan::class, 'on_status' ), 20, 3 );
		add_action( 'rooster_lms_plan_assigned', array( PortalPlan::class, 'on_assigned' ), 20, 3 );

		add_action( 'rooster_lms_programme_changed', array( LapseGuard::class, 'on_programme_changed' ), 20, 4 );

		add_filter( 'rooster_lms_account_sections', array( Notifications::class, 'add' ) );

		add_filter( 'render_block_rooster-lms/enrol-button', array( CourseFront::class, 'after_enrol' ), 30, 3 );
		add_filter( 'render_block_rooster-lms/org-portal', array( PortalPlan::class, 'portal' ), 10, 2 );
		add_filter( 'render_block_rooster-lms/org-dashboard', array( PortalPlan::class, 'dashboard' ), 10, 2 );

		add_action( 'rooster_lms_live_sessions_changed', array( Catalogue::class, 'forget' ), 10, 0 );
		add_action( 'save_post_' . PostTypes::COURSE, array( Catalogue::class, 'forget' ), 30, 0 );

		if ( is_admin() ) {
			$this->register_admin();
		}
	}

	private function register_admin(): void {
		add_action( 'admin_menu', array( self::class, 'admin_menu' ) );
		$handlers = new PlanHandlers();
		foreach ( PlanHandlers::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $handlers, $method ) );
		}
		$venues = new VenuesPage();
		foreach ( VenuesPage::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $venues, $method ) );
		}
		$schedule = new CourseScheduleBox();
		$links    = new CourseLinksBox();
		add_action( 'add_meta_boxes_' . PostTypes::COURSE, array( $schedule, 'add' ), 10, 0 );
		add_action( 'add_meta_boxes_' . PostTypes::COURSE, array( $links, 'add' ), 10, 0 );
		add_action( 'save_post_' . PostTypes::COURSE, array( $schedule, 'save' ), 22, 1 );
		add_action( 'save_post_' . PostTypes::COURSE, array( $links, 'save' ), 23, 1 );
		add_filter( 'redirect_post_location', array( $links, 'redirect_location' ), 10, 2 );
		add_action( 'admin_post_' . CourseLinksBox::NEXT_EDITION, array( CourseLinksBox::class, 'next_edition' ) );
		add_action( 'add_meta_boxes_' . PlansModule::POST_TYPE, array( self::class, 'plan_post_box' ), 10, 1 );
		add_filter( 'rooster_lms_org_admin_tabs', array( OrgPlanTab::class, 'tabs' ) );
		add_action( 'rooster_lms_org_admin_tab_' . OrgPlanTab::TAB, array( OrgPlanTab::class, 'render' ) );
		add_action( 'rooster_lms_org_admin_save_' . OrgPlanTab::TAB, array( OrgPlanTab::class, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'admin_assets' ), 20 );
		add_action( 'admin_notices', array( self::class, 'org_notice' ) );
	}

	public static function autoloaded( string $name ): mixed {
		$all = wp_load_alloptions();
		return isset( $all[ $name ] ) ? maybe_unserialize( $all[ $name ] ) : null;
	}

	public static function routes(): void {
		( new PlansController() )->register_routes();
		( new AccountNotificationsController() )->register_routes();
	}

	public static function register_block(): void {
		$dir = BlockRegistry::build_dir() . Plans::NAME;
		if ( ! is_file( $dir . '/block.json' ) || BlockRegistry::is_registered( Plans::NAME ) ) {
			return;
		}
		$type = register_block_type( $dir, array( 'render_callback' => array( Plans::class, 'render' ) ) );
		if ( false === $type ) {
			return;
		}
		$handle = generate_block_asset_handle( 'rooster-lms/' . Plans::NAME, 'editorScript' );
		if ( wp_script_is( $handle, 'registered' ) ) {
			wp_set_script_translations( $handle, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		}
	}

	public static function add_shortcode(): void {
		add_shortcode( Plans::SHORTCODE, array( Plans::class, 'shortcode' ) );
	}

	public static function elementor_blocks( $blocks ) {
		if ( is_array( $blocks ) ) {
			$blocks[] = Plans::NAME;
		}
		return $blocks;
	}

	public static function deleted_post( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && PlansModule::POST_TYPE === $post->post_type ) {
			PlansData::flush();
		}
		unset( $post_id );
	}

	public static function admin_menu(): void {
		add_submenu_page( AdminModule::PARENT, __( 'Plans', 'rooster-lms' ), __( 'Plans', 'rooster-lms' ), PlanService::CAP, PlansPage::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( new PlansPage(), 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		add_submenu_page( AdminModule::PARENT, __( 'Venues', 'rooster-lms' ), __( 'Venues', 'rooster-lms' ), VenuesPage::CAP, VenuesPage::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( new VenuesPage(), 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule::SETTINGS_CAP.
	}

	public static function admin_assets( $hook_suffix ): void {
		$hook_suffix = is_string( $hook_suffix ) ? $hook_suffix : '';
		$plans       = AdminModule::is_page( $hook_suffix, PlansPage::SLUG );
		if ( $plans || AdminModule::is_page( $hook_suffix, VenuesPage::SLUG ) ) {
			\RoosterLMS\UI\Assets::enqueue_admin();
			wp_enqueue_style( \RoosterLMS\UI\Assets::ADMIN_STYLE );
			wp_add_inline_style( 'rooster-lms-admin', '.rooster-lms-plans__order{white-space:nowrap}.rooster-lms-plans__handle{cursor:move;color:#8c8f94}.rooster-lms-plans-table tr[draggable]{cursor:default}.rooster-lms-inline-form{display:inline-block;margin:0 4px 4px 0}' );
		}
		if ( $plans ) {
			$dir   = (string) apply_filters( 'rooster_lms_admin_build_dir', ROOSTER_LMS_DIR . 'build/admin' );
			$asset = $dir . '/plans.asset.php';
			if ( is_file( $asset ) ) {
				$meta = require $asset;
				wp_enqueue_script( PlansPage::SCRIPT, plugins_url( 'build/admin/plans.js', ROOSTER_LMS_FILE ), (array) ( $meta['dependencies'] ?? array() ), (string) ( $meta['version'] ?? ROOSTER_LMS_VERSION ), array( 'in_footer' => true ) );
			}
		}
	}

	public static function org_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! str_ends_with( (string) $screen->id, '_page_' . AdminModule::ORGS_SLUG ) || 'edit' !== \RoosterLMS\Admin\Request::action() || OrgPlanTab::TAB === \RoosterLMS\Admin\Request::key( 'tab' ) ) {
			return;
		}
		$org_id = \RoosterLMS\Admin\Request::org();
		$a      = $org_id > 0 ? OrgPlan::current( $org_id ) : null;
		if ( null === $a ) {
			return;
		}
		$text = OrgPlan::banner( $a, OrgPlan::titles( array( $a->plan_id ), \RoosterLMS\I18n\Switcher::current() )[ $a->plan_id ] ?? '' );
		if ( '' !== $text ) {
			printf( '<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>', esc_html( $text ), esc_url( OrgPlanTab::url( $org_id ) ), esc_html__( 'Open the plan', 'rooster-lms' ) );
		}
	}

	public static function plan_post_box( $post = null ): void {
		unset( $post );
		add_meta_box(
			'rooster-lms-plan-settings',
			__( 'Plan settings', 'rooster-lms' ),
			static function ( $post ): void {
				$plan_id = $post instanceof \WP_Post ? \RoosterLMS\Domain\Services::plan_repo()->id_for_post( (int) $post->ID ) : 0;
				echo '<div class="rooster-lms rooster-lms-plan-settings"><p>' . esc_html__( 'Seats, term, price, call to action and badge are set on the plan\'s screen; this post holds its texts (title, short line as the excerpt, features as the content, one per line).', 'rooster-lms' ) . '</p>';
				if ( $plan_id > 0 && current_user_can( PlanService::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
					echo '<p>' . wp_kses( \RoosterLMS\UI\Ui::button( __( 'Open the plan\'s settings', 'rooster-lms' ), 'secondary', array( 'href' => PlansPage::edit_url( $plan_id ) ) ), \RoosterLMS\UI\Kses::admin() ) . '</p>';
				}
				echo '</div>';
			},
			PlansModule::POST_TYPE,
			'side',
			'high'
		);
	}
}
