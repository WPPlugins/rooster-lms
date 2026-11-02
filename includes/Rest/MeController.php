<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Reports\MyCoursesQuery;

defined( 'ABSPATH' ) || exit;

final class MeController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/me/courses',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'courses' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'status'   => Args::choice( Args::STATUS_FILTER, 'all', __( 'Progress status filter.', 'rooster-lms' ) ),
						'page'     => Args::page(),
						'per_page' => Args::per_page( 50 ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/me/progress',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'progress' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'course_ids' => Args::ids( __( 'Canonical course IDs.', 'rooster-lms' ) ),
						'lang'       => Args::lang(),
					),
				),
			)
		);
	}

	public function courses( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$per_page = self::int( $request, 'per_page' );
				$page     = Services::my_courses()->page(
					self::user(),
					new MyCoursesQuery( ProgressStatus::from_slug( self::str( $request, 'status' ) ), self::int( $request, 'page' ), $per_page, $lang )
				);
				return self::paged(
					array(
						'items' => array_map( array( Presenter::class, 'my_course' ), $page->rows ),
						'total' => $page->total,
						'pages' => self::pages( $page->total, $per_page ),
					),
					$page->total,
					$per_page
				);
			}
		);
	}

	public function progress( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$ids       = array_values( array_unique( array_map( 'intval', self::values( $request, 'course_ids' ) ) ) );
				$out       = array();
				$snapshots = Services::progress_repo()->for_user( self::user(), $ids );
				$scoped = array() === $snapshots ? array() : Services::progress_repo()->scoped()->for_learner( self::user(), array_keys( $snapshots ) );
				foreach ( $snapshots as $course_id => $snapshot ) {
					$out[ (string) $course_id ] = Presenter::progress( $snapshot, $scoped[ $course_id ] ?? null );
				}
				return array( 'progress' => (object) $out );
			}
		);
	}
}
