<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\AnalyticsScope;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Blocks\Tables\AccountCourseLearnersTable;
use RoosterLMS\UI\DataTable;

defined( 'ABSPATH' ) || exit;

final class Students {

	public static function render( AccountViewer $viewer ): string {
		$orgs    = $viewer->is_site_wide() || array() !== $viewer->report_org_ids();
		$courses = array() !== $viewer->staff_courses;
		$view    = $courses && ( ! $orgs || 'courses' === Request::key( 'rl_view' ) ) ? 'courses' : 'org';
		$html    = $orgs && $courses ? self::views( $view ) : '';
		if ( 'courses' === $view ) {
			return $html . DataTable::render( new AccountCourseLearnersTable() );
		}
		$scope = AnalyticsScope::for_viewer( $viewer, Request::int( 'rl_org' ) );
		if ( null === $scope ) {
			return $html . Markup::notice( __( 'You have no learners to report on.', 'rooster-lms' ) );
		}
		$html .= ScopeForm::render( $viewer, $scope, array() );
		if ( 'site' === $scope->kind ) {
			return $html . Markup::notice( __( 'Choose an organisation.', 'rooster-lms' ) );
		}
		return $html . Embed::block( 'org-progress', array( 'orgId' => $scope->org_id ) );
	}

	private static function views( string $view ): string {
		$items = '';
		foreach (
			array(
				'org'     => __( 'Organisation', 'rooster-lms' ),
				'courses' => __( 'My courses', 'rooster-lms' ),
			) as $slug => $label
		) {
			$url    = 'org' === $slug ? Request::url( array(), array( 'rl_view', 'rl_page', 'rl_course', 'rl_status', 'rl_orderby', 'rl_order' ) ) : Request::url( array( 'rl_view' => 'courses' ), array( 'rl_page', 'rl_course', 'rl_status', 'rl_orderby', 'rl_order' ) );
			$items .= '<li><a href="' . esc_url( $url ) . '"' . ( $slug === $view ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		return '<nav class="rooster-lms-tabs rooster-lms-account-page__tabs" aria-label="' . esc_attr__( 'Students', 'rooster-lms' ) . '"><ul>' . $items . '</ul></nav>';
	}
}
