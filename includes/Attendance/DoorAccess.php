<?php

namespace RoosterLMS\Attendance;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Live\Session;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class DoorAccess {

	public const CAP = 'rooster_lms_door_checkin';

	public const ROLE = 'rooster_lms_door_helper';

	private static array $memo = array();

	public static function install_role(): void {
		$role = get_role( self::ROLE );
		if ( null === $role ) {
			add_role( self::ROLE, 'Door helper', array( 'read' => true, self::CAP => true ) );
			return;
		}
		if ( ! $role->has_cap( self::CAP ) ) {
			$role->add_cap( self::CAP );
		}
	}

	public static function may_scan( Session $s, int $user_id ): bool {
		return null !== self::scope( $s, $user_id );
	}

	public static function scope( Session $s, int $user_id ): ?array {
		if ( $user_id <= 0 || ! $s->is_active() ) {
			return null;
		}
		$key = $s->id . '|' . $user_id;
		if ( ! array_key_exists( $key, self::$memo ) ) {
			self::$memo[ $key ] = self::compute( $s, $user_id );
		}
		return self::$memo[ $key ];
	}

	public static function forget(): void {
		self::$memo = array();
	}

	private static function compute( Session $s, int $user_id ): ?array {
		$all = array(
			'all'  => true,
			'orgs' => array(),
		);
		if ( Users::can( $user_id, 'manage_options' ) || Services::live_visibility()->can_edit( $s, $user_id ) ) {
			return $all;
		}
		if ( $s->course_id > 0 && in_array( $s->course_id, array_map( 'intval', Services::course_staff()->course_ids_of( $user_id ) ), true ) ) {
			return $all;
		}
		$helper = Users::can( $user_id, self::CAP );
		if ( $helper && self::hosts_venue( $s, $user_id ) ) {
			return $all;
		}
		$session = array_map( 'intval', Services::live_session_repo()->org_ids( $s->id ) );
		$orgs    = self::managed_orgs( $s, $user_id, $session );
		if ( $helper ) {
			$orgs = array_merge( $orgs, self::helper_orgs( $s, $user_id, $session ) );
		}
		$orgs = array_values( array_unique( $orgs ) );
		sort( $orgs );
		return array() === $orgs ? null : array(
			'all'  => false,
			'orgs' => $orgs,
		);
	}

	private static function managed_orgs( Session $s, int $user_id, array $session ): array {
		$managed = array_map( 'intval', OrgScope::for_user( $user_id )->org_ids( MemberRole::MANAGER->value ) );
		if ( array() === $managed ) {
			return array();
		}
		if ( array() !== $session ) {
			return array_values( array_intersect( $managed, $session ) );
		}
		if ( $s->course_id <= 0 ) {
			return array();
		}
		global $wpdb;
		return array_map( 'intval', Db::col( SqlPart::of( 'SELECT /* outside-tx */ DISTINCT m.org_id FROM %i e JOIN %i m ON m.user_id = e.user_id AND m.left_at IS NULL WHERE e.course_id = %d AND e.status = %d', Db::table( 'enrolments' ), Db::table( 'org_members' ), $s->course_id, EnrolmentStatus::ACTIVE->value )->add( SqlPart::and_in( 'm.org_id', $managed ) ) ) );
	}

	private static function hosts_venue( Session $s, int $user_id ): bool {
		$venue = $s->venue_id > 0 ? Services::venue_repo()->get( $s->venue_id ) : null;
		$unit  = null !== $venue && $venue->org_location_id > 0 ? Services::org_unit_repo()->get( $venue->org_location_id ) : null;
		if ( null === $unit || $unit->org_id <= 0 ) {
			return false;
		}
		foreach ( Services::member_repo()->memberships_of( $user_id ) as $membership ) {
			if ( (int) $membership->org_id === (int) $unit->org_id ) {
				return true;
			}
		}
		return false;
	}

	private static function helper_orgs( Session $s, int $user_id, array $session ): array {
		$mine = array();
		foreach ( Services::member_repo()->memberships_of( $user_id ) as $membership ) {
			$mine[] = (int) $membership->org_id;
		}
		$mine = array_values( array_unique( $mine ) );
		if ( array() === $mine ) {
			return array();
		}
		if ( array() !== $session ) {
			return array_values( array_intersect( $mine, $session ) );
		}
		if ( $s->course_id <= 0 ) {
			return array();
		}
		global $wpdb;
		return array_map( 'intval', Db::col( SqlPart::of( 'SELECT /* outside-tx */ org_id FROM %i WHERE course_id = %d', Db::table( 'org_catalogue' ), $s->course_id )->add( SqlPart::and_in( 'org_id', $mine ) ) ) );
	}

	public static function members( Session $s, array $orgs, array $users ): array {
		$users = array_values( array_unique( array_filter( array_map( 'intval', $users ) ) ) );
		if ( array() === $users || array() === $orgs ) {
			return array();
		}
		$keep  = array();
		$multi = array();
		foreach ( Services::member_repo()->current_for_users( $users ) as $user_id => $memberships ) {
			foreach ( $memberships as $membership ) {
				if ( ! in_array( (int) $membership->org_id, $orgs, true ) ) {
					continue;
				}
				if ( count( $memberships ) >= 2 ) {
					$multi[ (int) $user_id ][] = (int) $membership->org_id;
					continue;
				}
				$keep[ (int) $user_id ] = true;
			}
		}
		if ( array() !== $multi ) {
			foreach ( Services::attendance()->viewable_orgs( $s, $multi ) as $user_id => $allowed ) {
				if ( array() !== $allowed ) {
					$keep[ (int) $user_id ] = true;
				}
			}
		}
		return $keep;
	}

	public static function may_mark( Session $s, int $helper, int $learner ): bool {
		if ( $helper <= 0 || $learner <= 0 || ! Users::can( $helper, self::CAP ) ) {
			return false;
		}
		$scope = self::scope( $s, $helper );
		if ( null === $scope ) {
			return false;
		}
		return $scope['all'] || isset( self::members( $s, $scope['orgs'], array( $learner ) )[ $learner ] );
	}
}
