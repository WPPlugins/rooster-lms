<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldValues;

defined( 'ABSPATH' ) || exit;

final class OrgRegistrationValuesController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/orgs/(?P<org>\d+)/registration/fields/(?P<field>\d+)/values',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'org'   => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'field' => Args::id( __( 'Registration field ID.', 'rooster-lms' ) ),
						'lang'  => Args::lang(),
					),
				),
			)
		);
	}

	public function can_manage( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$org_id = self::int( $request, 'org' );
				$field  = self::int( $request, 'field' );
				$org    = Services::org_repo()->get( $org_id );
				if ( null === $org || null === FieldSet::for_settings( $org->settings )->field( $field ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return self::no_store(
					array(
						'field' => $field,
						'count' => FieldValues::ready() ? FieldValues::count_field( $org_id, $field ) : 0,
					)
				);
			}
		);
	}
}
