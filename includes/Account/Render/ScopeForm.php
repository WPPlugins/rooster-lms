<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AnalyticsScope;
use RoosterLMS\Account\AnalyticsWindow;
use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class ScopeForm {

	public const ORG_LIMIT = 200;

	public static function orgs( AccountViewer $viewer, AnalyticsScope $scope ): array {
		if ( $viewer->is_site_wide() ) {
			$names = Services::org_repo()->names_page( 0, self::ORG_LIMIT, Switcher::current() );
		} elseif ( count( $scope->org_ids ) > 1 ) {
			$names = Services::org_repo()->names( $scope->org_ids, Switcher::current() );
		} else {
			return array();
		}
		uksort( $names, static fn( int $a, int $b ): int => array( Fold::fold( $names[ $a ] ), $a ) <=> array( Fold::fold( $names[ $b ] ), $b ) );
		return $names;
	}

	public static function render( AccountViewer $viewer, AnalyticsScope $scope, array $courses, ?AnalyticsWindow $window = null ): string {
		$fields = '';
		$orgs   = self::orgs( $viewer, $scope );
		if ( array() !== $orgs ) {
			$options = $viewer->is_site_wide() ? array( 0 => __( 'Every organisation', 'rooster-lms' ) ) + $orgs : $orgs;
			$fields .= Markup::select( 'rl_org', __( 'Organisation', 'rooster-lms' ), $options, (string) $scope->org_id, ' class="rooster-lms-select"' );
		}
		if ( array() !== $courses ) {
			$fields .= Markup::select( 'rl_course', __( 'Course', 'rooster-lms' ), array( 0 => __( 'Every course', 'rooster-lms' ) ) + $courses, (string) $scope->course_id, ' class="rooster-lms-select"' );
		}
		if ( null !== $window ) {
			$presets = array(
				'this_month' => __( 'This month', 'rooster-lms' ),
				'last_month' => __( 'Last month', 'rooster-lms' ),
				'last_30'    => __( 'Last 30 days', 'rooster-lms' ),
				'this_year'  => __( 'This year', 'rooster-lms' ),
				'custom'     => __( 'Custom', 'rooster-lms' ),
			);
			$fields .= Markup::select( 'rl_range', __( 'Period', 'rooster-lms' ), $presets, $window->preset, ' class="rooster-lms-select" data-rl-range' );
			$fields .= '<label class="rooster-lms-account-page__date"><span>' . esc_html__( 'From', 'rooster-lms' ) . '</span> <input class="rooster-lms-input" type="date" name="rl_from" value="' . esc_attr( $window->from ) . '"></label> '
				. '<label class="rooster-lms-account-page__date"><span>' . esc_html__( 'To', 'rooster-lms' ) . '</span> <input class="rooster-lms-input" type="date" name="rl_to" value="' . esc_attr( $window->to ) . '"></label> ';
		}
		if ( '' === $fields ) {
			return '';
		}
		return '<form class="rooster-lms-account-page__filters" method="get" action="' . esc_url( Request::base() ) . '">'
			. Markup::hidden_args( array( 'rl_org', 'rl_course', 'rl_range', 'rl_from', 'rl_to', 'rl_page', 'rl_after' ) )
			. $fields . '<button type="submit" class="rooster-lms-button rooster-lms-button--secondary">' . esc_html__( 'Show', 'rooster-lms' ) . '</button></form>';
	}
}
