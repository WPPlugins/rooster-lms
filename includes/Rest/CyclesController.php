<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CyclesController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/orgs/(?P<org>\d+)/members/(?P<user>\d+)/courses/(?P<course>\d+)/cycles',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'open' ),
					'permission_callback' => array( $this, 'can_open' ),
					'args'                => array(
						'org'    => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'user'   => Args::id( __( 'Learner (WordPress user ID).', 'rooster-lms' ) ),
						'course' => Args::id( __( 'Canonical course ID.', 'rooster-lms' ) ),
						'lang'   => Args::lang(),
					),
				),
			)
		);
	}

	public function can_open( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$org    = self::int( $request, 'org' );
		$member = self::int( $request, 'user' );
		if ( ! current_user_can( 'rooster_lms_assign_org_member', $org, $member ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster meta capability (map_meta_cap).
			return current_user_can( 'rooster_lms_manage_org_members', $org ) ? Errors::not_found() : Errors::forbidden(); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster meta capability (map_meta_cap).
		}
		foreach ( Services::grant_repo()->active_for( $member, self::int( $request, 'course' ) ) as $grant ) {
			if ( $grant->org_id === $org ) {
				return true;
			}
		}
		return Errors::not_found();
	}

	public function open( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$member = self::int( $request, 'user' );
				$course = self::int( $request, 'course' );
				$cycle  = Services::progress()->start_new_cycle( $member, $course, self::org_actor(), 0, self::int( $request, 'org' ) );
				return new \WP_REST_Response(
					array(
						'user_id'   => $member,
						'course_id' => $course,
						'cycle'     => $cycle,
					),
					201
				);
			}
		);
	}
}
