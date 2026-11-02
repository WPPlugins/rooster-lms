<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class AdminGuard {

	private const PASS_THROUGH = array( 'admin-post.php', 'async-upload.php' );

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'admin_init', array( $this, 'guard' ), 1 );
		add_filter( 'login_redirect', array( $this, 'login_redirect' ), 10, 3 );
		add_filter( 'show_admin_bar', array( $this, 'admin_bar' ), 20 );
	}

	public function guard(): void {
		$target = $this->redirect_target();
		if ( null === $target ) {
			return;
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( $target ), 302 );
		exit;
	}

	public function redirect_target(): ?string {
		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return null;
		}
		$page = (string) ( $GLOBALS['pagenow'] ?? '' );
		if ( in_array( $page, self::PASS_THROUGH, true ) ) {
			return null;
		}
		if ( ! self::is_guarded( get_current_user_id() ) ) {
			return null;
		}
		$url = self::landing_url();
		return '' !== $url ? $url : home_url( '/' );
	}

	public function login_redirect( $redirect_to, $requested = '', $user = null ) {
		if ( ! $user instanceof \WP_User ) {
			return $redirect_to;
		}
		if ( ! self::is_guarded( (int) $user->ID ) ) {
			$asked = is_string( $requested ) ? $requested : '';
			if ( ( '' === $asked || admin_url() === $asked ) && ! user_can( $user, 'edit_posts' ) && \RoosterLMS\Account\AccountUrls::has_page() ) {
				return \RoosterLMS\Account\AccountUrls::url();
			}
			return $redirect_to;
		}
		$url = self::landing_url();
		return '' !== $url ? $url : $redirect_to;
	}

	public static function landing_url(): string {
		if ( \RoosterLMS\Account\AccountUrls::has_page() ) {
			return \RoosterLMS\Account\AccountUrls::url( '', \RoosterLMS\Account\AccountMode::STAFF->value );
		}
		return self::portal_url();
	}

	public function admin_bar( $show ) {
		return self::is_guarded( get_current_user_id() ) ? false : $show;
	}

	public static function is_guarded( int $user_id ): bool {
		if ( $user_id <= 0 || true !== Settings::get( 'keep_managers_out_admin' ) ) {
			return false;
		}
		$staff = MemberRole::MANAGER->value | MemberRole::INSTRUCTOR->value | MemberRole::REPORTER->value;
		$is_staff = false;
		foreach ( Services::member_repo()->current_for_users( array( $user_id ) )[ $user_id ] ?? array() as $membership ) {
			$is_staff = $is_staff || 0 !== ( $membership->roles & $staff );
		}
		if ( ! $is_staff || array() === OrgScope::for_user( $user_id )->org_ids( $staff ) ) {
			return false;
		}
		if ( array() !== Services::course_staff()->instructed_course_ids( $user_id ) ) {
			return false;
		}
		return ! ProtectedAccounts::is_protected( $user_id );
	}

	public static function portal_url(): string {
		$page_id = (int) Settings::get( 'portal_page_id' );
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return '';
		}
		$translations = Providers::current()->post_translations( $page_id );
		$current      = Switcher::current();
		if ( isset( $translations[ $current ] ) && 'publish' === get_post_status( $translations[ $current ] ) ) {
			$page_id = (int) $translations[ $current ];
		}
		$url = get_permalink( $page_id );
		return is_string( $url ) ? $url : '';
	}
}
