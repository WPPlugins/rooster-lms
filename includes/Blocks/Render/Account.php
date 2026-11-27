<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Account\AccountMode;
use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\Icons;
use RoosterLMS\Account\OrgChoice;
use RoosterLMS\Account\Section;
use RoosterLMS\Account\Sections;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Dock;
use RoosterLMS\UI\EarlyScripts;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class Account {

	public static bool $inside = false;

	private static int $count = 0;

	public static function attributes( array $attributes ): array {
		$section = isset( $attributes['defaultSection'] ) && is_string( $attributes['defaultSection'] ) ? sanitize_key( $attributes['defaultSection'] ) : '';
		return array( 'defaultSection' => '' !== $section ? $section : 'dashboard' );
	}

	public static function render( array $attributes = array(), string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		Assets::enqueue_account();
		$viewer = AccountViewer::current();
		if ( null === $viewer ) {
			$guest = array(
				'class'           => 'rooster-lms-account-page--guest',
				'data-rooster-ui' => Markup::ui( 'account' ),
			);
			return '<div ' . Markup::wrapper( 'account-page', $block, $guest ) . '>' . self::login() . '</div>';
		}
		Interactivity::no_page_cache();
		$requested = AccountMode::tryFrom( Request::key( AccountUrls::MODE_ARG ) );
		if ( null !== $requested ) {
			AccountViewer::request_mode( $requested );
		}
		$teaching = \RoosterLMS\CourseBuilder\Portal\Teaching::prepare( $viewer, null !== $requested );
		$mode     = $viewer->mode();
		$sections = Sections::for_viewer( $viewer, $mode );
		$slug     = '' !== $teaching ? $teaching : Request::key( AccountUrls::SECTION_ARG );
		$current  = Sections::resolve( $viewer, $mode, '' !== $slug ? $slug : $attributes['defaultSection'] );
		++self::$count;
		$id   = 'rooster-lms-account-' . self::$count;
		self::$inside = true;
		$body         = null === $current ? Markup::notice( __( 'There is nothing to show here yet.', 'rooster-lms' ) ) : $current->render( $viewer );
		self::$inside = false;
		$dock = Dock::attributes( Dock::NAV );
		$fold = Dock::panel_state( Dock::NAV )['folded'];
		$html = '<aside ' . Dock::panel_attributes( Dock::NAV, 'rooster-lms-account-page__sidebar' ) . '>'
			. Dock::head( __( 'Menu', 'rooster-lms' ), $dock['data-rl-dock-layout'], $fold ) . self::profile( $viewer ) . self::org_switch( $viewer, $id ) . self::mode_switch( $viewer, $mode, $id )
			. self::nav( $viewer, $mode, $sections, $current, $id ) . '</aside>'
			. '<section class="rooster-lms-account-page__content" aria-labelledby="' . esc_attr( $id ) . '-title" data-rl-section="' . esc_attr( null === $current ? '' : $current->slug ) . '"' . Markup::ui_attr( 'account/' . ( null === $current ? 'none' : $current->slug ) ) . '>'
			. '<h2 class="rooster-lms-account-page__title" id="' . esc_attr( $id ) . '-title">' . esc_html( null === $current ? __( 'My account', 'rooster-lms' ) : $current->label ) . '</h2>'
			. $body . '</section>'
			. self::logout_dialog( $id );
		return EarlyScripts::after(
			'<div ' . Markup::wrapper(
				'account-page',
				$block,
				array(
					'data-rl-account-page' => '',
					'data-mode'            => $mode->value,
					'data-rooster-ui'      => Markup::ui( 'account' ),
				) + $dock
			) . '>' . $html . '</div>',
			'document.querySelectorAll("[data-rl-account-page]").forEach(function(e){e.classList.add("is-js");});'
		);
	}

	private static function login(): string {
		$password = \RoosterLMS\Account\PasswordReset::card();
		if ( '' !== $password ) {
			return $password;
		}
		$back = \RoosterLMS\Account\LoginPost::back();
		if ( '' === $back ) {
			$back = \RoosterLMS\Account\AccountUrls::requested_back();
		}
		$form = wp_login_form(
			array(
				'echo'           => false,
				'redirect'       => '' !== $back ? $back : Request::url(),
				'form_id'        => 'rooster-lms-account-login',
				'label_username' => __( 'Username or e-mail address', 'rooster-lms' ),
				'remember'       => true,
				'value_username' => \RoosterLMS\Account\LoginPost::typed(),
			)
		);
		$form = str_replace( 'class="button button-primary"', 'class="button button-primary wp-element-button rooster-lms-button rooster-lms-button--primary"', (string) $form );
		$form = self::login_parts( \RoosterLMS\Account\LoginPost::to_this_page( $form ) );
		$html = '<div class="rooster-lms-card rooster-lms-account-page__login"><div class="rooster-lms-card__body">'
			. '<h2 class="rooster-lms-account-page__title">' . esc_html__( 'Log in to your account', 'rooster-lms' ) . '</h2>'
			. \RoosterLMS\Account\PasswordReset::done_notice()
			. \RoosterLMS\Account\LoginPost::error_html()
			. $form
			. '<p class="rooster-lms-account-page__login-links"><a class="rooster-lms-account-page__login-link" href="' . esc_url( \RoosterLMS\Account\PasswordReset::lost_url( Request::url() ) ) . '">' . esc_html__( 'Lost your password?', 'rooster-lms' ) . '</a>';
		if ( get_option( 'users_can_register' ) ) {
			$html .= ' <a class="rooster-lms-account-page__login-link" href="' . esc_url( \RoosterLMS\Registration\Front\Urls::register_url() ) . '">' . esc_html__( 'Register', 'rooster-lms' ) . '</a>';
		}
		return $html . '</p></div></div>';
	}

	private static function login_parts( string $form ): string {
		$tags = new \WP_HTML_Tag_Processor( $form );
		$own  = false;
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $tags->get_tag();
			if ( 'P' === $tag ) {
				$own = ! $tags->is_tag_closer() && 1 === preg_match( '/(^|\s)login-(username|password|remember)(\s|$)/', (string) $tags->get_attribute( 'class' ) );
				continue;
			}
			if ( $tags->is_tag_closer() ) {
				continue;
			}
			if ( 'FORM' === $tag ) {
				$tags->add_class( 'rooster-lms-account-page__login-form' );
			} elseif ( $own && 'LABEL' === $tag ) {
				$tags->add_class( null === $tags->get_attribute( 'for' ) ? 'rooster-lms-account-page__remember' : 'rooster-lms-account-page__label' );
			} elseif ( $own && 'INPUT' === $tag ) {
				$tags->add_class( 'checkbox' === $tags->get_attribute( 'type' ) ? 'rooster-lms-account-page__check' : 'rooster-lms-account-page__input' );
			}
		}
		return $tags->get_updated_html();
	}

	private static function profile( AccountViewer $viewer ): string {
		$avatar = \RoosterLMS\UI\Avatar::html( (int) ( $viewer->user instanceof \WP_User ? $viewer->user->ID : $viewer->user ), 64, 'rooster-lms-account-page__avatar', false );
		return '<div class="rooster-lms-account-page__profile">' . ( is_string( $avatar ) ? $avatar : '' )
			. '<div class="rooster-lms-account-page__who"><p class="rooster-lms-account-page__name">' . esc_html( $viewer->name() ) . '</p>'
			. self::role_lines( $viewer ) . '</div></div>';
	}

	private static function role_lines( AccountViewer $viewer ): string {
		$single = '<p class="rooster-lms-account-page__role">' . esc_html( self::role( $viewer ) ) . '</p>';
		if ( $viewer->scope->is_site_wide() || ! OrgChoice::shows( $viewer ) ) {
			return $single;
		}
		$rows = \RoosterLMS\Rest\MeOrganisationsController::memberships( $viewer->id(), \RoosterLMS\I18n\Switcher::current() );
		if ( count( $rows ) < 2 ) {
			return $single;
		}
		$labels = array();
		foreach ( \RoosterLMS\Orgs\MemberRole::cases() as $role ) {
			$labels[ $role->slug() ] = $role->label();
		}
		$items = '';
		foreach ( $rows as $row ) {
			$org   = in_array( 'manager', $row['roles'], true ) ? \RoosterLMS\Domain\Services::org_repo()->get( (int) $row['id'] ) : null;
			$named = null === $org ? $labels : array( 'manager' => \RoosterLMS\Orgs\ManagerTitles::role_label( \RoosterLMS\Orgs\MemberRole::MANAGER, $org ) ) + $labels;
			$facts = array( implode( ', ', array_map( static fn( string $slug ): string => $named[ $slug ] ?? $slug, $row['roles'] ) ) );
			foreach ( $row['units'] as $unit ) {
				/* translators: 1: the kind of unit (e.g. Department), 2: the unit's path. */
				$facts[] = sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $unit['label'], $unit['path'] );
			}
			if ( null !== $row['job_role'] && '' !== $row['job_role']['name'] ) {
				$facts[] = $row['job_role']['name'];
			}
			$facts[] = \RoosterLMS\Orgs\StaffStatus::label( $row['status'] );
			$items  .= '<li class="rooster-lms-account-page__membership" data-org="' . (int) $row['id'] . '"' . ( $row['chosen'] ? ' aria-current="true"' : '' ) . '>'
				. '<span class="rooster-lms-account-page__membership-title">' . esc_html( $row['name'] ) . '</span> '
				. '<span class="rooster-lms-account-page__role">' . esc_html( implode( ' · ', array_filter( $facts, static fn( string $fact ): bool => '' !== $fact ) ) ) . '</span></li>';
		}
		return '<ul class="rooster-lms-account-page__memberships" aria-label="' . esc_attr__( 'My organisations', 'rooster-lms' ) . '">' . $items . '</ul>';
	}

	private static function role( AccountViewer $viewer ): string {
		if ( $viewer->scope->is_site_wide() ) {
			return __( 'Site manager', 'rooster-lms' );
		}
		$orgs = $viewer->staff_org_ids();
		if ( array() !== $orgs ) {
			$mask = $viewer->scope->roles_in( $orgs[0] ) & ~\RoosterLMS\Orgs\MemberRole::LEARNER->value;
			$org = 0 !== ( $mask & \RoosterLMS\Orgs\MemberRole::MANAGER->value ) ? \RoosterLMS\Domain\Services::org_repo()->get( $orgs[0] ) : null;
			return implode( ', ', \RoosterLMS\Orgs\ManagerTitles::role_labels( $mask, $org ) );
		}
		if ( $viewer->is_staff() ) {
			return __( 'Instructor', 'rooster-lms' );
		}
		return __( 'Learner', 'rooster-lms' );
	}

	private static function org_switch( AccountViewer $viewer, string $id ): string {
		if ( ! OrgChoice::shows( $viewer ) ) {
			return '';
		}
		$chosen = OrgChoice::for_viewer( $viewer );
		$ids    = array_map( static fn( \RoosterLMS\Orgs\Membership $m ): int => (int) $m->org_id, \RoosterLMS\Domain\Services::member_repo()->memberships_of( $viewer->id() ) );
		$names  = \RoosterLMS\Domain\Services::org_repo()->names( $ids, \RoosterLMS\I18n\Switcher::current() );
		if ( count( $names ) < 2 ) {
			return '';
		}
		$options = '';
		foreach ( $names as $org_id => $name ) {
			$options .= '<option value="' . (int) $org_id . '"' . selected( (int) $org_id, $chosen, false ) . '>' . esc_html( $name ) . '</option>';
		}
		return '<form class="rooster-lms-account-page__org" method="get" action="' . esc_url( Request::base() ) . '" data-org="' . (int) $chosen . '">'
			. Markup::hidden_args( array( OrgChoice::ARG, 'rl_tab', 'rl_page', 'rl_after', 'rl_course', 'rl_view' ) )
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '-org">' . esc_html__( 'Organisation', 'rooster-lms' ) . '</label>'
			. '<select class="rooster-lms-select" id="' . esc_attr( $id ) . '-org" name="' . esc_attr( OrgChoice::ARG ) . '">' . $options . '</select></p>'
			. '<p>' . Ui::button( __( 'Show', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</p></form>';
	}

	private static function mode_switch( AccountViewer $viewer, AccountMode $mode, string $id ): string {
		if ( ! $viewer->is_staff() ) {
			return '';
		}
		$staff = AccountMode::STAFF === $mode;
		$other = $staff ? AccountMode::LEARNER : AccountMode::STAFF;
		$tip   = __( 'On: your instructor tools (dashboard, students, grading, analytics). Off: your own learning.', 'rooster-lms' );
		$url   = AccountUrls::page_url();
		$to    = '' !== $url ? AccountUrls::url( '', $other->value ) : Request::url( array( AccountUrls::MODE_ARG => $other->value ), array( AccountUrls::SECTION_ARG ) );
		return '<div class="rooster-lms-account-page__mode">'
			. '<label class="rooster-lms-toggle rooster-lms-toggle--end" title="' . esc_attr( $tip ) . '">'
			. '<input class="rooster-lms-toggle__input rooster-lms-account-page__mode-input" type="checkbox" role="switch" data-rl-mode-switch data-rl-href="' . esc_url( $to ) . '" aria-describedby="' . esc_attr( $id ) . '-mode-tip"' . checked( $staff, true, false ) . '>'
			. '<span class="rooster-lms-toggle__label">' . esc_html__( 'Instructor mode', 'rooster-lms' ) . '</span></label><span class="screen-reader-text" id="' . esc_attr( $id ) . '-mode-tip">' . esc_html( $tip ) . '</span>'
			. '<noscript><a class="rooster-lms-account-page__mode-link" href="' . esc_url( $to ) . '">' . esc_html( $staff ? __( 'Switch to learner mode', 'rooster-lms' ) : __( 'Switch to instructor mode', 'rooster-lms' ) ) . '</a></noscript>'
			. '</div>';
	}

	private static function nav( AccountViewer $viewer, AccountMode $mode, array $sections, ?Section $current, string $id ): string {
		$labels = Sections::group_labels();
		$groups = array();
		foreach ( $sections as $section ) {
			$groups[ $section->group ][] = $section;
		}
		$groups['account'] = $groups['account'] ?? array();
		$base              = AccountUrls::page_url();
		$html              = '';
		foreach ( Section::GROUPS as $group ) {
			if ( ! isset( $groups[ $group ] ) ) {
				continue;
			}
			$items = '';
			foreach ( $groups[ $group ] as $section ) {
				$on     = null !== $current && $current === $section;
				$url    = $section->is_link() ? $section->url : self::section_url( $section, $viewer, $mode, $base );
				$badge  = $section->is_link() ? null : $section->badge( $viewer );
				$tab    = $section->is_link() && str_starts_with( $url, admin_url() );
				$items .= '<li><a class="rooster-lms-account-page__link' . ( $on ? ' is-current' : '' ) . '" href="' . esc_url( $url ) . '" data-section="' . esc_attr( $section->slug ) . '"' . ( $on ? ' aria-current="page"' : '' ) . ( $tab ? ' target="_blank" rel="noopener"' : '' ) . '>'
					. Icons::svg( '' !== $section->icon ? $section->icon : 'dot' )
					. '<span class="rooster-lms-account-page__link-text">' . esc_html( $section->label ) . '</span>'
					. ( null !== $badge ? Ui::badge( Format::number( $badge ), 'primary sm' ) : '' )
					. ( $section->is_link() ? Icons::svg( 'external', 'rooster-lms-account-page__ext' ) : '' )
					. ( $tab ? '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span>' : '' )
					. '</a></li>';
			}
			if ( 'account' === $group ) {
				$items .= '<li><a class="rooster-lms-account-page__link rooster-lms-account-page__link--logout" href="' . esc_url( AccountUrls::logout_url() ) . '" data-rl-logout aria-haspopup="dialog">'
					. Icons::svg( 'logout' ) . '<span class="rooster-lms-account-page__link-text">' . esc_html__( 'Log out', 'rooster-lms' ) . '</span></a></li>';
			}
			$html .= '<div class="rooster-lms-account-page__group" data-group="' . esc_attr( $group ) . '">'
				. '<h3 class="rooster-lms-account-page__group-title" id="' . esc_attr( $id . '-' . $group ) . '">' . esc_html( $labels[ $group ] ) . '</h3>'
				. '<ul aria-labelledby="' . esc_attr( $id . '-' . $group ) . '">' . $items . '</ul></div>';
		}
		return '<button type="button" class="rooster-lms-account-page__nav-toggle" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '-nav">'
			. Icons::svg( 'menu' ) . '<span>' . esc_html__( 'Menu', 'rooster-lms' ) . '</span></button>'
			. '<nav class="rooster-lms-account-page__nav" id="' . esc_attr( $id ) . '-nav" aria-label="' . esc_attr__( 'My account', 'rooster-lms' ) . '">' . $html . '</nav>';
	}

	private static function section_url( Section $section, AccountViewer $viewer, AccountMode $mode, string $base ): string {
		$args = array( AccountUrls::SECTION_ARG => $section->slug );
		if ( $viewer->is_staff() ) {
			$args[ AccountUrls::MODE_ARG ] = $mode->value;
		}
		$args += OrgChoice::link_args( $viewer );
		if ( '' !== $base ) {
			return add_query_arg( $args, $base );
		}
		return Request::url( $args, array( 'rl_tab', 'rl_page', 'rl_org', 'rl_after', 'rl_view', 'rl_course', 'rl_from', 'rl_to', 'rl_range', 'rl_atab' ) );
	}

	private static function logout_dialog( string $id ): string {
		return Ui::dialog(
			$id . '-logout',
			__( 'Log out?', 'rooster-lms' ),
			'<p>' . esc_html__( 'You will need your password to log in again.', 'rooster-lms' ) . '</p>',
			__( 'Log out', 'rooster-lms' ),
			'destructive'
		);
	}
}
