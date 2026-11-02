<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\MemberListQuery;
use RoosterLMS\Orgs\MemberOutcome;
use RoosterLMS\Orgs\MemberPatch;
use RoosterLMS\Orgs\MemberResult;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\MemberStatus;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\ProtectedAccounts;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldValues;

defined( 'ABSPATH' ) || exit;

final class OrgMembersController extends Controller {

	private const FIELD_FILTERS_MAX = 10;

	private const FIELD_KEY = '^x[1-9][0-9]{0,4}$';

	public function register_routes(): void {
		$org  = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$user = Args::id( __( 'Member user ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/members',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_list' ),
					'args'                => array(
						'org'        => $org,
						'page'       => Args::page(),
						'per_page'   => Args::per_page( 50 ),
						'search'     => Args::search(),
						'role'       => Args::roles( false ),
						'lang'       => Args::lang(),
						'has_extras' => Args::boolean( __( 'Only members placed at several units (organisations where members can be placed at several units).', 'rooster-lms' ), false ),
						'fields'     => Args::boolean( __( 'Include each member\'s registration field values.', 'rooster-lms' ), false ),
						'field'      => self::field_filters(),
						'incomplete' => Args::boolean( __( 'Only members missing a required registration field, or holding a value another member already has.', 'rooster-lms' ), false ),
						'orderby'    => Args::schema(
							array(
								'description' => __( 'Sort key: name, or a registration field (x{id}).', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^(name|x[1-9][0-9]{0,4})$',
								'default'     => 'name',
							)
						),
						'order'      => Args::choice( array( 'asc', 'desc' ), 'asc', __( 'Sort direction.', 'rooster-lms' ) ),
					) + Args::member_filters(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_create' ),
					'args'                => array(
						'org'     => $org,
						'user_id' => Args::optional_id( __( 'User ID of the account to add (or give email).', 'rooster-lms' ) ),
						'email'   => Args::email(),
						'roles'   => Args::roles( true ),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/members/(?P<user>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage_member' ),
					'args'                => array(
						'org'          => $org,
						'user'         => $user,
						'roles'        => self::patch_roles(),
						'job_role_id'  => Args::optional_integer( __( 'Job role of the organisation\'s active set (0 = none).', 'rooster-lms' ), 0 ),
						'location_id'  => Args::optional_integer( __( 'Location of the organisation (0 = none).', 'rooster-lms' ), 0 ),
						'status'       => Args::member_status(),
						'active_until' => Args::day( __( 'Last active day (Y-m-d in the organisation\'s calendar); empty to clear.', 'rooster-lms' ) ),
						'lang'         => Args::lang(),
						'fields'       => self::field_values(),
						'restore'      => Args::schema(
							array(
								'description' => __( 'Registration fields whose parked value (another member held it) is made current again.', 'rooster-lms' ),
								'type'        => 'array',
								'items'       => array(
									'type'    => 'integer',
									'minimum' => 1,
									'maximum' => FieldSet::MAX_ID,
								),
								'maxItems'    => FieldSet::CAP_FIELDS,
								'uniqueItems' => true,
								'default'     => array(),
							)
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_delete_member' ),
					'args'                => array(
						'org'            => $org,
						'user'           => $user,
						'delete_account' => Args::boolean( __( 'Also delete the account (site administrators; only an account with no other membership that is not protected).', 'rooster-lms' ), false ),
						'lang'           => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_manage_member' ),
					'args'                => array(
						'org'  => $org,
						'user' => $user,
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	private static function field_filters(): array {
		return Args::schema(
			array(
				'description'          => __( 'Registration field filters: x{id} an exact value (a choice\'s ID, 1 or 0 for yes or no), x{id}~ the start of a text.', 'rooster-lms' ),
				'type'                 => 'object',
				'patternProperties'    => array(
					'^x[1-9][0-9]{0,4}~?$' => array(
						'type'      => 'string',
						'maxLength' => FieldDef::TEXT_MAX,
					),
				),
				'additionalProperties' => false,
				'maxProperties'        => self::FIELD_FILTERS_MAX,
				'default'              => array(),
			)
		);
	}

	private static function field_values(): array {
		return Args::schema(
			array(
				'description'          => __( 'Registration field values by key (x{id}); null or an empty string clears one.', 'rooster-lms' ),
				'type'                 => 'object',
				'patternProperties'    => array(
					self::FIELD_KEY => array(
						'type'      => array( 'string', 'null' ),
						'maxLength' => FieldDef::TEXT_MAX,
					),
				),
				'additionalProperties' => false,
				'maxProperties'        => FieldSet::CAP_FIELDS,
				'default'              => array(),
			)
		);
	}

	private static function patch_roles(): array {
		$schema = Args::roles( true );
		unset( $schema['required'] );
		return $schema;
	}

	public function can_list( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org_members', self::int( $request, 'org' ) );
	}

	public function can_create( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_manage_orgs' );
	}

	public function can_manage_member( \WP_REST_Request $request ) {
		$org  = self::int( $request, 'org' );
		$user = self::int( $request, 'user' );
		if ( 'PATCH' === $request->get_method() && $request->has_param( 'location_id' ) && self::user() > 0 && OrgScope::for_user( self::user() )->multi_unit( $org ) ) {
			$allowed = PlacementsController::location_patch_allowed( $org, $user, self::int( $request, 'location_id' ) );
			if ( true !== $allowed ) {
				return $allowed;
			}
			foreach ( array( 'roles', 'job_role_id', 'status', 'active_until' ) as $field ) {
				if ( $request->has_param( $field ) ) {
					return $this->can( 'rooster_lms_manage_org_member', $org, $user );
				}
			}
			return true;
		}
		return $this->can( 'rooster_lms_manage_org_member', $org, $user );
	}

	public function can_delete_member( \WP_REST_Request $request ) {
		$allowed = $this->can_manage_member( $request );
		if ( true !== $allowed || true !== $request->get_param( 'delete_account' ) ) {
			return $allowed;
		}
		$site = $this->can( 'rooster_lms_manage_orgs' );
		return true === $site ? $this->can( 'delete_user', self::int( $request, 'user' ) ) : $site;
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$per_page = self::int( $request, 'per_page' );
				$filters  = $request->get_param( 'field' );
				$values   = true === $request->get_param( 'fields' );
				$query    = new MemberListQuery(
					self::str( $request, 'search' ),
					MemberRole::mask_from_slugs( self::values( $request, 'role' ) ),
					self::int( $request, 'page' ),
					$per_page,
					self::int( $request, 'job_role_id' ),
					self::int( $request, 'location_id' ),
					self::str( $request, 'staff_status' ),
					'' !== self::str( $request, 'orderby' ) ? self::str( $request, 'orderby' ) : 'name',
					'desc' === self::str( $request, 'order' ) ? 'desc' : 'asc',
					null,
					array(),
					array(),
					array(),
					MemberListQuery::ids( self::values( $request, 'unit_ids' ) ),
					true === $request->get_param( 'has_extras' ),
					is_array( $filters ) ? $filters : array(),
					true === $request->get_param( 'incomplete' ),
					$values
				);
				$scope    = OrgScope::for_user( self::user() );
				$org      = self::int( $request, 'org' );
				$result   = Services::member_repo()->page( $scope, $org, $query );
				$extra = MemberShapes::for_rows( $scope, $org, $result['rows'], self::lang( $request ) );
				$asked = $values ? self::asked_ids( $org ) : array();
				$items = array();
				foreach ( $result['rows'] as $row ) {
					$item = array_merge( Presenter::member_row( $row ), $extra[ $row->membership->user_id ] ?? array() );
					if ( array() !== $asked ) {
						$item['fields'] = self::field_cells( $asked, $row->fields );
						$item['parked'] = self::parked_keys( $asked, $row->parked );
					}
					$items[] = $item;
				}
				return self::paged(
					array(
						'items' => $items,
						'total' => $result['total'],
						'pages' => self::pages( $result['total'], $per_page ),
					),
					$result['total'],
					$per_page
				);
			}
		);
	}

	private static function asked_ids( int $org_id ): array {
		$org = FieldValues::ready() ? Services::org_repo()->get( $org_id ) : null;
		if ( null === $org ) {
			return array();
		}
		$out = array();
		foreach ( FieldSet::for_settings( $org->settings )->fields() as $def ) {
			if ( $def->asked() ) {
				$out[] = $def->id;
			}
		}
		return $out;
	}

	private static function field_cells( array $asked, array $values ): object {
		$out = array();
		foreach ( $asked as $id ) {
			if ( isset( $values[ $id ] ) && '' !== $values[ $id ] ) {
				$out[ 'x' . $id ] = (string) $values[ $id ];
			}
		}
		return (object) $out;
	}

	private static function parked_keys( array $asked, array $parked ): array {
		return array_values( array_map( static fn( int $id ): string => 'x' . $id, array_intersect( $asked, array_map( 'intval', $parked ) ) ) );
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$org_id     = self::int( $request, 'org' );
				$user_id    = self::int( $request, 'user' );
				$membership = Services::member_repo()->get( $org_id, $user_id );
				if ( null === $membership || null !== $membership->left_at ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$out   = $this->member_response( new MemberResult( MemberOutcome::UNCHANGED, $membership ), get_userdata( $user_id ) );
				$asked = self::asked_ids( $org_id );
				unset( $out['outcome'] );
				$out['fields'] = self::field_cells( $asked, array() === $asked ? array() : ( FieldValues::read( $org_id, array( $user_id ) )[ $user_id ] ?? array() ) );
				$out['parked'] = array() === $asked ? array() : array_values( array_map( static fn( int $id ): string => 'x' . $id, array_intersect( FieldValues::parked( $org_id, $user_id ), $asked ) ) );
				return $out;
			}
		);
	}

	private static function field_plan( int $org_id, array $fields, array $restore ): array {
		$org = FieldValues::ready() ? Services::org_repo()->get( $org_id ) : null;
		if ( null === $org ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'schema' ) );
		}
		$set    = FieldSet::for_settings( $org->settings );
		$values = array();
		$bad    = array();
		$kinds  = array();
		$unique = array();
		foreach ( $fields as $key => $raw ) {
			$def = 1 === preg_match( '/^x([1-9][0-9]{0,4})$/', (string) $key, $m ) ? $set->field( (int) $m[1] ) : null;
			if ( null === $def || ! $def->asked() ) {
				$bad[] = (string) $key;
				continue;
			}
			$value = FieldValues::canonical( $def, null === $raw ? '' : (string) $raw );
			if ( null === $value ) {
				$kinds[] = (string) $key;
				continue;
			}
			$values[ $def->id ] = $value;
			if ( $def->unique && '' !== $value ) {
				$unique[ $def->id ] = FieldValues::vkey( $def, $value );
			}
		}
		foreach ( $restore as $id ) {
			$def = $set->field( (int) $id );
			if ( null === $def || ! $def->asked() ) {
				$bad[] = 'x' . (int) $id;
			}
		}
		if ( array() !== $bad ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'field',
					'keys'   => array_values( array_unique( $bad ) ),
				)
			);
		}
		if ( array() !== $kinds ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'   => 'kind',
					'keys'     => $kinds,
					'problems' => array_map( static fn( string $k ): string => $k . '.kind', $kinds ),
				)
			);
		}
		return array(
			'org'     => $org,
			'values'  => $values,
			'unique'  => $unique,
			'restore' => array_values( array_map( 'intval', $restore ) ),
			'lock'    => $set->has_unique() && ( array() !== $unique || array() !== $restore ),
		);
	}

	private static function probe_fields( array $plan, int $user_id, bool $staff ): array {
		$org  = $plan['org'];
		$left = Db::row( 'SELECT left_at FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org->id, $user_id );
		if ( null === $left || null !== $left['left_at'] ) {
			DomainError::raise( $staff ? ErrorCode::NOT_A_MEMBER : ErrorCode::NOT_FOUND );
		}
		$clash = array();
		foreach ( $plan['unique'] as $field_id => $vkey ) {
			if ( array() !== FieldValues::probe_unique( $org->id, (int) $field_id, array( $vkey ), $user_id ) ) {
				$clash[] = 'x' . (int) $field_id;
			}
		}
		$parked = array() === $plan['restore'] ? array() : FieldValues::restore_clashes( $org->id, $user_id, $plan['restore'] );
		foreach ( $parked as $id ) {
			$clash[] = 'x' . $id;
		}
		if ( array() !== $clash ) {
			self::refuse_unique( array_values( array_unique( $clash ) ) );
		}
		return $parked;
	}

	private static function write_fields( array $plan, int $user_id, \RoosterLMS\Domain\Actor $actor ): bool {
		$written = array() === $plan['values'] ? 0 : FieldValues::write( $plan['org'], $user_id, $plan['values'], $actor->user_id, true );
		if ( array() !== $plan['restore'] ) {
			FieldValues::restore( $plan['org'], $user_id, $plan['restore'], array() );
		}
		return $written > 0 || array() !== $plan['restore'];
	}

	private static function refuse_unique( array $keys ): never {
		DomainError::raise(
			ErrorCode::INVALID,
			array(
				'reason'   => 'unique',
				'keys'     => $keys,
				'problems' => array_map( static fn( string $k ): string => $k . '.unique', $keys ),
			)
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$user_id = self::int( $request, 'user_id' );
				$email   = self::str( $request, 'email' );
				if ( ( $user_id > 0 ) === ( '' !== $email ) ) {
					return new \WP_Error( 'rest_invalid_param', __( 'Give either user_id or email.', 'rooster-lms' ), array( 'status' => 400 ) );
				}
				$user = $user_id > 0 ? get_userdata( $user_id ) : get_user_by( 'email', $email );
				if ( ! $user instanceof \WP_User ) {
					return Errors::not_found();
				}
				$result = Services::members()->add(
					self::int( $request, 'org' ),
					(int) $user->ID,
					MemberRole::mask_from_slugs( self::values( $request, 'roles' ) ),
					self::org_actor()
				);
				return new \WP_REST_Response( $this->member_response( $result, $user ), MemberOutcome::ADDED === $result->outcome ? 201 : 200 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$org_id  = self::int( $request, 'org' );
				$user_id = self::int( $request, 'user' );
				$patch   = new MemberPatch(
					$request->has_param( 'job_role_id' ) ? self::int( $request, 'job_role_id' ) : null,
					$request->has_param( 'location_id' ) ? self::int( $request, 'location_id' ) : null,
					$request->has_param( 'status' ) ? MemberStatus::from_slug( self::str( $request, 'status' ) ) : null,
					$request->has_param( 'active_until' ) ? self::str( $request, 'active_until' ) : null
				);
				$roles   = $request->has_param( 'roles' );
				$fields  = is_array( $request->get_param( 'fields' ) ) ? (array) $request->get_param( 'fields' ) : array();
				$restore = is_array( $request->get_param( 'restore' ) ) ? array_values( array_map( 'intval', $request->get_param( 'restore' ) ) ) : array();
				if ( ! $roles && $patch->is_empty() && array() === $fields && array() === $restore ) {
					return new \WP_Error( 'rest_missing_callback_param', __( 'Give roles or a staff field to change.', 'rooster-lms' ), array( 'status' => 400 ) );
				}
				$staff = function () use ( $request, $org_id, $user_id, $patch, $roles ): ?MemberResult {
					$result = null;
					if ( $roles ) {
						$result = Services::members()->set_roles( $org_id, $user_id, MemberRole::mask_from_slugs( self::values( $request, 'roles' ) ), self::org_actor() );
					}
					if ( ! $patch->is_empty() ) {
						$profile = Services::members()->update_profile( $org_id, $user_id, $patch, self::org_actor() );
						$result  = null === $result || $profile->changed() ? $profile : new MemberResult( $result->outcome, $profile->membership ?? $result->membership );
					}
					return $result;
				};
				if ( array() === $fields && array() === $restore ) {
					return $this->member_response( $staff(), get_userdata( $user_id ) );
				}
				$plan     = self::field_plan( $org_id, $fields, $restore );
				$is_staff = $roles || ! $patch->is_empty();
				$actor    = self::org_actor();
				list( $result, $changed ) = Transaction::run(
					static function () use ( $plan, $user_id, $is_staff, $staff, $actor ): array {
						if ( $plan['lock'] ) {
							Lock::exclusive( Lock::regf( $plan['org']->id ) );
						}
						if ( $is_staff ) {
							Services::people()->lock( $user_id );
						}
						self::probe_fields( $plan, $user_id, $is_staff );
						$result = $is_staff ? $staff() : null;
						return array( $result, self::write_fields( $plan, $user_id, $actor ) );
					}
				);
				if ( null === $result ) {
					$membership = Services::member_repo()->get( $org_id, $user_id );
					$result     = new MemberResult( $changed ? MemberOutcome::UPDATED : MemberOutcome::UNCHANGED, $membership );
				} elseif ( $changed && ! $result->changed() ) {
					$result = new MemberResult( MemberOutcome::UPDATED, $result->membership );
				}
				$out   = $this->member_response( $result, get_userdata( $user_id ) );
				$asked = self::asked_ids( $org_id );
				$out['fields'] = self::field_cells( $asked, FieldValues::read( $org_id, array( $user_id ) )[ $user_id ] ?? array() );
				$out['parked'] = array_values( array_map( static fn( int $id ): string => 'x' . $id, array_intersect( FieldValues::parked( $org_id, $user_id ), $asked ) ) );
				return $out;
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$org_id  = self::int( $request, 'org' );
				$user_id = self::int( $request, 'user' );
				$result  = Services::members()->remove( $org_id, $user_id, self::org_actor() );
				$deleted = false;
				if ( true === $request->get_param( 'delete_account' ) && self::user() !== $user_id && ! ProtectedAccounts::is_protected( $user_id ) ) {
					Services::member_repo()->forget( $user_id );
					if ( null === Services::member_repo()->current_for_user( $user_id ) ) {
						if ( ! function_exists( 'wp_delete_user' ) ) {
							require_once ABSPATH . 'wp-admin/includes/user.php';
						}
						$deleted = (bool) wp_delete_user( $user_id );
					}
				}
				$out = array(
					'outcome'        => $result->outcome->value,
					'revoked_grants' => $result->revoked_grants,
				);
				if ( true === $request->get_param( 'delete_account' ) ) {
					$out['account_deleted'] = $deleted;
				}
				return $out;
			}
		);
	}

	private function member_response( MemberResult $result, $user ): array {
		$account = $user instanceof \WP_User ? $user : null;
		return array(
			'outcome' => $result->outcome->value,
			'member'  => null === $result->membership ? null : array_merge(
				Presenter::member(
					$result->membership,
					null === $account ? '' : (string) $account->display_name,
					null === $account ? '' : (string) $account->user_email
				),
				MemberShapes::for_member( OrgScope::for_user( self::user() ), $result->membership->org_id, $result->membership, Switcher::current() )
			),
		);
	}
}
