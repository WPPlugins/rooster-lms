<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\TimingReport;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class TimingController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/reports/timing',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'report' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'item_id' => Args::id( __( 'Quiz placement (curriculum item) ID.', 'rooster-lms' ) ),
						'org'     => Args::integer( __( 'Organisation ID (0 = every organisation).', 'rooster-lms' ), 0, null, 0 ),
						'cohort'  => Args::optional_id( __( 'Only this cohort of the organisation (0 = every cohort).', 'rooster-lms' ) ),
						'user'    => Args::optional_id( __( 'Only this learner (learner group; 0 = every learner).', 'rooster-lms' ) ),
						'group'   => Args::choice( TimingReport::GROUPS, 'question', __( 'Rows per question, per learner or per cohort.', 'rooster-lms' ) ),
						'all'     => Args::boolean( __( 'Every attempt of each learner instead of the best one (learner group).', 'rooster-lms' ), false ),
						'lang'    => Args::lang(),
					),
				),
			)
		);
	}

	public function can_view( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		return Services::timing_report()->can_view( self::int( $request, 'item_id' ), self::int( $request, 'org' ), OrgScope::for_user( $user ) ) ? true : Errors::forbidden();
	}

	public function report( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$scope  = OrgScope::for_user( self::user() );
				$group  = self::str( $request, 'group' );
				$item   = self::int( $request, 'item_id' );
				$org    = self::int( $request, 'org' );
				$cohort = 'cohort' === $group ? 0 : self::int( $request, 'cohort' );
				$head   = array(
					'group'   => $group,
					'item_id' => $item,
					'org'     => $org,
					'cohort'  => $cohort,
				);
				$report = Services::timing_report();
				if ( 'learner' === $group ) {
					$user = self::int( $request, 'user' );
					$all  = rest_sanitize_boolean( $request->get_param( 'all' ) );
					return self::no_store(
						$head + array(
							'user' => $user,
							'all'  => $all,
						) + $report->per_learner( $item, $org, $cohort, $scope, $user, $all )
					);
				}
				if ( 'cohort' === $group ) {
					return self::no_store( $head + $report->per_cohort( $item, $org, $scope ) );
				}
				return self::no_store( $head + $report->per_question( $item, $org, $cohort, $scope ) );
			}
		);
	}
}
