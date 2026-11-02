<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class AccommodationController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/orgs/(?P<org>\d+)/members/(?P<user>\d+)/accommodation',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_set' ),
					'args'                => array(
						'org'         => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'user'        => Args::id( __( 'Member user ID.', 'rooster-lms' ) ),
						'time_factor' => Args::schema(
							array(
								'description' => __( 'Time allowed as a percentage of every question time limit: 100 = none, 0 = no time limit; one of the offered values (filter rooster_lms_time_factors).', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'maximum'     => 1000,
								'required'    => true,
							)
						),
						'lang'        => Args::lang(),
					),
				),
			)
		);
	}

	public function can_set( \WP_REST_Request $request ) {
		$org     = self::int( $request, 'org' );
		$member  = self::int( $request, 'user' );
		$allowed = $this->can( 'rooster_lms_manage_org_members', $org );
		if ( true !== $allowed ) {
			return $allowed;
		}
		if ( ! current_user_can( 'rooster_lms_assign_org_member', $org, $member ) || ! PlacementsController::member_of( $org, $member ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster meta capability (map_meta_cap); AP-3: the target's facts.
			return Errors::not_found();
		}
		return true;
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$user    = self::int( $request, 'user' );
				$changed = Services::accommodations()->set( $user, self::int( $request, 'time_factor' ), self::int( $request, 'org' ), self::org_actor() );
				return self::no_store(
					array(
						'time_factor' => Services::accommodations()->get_many( array( $user ) )[ $user ] ?? 100,
						'changed'     => $changed,
					)
				);
			}
		);
	}
}
