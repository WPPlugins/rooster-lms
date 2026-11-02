<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Admin\AdminMenuSections;
use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;

defined( 'ABSPATH' ) || exit;

final class Chrome {

	private const ROOSTER_ONE_CHAT = 'admin.php?page=ai-eshop-dmm&dmm_tab=insights_chat';

	public const ROOSTER_ONE_ORG = 'https://wordpress.org/plugins/ai-eshop-optimizer/';

	public static function is_ours(): bool {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return false;
		}
		$page = (string) ( $GLOBALS['plugin_page'] ?? '' );
		if ( '' !== $page ) {
			return in_array( $page, self::page_slugs(), true ) && ( ! in_array( $page, AdminMenuSections::LTI_SLUGS, true ) || Registry::lti_under_us() );
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || $screen->is_block_editor() ) {
			return false;
		}
		if ( 'edit' === $screen->base ) {
			return in_array( $screen->post_type, array( PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ ), true );
		}
		return self::is_terms( $screen );
	}

	public static function is_terms( ?\WP_Screen $screen = null ): bool {
		$screen ??= function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && in_array( $screen->base, array( 'edit-tags', 'term' ), true ) && in_array( $screen->taxonomy, array( Taxonomies::COURSE_CATEGORY, Taxonomies::COURSE_TAG, Taxonomies::LESSON_CATEGORY ), true );
	}

	public static function page_slugs(): array {
		return array_merge( array( HomePage::SLUG, CreatePage::SLUG ), AdminModule::PAGES, array_keys( AdminMenuSections::S1_PAGES ), array_keys( AdminMenuSections::PE_PAGES ), self::HIDDEN_PAGES, array_keys( AdminMenuSections::PRO_PAGES ), AdminMenuSections::LTI_SLUGS, array_keys( AdminMenuSections::addon_pages() ) );
	}

	public const HIDDEN_PAGES = array(
		\RoosterLMS\Live\Lesson\AttendancePage::SLUG,
		\RoosterLMS\Import\Amelia\Admin\AmeliaPage::SLUG,
		\RoosterLMS\Import\ERoom\Admin\ERoomPage::SLUG,
		\RoosterLMS\Import\Posts\PersonsPage::SLUG,
		\RoosterLMS\CourseBuilder\BuilderPage::SLUG,
		\RoosterLMS\Admin\Courses\CoursesPage::SLUG,
		\RoosterLMS\Admin\CourseLearners\CourseLearnersPage::SLUG,
	);

	public static function ai_chat_url(): string {
		$url = class_exists( '\AIEO_Merchant_Chat' ) && current_user_can( 'manage_woocommerce' ) ? admin_url( self::ROOSTER_ONE_CHAT ) : self::ROOSTER_ONE_ORG; // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		$url = apply_filters( 'rooster_lms_ai_chat_url', $url );
		return is_string( $url ) ? esc_url_raw( $url ) : '';
	}

	public static function links(): array {
		$lang  = 'el' === strtolower( substr( get_user_locale(), 0, 2 ) ) ? 'el' : 'en';
		return array(
			'manual'    => 'https://rooster.systems/category/' . $lang . '/documentation/rooster-lms/',
			'help'      => 'https://rooster.systems/help-and-support/',
			'feedback'  => 'https://rooster.systems/help-and-support/feedback/',
			'chat'      => 'https://invite.viber.com/?g2=AQBLYG4uDl%2B7a1bwZ7%2FJ%2Bw6MeguHY3TT2Id2N%2FwfC%2F%2FnzlWGnVxA0eJPIk8L%2F4B%2B',
			'review'    => 'https://wordpress.org/support/plugin/rooster-lms/reviews/#new-post',
			'product'   => StatusRows::PRODUCT_URL,
			'directory' => 'https://wordpress.org/plugins/rooster-lms/',
			'pro'       => StatusRows::PRODUCT_URL,
		);
	}

	public static function welcome(): array {
		return array();
	}

	public static function status(): array {
		$pro = Registry::plugin_active( Registry::PRO );
		$lti = Registry::plugin_active( Registry::LTI );
		return array(
			'pro'           => $pro,
			'pro_installed' => $pro || Addons::installed( 'lms-pro' ),
			'pro_version'   => defined( 'ROOSTER_LMS_PRO_VERSION' ) ? (string) constant( 'ROOSTER_LMS_PRO_VERSION' ) : '',
			'lti'           => $lti,
			'lti_installed' => $lti || Addons::installed( 'lti' ),
			'lti_version'   => defined( 'ROOSTER_LTI_VERSION' ) ? (string) constant( 'ROOSTER_LTI_VERSION' ) : '',
		);
	}

	public static function icon( string $name, int $size = 18 ): string {
		return Icons::svg( Icons::UI[ $name ] ?? '', $size, 'rooster-lms-icon rooster-lms-icon--' . sanitize_html_class( $name ) );
	}
}
