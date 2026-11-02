<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\RegradeRow;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Orgs\MemberRepository;

defined( 'ABSPATH' ) || exit;

final class ReevaluationsController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/quizzes/(?P<unit>\d+)/reevaluations',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'can_reevaluate_quiz' ),
					'args'                => array(
						'unit' => Args::id( __( 'Quiz unit ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/reevaluations/(?P<run>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_see_run' ),
					'args'                => array(
						'run'      => Args::id( __( 'Re-evaluation run ID.', 'rooster-lms' ) ),
						'after'    => Args::optional_id( __( 'Cursor: the last attempt ID of the previous page (0 = first page).', 'rooster-lms' ) ),
						'per_page' => Args::page_size( 50, 100 ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/reevaluations/(?P<run>\d+)/apply',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'apply' ),
					'permission_callback' => array( $this, 'can_see_run' ),
					'args'                => array(
						'run'    => Args::id( __( 'Re-evaluation preview run ID.', 'rooster-lms' ) ),
						'notify' => Args::boolean( __( 'Notify the learners whose result changed.', 'rooster-lms' ), false ),
						'lang'   => Args::lang(),
					),
				),
			)
		);
	}

	public function can_reevaluate_quiz( \WP_REST_Request $request ) {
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
				$run = Services::reevaluations()->preview( self::int( $request, 'unit' ), self::org_actor() );
				$out = array(
					'run_id' => $run->id,
					'status' => $run->status->slug(),
					'totals' => (object) $run->totals,
				);
				return RunStatus::DONE === $run->status ? self::no_store( $out ) : self::no_store( $out, 202 );
			}
		);
	}

	public function can_see_run( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$run     = self::reevaluation_run( self::int( $request, 'run' ) );
		$post_id = null === $run ? 0 : self::quiz_post( (int) ( $run->options['unit_id'] ?? 0 ) );
		if ( $post_id <= 0 ) {
			return Errors::not_found();
		}
		return Users::can( $user, 'edit_post', $post_id ) ? true : Errors::forbidden();
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response|\WP_Error {
				$run = self::reevaluation_run( self::int( $request, 'run' ) );
				if ( null === $run ) {
					return Errors::not_found();
				}
				$preview = 'reeval_apply' === $run->handler_kind() ? ( Services::runs()->get( $run->parent_id ) ?? $run ) : $run;
				$limit   = self::int( $request, 'per_page' );
				$rows    = Services::reevaluations()->rows( $run->id, self::int( $request, 'after' ), $limit + 1 );
				$more    = count( $rows ) > $limit;
				$rows    = array_slice( $rows, 0, $limit );
				$names   = MemberRepository::users( array_map( static fn( RegradeRow $r ): int => $r->user_id, $rows ) );
				$out     = array();
				foreach ( $rows as $row ) {
					$out[] = Presenter::regrade_row( $row, (string) ( $names[ $row->user_id ]['display_name'] ?? '' ) );
				}
				$last = end( $rows );
				return self::no_store(
					array(
						'run'    => $run->to_array(),
						'totals' => (object) $preview->totals,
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
				$run = Services::reevaluations()->apply( self::int( $request, 'run' ), (bool) $request->get_param( 'notify' ), self::org_actor() );
				return self::no_store(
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

	private static function reevaluation_run( int $run_id ): ?Run {
		$run = Services::runs()->get( $run_id );
		return null !== $run && in_array( $run->handler_kind(), array( 'reeval', 'reeval_apply' ), true ) ? $run : null;
	}
}
