<?php

namespace RoosterLMS\Elementor;

use RoosterLMS\Account\AccountMenu;
use RoosterLMS\Account\AccountMode;
use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Core\Settings;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\UI\Theme;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\AdminGuard;

defined( 'ABSPATH' ) || exit;

final class AccountLinks {

	public const MODES = array( 'list', 'icon' );

	private static int $count = 0;

	public static function render( array $settings ): string {
		$mode = isset( $settings['mode'] ) && in_array( $settings['mode'], self::MODES, true ) ? (string) $settings['mode'] : 'list';
		if ( 'icon' === $mode ) {
			return self::icon_mode( $settings, get_current_user_id() > 0 ? array() : self::links( $settings ) );
		}
		$links = self::links( $settings );
		$html  = '';
		foreach ( $links as $link ) {
			$html .= '<li><a class="rooster-lms-account-links__' . esc_attr( $link[2] ) . '" href="' . esc_url( $link[0] ) . '">' . esc_html( $link[1] ) . '</a></li>';
		}
		return '<nav class="rooster-lms rooster-lms-account-links" aria-label="' . esc_attr__( 'Account', 'rooster-lms' ) . '"><ul>' . $html . '</ul></nav>';
	}

	private static function text( array $settings, string $key, string $fallback ): string {
		$value = isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ? trim( sanitize_text_field( (string) $settings[ $key ] ) ) : '';
		return '' !== $value ? $value : $fallback;
	}

	private static function links( array $settings ): array {
		$here  = Request::url();
		$links = array();
		if ( get_current_user_id() <= 0 ) {
			$links[] = array( \RoosterLMS\Account\AccountUrls::login_url( $here ), self::text( $settings, 'loginLabel', __( 'Log in', 'rooster-lms' ) ), 'login' );
			if ( get_option( 'users_can_register' ) ) {
				$links[] = array( \RoosterLMS\Registration\Front\Urls::register_url(), self::text( $settings, 'registerLabel', __( 'Register', 'rooster-lms' ) ), 'register' );
			}
			return $links;
		}
		Interactivity::no_page_cache();
		$has_account = AccountUrls::has_page();
		$url         = self::page_url( $settings['myCoursesPage'] ?? 0 );
		if ( '' === $url && $has_account ) {
			$url = AccountUrls::url( 'courses', AccountMode::LEARNER->value );
		}
		if ( '' !== $url ) {
			$links[] = array( $url, self::text( $settings, 'myCoursesLabel', __( 'My courses', 'rooster-lms' ) ), 'my-courses' );
		}
		$portal = AdminGuard::portal_url();
		$ctx    = OrgContext::resolve();
		if ( null !== $ctx && array() !== $ctx->tabs() ) {
			$org_args = \RoosterLMS\Account\OrgChoice::scope_link_args( get_current_user_id(), $ctx->scope );
			$portal   = '' !== $portal ? ( array() === $org_args ? $portal : add_query_arg( $org_args, $portal ) ) : ( $has_account ? AccountUrls::url( 'organisation', AccountMode::STAFF->value, $org_args ) : '' );
			if ( '' !== $portal ) {
				$links[] = array( $portal, self::text( $settings, 'portalLabel', __( 'Organisation portal', 'rooster-lms' ) ), 'portal' );
			}
		}
		$account = self::page_url( $settings['accountPage'] ?? 0 );
		$links[] = array( '' !== $account ? $account : AccountUrls::url(), self::text( $settings, 'accountLabel', __( 'My account', 'rooster-lms' ) ), 'account' );
		$links[] = array( $has_account ? AccountUrls::logout_url() : wp_logout_url( $here ), self::text( $settings, 'logoutLabel', __( 'Log out', 'rooster-lms' ) ), 'logout' );
		return $links;
	}

	public static function page_url( $page ): string {
		$page_id = is_numeric( $page ) ? (int) $page : 0;
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return '';
		}
		$lang = Switcher::current();
		foreach ( Providers::current()->post_translations( $page_id ) as $code => $translation ) {
			if ( (int) $translation !== $page_id && Language::normalize( (string) $code ) === $lang && 'publish' === get_post_status( (int) $translation ) ) {
				$page_id = (int) $translation;
				break;
			}
		}
		$url = get_permalink( $page_id );
		return is_string( $url ) ? $url : '';
	}

	private static function icon_mode( array $settings, array $links ): string {
		++self::$count;
		$id         = 'rooster-lms-account-' . self::$count;
		$show_label = ! isset( $settings['showButtonText'] ) || 'yes' === $settings['showButtonText'] || true === $settings['showButtonText'];
		$user       = wp_get_current_user();
		$action     = ! empty( $settings['action'] ) && function_exists( 'rooster_icon' ) && Theme::declares( 'C11' );
		if ( ! $user instanceof \WP_User || $user->ID <= 0 ) {
			$label = self::text( $settings, 'buttonLabel', self::text( $settings, 'loginLabel', __( 'Log in', 'rooster-lms' ) ) );
			if ( $action ) {
				return '<div class="rooster-lms rooster-lms-account rooster-lms-account--guest" data-rl-account="guest">'
					. '<a class="rooster-lms-account__button' . self::action_class() . '" href="' . esc_url( $links[0][0] ) . '" aria-haspopup="dialog" aria-controls="' . esc_attr( $id ) . '-dialog">'
					. self::action_inner( $label ) . '</a>'
					. self::dialog( $id, $settings, $links )
					. ( self::register_popup() && '' !== self::register_link( $links ) ? self::register_dialog( $id, $settings ) : '' ) . '</div>';
			}
			$register = self::register_link( $links );
			$parts  = $show_label && '' !== $register && 1 === substr_count( $label, '/' ) ? array_map( 'trim', explode( '/', $label, 2 ) ) : array();
			$split  = 2 === count( $parts ) && '' !== $parts[0] && '' !== $parts[1];
			$signup = $split ? '<span class="rooster-lms-account__label rooster-lms-account__sep" aria-hidden="true">/</span>'
				. '<a class="rooster-lms-account__label rooster-lms-account__signup" href="' . esc_url( $register ) . '"' . ( self::register_popup() ? ' data-rl-open="register" aria-haspopup="dialog" aria-controls="' . esc_attr( $id ) . '-register"' : '' ) . '>' . esc_html( $parts[1] ) . '</a>' : '';
			return '<div class="rooster-lms rooster-lms-account rooster-lms-account--guest' . ( $split ? ' rooster-lms-account--split' : '' ) . '" data-rl-account="guest">'
				. '<a class="rooster-lms-account__button" href="' . esc_url( $links[0][0] ) . '" aria-haspopup="dialog" aria-controls="' . esc_attr( $id ) . '-dialog">'
				. '<span class="rooster-lms-icon-button">' . CourseSearch::icon( 'user' ) . '</span>'
				. '<span class="rooster-lms-account__label' . ( $show_label ? '' : ' screen-reader-text' ) . '">' . esc_html( $split ? $parts[0] : $label ) . '</span></a>'
				. $signup
				. self::dialog( $id, $settings, $links )
				. ( self::register_popup() && '' !== $register ? self::register_dialog( $id, $settings ) : '' ) . '</div>';
		}
		$viewer = AccountViewer::for_user( (int) $user->ID );
		if ( null === $viewer ) {
			return '';
		}
		Interactivity::no_page_cache();
		$label = self::text( $settings, 'accountLabel', __( 'My account', 'rooster-lms' ) );
		/* translators: %s: the member's first name. */
		$greeting = sprintf( __( 'Hey, %s', 'rooster-lms' ), $viewer->first_name() );
		$phone = AccountMenu::phone();
		$menu  = AccountMenu::render( $viewer, $settings, $id, $phone ) . '</div>';
		$opens = ' aria-expanded="false" aria-controls="' . esc_attr( $id ) . '-menu"' . ( $phone ? ' aria-haspopup="dialog"' : '' );
		if ( $action ) {
			return '<div class="rooster-lms rooster-lms-account rooster-lms-account--member" data-rl-account="member">'
				. '<button type="button" class="rooster-lms-account__button' . self::action_class() . '"' . $opens . '>'
				. self::action_inner( $viewer->first_name(), 'user-check' ) . '</button>' . $menu;
		}
		return '<div class="rooster-lms rooster-lms-account rooster-lms-account--member" data-rl-account="member">'
			. '<button type="button" class="rooster-lms-account__button rooster-lms-account__pill"' . $opens . '>'
			. '<span class="rooster-lms-account__pill-icon">' . CourseSearch::icon( 'user' ) . '</span>'
			. '<span class="rooster-lms-account__greeting' . ( $show_label ? '' : ' screen-reader-text' ) . '">' . esc_html( $greeting ) . '</span>'
			. '<span class="rooster-lms-account__caret" aria-hidden="true"></span>'
			. '<span class="screen-reader-text">' . esc_html( $label ) . '</span></button>' . $menu;
	}

	private static function action_class(): string {
		$labeled = function_exists( 'rooster_setting' ) ? (array) rooster_setting( 'general', 'header_action_labels', array() ) : array();
		return ' rooster-action rooster-action--account' . ( in_array( 'account', $labeled, true ) ? ' rooster-action--labeled' : '' );
	}

	private static function action_inner( string $text, string $icon = 'user' ): string {
		$size = array(
			'width'  => 22,
			'height' => 22,
		);
		$svg  = (string) rooster_icon( $icon, $size );
		return ( '' !== $svg ? $svg : (string) rooster_icon( 'user', $size ) ) . '<span class="rooster-action__label">' . esc_html( $text ) . '</span>';
	}

	private static function dialog( string $id, array $settings, array $links ): string {
		$here     = Request::url();
		$register = '';
		foreach ( $links as $link ) {
			if ( 'register' === $link[2] ) {
				$register = '<p class="rooster-lms-account__register">' . esc_html__( 'No account yet?', 'rooster-lms' ) . ' <a class="rooster-lms-account__register-link" href="' . esc_url( $link[0] ) . '"' . ( self::register_popup() ? ' data-rl-open="register"' : '' ) . '>' . esc_html( $link[1] ) . '</a></p>';
			}
		}
		$title = self::text( $settings, 'loginLabel', __( 'Log in', 'rooster-lms' ) );
		$title = 1 === substr_count( $title, '/' ) ? trim( explode( '/', $title, 2 )[0] ) : $title;
		return '<dialog class="rooster-lms-dialog rooster-lms-account__dialog" id="' . esc_attr( $id ) . '-dialog" data-rl-dialog="login" aria-labelledby="' . esc_attr( $id ) . '-title"' . Markup::ui_attr( 'login-dialog' ) . '>'
			. '<form class="rooster-lms-account__form" method="post" action="' . esc_url( \RoosterLMS\Account\LoginPost::dialog_action() ) . '" data-session="' . esc_url( rest_url( 'rooster-lms/v1/session' ) ) . '" novalidate>'
			. '<div class="rooster-lms-dialog__header"><h2 class="rooster-lms-dialog__title" id="' . esc_attr( $id ) . '-title">' . esc_html( $title ) . '</h2>'
			. '<button type="button" class="rooster-lms-account__close" data-rl-close>' . CourseSearch::icon( 'close' ) . '<span class="screen-reader-text">' . esc_html__( 'Close', 'rooster-lms' ) . '</span></button></div>'
			. '<div class="rooster-lms-dialog__body">'
			. '<div class="rooster-lms-notice rooster-lms-notice--destructive rooster-lms-account__error" role="alert" hidden></div>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '-log">' . esc_html__( 'Username or e-mail address', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="text" name="log" id="' . esc_attr( $id ) . '-log" autocomplete="username" required></p>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '-pwd">' . esc_html__( 'Password', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="password" name="pwd" id="' . esc_attr( $id ) . '-pwd" autocomplete="current-password" required></p>'
			. '<p class="rooster-lms-account__row"><label class="rooster-lms-account__remember"><input class="rooster-lms-account__remember-check" type="checkbox" name="rememberme" value="forever"> ' . esc_html__( 'Remember me', 'rooster-lms' ) . '</label>'
			. '<a class="rooster-lms-account__lost" href="' . esc_url( \RoosterLMS\Account\PasswordReset::lost_url( $here ) ) . '">' . esc_html__( 'Lost your password?', 'rooster-lms' ) . '</a></p>'
			. '<input type="hidden" name="redirect_to" value="' . esc_url( $here ) . '">'
			. '<p class="rooster-lms-account__actions"><button type="submit" name="wp-submit" class="rooster-lms-button rooster-lms-button--primary rooster-lms-account__submit">' . esc_html( $title ) . '</button></p>'
			. $register
			. '</div></form></dialog>';
	}

	public static function register_popup(): bool {
		return (bool) get_option( 'users_can_register' ) && 'page' !== Settings::get( 'register_opens' );
	}

	private static function register_link( array $links ): string {
		foreach ( $links as $link ) {
			if ( 'register' === $link[2] ) {
				return $link[0];
			}
		}
		return '';
	}

	private static function register_dialog( string $id, array $settings ): string {
		$title = self::text( $settings, 'registerLabel', __( 'Register', 'rooster-lms' ) );
		$url   = add_query_arg( 'lang', Switcher::current(), rest_url( 'rooster-lms/v1/register/form' ) );
		return '<dialog class="rooster-lms-dialog rooster-lms-account__dialog rooster-lms-account__register-dialog" id="' . esc_attr( $id ) . '-register" data-rl-dialog="register" data-form="' . esc_url( $url ) . '" aria-labelledby="' . esc_attr( $id ) . '-register-title"' . Markup::ui_attr( 'login-dialog/register' ) . '>'
			. '<div class="rooster-lms-dialog__header"><h2 class="rooster-lms-dialog__title" id="' . esc_attr( $id ) . '-register-title">' . esc_html( $title ) . '</h2>'
			. '<button type="button" class="rooster-lms-account__close" data-rl-close>' . CourseSearch::icon( 'close' ) . '<span class="screen-reader-text">' . esc_html__( 'Close', 'rooster-lms' ) . '</span></button></div>'
			. '<div class="rooster-lms-dialog__body" data-rl-register-body><p class="rooster-lms-account__loading">' . esc_html__( 'Loading…', 'rooster-lms' ) . '</p></div>'
			. '</dialog>';
	}
}
