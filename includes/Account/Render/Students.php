<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\AnalyticsScope;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Blocks\Tables\AccountCourseLearnersTable;
use RoosterLMS\Blocks\Tables\AccountEnrolRequestsTable;
use RoosterLMS\Enrolment\EnrolRequests;
use RoosterLMS\I18n\Format;
use RoosterLMS\Learn\LessonNav;
use RoosterLMS\UI\DataTable;

defined( 'ABSPATH' ) || exit;

final class Students {

	public static function render( AccountViewer $viewer ): string {
		$orgs     = $viewer->is_site_wide() || array() !== $viewer->report_org_ids();
		$courses  = array() !== $viewer->staff_courses;
		$pending  = EnrolRequests::used() ? EnrolRequests::pending_for( get_current_user_id() ) : 0;
		$asked    = AccountEnrolRequestsTable::VIEW === Request::key( 'rl_view' );
		$requests = $pending > 0 || $asked;
		$view     = $courses && ( ! $orgs || 'courses' === Request::key( 'rl_view' ) ) ? 'courses' : 'org';
		$view     = $asked || ( ! $orgs && ! $courses ) ? AccountEnrolRequestsTable::VIEW : $view;
		$tabs     = array_keys(
			array_filter(
				array(
					'org'                           => $orgs,
					'courses'                       => $courses,
					AccountEnrolRequestsTable::VIEW => $requests,
				)
			)
		);
		$html     = count( $tabs ) > 1 ? self::views( $view, $tabs, $pending ) : '';
		if ( AccountEnrolRequestsTable::VIEW === $view ) {
			$html  .= AccountEnrolRequestsTable::said_html( Request::key( LessonNav::SAID ) );
			$decide = Request::key( AccountEnrolRequestsTable::DECIDE_ARG );
			if ( 'approve' === $decide || 'reject' === $decide ) {
				$ids = array_values( array_filter( array_map( 'absint', explode( ',', Request::text( AccountEnrolRequestsTable::IDS_ARG, 4000 ) ) ) ) );
				return $html . AccountEnrolRequestsTable::decide_html( $decide, $ids );
			}
			return $html . DataTable::render( new AccountEnrolRequestsTable() );
		}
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

	private static function views( string $view, array $tabs, int $pending ): string {
		$items  = '';
		$labels = array(
			'org'                           => __( 'Organisation', 'rooster-lms' ),
			'courses'                       => __( 'My courses', 'rooster-lms' ),
			/* translators: %s: number of requests waiting. */
			AccountEnrolRequestsTable::VIEW => sprintf( __( 'Requests (%s)', 'rooster-lms' ), Format::number( $pending ) ),
		);
		$drop   = array( 'rl_page', 'rl_course', 'rl_status', 'rl_orderby', 'rl_order', 'rl_decide', 'rl_ids', LessonNav::SAID );
		foreach ( array_intersect_key( $labels, array_flip( $tabs ) ) as $slug => $label ) {
			$url    = 'org' === $slug ? Request::url( array(), array_merge( array( 'rl_view' ), $drop ) ) : Request::url( array( 'rl_view' => $slug ), $drop );
			$items .= '<li><a href="' . esc_url( $url ) . '"' . ( $slug === $view ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		return '<nav class="rooster-lms-tabs rooster-lms-account-page__tabs" aria-label="' . esc_attr__( 'Students', 'rooster-lms' ) . '"><ul>' . $items . '</ul></nav>';
	}
}
