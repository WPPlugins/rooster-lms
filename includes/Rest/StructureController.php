<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\Templates;
use RoosterLMS\Orgs\UnitType;

defined( 'ABSPATH' ) || exit;

final class StructureController extends Controller {

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/structure/preview',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'can_manage_org' ),
					'args'                => array(
						'org'      => $org,
						'template' => Args::schema(
							array(
								'description' => __( 'Key of the structure template.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 64,
								'pattern'     => '^[a-z0-9_-]+$',
								'required'    => true,
							)
						),
						'map'      => Args::schema(
							array(
								'description' => __( 'A mapping to check: {levels|types: {old: new type key}, units: {unit ID: new type key}}.', 'rooster-lms' ),
								'type'        => array( 'object', 'null' ),
								'default'     => null,
							)
						),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/units/(?P<id>\d+)/type',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'set_type' ),
					'permission_callback' => array( $this, 'can_set_type' ),
					'args'                => array(
						'org'     => $org,
						'id'      => Args::id( __( 'Unit ID.', 'rooster-lms' ) ),
						'type_id' => Args::schema(
							array(
								'description' => __( 'The unit type.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => UnitType::MAX_ID,
								'required'    => true,
							)
						),
						'lang'    => Args::lang(),
					),
				),
			)
		);
	}

	public function can_manage_org( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
	}

	public function can_set_type( \WP_REST_Request $request ) {
		$org  = self::int( $request, 'org' );
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$scope = OrgScope::for_user( $user );
		if ( ! $scope->is_site_wide() && ! $scope->has_authority( $org, OrgScope::MANAGE_MASK ) ) {
			return Errors::forbidden();
		}
		$unit = Services::org_unit_repo()->get( self::int( $request, 'id' ) );
		if ( null === $unit || $unit->org_id !== $org || OrgUnit::ACTIVE !== $unit->state || $unit->is_root() ) {
			return Errors::not_found();
		}
		return $this->can( 'rooster_lms_manage_unit', $org, $unit->parent_id );
	}

	public function preview( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$map = $request->get_param( 'map' );
				return self::no_store( Templates::preview( self::int( $request, 'org' ), self::str( $request, 'template' ), self::org_actor(), is_array( $map ) ? $map : null ) );
			}
		);
	}

	public function set_type( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org  = self::int( $request, 'org' );
				$unit = Services::org_units()->set_type( self::int( $request, 'id' ), self::int( $request, 'type_id' ), self::org_actor() );
				Services::org_unit_repo()->forget();
				$fresh = Services::org_unit_repo()->get( $unit->id ) ?? $unit;
				return self::no_store( UnitsController::shapes( $org, array( $fresh ), $lang )[0] );
			}
		);
	}
}
