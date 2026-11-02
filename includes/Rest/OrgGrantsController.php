<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantListQuery;
use RoosterLMS\Enrolment\GrantOutcome;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class OrgGrantsController extends Controller {

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/grants',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_list' ),
					'args'                => array(
						'org'       => $org,
						'user_id'   => Args::optional_id( __( 'Only grants of this learner.', 'rooster-lms' ) ),
						'course_id' => Args::optional_id( __( 'Only grants of this course.', 'rooster-lms' ) ),
						'page'      => Args::page(),
						'per_page'  => Args::per_page( 50 ),
						'lang'      => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_assign' ),
					'args'                => array(
						'org'       => $org,
						'user_id'   => Args::id( __( 'Learner user ID.', 'rooster-lms' ) ),
						'course_id' => Args::id( __( 'Canonical course ID.', 'rooster-lms' ) ),
						'lang'      => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_assign' ),
					'args'                => array(
						'org'       => $org,
						'user_id'   => Args::id( __( 'Learner user ID.', 'rooster-lms' ) ),
						'course_id' => Args::id( __( 'Canonical course ID.', 'rooster-lms' ) ),
						'lang'      => Args::lang(),
					),
				),
			)
		);
	}

	public function can_list( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
	}

	public function can_assign( \WP_REST_Request $request ) {
		$org     = self::int( $request, 'org' );
		$allowed = $this->can( 'rooster_lms_manage_org', $org );
		if ( true !== $allowed ) {
			return $allowed;
		}
		return $this->can( 'rooster_lms_assign_org_member', $org, self::int( $request, 'user_id' ) );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$per_page = self::int( $request, 'per_page' );
				$result   = Services::grant_repo()->page_for_org(
					OrgScope::for_user( self::user() ),
					self::int( $request, 'org' ),
					new GrantListQuery( self::int( $request, 'user_id' ), self::int( $request, 'course_id' ), self::int( $request, 'page' ), $per_page )
				);
				return self::paged(
					array(
						'items' => array_map( array( Presenter::class, 'grant' ), $result['rows'] ),
						'total' => $result['total'],
						'pages' => self::pages( $result['total'], $per_page ),
					),
					$result['total'],
					$per_page
				);
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$result = Services::grants()->grant(
					self::int( $request, 'org' ),
					self::int( $request, 'user_id' ),
					self::int( $request, 'course_id' ),
					GrantSource::MANUAL,
					self::org_actor()
				);
				return new \WP_REST_Response(
					array(
						'outcome'   => $result->outcome->value,
						'grant_id'  => $result->grant_id,
						'enrolment' => Presenter::enrolment( $result->enrolment ),
					),
					GrantOutcome::CREATED === $result->outcome ? 201 : 200
				);
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$result = Services::grants()->revoke(
					self::int( $request, 'org' ),
					self::int( $request, 'user_id' ),
					self::int( $request, 'course_id' ),
					GrantSource::MANUAL,
					self::org_actor()
				);
				return array( 'outcome' => $result->outcome->value );
			}
		);
	}
}
