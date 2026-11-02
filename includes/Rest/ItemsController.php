<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\StaffAccess;

defined( 'ABSPATH' ) || exit;

final class ItemsController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/items/(?P<id>\d+)/complete',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'complete' ),
					'permission_callback' => array( $this, 'can_complete' ),
					'args'                => array(
						'id'   => Args::id( __( 'Canonical curriculum item ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	public function can_complete( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$item_id  = self::int( $request, 'id' );
		$decision = Services::gate()->can_complete_item( $user, $item_id );
		if ( $decision->allowed || ( AccessReason::NOT_ENROLLED === $decision->reason && StaffAccess::would_enrol( $user, $item_id ) ) ) {
			return true;
		}
		$item   = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		$viewer = null !== $item && Services::gate()->can_view_course( $user, $item->course_id )->allowed;
		return Errors::access( $decision, $viewer );
	}

	public function complete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$user = self::user();
				StaffAccess::ensure_for_item( $user, self::int( $request, 'id' ) );
				$result = Services::progress()->complete_item( $user, self::int( $request, 'id' ), Actor::learner( $user ) );
				return array(
					'item_id'              => $result->item_id,
					'course_id'            => $result->course_id,
					'changed'              => $result->changed,
					'course_completed_now' => $result->course_completed_now,
					'progress'             => Presenter::progress( $result->progress, Services::progress_repo()->scoped()->one( $user, $result->course_id ) ),
					'certificate_url'      => $result->course_completed_now ? \RoosterLMS\Blocks\Said::certificate_url( $user, $result->course_id, $result->progress->cycle ) : '',
					'next_url'             => $result->course_completed_now ? '' : \RoosterLMS\Learn\AfterComplete::next_url( $result->course_id, $result->item_id ),
				);
			}
		);
	}
}
