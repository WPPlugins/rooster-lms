<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class DashboardController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/orgs/(?P<org>\d+)/dashboard',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'org'   => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'lang'  => Args::lang(),
						'units' => Args::boolean( __( 'Also name the units of by_location by their path (one statement more, two in a language other than the default).', 'rooster-lms' ), false ),
					),
				),
			)
		);
	}

	public function can_view( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_view_org_reports', self::int( $request, 'org' ) );
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				return self::figures( self::int( $request, 'org' ), $lang, OrgScope::for_user( self::user() ), (bool) $request->get_param( 'units' ) );
			}
		);
	}

	public static function figures( int $org_id, string $lang, ?OrgScope $scope = null, bool $units = false ): array {
		if ( null === Services::org_repo()->get( $org_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$scope  = $scope ?? OrgScope::for_user( self::user() );
		$stats  = Reads::course_stats( $org_id, $scope );
		$titles = Reads::titles( array_keys( $stats ), array(), $lang )['courses'];
		$counts = array(
			'assigned'    => 0,
			'not_started' => 0,
			'in_progress' => 0,
			'completed'   => 0,
		);
		$course = array();
		foreach ( $stats as $course_id => $row ) {
			foreach ( $counts as $key => $value ) {
				$counts[ $key ] = $value + $row[ $key ];
			}
			$course[] = array_merge(
				array(
					'course_id' => $course_id,
					'title'     => $titles[ $course_id ] ?? '',
				),
				$row
			);
		}
		$mix   = Reads::member_mix( $scope, $org_id, Clock::org_today( $org_id ) );
		$roles = array();
		foreach ( $mix['by_job_role'] as $id => $n ) {
			$roles[] = array(
				'job_role_id' => (int) $id,
				'learners'    => $n,
			);
		}
		$places = array();
		$named  = array();
		foreach ( $mix['by_location'] as $id => $n ) {
			$places[] = array(
				'location_id' => (int) $id,
				'learners'    => $n,
			);
			if ( $units && (int) $id > 0 ) {
				$named[] = (int) $id;
			}
		}
		if ( array() !== $named ) {
			Services::org_unit_repo()->for_org( $org_id, true );
			$named = Services::org_unit_repo()->path_labels( $named, $lang );
		}
		return array(
			'org_id'          => $org_id,
			'counts'          => $counts,
			'by_course'       => $course,
			'by_job_role'     => $roles,
			'by_location'     => $places,
			'by_staff_status' => $mix['by_staff_status'],
			'members'         => $mix['members'],
			'units'           => (object) $named,
		);
	}
}
