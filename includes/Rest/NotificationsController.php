<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class NotificationsController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/notifications/preview',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'can_preview' ),
					'args'                => array(
						'key'          => Args::schema(
							array(
								'description' => __( 'Notification: welcome, programme_changed, job_role_changed, enrolled_bulk or unenrolled_bulk.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => array_map( static fn( NotificationKey $k ): string => $k->value, NotificationKey::cases() ),
								'required'    => true,
							)
						),
						'recipient_id' => Args::id( __( 'User the preview is rendered for.', 'rooster-lms' ) ),
						'org_id'       => Args::integer( __( 'Organisation whose branding and courses are used (0 = none, site administrators).', 'rooster-lms' ), 0, null, 0 ),
						'lang'         => Args::lang(),
					),
				),
			)
		);
	}

	public function can_preview( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		if ( current_user_can( 'rooster_lms_manage_orgs' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
			return true;
		}
		$org = self::int( $request, 'org_id' );
		if ( $org <= 0 ) {
			return Errors::forbidden();
		}
		$allowed = $this->can( 'rooster_lms_manage_org', $org );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$member = Services::member_repo()->get( $org, self::int( $request, 'recipient_id' ) );
		return null !== $member && $member->is_current() ? true : Errors::not_found();
	}

	public function preview( \WP_REST_Request $request ) {
		$lang = self::str( $request, 'lang' );
		return $this->run(
			$request,
			static function () use ( $request, $lang ): array {
				$out = Services::notifier()->preview(
					NotificationKey::from( self::str( $request, 'key' ) ),
					self::int( $request, 'recipient_id' ),
					self::int( $request, 'org_id' ),
					$lang
				);
				return array(
					'subject' => (string) ( $out['subject'] ?? '' ),
					'html'    => (string) ( $out['html'] ?? '' ),
				);
			}
		);
	}
}
