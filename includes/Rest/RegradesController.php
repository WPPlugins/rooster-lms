<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\RegradeRow;
use RoosterLMS\Assessment\RegradeService;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Orgs\MemberRepository;

defined( 'ABSPATH' ) || exit;

final class RegradesController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/quizzes/(?P<unit>\d+)/regrades',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'can_regrade_quiz' ),
					'args'                => array(
						'unit'         => Args::id( __( 'Quiz unit ID.', 'rooster-lms' ) ),
						'question_ids' => Args::id_set( __( 'Questions to regrade; empty for every question with a newer version.', 'rooster-lms' ), 500 ),
						'award_full'   => Args::id_set( __( 'Questions whose answers that cannot be regraded get full points (each one a regraded question).', 'rooster-lms' ), 500 ),
						'grading'      => Args::choice( array( 'keep', 'regrade' ), 'keep', __( 'Questions that changed type: keep each earlier answer right or wrong, or grade it again with the new answer key.', 'rooster-lms' ) ),
						'keep_right'   => Args::boolean( __( 'Answers that were right stay right.', 'rooster-lms' ), false ),
						'lang'         => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/regrades/(?P<run>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_see_run' ),
					'args'                => array(
						'run'      => Args::id( __( 'Regrade run ID.', 'rooster-lms' ) ),
						'after'    => Args::optional_id( __( 'Cursor: the last attempt ID of the previous page (0 = first page).', 'rooster-lms' ) ),
						'per_page' => Args::page_size( 50, 100 ),
						'kind'     => Args::choice( array( 'changed', 'kept' ), 'changed', __( 'The rows to list: attempts that change, or attempts whose answers keep their grades.', 'rooster-lms' ) ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/regrades/(?P<run>\d+)/apply',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'apply' ),
					'permission_callback' => array( $this, 'can_see_run' ),
					'args'                => array(
						'run'    => Args::id( __( 'Regrade preview run ID.', 'rooster-lms' ) ),
						'notify' => Args::boolean( __( 'Notify the learners whose result changed.', 'rooster-lms' ), false ),
						'lang'   => Args::lang(),
					),
				),
			)
		);
	}

	public function can_regrade_quiz( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$post_id = self::quiz_post( self::int( $request, 'unit' ) );
		if ( $post_id <= 0 ) {
			return Errors::not_found();
		}
		return Users::can( $user, 'edit_post', $post_id ) ? true : Errors::forbidden();
	}

	public function preview( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$ids   = array_values( array_unique( array_map( 'intval', self::values( $request, 'question_ids' ) ) ) );
				$award = array_values( array_unique( array_map( 'intval', self::values( $request, 'award_full' ) ) ) );
				$mode  = 'regrade' === $request->get_param( 'grading' ) ? RegradeService::REGRADE : RegradeService::KEEP;
				$run   = Services::regrades()->preview( self::int( $request, 'unit' ), $ids, self::org_actor(), $award, $mode, rest_sanitize_boolean( $request->get_param( 'keep_right' ) ) );
				return new \WP_REST_Response(
					array(
						'run_id' => $run->id,
						'status' => $run->status->slug(),
						'totals' => (object) $run->totals,
					),
					RunStatus::DONE === $run->status ? 200 : 202
				);
			}
		);
	}

	public function can_see_run( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$run     = self::regrade_run( self::int( $request, 'run' ) );
		$post_id = null === $run ? 0 : self::quiz_post( (int) ( $run->options['unit_id'] ?? 0 ) );
		return $post_id > 0 && Users::can( $user, 'edit_post', $post_id ) ? true : Errors::not_found();
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response|\WP_Error {
				$run = self::regrade_run( self::int( $request, 'run' ) );
				if ( null === $run ) {
					return Errors::not_found();
				}
				$limit = self::int( $request, 'per_page' );
				$kind  = 'kept' === self::str( $request, 'kind' ) ? RegradeRow::KEPT : RegradeRow::CHANGED;
				$rows  = Services::regrades()->rows( $run->id, self::int( $request, 'after' ), $limit + 1, $kind );
				$more  = count( $rows ) > $limit;
				$rows  = array_slice( $rows, 0, $limit );
				$names = MemberRepository::users( array_map( static fn( RegradeRow $r ): int => $r->user_id, $rows ) );
				$out   = array();
				foreach ( $rows as $row ) {
					$out[] = Presenter::regrade_row( $row, (string) ( $names[ $row->user_id ]['display_name'] ?? '' ) );
				}
				$last = end( $rows );
				return self::no_store(
					array(
						'run'    => $run->to_array(),
						'totals' => (object) $run->totals,
						'kept'   => (object) Services::regrades()->kept_summary( $run->id ),
						'rows'   => $out,
						'next'   => $more && $last instanceof RegradeRow ? $last->attempt_id : null,
					)
				);
			}
		);
	}

	public function apply( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$run = Services::regrades()->apply( self::int( $request, 'run' ), (bool) $request->get_param( 'notify' ), self::org_actor() );
				return new \WP_REST_Response(
					array(
						'run_id' => $run->id,
						'status' => $run->status->slug(),
					),
					202
				);
			}
		);
	}

	private static function quiz_post( int $unit_id ): int {
		$unit = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		return null !== $unit && UnitType::QUIZ === $unit->type ? (int) $unit->home_post_id : 0;
	}

	private static function regrade_run( int $run_id ): ?Run {
		$run = Services::runs()->get( $run_id );
		return null !== $run && in_array( $run->handler_kind(), array( 'regrade', 'regrade_apply' ), true ) ? $run : null;
	}
}
