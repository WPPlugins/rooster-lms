<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\GradingRow;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\MemberRepository;

defined( 'ABSPATH' ) || exit;

final class GradingController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/grading/queue',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'queue' ),
					'permission_callback' => array( $this, 'can_see_queue' ),
					'args'                => array(
						'org'      => Args::optional_id( __( 'Only learners of this organisation (0 = the whole scope).', 'rooster-lms' ) ),
						'course'   => Args::optional_id( __( 'Only attempts in this course (0 = any).', 'rooster-lms' ) ),
						'after'    => Args::queue_cursor(),
						'per_page' => Args::page_size( 50, 50 ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/attempts/(?P<id>\d+)/grades',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'grade' ),
					'permission_callback' => array( $this, 'can_grade' ),
					'args'                => array(
						'id'     => Args::id( __( 'Attempt ID.', 'rooster-lms' ) ),
						'grades' => Args::grades(),
						'lang'   => Args::lang(),
					),
				),
			)
		);
	}

	public function can_see_queue( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$scope = Services::grade_access()->scope_for( $user );
		if ( $scope->is_empty() ) {
			return Errors::forbidden();
		}
		$org = self::int( $request, 'org' );
		if ( $org > 0 && ! $scope->covers( $org ) ) {
			return Errors::forbidden();
		}
		return true;
	}

	public function queue( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$page   = Services::grading_queue()->page(
					Services::grade_access()->scope_for( self::user() ),
					self::int( $request, 'org' ),
					self::int( $request, 'course' ),
					self::str( $request, 'after' ),
					self::int( $request, 'per_page' )
				);
				$rows   = $page['rows'];
				$names  = MemberRepository::users( array_map( static fn( GradingRow $r ): int => $r->user_id, $rows ) );
				$titles = Reads::titles(
					array_map( static fn( GradingRow $r ): int => $r->course_id, $rows ),
					array_map( static fn( GradingRow $r ): int => $r->unit_id, $rows ),
					$lang
				);
				$out    = array();
				foreach ( $rows as $row ) {
					$out[] = Presenter::grading_row(
						$row,
						(string) ( $names[ $row->user_id ]['display_name'] ?? '' ),
						(string) ( $titles['courses'][ $row->course_id ] ?? '' ),
						(string) ( $titles['units'][ $row->unit_id ] ?? '' )
					);
				}
				return self::no_store(
					array(
						'rows' => $out,
						'next' => $page['next'],
					)
				);
			}
		);
	}

	public function can_grade( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$attempt = Services::attempt_repo()->get( self::int( $request, 'id' ) );
		if ( null !== $attempt && Services::grade_access()->can_grade( $user, $attempt ) ) {
			return true;
		}
		return Services::grade_access()->scope_for( $user )->is_empty() ? Errors::forbidden() : Errors::not_found();
	}

	public function grade( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$user                  = self::user();
				$grades                = $request->get_param( 'grades' );
				$outcome               = Services::attempts()->grade( self::int( $request, 'id' ), is_array( $grades ) ? $grades : array(), self::org_actor() );
				list( $review, $html ) = AttemptsController::review( $outcome->attempt, $user, $lang );
				return self::no_store( Presenter::outcome( $outcome, $review, $html ) );
			}
		);
	}
}
