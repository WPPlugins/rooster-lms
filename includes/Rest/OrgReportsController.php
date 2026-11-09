<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\MemberListQuery;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Reports\ReportQuery;

defined( 'ABSPATH' ) || exit;

final class OrgReportsController extends Controller {

	public const STATUS_VIEWS = array( 'all', 'not_started', 'in_progress', 'completed', 'not_assigned', 'former' );

	public function register_routes(): void {
		$this->route(
			'/orgs/(?P<org>\d+)/reports/progress',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'progress' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'org'          => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'course_id'    => Args::optional_id( __( 'Only this course (0 = all).', 'rooster-lms' ) ),
						'status'       => Args::choice( self::STATUS_VIEWS, 'all', __( 'Progress status filter.', 'rooster-lms' ) ),
						'search'       => Args::search(),
						'orderby'      => Args::choice( Args::REPORT_ORDERBY, 'name', __( 'Sort key.', 'rooster-lms' ) ),
						'order'        => Args::choice( array( 'asc', 'desc' ), 'asc', __( 'Sort direction.', 'rooster-lms' ) ),
						'page'         => Args::page(),
						'per_page'     => Args::per_page( 50 ),
						'user_id'      => Args::optional_id( __( 'Only this learner (0 = all).', 'rooster-lms' ) ),
						'not_assigned' => Args::boolean( __( 'The organisation\'s learners without a grant of the chosen course instead.', 'rooster-lms' ), false ),
						'lang'         => Args::lang(),
					) + Args::member_filters(),
				),
			)
		);
	}

	public function can_view( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_view_org_reports', self::int( $request, 'org' ) );
	}

	public static function query( \WP_REST_Request $request, string $lang ): ReportQuery {
		$user = $request->get_param( 'user_id' );
		$none = $request->get_param( 'not_assigned' );
		$asked = array_values( array_filter( self::list_param( $request, 'statuses' ), 'is_string' ) );
		$one   = self::str( $request, 'status' );
		if ( '' !== $one && 'all' !== $one ) {
			$asked[] = $one;
		}
		$unassigned = true === $none || 1 === $none || '1' === $none || 'true' === $none || in_array( 'not_assigned', $asked, true );
		$former     = ! $unassigned && in_array( 'former', $asked, true );
		$statuses   = array();
		foreach ( $unassigned || $former ? array() : $asked as $slug ) {
			$status = ProgressStatus::from_slug( $slug );
			if ( null !== $status && ! in_array( $status, $statuses, true ) ) {
				$statuses[] = $status;
			}
		}
		$staff = array_values( array_intersect( StaffStatus::ALL, array_filter( self::list_param( $request, 'staff_statuses' ), 'is_string' ) ) );
		return new ReportQuery(
			self::int( $request, 'org' ),
			self::int( $request, 'course_id' ),
			null,
			self::str( $request, 'search' ),
			self::str( $request, 'orderby' ),
			self::str( $request, 'order' ),
			max( 1, self::int( $request, 'page' ) ),
			max( 1, self::int( $request, 'per_page' ) ),
			$lang,
			self::int( $request, 'job_role_id' ),
			self::int( $request, 'location_id' ),
			self::str( $request, 'staff_status' ),
			is_scalar( $user ) ? absint( $user ) : 0,
			$unassigned,
			null,
			null,
			MemberListQuery::ids( self::list_param( $request, 'course_ids' ) ),
			$statuses,
			MemberListQuery::ids( self::list_param( $request, 'user_ids' ) ),
			MemberListQuery::ids( self::list_param( $request, 'job_role_ids' ) ),
			MemberListQuery::ids( self::list_param( $request, 'location_ids' ) ),
			$staff,
			self::id_set( $request, 'unit_ids' ),
			$former
		);
	}

	private static function id_set( \WP_REST_Request $request, string $name ): array {
		$value = $request->get_param( $name );
		$out   = array();
		foreach ( is_array( $value ) ? $value : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$out[ (int) $id ] = (int) $id;
			}
		}
		return array_slice( array_values( $out ), 0, ReportQuery::UNIT_MAX );
	}

	private static function list_param( \WP_REST_Request $request, string $name ): array {
		$value = $request->get_param( $name );
		if ( is_scalar( $value ) && '' !== (string) $value ) {
			$value = array( $value );
		}
		return is_array( $value ) ? array_slice( array_values( array_filter( $value, 'is_scalar' ) ), 0, \RoosterLMS\UI\TableQuery::MULTI_MAX ) : array();
	}

	public function progress( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$per_page = self::int( $request, 'per_page' );
				$query    = self::query( $request, $lang );
				$page     = Services::org_report()->page( OrgScope::for_user( self::user() ), $query );
				$roles    = array();
				$places   = array();
				foreach ( $page->rows as $row ) {
					if ( $row->job_role_id > 0 ) {
						$roles[ $row->job_role_id ] = $row->job_role_id;
					}
					if ( $row->location_id > 0 ) {
						$places[ $row->location_id ] = $row->location_id;
					}
				}
				$units = array();
				if ( array() !== $places ) {
					Services::org_unit_repo()->for_org( $query->org_id, true );
					$units = Services::org_unit_repo()->path_labels( array_values( $places ), $lang );
				}
				return self::paged(
					array(
						'rows'      => array_map( array( Presenter::class, 'report_row' ), $page->rows ),
						'total'     => $page->total,
						'pages'     => self::pages( $page->total, $per_page ),
						'counts'    => Presenter::counts( $page->counts ),
						'columns'   => (object) Services::org_report()->columns( $query->org_id ),
						'job_roles' => (object) ( array() === $roles ? array() : Services::job_role_repo()->names( array_values( $roles ), $lang ) ),
						'locations' => (object) ( array() === $places ? array() : Services::location_repo()->names( array_values( $places ), $lang ) ),
						'units'     => (object) $units,
					),
					$page->total,
					$per_page
				);
			}
		);
	}
}
