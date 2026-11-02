<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\InForce;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Orgs\UnitType;
use RoosterLMS\Orgs\UnitTypes;

defined( 'ABSPATH' ) || exit;

final class UnitsController extends Controller {

	public const MAX_SET = 500;

	public function register_routes(): void {
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$id  = Args::id( __( 'Unit ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/units',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'org'      => $org,
						'archived' => Args::boolean( __( 'Include archived units (managers).', 'rooster-lms' ), false ),
						'lang'     => Args::lang(),
						'counts'   => Args::boolean( __( 'Add the counts of the Active and Archived views of the units the viewer sees (counts: {active, archived}; archived only for viewers who may list archived units).', 'rooster-lms' ), false ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_create' ),
					'args'                => array(
						'org'        => $org,
						'parent_id'  => Args::integer( __( 'Parent unit; 0 = the organisation itself (a first-level unit).', 'rooster-lms' ), 0, null, 0 ),
						'name'       => Args::name( true ),
						'names'      => self::names_arg(),
						'address'    => self::address_arg( '' ),
						'seat_limit' => self::seat_arg(),
						'text_lang'  => self::text_lang_arg(),
						'lang'       => Args::lang(),
						'type_id'    => Args::integer( __( 'Unit type of the new unit (type mode); 0 = the only type allowed under the parent.', 'rooster-lms' ), 0, UnitType::MAX_ID, 0 ),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/units/order',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'order' ),
					'permission_callback' => array( $this, 'can_order' ),
					'args'                => array(
						'org'       => $org,
						'parent_id' => Args::integer( __( 'Parent unit whose children are ordered; 0 = the organisation itself.', 'rooster-lms' ), 0, null, 0 ),
						'ids'       => Args::ordered_ids( __( 'Every active child of the parent exactly once, in the new order.', 'rooster-lms' ), self::MAX_SET ),
						'lang'      => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/units/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_update' ),
					'args'                => array(
						'org'        => $org,
						'id'         => $id,
						'name'       => self::text_arg( __( 'Name in text_lang (absent = unchanged; outside the default language an empty name removes its translation).', 'rooster-lms' ), 190 ),
						'names'      => self::names_arg(),
						'address'    => self::address_arg( null ),
						'seat_limit' => self::seat_arg(),
						'text_lang'  => self::text_lang_arg(),
						'lang'       => Args::lang(),
						'type_id'    => Args::schema(
							array(
								'description' => __( 'Unit type (type mode); absent or null = unchanged.', 'rooster-lms' ),
								'type'        => array( 'integer', 'null' ),
								'minimum'     => 1,
								'maximum'     => UnitType::MAX_ID,
								'default'     => null,
							)
						),
						'state'      => Args::choice( array( '', 'active' ), '', __( 'active: restore the archived unit (OrgUnitService::restore(); a manager of its parent); "" = unchanged.', 'rooster-lms' ) ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'archive' ),
					'permission_callback' => array( $this, 'can_archive' ),
					'args'                => array(
						'org'       => $org,
						'id'        => $id,
						'lang'      => Args::lang(),
						'permanent' => Args::boolean( __( 'Delete the unit for good while nothing uses it (OrgUnitService::delete(); 409 in_use naming the uses otherwise); false = archive.', 'rooster-lms' ), false ),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/units/(?P<id>\d+)/move',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'move' ),
					'permission_callback' => array( $this, 'can_move' ),
					'args'                => array(
						'org'       => $org,
						'id'        => $id,
						'parent_id' => Args::id( __( 'The new parent unit (the organisation\'s root for the first level).', 'rooster-lms' ) ),
						'position'  => Args::integer( __( 'Position among the new siblings, from 1; 0 = last.', 'rooster-lms' ), 0, null, 0 ),
						'lang'      => Args::lang(),
					),
				),
			)
		);
	}

	public function can_read( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_view_org_reports', self::int( $request, 'org' ) );
	}

	public function can_create( \WP_REST_Request $request ) {
		return $this->on_unit( $request, self::parent_of( $request ) );
	}

	public function can_order( \WP_REST_Request $request ) {
		return $this->on_unit( $request, self::parent_of( $request ) );
	}

	public function can_update( \WP_REST_Request $request ) {
		if ( 'active' === self::str( $request, 'state' ) ) {
			return $this->can_lifecycle( $request );
		}
		$allowed = $this->on_unit( $request, self::int( $request, 'id' ) );
		$parent_needed = self::sent( $request, 'seat_limit' ) || null !== $request->get_param( 'type_id' );
		if ( true !== $allowed || ! $parent_needed ) {
			return $allowed;
		}
		$unit = Services::org_unit_repo()->get( self::int( $request, 'id' ) );
		return null === $unit || $unit->is_root() ? true : $this->can( 'rooster_lms_manage_unit', $unit->org_id, $unit->parent_id );
	}

	public function can_archive( \WP_REST_Request $request ) {
		if ( true === $request->get_param( 'permanent' ) ) {
			return $this->can_lifecycle( $request );
		}
		$org     = self::int( $request, 'org' );
		$allowed = $this->gate( $org );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$unit = self::active_unit( $org, self::int( $request, 'id' ) );
		if ( null === $unit ) {
			return Errors::not_found();
		}
		return $this->can( 'rooster_lms_manage_unit', $org, $unit->is_root() ? $unit->id : $unit->parent_id );
	}

	public function can_move( \WP_REST_Request $request ) {
		$allowed = $this->gate( self::int( $request, 'org' ) );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$org    = self::int( $request, 'org' );
		$unit   = self::active_unit( $org, self::int( $request, 'id' ) );
		$target = self::active_unit( $org, self::int( $request, 'parent_id' ) );
		if ( null === $unit || null === $target ) {
			return Errors::not_found();
		}
		$old = $unit->is_root() ? $unit->id : $unit->parent_id;
		foreach ( array_unique( array( $old, $target->id ) ) as $parent ) {
			$allowed = $this->can( 'rooster_lms_manage_unit', $org, $parent );
			if ( true !== $allowed ) {
				return $allowed;
			}
		}
		return true;
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org      = self::int( $request, 'org' );
				$scope    = OrgScope::for_user( self::user() );
				$archived = (bool) $request->get_param( 'archived' ) && ( $scope->is_site_wide() || array() !== $scope->unit_scope( $org, OrgScope::MANAGE_MASK ) );
				$units    = UnitLabels::units( $org, $scope->unit_scope( $org, OrgScope::REPORT_MASK ), $archived, true );
				if ( true === $request->get_param( 'counts' ) ) {
					return self::no_store(
						array(
							'items'  => self::shapes( $org, $units, $lang ),
							'counts' => self::view_counts( $org, $scope->unit_scope( $org, OrgScope::REPORT_MASK ), $scope->is_site_wide() || array() !== $scope->unit_scope( $org, OrgScope::MANAGE_MASK ) ),
						)
					);
				}
				return self::no_store( array( 'items' => self::shapes( $org, $units, $lang ) ) );
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org             = self::int( $request, 'org' );
				$actor           = self::org_actor();
				list( , $names ) = Translations::split( self::str( $request, 'name' ), self::names( $request ) );
				$seat            = self::seat( $request );
				$unit = Services::org_units()->create( $org, self::parent_of( $request ), self::str( $request, 'name' ), $actor, self::str( $request, 'address' ), $seat, self::int( $request, 'type_id' ) );
				Translations::save( TextObject::LOCATION, $unit->id, $names, $actor );
				$text_lang = self::str( $request, 'text_lang' );
				Services::strings()->created_in( TextObject::LOCATION, $unit->id, $unit->name, $text_lang, $actor );
				Services::strings()->created_in( TextObject::LOCATION, $unit->id, $unit->address, $text_lang, $actor, 'address' );
				return self::no_store( self::shapes( $org, array( $unit ), $lang )[0], 201 );
			}
		);
	}

	public function order( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org    = self::int( $request, 'org' );
				$parent = self::parent_of( $request );
				Services::org_units()->reorder( $parent, array_map( 'intval', self::values( $request, 'ids' ) ), self::org_actor() );
				Services::org_unit_repo()->forget();
				return self::no_store( array( 'items' => self::shapes( $org, Services::org_unit_repo()->children( $parent ), $lang ) ) );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org = self::int( $request, 'org' );
				$id  = self::int( $request, 'id' );
				Services::orgs()->tree_write(
					$org,
					static function () use ( $request, $org, $id ): void {
						$restored = 'active' === self::str( $request, 'state' );
						if ( $restored ) {
							Services::org_units()->restore( $id, self::org_actor(), null === $request->get_param( 'type_id' ) ? 0 : self::int( $request, 'type_id' ) );
							Services::org_unit_repo()->forget();
						}
						$actor     = self::org_actor();
						$unit      = Services::org_unit_repo()->get( $id );
						$given     = self::sent( $request, 'name' ) && is_string( $request->get_param( 'name' ) ) ? self::str( $request, 'name' ) : null;
						$address   = self::sent( $request, 'address' ) && is_string( $request->get_param( 'address' ) ) ? self::str( $request, 'address' ) : null;
						$text_lang = self::str( $request, 'text_lang' );
						$pool      = self::sent( $request, 'seat_limit' );
						$seat      = self::seat( $request );
						if ( null === $unit ) {
							DomainError::raise( ErrorCode::NOT_FOUND );
						}
						if ( $pool && null !== $seat && ! $unit->is_root() && ! UnitLabels::allows_unit( $org, $unit, Level::ALLOWS_WALLET ) ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'level' ) );
						}
						if ( ! Strings::writes_stored( $text_lang ) ) {
							self::translate( $unit, $given, $address, $text_lang, $actor );
							Translations::save( TextObject::LOCATION, $id, self::names( $request ), $actor );
						} else {
							list( $name, $names ) = Translations::split( $given, self::names( $request ) );
							if ( null !== $name || null !== $address ) {
								Services::org_units()->rename( $id, $name ?? $unit->name, $actor, $address );
							}
							Translations::save( TextObject::LOCATION, $id, $names, $actor );
						}
						if ( null !== $request->get_param( 'type_id' ) && ! $restored ) {
							Services::org_units()->set_type( $id, self::int( $request, 'type_id' ), $actor );
						}
						if ( $pool ) {
							Services::org_units()->set_seat_limit( $id, $seat, $actor );
						}
					}
				);
				Services::org_unit_repo()->forget();
				Services::strings()->forget();
				$fresh = Services::org_unit_repo()->get( $id );
				return self::no_store( null === $fresh ? array() : self::shapes( $org, array( $fresh ), $lang )[0] );
			}
		);
	}

	public function archive( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				if ( true === $request->get_param( 'permanent' ) ) {
					Services::org_units()->delete( self::int( $request, 'id' ), self::org_actor() );
					Services::org_unit_repo()->forget();
					return self::no_store(
						array(
							'outcome' => 'deleted',
							'id'      => self::int( $request, 'id' ),
						)
					);
				}
				return self::no_store(
					array(
						'outcome'       => 'archived',
						'members_moved' => Services::org_units()->archive( self::int( $request, 'id' ), self::org_actor() ),
					)
				);
			}
		);
	}

	public function move( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$org  = self::int( $request, 'org' );
				$unit = Services::org_units()->move( self::int( $request, 'id' ), self::int( $request, 'parent_id' ), self::int( $request, 'position' ), self::org_actor() );
				Services::org_unit_repo()->forget();
				$fresh = Services::org_unit_repo()->get( $unit->id ) ?? $unit;
				return self::no_store( self::shapes( $org, array( $fresh ), $lang )[0] );
			}
		);
	}

	public static function shapes( int $org_id, array $units, string $lang ): array {
		if ( array() === $units ) {
			return array();
		}
		$ids       = array_map( static fn( OrgUnit $u ): int => $u->id, $units );
		$repo      = Services::org_unit_repo();
		$name_lang = Strings::writes_stored( $lang ) ? '' : $lang;
		$labels    = $repo->names( $ids, $name_lang );
		$paths     = $repo->path_labels( $ids, $name_lang );
		$addresses = array();
		foreach ( $units as $unit ) {
			$addresses[ $unit->id ] = $unit->address;
		}
		$addresses = '' === $name_lang ? $addresses : Services::strings()->translate_many( TextObject::LOCATION, $addresses, $name_lang, 'address' );
		$plain     = array();
		foreach ( $units as $unit ) {
			if ( ! $unit->is_root() ) {
				$plain[] = $unit->id;
			}
		}
		$names  = array() === $plain ? array() : Translations::of( TextObject::LOCATION, $plain );
		$counts = self::counts( $org_id );
		$out    = array();
		$above = \RoosterLMS\Orgs\ApparentRoot::unit_in( $org_id ) > 0 && \RoosterLMS\Orgs\ApparentRoot::hides() ? array_flip( \RoosterLMS\Orgs\ApparentRoot::units_above( $org_id ) ) : array();
		foreach ( $units as $unit ) {
			if ( isset( $above[ $unit->id ] ) ) {
				continue;
			}
			$out[] = array(
				'id'            => $unit->id,
				'parent_id'     => isset( $above[ $unit->parent_id ] ) ? 0 : $unit->parent_id,
				'depth'         => $unit->depth,
				'position'      => $unit->position,
				'name'          => $unit->name,
				'label'         => (string) ( $labels[ $unit->id ] ?? $unit->name ),
				'names'         => (object) ( $names[ $unit->id ] ?? array() ),
				'address'       => $unit->address,
				'address_label' => (string) ( $addresses[ $unit->id ] ?? $unit->address ),
				'seat_limit'    => $unit->seat_limit,
				'state'         => $unit->is_active() ? 'active' : 'archived',
				'level'         => array(
					'singular' => UnitLabels::label( $org_id, $unit, false, $lang ),
					'plural'   => UnitLabels::label( $org_id, $unit, true, $lang ),
					'flags'    => UnitLabels::level_at( $org_id, $unit->depth )?->flags ?? ( Services::org_repo()->get( $org_id )?->settings->type( UnitLabels::type_of( $org_id, $unit ) )?->flags ?? 0 ),
				),
				'path_label'    => (string) ( $paths[ $unit->id ] ?? '' ),
				'members'       => (int) ( $counts['members'][ $unit->is_root() ? 0 : $unit->id ] ?? 0 ),
				'managers'      => (int) ( $counts['managers'][ $unit->id ] ?? 0 ),
			) + self::type_shape( $org_id, $unit, $lang );
		}
		return $out;
	}

	private static function type_shape( int $org_id, OrgUnit $unit, string $lang ): array {
		$org  = Services::org_repo()->get( $org_id );
		$type = null === $org ? null : UnitTypes::of( $org, $unit );
		$row  = static fn( UnitType $t ): array => array(
			'id'       => $t->id,
			'key'      => $t->key,
			'singular' => UnitLabels::label( $org_id, $t->id, false, $lang ),
			'plural'   => UnitLabels::label( $org_id, $t->id, true, $lang ),
			'flags'    => $t->flags,
		);
		return array(
			'type_id'     => $unit->is_root() ? 0 : UnitLabels::type_of( $org_id, $unit ),
			'type'        => null === $type ? null : $row( $type ),
			'child_types' => null === $org ? array() : array_map( $row, UnitLabels::child_types( $org, $unit ) ),
		);
	}

	public static function view_counts( int $org_id, ?array $scope, bool $archived ): array {
		$out = array( 'active' => count( UnitLabels::units( $org_id, $scope ) ) );
		if ( $archived ) {
			$out['archived'] = count( array_filter( UnitLabels::units( $org_id, $scope, true ), static fn( OrgUnit $u ): bool => ! $u->is_active() ) );
		}
		return $out;
	}

	private function can_lifecycle( \WP_REST_Request $request ) {
		$org     = self::int( $request, 'org' );
		$allowed = $this->gate( $org );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$id   = self::int( $request, 'id' );
		$unit = $id > 0 ? Services::org_unit_repo()->get( $id ) : null;
		if ( null === $unit || $unit->org_id !== $org ) {
			return Errors::not_found();
		}
		if ( 'DELETE' === $request->get_method() && ! $unit->is_root() ) {
			return OrgScope::for_user( get_current_user_id() )->can_delete_below( $org, $unit->parent_id ) ? true : Errors::forbidden();
		}
		return $this->can( 'rooster_lms_manage_unit', $org, $unit->is_root() ? $unit->id : $unit->parent_id );
	}

	public static function counts( int $org_id, string $day = '' ): array {
		global $wpdb;
		$out = array(
			'members'  => array(),
			'managers' => array(),
			'assigned' => array(),
		);
		$assignments = SqlPart::of( 'SELECT 2 AS rl_kind, ra.unit_id AS rl_unit, SUM( ra.roles IN (' . MemberRole::values_sql( MemberRole::MANAGER->value ) . ')' )->add( InForce::sql( 'ra', '' !== $day ? $day : InForce::day( $org_id ) ) )->add( ' ) AS n' )->add( SqlPart::of( ' FROM %i ra', Db::table( 'role_assignments' ) ) )->add( InForce::join( 'ra' ) )->add( SqlPart::of( ' WHERE ra.org_id = %d AND ra.open_slot = 1 GROUP BY ra.unit_id', $org_id ) );
		$primaries   = \RoosterLMS\Reports\UnitRollup::primaries_sql( $org_id );
		$sql         = $primaries['stored']->add( SqlPart::of( 'SELECT 1 AS rl_kind, COALESCE(location_id, 0) AS rl_unit, COUNT(*) AS n FROM %i WHERE org_id = %d AND left_at IS NULL', Db::table( 'org_members' ), $org_id ) )->add( $primaries['guard']->add( ' GROUP BY location_id' . ' UNION ALL ' ) )->add( $assignments );
		if ( OrgScope::for_user( get_current_user_id() )->multi_unit( $org_id ) ) {
			$extras = Services::placement_repo()->extras_by_unit_sql( $org_id );
			$sql = $sql->add( $extras->is_empty() ? SqlPart::of( '' ) : SqlPart::of( ' UNION ALL SELECT 3 AS rl_kind, t.rl_unit, t.n FROM ( ' )->add( $extras )->add( ' ) t' ) );
		}
		foreach ( Db::rows( $sql ) as $row ) {
			$unit = (int) $row['rl_unit'];
			$n    = (int) $row['n'];
			if ( 1 === (int) $row['rl_kind'] || 3 === (int) $row['rl_kind'] ) {
				if ( $n > 0 ) {
					$out['members'][ $unit ] = ( $out['members'][ $unit ] ?? 0 ) + $n;
				}
				continue;
			}
			$out['assigned'][ $unit ] = true;
			if ( $n > 0 ) {
				$out['managers'][ $unit ] = $n;
			}
		}
		return $out;
	}

	private function on_unit( \WP_REST_Request $request, int $unit_id ) {
		$org     = self::int( $request, 'org' );
		$allowed = $this->gate( $org );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$unit = self::active_unit( $org, $unit_id );
		if ( null === $unit ) {
			return Errors::not_found();
		}
		return $this->can( 'rooster_lms_manage_unit', $org, $unit->id );
	}

	private function gate( int $org_id ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$scope = OrgScope::for_user( $user );
		return $scope->is_site_wide() || $scope->has_authority( $org_id, OrgScope::MANAGE_MASK ) ? true : Errors::forbidden();
	}

	private static function active_unit( int $org_id, int $unit_id ): ?OrgUnit {
		$unit = $unit_id > 0 ? Services::org_unit_repo()->get( $unit_id ) : null;
		return null !== $unit && $unit->org_id === $org_id && $unit->is_active() ? $unit : null;
	}

	private static function parent_of( \WP_REST_Request $request ): int {
		$parent = self::int( $request, 'parent_id' );
		return $parent > 0 ? $parent : (int) Services::org_unit_repo()->root( self::int( $request, 'org' ) )?->id;
	}

	private static function translate( OrgUnit $unit, ?string $name, ?string $address, string $lang, Actor $actor ): void {
		if ( $unit->is_root() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		$strings = Services::strings();
		if ( null !== $name ) {
			$strings->save_translation( TextObject::LOCATION, $unit->id, $unit->name, $lang, $name, $actor );
		}
		if ( null === $address ) {
			return;
		}
		if ( '' === trim( $unit->address ) && '' !== trim( $address ) ) {
			$unit = Services::org_units()->rename( $unit->id, $unit->name, $actor, $address );
			$strings->created_in( TextObject::LOCATION, $unit->id, $unit->address, $lang, $actor, 'address' );
			return;
		}
		$strings->save_translation( TextObject::LOCATION, $unit->id, $unit->address, $lang, $address, $actor, 'address' );
	}

	public static function sent( \WP_REST_Request $request, string $name ): bool {
		foreach ( array( $request->get_json_params(), $request->get_body_params(), $request->get_query_params() ) as $params ) {
			if ( is_array( $params ) && array_key_exists( $name, $params ) ) {
				return true;
			}
		}
		return false;
	}

	private static function seat( \WP_REST_Request $request ): ?int {
		$value = $request->get_param( 'seat_limit' );
		return is_numeric( $value ) ? max( 0, (int) $value ) : null;
	}

	private static function names( \WP_REST_Request $request ): array {
		$names = $request->get_param( 'names' );
		return is_array( $names ) ? Args::sanitize_names( $names ) : array();
	}

	private static function names_arg(): array {
		return array_merge(
			Args::names(),
			array(
				'type'              => array( 'object', 'null' ),
				'default'           => null,
				'validate_callback' => static fn( $value, $request, $param ) => null === $value ? true : Args::validate_names( $value, $request, $param ),
				'sanitize_callback' => static fn( $value ) => null === $value ? null : Args::sanitize_names( $value ),
			)
		);
	}

	private static function text_arg( string $description, int $max ): array {
		return array(
			'description'       => $description,
			'type'              => array( 'string', 'null' ),
			'maxLength'         => $max,
			'default'           => null,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => array( self::class, 'sanitize_optional_text' ),
		);
	}

	private static function address_arg( ?string $default_value ): array {
		return array(
			'description'       => __( 'Address of the unit (one line).', 'rooster-lms' ),
			'type'              => null === $default_value ? array( 'string', 'null' ) : 'string',
			'maxLength'         => 255,
			'default'           => $default_value,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => array( self::class, 'sanitize_optional_text' ),
		);
	}

	private static function seat_arg(): array {
		return Args::schema(
			array(
				'description' => __( 'Seat pool of the unit\'s subtree (learners); null for none.', 'rooster-lms' ),
				'type'        => array( 'integer', 'null' ),
				'minimum'     => 0,
				'maximum'     => 1000000,
				'default'     => null,
			)
		);
	}

	private static function text_lang_arg(): array {
		return array_merge(
			Args::lang(),
			array( 'description' => __( 'Language the name and address are written in (empty or the default language: the stored values; another language: its translations).', 'rooster-lms' ) )
		);
	}

	public static function sanitize_optional_text( $value ): ?string {
		return null === $value ? null : Args::sanitize_text( $value );
	}
}
