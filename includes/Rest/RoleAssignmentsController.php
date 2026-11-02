<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Strings;
use RoosterLMS\Orgs\MemberRepository;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\RoleAssignment;

defined( 'ABSPATH' ) || exit;

final class RoleAssignmentsController extends Controller {

	private const ROLES = array(
		'manager'    => MemberRole::MANAGER,
		'instructor' => MemberRole::INSTRUCTOR,
		'reporter'   => MemberRole::REPORTER,
	);

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/role-assignments',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_list' ),
					'args'                => array(
						'org'     => $org,
						'unit_id' => Args::integer( __( 'Only the assignments of this unit (0 = every unit you manage).', 'rooster-lms' ), 0, null, 0 ),
						'user_id' => Args::integer( __( 'Only the assignments of this person (0 = everyone).', 'rooster-lms' ), 0, null, 0 ),
						'history' => Args::boolean( __( 'Include revoked assignments.', 'rooster-lms' ), false ),
						'lang'    => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_assign' ),
					'args'                => array(
						'org'       => $org,
						'unit_id'   => Args::id( __( 'Unit (not the organisation itself).', 'rooster-lms' ) ),
						'user_id'   => Args::integer( __( 'The member (or give email).', 'rooster-lms' ), 0, null, 0 ),
						'email'     => Args::schema(
							array(
								'description' => __( 'E-mail address of the member (instead of user_id).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 100,
								'default'     => '',
							)
						),
						'roles'     => Args::schema(
							array(
								'description' => __( 'Roles over the unit\'s subtree: manager, instructor, reporter.', 'rooster-lms' ),
								'type'        => 'array',
								'items'       => array(
									'type' => 'string',
									'enum' => array_keys( self::ROLES ),
								),
								'minItems'    => 1,
								'uniqueItems' => true,
								'required'    => true,
							)
						),
						'starts_on' => array_merge( Args::day( __( 'First day (Y-m-d, the organisation\'s calendar); empty for none.', 'rooster-lms' ) ), array( 'default' => '' ) ),
						'ends_on'   => array_merge( Args::day( __( 'Last day (Y-m-d); empty for none.', 'rooster-lms' ) ), array( 'default' => '' ) ),
						'lang'      => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/role-assignments/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'revoke' ),
					'permission_callback' => array( $this, 'can_revoke' ),
					'args'                => array(
						'org'  => $org,
						'id'   => Args::id( __( 'Role assignment ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	public function can_list( \WP_REST_Request $request ) {
		$unit = self::int( $request, 'unit_id' );
		return $unit > 0 ? $this->on_unit( self::int( $request, 'org' ), $unit ) : $this->gate( self::int( $request, 'org' ) );
	}

	public function can_assign( \WP_REST_Request $request ) {
		return $this->on_unit( self::int( $request, 'org' ), self::int( $request, 'unit_id' ) );
	}

	public function can_revoke( \WP_REST_Request $request ) {
		$org     = self::int( $request, 'org' );
		$allowed = $this->gate( $org );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$assignment = Services::role_assignment_repo()->get( self::int( $request, 'id' ) );
		if ( null === $assignment || $assignment->org_id !== $org ) {
			return Errors::not_found();
		}
		return $this->on_unit( $org, $assignment->unit_id );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org  = self::int( $request, 'org' );
				$rows = Services::role_assignment_repo()->for_org( OrgScope::for_user( self::user() ), $org, self::int( $request, 'unit_id' ), self::int( $request, 'user_id' ), (bool) $request->get_param( 'history' ) );
				return self::no_store( array( 'items' => self::shapes( $rows, $lang ) ) );
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org   = self::int( $request, 'org' );
				$user  = self::person( $request );
				$roles = 0;
				foreach ( self::values( $request, 'roles' ) as $slug ) {
					$roles |= isset( self::ROLES[ $slug ] ) ? self::ROLES[ $slug ]->value : 0;
				}
				$before     = self::open_id( $org, $user, self::int( $request, 'unit_id' ) );
				$assignment = Services::role_assignments()->assign( $org, $user, self::int( $request, 'unit_id' ), $roles, self::org_actor(), self::str( $request, 'starts_on' ), self::str( $request, 'ends_on' ) );
				return self::no_store( self::shapes( array( $assignment ), $lang )[0], $before === $assignment->id ? 200 : 201 );
			}
		);
	}

	public function revoke( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$revoked = Services::role_assignments()->revoke( self::int( $request, 'id' ), self::org_actor() );
				return self::no_store( array( 'outcome' => $revoked ? 'revoked' : 'unchanged' ) );
			}
		);
	}

	public static function shapes( array $rows, string $lang ): array {
		if ( array() === $rows ) {
			return array();
		}
		$users  = MemberRepository::users( array_map( static fn( RoleAssignment $r ): int => $r->user_id, $rows ) );
		$units  = array_values( array_unique( array_map( static fn( RoleAssignment $r ): int => $r->unit_id, $rows ) ) );
		$labels = Services::org_unit_repo()->path_labels( $units, Strings::writes_stored( $lang ) ? '' : $lang );
		$out    = array();
		foreach ( $rows as $row ) {
			$out[] = $row->to_array() + array(
				'user_name'  => (string) ( $users[ $row->user_id ]['display_name'] ?? '' ),
				'unit_label' => (string) ( $labels[ $row->unit_id ] ?? '' ),
			);
		}
		return $out;
	}

	private static function person( \WP_REST_Request $request ): int {
		$user  = self::int( $request, 'user_id' );
		$email = sanitize_email( self::str( $request, 'email' ) );
		if ( $user > 0 ) {
			return $user;
		}
		if ( '' === $email ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'user' ) );
		}
		$found = get_user_by( 'email', $email );
		if ( ! $found instanceof \WP_User ) {
			DomainError::raise( ErrorCode::NOT_A_MEMBER );
		}
		return (int) $found->ID;
	}

	private static function open_id( int $org_id, int $user_id, int $unit_id ): int {
		foreach ( Services::role_assignment_repo()->open_for_user( $user_id ) as $row ) {
			if ( $row->org_id === $org_id && $row->unit_id === $unit_id ) {
				return $row->id;
			}
		}
		return 0;
	}

	private function on_unit( int $org_id, int $unit_id ) {
		$allowed = $this->gate( $org_id );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$unit = $unit_id > 0 ? Services::org_unit_repo()->get( $unit_id ) : null;
		if ( null === $unit || $unit->org_id !== $org_id || OrgUnit::ACTIVE !== $unit->state ) {
			return Errors::not_found();
		}
		return $this->can( 'rooster_lms_manage_unit', $org_id, $unit_id );
	}

	private function gate( int $org_id ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$scope = OrgScope::for_user( $user );
		return $scope->is_site_wide() || $scope->has_authority( $org_id, OrgScope::MANAGE_MASK ) ? true : Errors::forbidden();
	}
}
