<?php

namespace RoosterLMS\Account;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Elementor\AccountLinks;
use RoosterLMS\I18n\Format;
use RoosterLMS\Orgs\AdminGuard;

defined( 'ABSPATH' ) || exit;

final class AccountMenu {

	public static function links( AccountViewer $viewer, array $settings = array() ): array {
		$out = array(
			'learn' => array(),
			'staff' => array(),
			'admin' => self::admin_links( $viewer ),
		);
		if ( ! AccountUrls::has_page() ) {
			$courses = AccountLinks::page_url( $settings['myCoursesPage'] ?? 0 );
			if ( '' !== $courses ) {
				$out['learn'][] = self::link( 'my-courses', self::text( $settings, 'myCoursesLabel', __( 'My courses', 'rooster-lms' ) ), $courses, 'book' );
			}
			$out['learn'][] = self::link( 'account', self::text( $settings, 'accountLabel', __( 'My account', 'rooster-lms' ) ), AccountUrls::url(), 'gear' );
			$portal         = AdminGuard::portal_url();
			$ctx            = '' !== $portal ? OrgContext::resolve() : null;
			if ( null !== $ctx && array() !== $ctx->tabs() ) {
				$portal         = self::with_org( $viewer, $portal );
				$out['staff'][] = self::link( 'portal', self::text( $settings, 'portalLabel', __( 'Organisation portal', 'rooster-lms' ) ), $portal, 'organisation' );
			}
			return $out;
		}
		$staff = $viewer->is_staff();
		foreach ( Sections::for_viewer( $viewer, AccountMode::LEARNER ) as $section ) {
			if ( ! $section->is_link() ) {
				$out['learn'][] = self::link( $section->slug, $section->label, AccountUrls::url( $section->slug, $staff ? AccountMode::LEARNER->value : '' ), $section->icon, $section->badge( $viewer ) );
			}
		}
		if ( $staff ) {
			foreach ( Sections::for_viewer( $viewer, AccountMode::STAFF ) as $section ) {
				if ( 'both' === $section->mode || $section->is_link() ) {
					continue;
				}
				$out['staff'][] = self::link( $section->slug, $section->label, AccountUrls::url( $section->slug, AccountMode::STAFF->value, OrgChoice::link_args( $viewer ) ), $section->icon, $section->badge( $viewer ) );
			}
		}
		return $out;
	}

	public static function admin_links( AccountViewer $viewer ): array {
		if ( AdminGuard::is_guarded( $viewer->id() ) ) {
			return array();
		}
		$out = array();
		if ( $viewer->can( 'edit_rooster_courses' ) ) {
			$out[] = self::link( 'admin-courses', __( 'Courses', 'rooster-lms' ), admin_url( 'edit.php?post_type=' . PostTypes::COURSE ), 'book' );
		}
		if ( $viewer->can( AdminModule::ORGS_CAP ) ) {
			$out[] = self::link( 'admin-orgs', __( 'Organisations', 'rooster-lms' ), AdminModule::page_url( AdminModule::ORGS_SLUG ), 'organisation' );
		}
		if ( $viewer->can( AdminModule::REPORT_CAP ) ) {
			$out[] = self::link( 'admin-reports', __( 'Reports', 'rooster-lms' ), AdminModule::page_url( AdminModule::REPORT_SLUG ), 'chart' );
		}
		if ( $viewer->can( AdminModule::SETTINGS_CAP ) ) {
			$out[] = self::link( 'admin-settings', __( 'Settings', 'rooster-lms' ), AdminModule::page_url( AdminModule::SETTINGS_SLUG ), 'gear' );
		}
		return $out;
	}

	private static function with_org( AccountViewer $viewer, string $url ): string {
		$args = OrgChoice::link_args( $viewer );
		return array() === $args ? $url : add_query_arg( $args, $url );
	}

	private static function link( string $key, string $label, string $url, string $icon = '', ?int $badge = null ): array {
		return array(
			'key'   => $key,
			'label' => $label,
			'url'   => $url,
			'icon'  => $icon,
			'badge' => $badge,
		);
	}

	private static function text( array $settings, string $key, string $fallback ): string {
		$value = isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ? trim( sanitize_text_field( (string) $settings[ $key ] ) ) : '';
		return '' !== $value ? $value : $fallback;
	}

	public static function panels( AccountViewer $viewer, array $settings, string $id ): string {
		$links  = self::links( $viewer, $settings );
		$logout = AccountUrls::logout_url();
		$html   = '<div class="rooster-lms-account__panel rooster-lms-account__panel--learn">'
			. '<p class="rooster-lms-account__panel-head"><span class="rooster-lms-account__panel-title" id="' . esc_attr( $id ) . '-learn">' . esc_html__( 'Learning area', 'rooster-lms' ) . '</span>'
			. '<span class="rooster-lms-account__name">' . esc_html( $viewer->name() ) . '</span></p>'
			. self::items( $links['learn'], $id . '-learn', 'rooster-lms-account__links rooster-lms-account__links--cols' )
			. '<hr class="rooster-lms-account__divider">'
			. '<p class="rooster-lms-account__logout-row"><a class="rooster-lms-account__link rooster-lms-account__link--logout" href="' . esc_url( $logout ) . '">'
			. Icons::svg( 'logout' ) . '<span>' . esc_html( self::text( $settings, 'logoutLabel', __( 'Log out', 'rooster-lms' ) ) ) . '</span></a></p></div>';
		if ( array() !== $links['staff'] || array() !== $links['admin'] ) {
			$html .= '<div class="rooster-lms-account__panel rooster-lms-account__panel--staff">';
			if ( array() !== $links['staff'] ) {
				$html .= '<p class="rooster-lms-account__panel-head"><span class="rooster-lms-account__panel-title" id="' . esc_attr( $id ) . '-staff">' . esc_html__( 'Instructor area', 'rooster-lms' ) . '</span></p>'
					. self::items( $links['staff'], $id . '-staff', 'rooster-lms-account__links' );
			}
			if ( array() !== $links['admin'] ) {
				$html .= '<p class="rooster-lms-account__panel-head"><span class="rooster-lms-account__panel-title" id="' . esc_attr( $id ) . '-admin">' . esc_html__( 'Administration', 'rooster-lms' ) . '</span></p>'
					. self::items( $links['admin'], $id . '-admin', 'rooster-lms-account__links' );
			}
			$html .= '</div>';
		}
		return $html;
	}

	private static function items( array $links, string $label, string $css ): string {
		$html  = '';
		$admin = admin_url();
		foreach ( $links as $link ) {
			$tab   = str_starts_with( $link['url'], $admin );
			$html .= '<li><a class="rooster-lms-account__link rooster-lms-account__link--' . esc_attr( $link['key'] ) . '" href="' . esc_url( $link['url'] ) . '"' . ( $tab ? ' target="_blank" rel="noopener"' : '' ) . '>'
				. Icons::svg( '' !== $link['icon'] ? $link['icon'] : 'dot' ) . '<span>' . esc_html( $link['label'] ) . '</span>'
				. ( $tab ? '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span>' : '' )
				. ( null !== $link['badge'] ? '<span class="rooster-lms-account__count">' . esc_html( Format::number( $link['badge'] ) ) . '<span class="screen-reader-text"> ' . esc_html__( 'waiting', 'rooster-lms' ) . '</span></span>' : '' )
				. '</a></li>';
		}
		return '<ul class="' . esc_attr( $css ) . '" aria-labelledby="' . esc_attr( $label ) . '">' . $html . '</ul>';
	}
}
