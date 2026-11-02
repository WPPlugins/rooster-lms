<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Strings;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\Placement;

defined( 'ABSPATH' ) || exit;

final class PlacementsController extends Controller {

	public function register_routes(): void {
		$org  = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$user = Args::id( __( 'Member user ID.', 'rooster-lms' ) );
		$unit = Args::id( __( 'Unit ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/members/(?P<user>\d+)/units',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'org'     => $org,
						'user'    => $user,
						'history' => Args::boolean( __( 'Also the ended placements (inside the viewer\'s scope).', 'rooster-lms' ), false ),
						'lang'    => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add' ),
					'permission_callback' => array( $this, 'can_add' ),
					'args'                => array(
						'org'     => $org,
						'user'    => $user,
						'unit_id' => Args::id( __( 'Unit to add.', 'rooster-lms' ) ),
						'lang'    => Args::lang(),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'set' ),
					'permission_callback' => array( $this, 'can_set' ),
					'args'                => array(
						'org'      => $org,
						'user'     => $user,
						'unit_ids' => Args::id_set( __( 'The whole set of units, the primary first (organisation-wide managers).', 'rooster-lms' ), \RoosterLMS\Orgs\PlacementService::MAX, true ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/members/(?P<user>\d+)/units/(?P<unit>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove' ),
					'permission_callback' => array( $this, 'can_remove' ),
					'args'                => array(
						'org'  => $org,
						'user' => $user,
						'unit' => $unit,
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/members/(?P<user>\d+)/units/primary',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'make_primary' ),
					'permission_callback' => array( $this, 'can_make_primary' ),
					'args'                => array(
						'org'     => $org,
						'user'    => $user,
						'unit_id' => Args::id( __( 'The unit that becomes the primary placement.', 'rooster-lms' ) ),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/placements',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_by_identifier' ),
					'permission_callback' => array( $this, 'can_add_by_identifier' ),
					'args'                => array(
						'org'        => $org,
						'identifier' => array(
							'description'       => __( 'The exact e-mail address or username of a member of the organisation.', 'rooster-lms' ),
							'type'              => 'string',
							'minLength'         => 1,
							'maxLength'         => 190,
							'required'          => true,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => array( Args::class, 'sanitize_text' ),
						),
						'unit_id'    => Args::id( __( 'One of your units.', 'rooster-lms' ) ),
						'lang'       => Args::lang(),
					),
				),
			)
		);
	}

	public function can_read( \WP_REST_Request $request ) {
		return $this->visible( self::int( $request, 'org' ), self::int( $request, 'user' ) );
	}

	public function can_add( \WP_REST_Request $request ) {
		return $this->can_place( $request, array( self::int( $request, 'unit_id' ) ) );
	}

	public function can_remove( \WP_REST_Request $request ) {
		return $this->can_place( $request, array( self::int( $request, 'unit' ) ), true );
	}

	public function can_make_primary( \WP_REST_Request $request ) {
		$primary = OrgScope::for_user( self::int( $request, 'user' ) )->member_unit( self::int( $request, 'org' ) );
		return $this->can_place( $request, array_values( array_unique( array_filter( array( self::int( $request, 'unit_id' ), $primary ) ) ) ), true );
	}

	public function can_set( \WP_REST_Request $request ) {
		$org     = self::int( $request, 'org' );
		$user    = self::int( $request, 'user' );
		$allowed = $this->visible( $org, $user );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$scope = OrgScope::for_user( self::user() );
		if ( ! $scope->is_site_wide() && ! $scope->can_manage( $org ) ) {
			return Errors::forbidden();
		}
		return $this->can( 'rooster_lms_manage_org_member', $org, $user );
	}

	public function can_add_by_identifier( \WP_REST_Request $request ) {
		$org     = self::int( $request, 'org' );
		$allowed = $this->gate( $org );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$scope = OrgScope::for_user( self::user() );
		if ( ! $scope->multi_unit( $org ) ) {
			return Errors::domain( new DomainError( ErrorCode::INVALID, array( 'reason' => 'multi_unit' ) ) );
		}
		$unit = self::int( $request, 'unit_id' );
		return $scope->is_site_wide() || $scope->can_manage_unit( $org, $unit ) ? true : Errors::forbidden();
	}

	public static function location_patch_allowed( int $org, int $user, int $location ) {
		$actor = get_current_user_id();
		$scope = OrgScope::for_user( $actor );
		if ( $scope->is_site_wide() || $scope->can_manage( $org ) ) {
			return current_user_can( 'rooster_lms_manage_org_member', $org, $user ) ? true : Errors::forbidden();
		}
		$units = Services::placement_repo()->units_of( $org, $user );
		$old   = OrgScope::target( $org, $user )['unit'];
		if ( $old <= 0 || ( $units[0] ?? 0 ) !== $old || ! current_user_can( 'rooster_lms_place_member', $org, $user, $old ) ) {
			return Errors::forbidden();
		}
		$new = $location > 0 ? $location : (int) ( $units[1] ?? 0 );
		if ( $new === $old ) {
			return true;
		}
		return $new > 0 && $scope->can_manage_unit( $org, $new ) ? true : Errors::forbidden();
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org   = self::int( $request, 'org' );
				$user  = self::int( $request, 'user' );
				$scope = OrgScope::for_user( self::user() );
				$out   = array( 'units' => $this->units( $org, $user, $lang ) );
				if ( true === $request->get_param( 'history' ) ) {
					$ended = Services::placement_repo()->ended_of( $org, $user );
					$keep  = $this->in_scope( $scope, $org, array_map( static fn( Placement $p ): int => $p->unit_id, $ended ) );
					$names = self::labels( $keep, $lang );
					$rows  = array();
					foreach ( $ended as $placement ) {
						if ( in_array( $placement->unit_id, $keep, true ) ) {
							$rows[] = array(
								'id'        => $placement->unit_id,
								'label'     => (string) ( $names[ $placement->unit_id ] ?? '' ),
								'joined_at' => $placement->joined_at,
								'left_at'   => $placement->left_at,
							);
						}
					}
					$out['history'] = $rows;
				}
				return self::no_store( $out );
			}
		);
	}

	public function add( \WP_REST_Request $request ) {
		return $this->write( $request, static fn( int $org, int $user ) => Services::placements()->add( $org, $user, self::int( $request, 'unit_id' ), self::org_actor() ), 201 );
	}

	public function remove( \WP_REST_Request $request ) {
		return $this->write( $request, static fn( int $org, int $user ) => Services::placements()->remove( $org, $user, self::int( $request, 'unit' ), self::org_actor() ) );
	}

	public function make_primary( \WP_REST_Request $request ) {
		return $this->write( $request, static fn( int $org, int $user ) => Services::placements()->make_primary( $org, $user, self::int( $request, 'unit_id' ), self::org_actor() ) );
	}

	public function set( \WP_REST_Request $request ) {
		return $this->write( $request, static fn( int $org, int $user ) => Services::placements()->set( $org, $user, array_map( 'intval', (array) $request->get_param( 'unit_ids' ) ), self::org_actor() ) );
	}

	public function add_by_identifier( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$org        = self::int( $request, 'org' );
				$unit       = self::int( $request, 'unit_id' );
				$identifier = trim( self::str( $request, 'identifier' ) );
				$account    = str_contains( $identifier, '@' ) ? get_user_by( 'email', $identifier ) : get_user_by( 'login', $identifier );
				$user       = $account instanceof \WP_User ? (int) $account->ID : 0;
				if ( $user <= 0 || ! self::member_of( $org, $user ) || ! current_user_can( 'rooster_lms_place_member', $org, $user, $unit ) ) {
					return Errors::not_found();
				}
				try {
					Services::placements()->add( $org, $user, $unit, self::org_actor() );
				} catch ( DomainError $e ) {
					if ( ErrorCode::FORBIDDEN === $e->error || ErrorCode::NOT_A_MEMBER === $e->error ) {
						return Errors::not_found();
					}
					throw $e;
				}
				Services::member_repo()->forget( $user );
				$fresh = Services::member_repo()->membership_in( $org, $user );
				if ( null === $fresh ) {
					return Errors::not_found();
				}
				return new \WP_REST_Response(
					array(
						'outcome' => 'added',
						'member'  => array_merge( Presenter::member( $fresh, (string) $account->display_name, (string) $account->user_email ), MemberShapes::for_member( OrgScope::for_user( self::user() ), $org, $fresh, $lang ) ),
					),
					201,
					array( 'Cache-Control' => 'no-store, private' )
				);
			}
		);
	}

	private function gate( int $org ) {
		$actor = self::user();
		if ( $actor <= 0 ) {
			return Errors::not_logged_in();
		}
		return current_user_can( 'rooster_lms_manage_org_members', $org ) ? true : Errors::forbidden();
	}

	public static function member_of( int $org, int $user ): bool {
		$target = OrgScope::target( $org, $user );
		return $target['member'] && 0 !== $target['roles'] && false !== get_userdata( $user );
	}

	private function visible( int $org, int $user ) {
		$allowed = $this->gate( $org );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$scope = OrgScope::for_user( self::user() );
		if ( ! self::member_of( $org, $user ) ) {
			return Errors::not_found();
		}
		if ( $scope->is_site_wide() || $scope->can_manage( $org ) ) {
			return true;
		}
		return array() === $this->in_scope( $scope, $org, Services::placement_repo()->units_of( $org, $user ) ) ? Errors::not_found() : true;
	}

	private function can_place( \WP_REST_Request $request, array $units, bool $held = false ) {
		$org     = self::int( $request, 'org' );
		$user    = self::int( $request, 'user' );
		$allowed = $this->visible( $org, $user );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$scope = OrgScope::for_user( self::user() );
		if ( $held && ! $scope->is_site_wide() && ! $scope->can_manage( $org ) && count( $this->in_scope( $scope, $org, $units ) ) !== count( $units ) ) {
			return Errors::not_found();
		}
		if ( ! $scope->multi_unit( $org ) ) {
			return true;
		}
		foreach ( $units as $unit ) {
			if ( ! current_user_can( 'rooster_lms_place_member', $org, $user, $unit ) ) {
				return Errors::forbidden();
			}
		}
		return true;
	}

	private function write( \WP_REST_Request $request, callable $work, int $status = 200 ) {
		return $this->run(
			$request,
			function () use ( $request, $work, $status ): \WP_REST_Response {
				$org   = self::int( $request, 'org' );
				$units = $work( $org, self::int( $request, 'user' ) );
				$scope = OrgScope::for_user( self::user() );
				$keep  = $this->in_scope( $scope, $org, $units );
				$out   = array();
				foreach ( $units as $i => $unit ) {
					if ( in_array( (int) $unit, $keep, true ) ) {
						$out[] = array(
							'id'      => (int) $unit,
							'primary' => 0 === $i,
						);
					}
				}
				return self::no_store( array( 'units' => $out ), $status );
			}
		);
	}

	private function units( int $org, int $user, string $lang ): array {
		$scope  = OrgScope::for_user( self::user() );
		$placed = Services::placement_repo()->for_members( $org, array( $user ), $scope->unit_scope( $org, OrgScope::MANAGE_MASK ) )[ $user ] ?? null;
		$ids    = array_map( static fn( array $u ): int => (int) $u['unit'], $placed['units'] ?? array() );
		$names  = self::labels( $ids, $lang );
		$out    = array();
		foreach ( $placed['units'] ?? array() as $unit ) {
			$out[] = array(
				'id'      => (int) $unit['unit'],
				'label'   => (string) ( $names[ (int) $unit['unit'] ] ?? '' ),
				'primary' => (bool) $unit['primary'],
			);
		}
		return $out;
	}

	private function in_scope( OrgScope $scope, int $org, array $units ): array {
		$roots = $scope->unit_scope( $org, OrgScope::MANAGE_MASK );
		if ( null === $roots ) {
			return array_values( array_map( 'intval', $units ) );
		}
		$tree = OrgScope::subtrees( $roots );
		return array_values( array_filter( array_map( 'intval', $units ), static fn( int $u ): bool => isset( $tree[ $u ] ) ) );
	}

	private static function labels( array $ids, string $lang ): array {
		return array() === $ids ? array() : Services::org_unit_repo()->names( $ids, Strings::writes_stored( $lang ) ? '' : $lang );
	}
}
