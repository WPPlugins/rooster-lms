<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Account\OrgChoice;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\Membership;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Orgs\UnitLabels;

defined( 'ABSPATH' ) || exit;

final class MeOrganisationsController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/me/organisations',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'organisations' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	public function organisations( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ): \WP_REST_Response {
				return self::no_store( self::shape( self::user(), $lang ) );
			}
		);
	}

	public static function shape( int $user_id, string $lang ): array {
		$out = self::memberships( $user_id, $lang );
		return array(
			'organisations' => $out,
			'courses'       => (object) self::granting( $user_id, array_column( $out, 'id' ) ),
		);
	}

	public static function memberships( int $user_id, string $lang ): array {
		$memberships = Services::member_repo()->memberships_of( $user_id );
		if ( array() === $memberships ) {
			return array();
		}
		$home = Services::orgs()->home_membership( $user_id );
		usort(
			$memberships,
			static fn( Membership $a, Membership $b ): int => array( null !== $home && $a->org_id === $home->org_id ? 0 : 1, $a->org_id ) <=> array( null !== $home && $b->org_id === $home->org_id ? 0 : 1, $b->org_id )
		);
		$chosen = OrgChoice::for_user( $user_id );
		$ids    = array_map( static fn( Membership $m ): int => $m->org_id, $memberships );
		$orgs   = Services::org_repo()->get_many( $ids );
		$names  = Services::org_repo()->names( array_keys( $orgs ), $lang );
		$jobs   = Services::job_role_repo()->names( array_values( array_filter( array_map( static fn( Membership $m ): int => $m->job_role_id, $memberships ) ) ), $lang );
		$out    = array();
		foreach ( $memberships as $m ) {
			$org = $orgs[ $m->org_id ] ?? null;
			if ( null === $org ) {
				continue;
			}
			$units = array();
			$held  = Services::placement_repo()->units_of( $m->org_id, $user_id );
			if ( array() !== $held ) {
				Services::org_unit_repo()->for_org( $m->org_id, true );
				foreach ( $held as $i => $unit_id ) {
					$unit = Services::org_unit_repo()->get( (int) $unit_id );
					if ( null === $unit || $unit->is_root() || $unit->org_id !== $m->org_id || \RoosterLMS\Orgs\ApparentRoot::is_above( $m->org_id, $unit->id ) ) {
						continue;
					}
					$units[] = array(
						'id'      => $unit->id,
						'label'   => UnitLabels::label( $org, $unit, false, $lang ),
						'path'    => UnitLabels::path( $unit->id, $lang ),
						'primary' => 0 === $i,
					);
				}
			}
			$status = StaffStatus::effective( $m, \RoosterLMS\Core\Clock::org_today( $m->org_id ) );
			$out[]  = array(
				'id'           => $m->org_id,
				'name'         => $names[ $m->org_id ] ?? $org->name,
				'home'         => null !== $home && $home->org_id === $m->org_id,
				'chosen'       => $chosen === $m->org_id,
				'roles'        => MemberRole::slugs( $m->roles ),
				'units'        => $units,
				'job_role'     => $m->job_role_id > 0 ? array(
					'id'   => $m->job_role_id,
					'name' => (string) ( $jobs[ $m->job_role_id ] ?? '' ),
				) : null,
				'status'       => $status,
				'active_until' => $m->active_until,
				'joined_at'    => $m->joined_at,
			);
		}
		return $out;
	}

	public static function granting( int $user_id, array $org_ids, ?array $course_ids = null ): array {
		$org_ids = array_values( array_unique( array_filter( array_map( 'intval', $org_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$courses = null === $course_ids ? null : array_values( array_unique( array_filter( array_map( 'intval', $course_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( $user_id <= 0 || array() === $org_ids || array() === $courses ) {
			return array();
		}
		global $wpdb;
		$out = array();
		$sql = SqlPart::of( 'SELECT course_id, org_id FROM %i WHERE user_id = %d AND revoked_at IS NULL AND org_id IN (' . implode( ',', array_fill( 0, count( $org_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'grants' ), $user_id ), $org_ids ) )->add( null === $courses ? SqlPart::of( '' ) : SqlPart::of( ' AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', $courses ) );
		foreach ( Db::rows( $sql->add( ' ORDER BY course_id, org_id' ) ) as $row ) {
			$out[ (string) (int) $row['course_id'] ][] = (int) $row['org_id'];
		}
		return $out;
	}
}
