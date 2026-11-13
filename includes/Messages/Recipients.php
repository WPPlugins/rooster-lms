<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\UnitAuthority;

defined( 'ABSPATH' ) || exit;

final class Recipients {

	private const MAX_ADMINS = 50;

	private static array $trainers = array();

	public static function reset(): void {
		self::$trainers = array();
	}

	public static function staff( int $roles, int $course_id = 0, int $session_id = 0, int $org_id = 0, int $learner_id = 0, int $unit_id = 0, array $reviewers = array() ): array {
		$out = array();
		if ( ( $roles & StaffRoles::TRAINERS ) && $course_id > 0 ) {
			if ( ! isset( self::$trainers[ $course_id ] ) ) {
				self::$trainers[ $course_id ] = array();
				foreach ( Services::course_staff()->for_course( $course_id ) as $user => $role ) {
					if ( \RoosterLMS\Content\StaffRole::GRADER !== $role ) {
						self::$trainers[ $course_id ][] = (int) $user;
					}
				}
			}
			$out = array_merge( $out, self::$trainers[ $course_id ] );
		} elseif ( ( $roles & StaffRoles::TRAINERS ) && $session_id > 0 ) {
			$session = Services::live_session_repo()->get( $session_id );
			if ( null !== $session ) {
				$out = array_merge( $out, Services::live_visibility()->hosts( $session ) );
			}
		}
		if ( $roles & ( StaffRoles::MANAGERS | StaffRoles::UNIT_MANAGERS ) ) {
			foreach ( self::orgs( $course_id, $session_id, $org_id, $learner_id ) as $org ) {
				$out = array_merge( $out, self::managers( $org, $roles, $unit_id, $learner_id ) );
			}
		}
		if ( $roles & StaffRoles::REVIEWERS ) {
			$out = array_merge( $out, array_map( 'intval', $reviewers ) );
		}
		if ( $roles & StaffRoles::ADMINS ) {
			$out = array_merge( $out, self::admins() );
		}
		$out = array_values( array_unique( array_filter( $out, static fn( int $id ): bool => $id > 0 && $id !== $learner_id ) ) );
		sort( $out );
		return $out;
	}

	public static function admins(): array {
		return array_map(
			'intval',
			get_users(
				array(
					'capability' => 'rooster_lms_manage_settings',
					'fields'     => 'ID',
					'number'     => self::MAX_ADMINS,
					'orderby'    => 'ID',
				)
			)
		);
	}

	public static function orgs( int $course_id, int $session_id, int $org_id, int $learner_id ): array {
		$orgs = array();
		if ( $org_id > 0 ) {
			$orgs = array( $org_id );
		} elseif ( $learner_id > 0 && ( $course_id > 0 || $session_id > 0 ) ) {
			$orgs = OrgScope::membership_orgs_of( $learner_id );
			if ( count( $orgs ) >= 2 && $course_id > 0 ) {
				$orgs = array( Services::steering()->org_for( $learner_id, $course_id ) );
			}
			if ( $session_id > 0 ) {
				$shared = self::session_orgs( $session_id );
				if ( array() !== $shared ) {
					$both = array_values( array_intersect( $orgs, $shared ) );
					$orgs = array() !== $both ? $both : $shared;
				}
			}
		} elseif ( $learner_id <= 0 && $session_id > 0 ) {
			$orgs = self::session_orgs( $session_id );
		}
		$orgs = array_values( array_unique( array_filter( array_map( 'intval', $orgs ) ) ) );
		if ( array() === $orgs ) {
			return array();
		}
		$active = array();
		foreach ( Services::org_repo()->get_many( $orgs ) as $id => $org ) {
			if ( null !== $org && OrgStatus::ACTIVE === $org->status ) {
				$active[] = (int) $id;
			}
		}
		sort( $active );
		return $active;
	}

	private static function session_orgs( int $session_id ): array {
		return array_map( 'intval', Db::col( 'SELECT org_id FROM %i WHERE session_id = %d /* outside-tx */', Db::table( 'live_session_orgs' ), $session_id ) );
	}

	public static function managers( int $org_id, int $roles, int $unit_id, int $learner_id ): array {
		$units = array();
		if ( $roles & StaffRoles::UNIT_MANAGERS ) {
			$units = $unit_id > 0 ? array( $unit_id ) : ( $learner_id > 0 ? ( OrgScope::placements_of( $learner_id )[ $org_id ] ?? array() ) : array() );
			$units = array_values( array_filter( array_map( 'intval', $units ), static fn( int $u ): bool => $u > 0 ) );
		}
		$flags = UnitAuthority::notify_flags( $org_id );
		if ( $roles & StaffRoles::MANAGERS ) {
			$units[] = 0;
		} else {
			$flags &= ~UnitAuthority::ORG_WIDE;
		}
		if ( array() === $units ) {
			return array();
		}
		return UnitAuthority::users( UnitAuthority::holders( $org_id, $units, MemberRole::MANAGER->value, $flags ) );
	}
}
