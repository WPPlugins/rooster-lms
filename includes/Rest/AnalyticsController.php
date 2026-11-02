<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\AnalyticsScope;
use RoosterLMS\Account\AnalyticsWindow;
use RoosterLMS\Account\Render\Analytics;

defined( 'ABSPATH' ) || exit;

final class AnalyticsController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/reports/analytics',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'figures' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'org'    => Args::optional_id( __( 'Organisation (0 = your own, or every organisation for site-wide users).', 'rooster-lms' ) ),
						'course' => Args::optional_id( __( 'Only this course of the scope.', 'rooster-lms' ) ),
						'scope'  => Args::choice( array( 'org', 'courses' ), 'org', __( 'courses: the courses you are staff of, when you also report on an organisation.', 'rooster-lms' ) ),
						'range'  => Args::choice( AnalyticsWindow::PRESETS, 'this_month', __( 'Date range preset.', 'rooster-lms' ) ),
						'from'   => Args::day( __( 'First day of a custom range (Y-m-d, site time zone).', 'rooster-lms' ) ),
						'to'     => Args::day( __( 'Last day of a custom range (Y-m-d, site time zone).', 'rooster-lms' ) ),
						'lang'   => Args::lang(),
					),
				),
			)
		);
	}

	public function can_read( \WP_REST_Request $request ) {
		$viewer = AccountViewer::current();
		if ( null === $viewer ) {
			return Errors::not_logged_in();
		}
		if ( ! $viewer->sees_learners() ) {
			return Errors::forbidden();
		}
		$org    = self::int( $request, 'org' );
		$course = self::int( $request, 'course' );
		$scope  = self::scope( $viewer, $request );
		if ( null === $scope || ( $org > 0 && 'org' === $scope->kind && $scope->org_id !== $org ) ) {
			return Errors::forbidden();
		}
		if ( $course > 0 && 'courses' === $scope->kind && ! in_array( $course, $scope->course_ids, true ) ) {
			return Errors::forbidden();
		}
		if ( $course > 0 && 'org' === $scope->kind && empty( \RoosterLMS\Domain\Services::catalogue_repo()->contains( $scope->org_id, array( $course ) )[ $course ] ) ) {
			return Errors::forbidden();
		}
		return true;
	}

	private static function scope( AccountViewer $viewer, \WP_REST_Request $request ): ?AnalyticsScope {
		return AnalyticsScope::for_viewer( $viewer, self::int( $request, 'org' ), self::int( $request, 'course' ), 'courses' === self::str( $request, 'scope' ) ? 'courses' : '' );
	}

	public function figures( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$viewer = AccountViewer::current();
				$scope  = null === $viewer ? null : self::scope( $viewer, $request );
				$window = AnalyticsWindow::make( self::str( $request, 'range' ), self::str( $request, 'from' ), self::str( $request, 'to' ) );
				return self::no_store( null === $scope ? array() : Analytics::figures( $scope, $window ) );
			}
		);
	}
}
