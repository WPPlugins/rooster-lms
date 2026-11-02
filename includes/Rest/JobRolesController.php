<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\JobRole;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class JobRolesController extends Controller {

	public const MAX_SET = 500;

	public function register_routes(): void {
		$id = Args::id( __( 'Job role ID.', 'rooster-lms' ) );
		$this->route(
			'/job-roles',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'archived' => Args::boolean( __( 'Include archived job roles (site administrators).', 'rooster-lms' ), false ),
						'lang'     => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'name'  => Args::name( true ),
						'slug'  => Args::slug(),
						'names' => Args::names(),
						'lang'  => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/job-roles/order',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'order' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'ids'  => Args::ordered_ids( __( 'Every job role exactly once (archived included), in the new order.', 'rooster-lms' ), self::MAX_SET ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/job-roles/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'    => $id,
						'name'  => Args::name( false ),
						'names' => Args::names(),
						'lang'  => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'   => $id,
						'mode' => Args::choice( array( 'delete', 'archive' ), 'delete', __( 'delete (only when nothing uses it) or archive.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/job-roles',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'org_index' ),
					'permission_callback' => array( $this, 'can_manage_org' ),
					'args'                => array(
						'org'  => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'org_update' ),
					'permission_callback' => array( $this, 'can_manage_org' ),
					'args'                => array(
						'org'          => Args::id( __( 'Organisation ID.', 'rooster-lms' ) ),
						'job_role_ids' => Args::id_set( __( 'The complete active set of the organisation.', 'rooster-lms' ), self::MAX_SET, true ),
						'confirm'      => Args::confirm(),
						'lang'         => Args::lang(),
					),
				),
			)
		);
	}

	public function can_read( \WP_REST_Request $request ) {
		unset( $request );
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$scope = OrgScope::for_user( $user );
		if ( $scope->is_site_wide() || array() !== $scope->org_ids( MemberRole::MANAGER->value | MemberRole::REPORTER->value ) ) {
			return true;
		}
		return Errors::forbidden();
	}

	public function can_manage( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_manage_orgs' );
	}

	public function can_manage_org( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$archived = (bool) $request->get_param( 'archived' ) && OrgScope::for_user( self::user() )->is_site_wide();
				return array( 'items' => self::shapes( Services::job_role_repo()->all( $archived ), $lang ) );
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$actor           = self::site_actor();
				list( , $names ) = Translations::split( self::str( $request, 'name' ), self::names( $request ) );
				$role            = Services::job_roles()->create( self::str( $request, 'name' ), self::str( $request, 'slug' ), $actor );
				Translations::save( TextObject::JOB_ROLE, $role->id, $names, $actor );
				return new \WP_REST_Response( self::shapes( array( $role ), $lang )[0], 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$id                   = self::int( $request, 'id' );
				$actor                = self::site_actor();
				$given                = $request->has_param( 'name' ) ? self::str( $request, 'name' ) : null;
				list( $name, $names ) = Translations::split( $given, self::names( $request ) );
				$role                 = Services::job_role_repo()->get_many( array( $id ) )[ $id ] ?? null;
				if ( null === $role ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( null !== $name ) {
					$role = Services::job_roles()->rename( $id, $name, $actor );
				}
				Translations::save( TextObject::JOB_ROLE, $id, $names, $actor );
				return self::shapes( array( $role ), $lang )[0];
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$id = self::int( $request, 'id' );
				if ( 'archive' === self::str( $request, 'mode' ) ) {
					return array(
						'outcome' => 'archived',
						'item'    => self::shapes( array( Services::job_roles()->archive( $id, self::site_actor() ) ), $lang )[0],
					);
				}
				Services::job_roles()->delete( $id, self::site_actor() );
				return array(
					'outcome' => 'deleted',
					'id'      => $id,
				);
			}
		);
	}

	public function order( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				Services::job_roles()->reorder( array_map( 'intval', self::values( $request, 'ids' ) ), self::site_actor() );
				return array( 'items' => self::shapes( Services::job_role_repo()->all( true ), $lang ) );
			}
		);
	}

	public function org_index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$org = self::int( $request, 'org' );
				if ( null === Services::org_repo()->get( $org ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return array( 'items' => self::shapes( Services::job_role_repo()->for_org( $org ), $lang ) );
			}
		);
	}

	public function org_update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$org    = self::int( $request, 'org' );
				$result = Services::job_roles()->set_org_roles( $org, array_map( 'intval', self::values( $request, 'job_role_ids' ) ), self::org_actor(), self::str( $request, 'confirm' ) );
				Services::job_role_repo()->forget();
				return self::change( $result, array( 'items' => self::shapes( Services::job_role_repo()->for_org( $org ), $lang ) ) );
			}
		);
	}

	private static function shapes( array $roles, string $lang ): array {
		$names = Translations::of( TextObject::JOB_ROLE, array_map( static fn( JobRole $r ): int => $r->id, $roles ) );
		$out   = array();
		foreach ( $roles as $role ) {
			$out[] = Presenter::job_role( $role, $names[ $role->id ] ?? array(), $lang );
		}
		return $out;
	}

	private static function names( \WP_REST_Request $request ): array {
		$names = $request->get_param( 'names' );
		return is_array( $names ) ? Args::sanitize_names( $names ) : array();
	}
}
