<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\GrantOutcome;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Progress\ProgressSnapshot;

defined( 'ABSPATH' ) || exit;

final class EnrolmentsController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/enrolments',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_create' ),
					'args'                => array(
						'course_id' => Args::id( __( 'Canonical course ID.', 'rooster-lms' ) ),
						'lang'      => Args::lang(),
					),
				),
			)
		);
	}

	public function can_create( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$course = self::int( $request, 'course_id' );
		$gate   = Services::gate();
		$view   = $gate->can_view_course( $user, $course );
		if ( $view->allowed && $this->actively_enrolled( $user, $course ) ) {
			return true;
		}
		$decision = $gate->can_enrol( $user, $course );
		if ( $decision->allowed || AccessReason::ALREADY_ENROLLED === $decision->reason ) {
			return true;
		}
		return Errors::access( $decision, $view->allowed );
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$user   = self::user();
				$course = self::int( $request, 'course_id' );
				$status = 200;
				if ( $this->actively_enrolled( $user, $course ) ) {
					$outcome   = GrantOutcome::UNCHANGED;
					$enrolment = Services::enrolment_repo()->for_user( $user, array( $course ) )[ $course ] ?? null;
				} else {
					$result    = Services::grants()->grant( 0, $user, $course, GrantSource::SELF, Actor::learner( $user ) );
					$outcome   = $result->outcome;
					$enrolment = $result->enrolment ?? ( Services::enrolment_repo()->for_user( $user, array( $course ) )[ $course ] ?? null );
					$status    = GrantOutcome::CREATED === $outcome ? 201 : 200;
				}
				$progress = Services::progress_repo()->for_user( $user, array( $course ) )[ $course ] ?? ProgressSnapshot::empty( $user, $course );
				return new \WP_REST_Response(
					array(
						'course_id' => $course,
						'outcome'   => $outcome->value,
						'enrolment' => Presenter::enrolment( $enrolment ),
						'progress'  => Presenter::progress( $progress, Services::progress_repo()->scoped()->one( $user, $course ) ),
					),
					$status
				);
			}
		);
	}

	private function actively_enrolled( int $user, int $course ): bool {
		$enrolment = Services::enrolment_repo()->for_user( $user, array( $course ) )[ $course ] ?? null;
		return null !== $enrolment && $enrolment->is_active();
	}
}
