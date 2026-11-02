<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Persons\LinkService;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Targets;

defined( 'ABSPATH' ) || exit;

final class PersonLinksController extends PersonsBase {

	public function register_routes(): void {
		$args = array(
			'target_type' => Args::schema(
				array(
					'description' => __( 'Target type: course, lesson, category, committee, org or org_unit.', 'rooster-lms' ),
					'type'        => 'string',
					'enum'        => PersonTarget::slugs(),
					'required'    => true,
				)
			),
			'target_id'   => Args::id( __( 'Target ID (the canonical course, lesson, category, committee, organisation or unit).', 'rooster-lms' ) ),
		);
		$this->route(
			'/person-links/(?P<target_type>' . implode( '|', PersonTarget::slugs() ) . ')/(?P<target_id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_link' ),
					'args'                => $args + array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'replace' ),
					'permission_callback' => array( $this, 'can_link' ),
					'args'                => $args + array(
						'persons' => self::rows( false ),
						'expect'  => self::expect(),
						'lang'    => Args::lang(),
					),
				),
				'schema' => self::schema_of( 'person-links-set' ),
			)
		);
	}

	public function can_link( \WP_REST_Request $request ) {
		$type = PersonTarget::from_slug( self::str( $request, 'target_type' ) );
		return null === $type ? $this->can( 'do_not_allow' ) : $this->can( 'rooster_lms_link_persons', $type->value, self::int( $request, 'target_id' ) );
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$type = PersonTarget::from_slug( self::str( $request, 'target_type' ) );
				$id   = self::int( $request, 'target_id' );
				if ( null === $type || ! Targets::exists( $type, $id ) ) {
					DomainError::raise(
						ErrorCode::INVALID_TARGET,
						array(
							'target_type' => self::str( $request, 'target_type' ),
							'target_id'   => $id,
						)
					);
				}
				$links = Services::person_repo()->links_to( $type, array( $id ), null );
				return self::no_store(
					PersonShapes::set(
						array(
							'links' => $links,
							'hash'  => LinkService::hash( $links ),
						),
						$lang,
						array(
							'target_type' => $type->slug(),
							'target_id'   => $id,
						)
					)
				);
			}
		);
	}

	public function replace( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$type = PersonTarget::from_slug( self::str( $request, 'target_type' ) );
				$id   = self::int( $request, 'target_id' );
				if ( null === $type ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'target_type' ) );
				}
				$of = array(
					'target_type' => $type->slug(),
					'target_id'   => $id,
				);
				try {
					$set = Services::person_links()->replace_for_target( $type, $id, self::values( $request, 'persons' ), PersonShapes::actor(), self::str( $request, 'expect' ) );
				} catch ( DomainError $e ) {
					if ( ErrorCode::CONFLICT === $e->error ) {
						return PersonShapes::conflict( $e, $lang, $of );
					}
					throw $e;
				}
				return self::no_store( PersonShapes::set( $set, $lang, $of ) );
			}
		);
	}
}
