<?php

namespace RoosterLMS\Live;

use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class Visibility {

	public const STANDALONE_CAP = 'rooster_lms_manage_orgs';

	public const SCREEN_CAP = 'edit_rooster_courses';

	public function can_join( Session $s, int $user_id ): bool {
		if ( $user_id <= 0 || ! $s->is_active() ) {
			return false;
		}
		if ( self::is_site_staff( $user_id ) || $this->can_edit( $s, $user_id ) ) {
			return true;
		}
		if ( Placement::APPOINTMENT === $s->placement ) {
			return in_array( $user_id, $this->attendees( $s ), true );
		}
		if ( $s->placement->in_course() ) {
			if ( $s->unit_id <= 0 || ! Services::gate()->can_open_unit( $user_id, $s->unit_id )->allowed ) {
				return false;
			}
		}
		return ! $s->orgs_only || $this->member_of_listed( $s, $user_id );
	}

	public function can_see( Session $s, int $user_id ): bool {
		if ( $user_id <= 0 || SessionState::TRASHED === $s->state ) {
			return false;
		}
		if ( $this->can_edit( $s, $user_id ) || $this->can_join( $s, $user_id ) ) {
			return true;
		}
		return SessionState::CANCELLED === $s->state && $this->can_join( self::as_active( $s ), $user_id );
	}

	private static function as_active( Session $s ): Session {
		return new Session( $s->id, $s->unit_id, $s->placement, $s->course_id, $s->provider, $s->provider_ref, $s->eroom_post_id, $s->timezone, $s->starts_local, $s->starts_at, $s->duration_min, $s->rrule, $s->ends_at, $s->join_url, $s->host_url_sealed, $s->password, $s->join_before_min, $s->orgs_only, $s->options, SessionState::ACTIVE, $s->created_by, $s->created_at, $s->updated_at, $s->venue_id, $s->delivery, $s->capacity, $s->stream_url_sealed, $s->studio_url_sealed );
	}

	public function can_edit( Session $s, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( Placement::APPOINTMENT === $s->placement ) {
			return Users::can( $user_id, self::STANDALONE_CAP ) || in_array( $user_id, $this->hosts( $s ), true );
		}
		if ( ! $s->placement->in_course() ) {
			return Users::can( $user_id, self::STANDALONE_CAP );
		}
		return $this->can_edit_course( $s->course_id, $user_id );
	}

	public function attendees( Session $s ): array {
		if ( Placement::APPOINTMENT !== $s->placement ) {
			return array();
		}
		return self::ids( apply_filters( 'rooster_lms_live_session_attendees', array(), $s->id, $s ) );
	}

	public function hosts( Session $s ): array {
		if ( Placement::APPOINTMENT !== $s->placement ) {
			return array();
		}
		return self::ids( apply_filters( 'rooster_lms_live_session_hosts', array(), $s->id, $s ) );
	}

	public function appointments_of( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		return self::ids( apply_filters( 'rooster_lms_live_user_appointments', array(), $user_id ) );
	}

	private static function ids( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$out[ (int) $id ] = (int) $id;
			}
		}
		ksort( $out );
		return array_values( $out );
	}

	public function can_edit_course( int $course_id, int $user_id ): bool {
		$course = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		return null !== $course && $user_id > 0 && Users::can( $user_id, 'edit_post', $course->home_post_id );
	}

	public function can_edit_standalone( int $user_id ): bool {
		return $user_id > 0 && Users::can( $user_id, self::STANDALONE_CAP );
	}

	public static function is_site_staff( int $user_id ): bool {
		return $user_id > 0 && ( Users::can( $user_id, 'manage_options' ) || Users::can( $user_id, self::STANDALONE_CAP ) );
	}

	public function sql_for_user( int $user_id, string $alias = 's' ): SqlPart {
		if ( $user_id <= 0 ) {
			return SqlPart::of( '1=0' );
		}
		if ( self::is_site_staff( $user_id ) ) {
			return SqlPart::of( '1=1' );
		}
		global $wpdb;
		$a      = self::alias( $alias );
		$orgs   = self::orgs_ok( $a, $user_id );
		$staff  = SqlPart::of( '%i.course_id IN (SELECT cs.course_id FROM %i cs WHERE cs.user_id = %d)', $a, Db::table( 'course_staff' ), $user_id );
		$enrol  = SqlPart::of(
			'%i.course_id IN (SELECT e.course_id FROM %i e JOIN %i c ON c.id = e.course_id AND c.state IN (1, 2) WHERE e.user_id = %d AND e.status = %d AND ( e.access_until IS NULL OR e.access_until > %s ))',
			$a,
			Db::table( 'enrolments' ),
			Db::table( 'courses' ),
			$user_id,
			EnrolmentStatus::ACTIVE->value,
			Clock::now()
		);
		$direct = SqlPart::of( '' );
		if ( true === Settings::get( 'manager_course_access' ) ) {
			$direct = SqlPart::of( ' OR ' )->add( SqlPart::of(
				'%i.course_id IN (SELECT oc.course_id FROM %i oc JOIN %i mm ON mm.org_id = oc.org_id AND mm.user_id = %d AND mm.left_at IS NULL AND ( mm.roles & %d ) <> 0 JOIN %i og ON og.id = oc.org_id AND og.status = %d JOIN %i oco ON oco.id = oc.course_id AND oco.state <> 2)',
				$a,
				Db::table( 'org_catalogue' ),
				Db::table( 'org_members' ),
				$user_id,
				MemberRole::MANAGER->value,
				Db::table( 'orgs' ),
				OrgStatus::ACTIVE->value,
				Db::table( 'courses' )
			) );
		}
		$standalone = SqlPart::of( '%i.placement = %d', $a, Placement::STANDALONE->value );
		$in_course  = SqlPart::of( '%i.placement IN (%d, %d)', $a, Placement::LESSON->value, Placement::ACTIVITY->value );
		$own        = $this->appointments_of( $user_id );
		$booked     = array() === $own ? SqlPart::of( '' ) : SqlPart::of( ' OR ( %i.placement = %d AND %i.id IN (', $a, Placement::APPOINTMENT->value, $a )->add( SqlPart::in_list( $own ) )->add( ') )' );
		return SqlPart::of( '( ( ' )->add( $standalone )->add( ' AND ' )->add( $orgs )->add( ' ) OR ( ' )->add( $in_course )->add( ' AND ( ' )->add( $staff )->add( ' OR ( ( ' )->add( $enrol )->add( $direct )->add( ' ) AND ' )->add( $orgs )->add( ' ) ) )' )->add( $booked )->add( ' )' );
	}

	public function sql_for_editor( int $user_id, string $alias = 's' ): SqlPart {
		if ( $user_id <= 0 ) {
			return SqlPart::of( '1=0' );
		}
		global $wpdb;
		$a = self::alias( $alias );
		if ( Users::can( $user_id, self::STANDALONE_CAP ) ) {
			return SqlPart::of( '%i.placement <> %d', $a, Placement::APPOINTMENT->value );
		}
		if ( Users::can( $user_id, 'edit_others_rooster_courses' ) ) {
			return SqlPart::of( '%i.placement IN (%d, %d)', $a, Placement::LESSON->value, Placement::ACTIVITY->value );
		}
		if ( ! Users::can( $user_id, self::SCREEN_CAP ) ) {
			return SqlPart::of( '1=0' );
		}
		return SqlPart::of( '( %i.placement <> %d AND %i.course_id IN (SELECT cs.course_id FROM %i cs WHERE cs.user_id = %d) )', $a, Placement::STANDALONE->value, $a, Db::table( 'course_staff' ), $user_id );
	}

	private static function orgs_ok( string $a, int $user_id ): SqlPart {
		global $wpdb;
		return SqlPart::of( '( %i.orgs_only = 0 OR EXISTS (SELECT 1 FROM %i lo JOIN %i lm ON lm.org_id = lo.org_id AND lm.user_id = %d AND lm.left_at IS NULL WHERE lo.session_id = %i.id) )', $a, Db::table( 'live_session_orgs' ), Db::table( 'org_members' ), $user_id, $a );
	}

	private function member_of_listed( Session $s, int $user_id ): bool {
		$listed = Services::live_session_repo()->org_ids( $s->id );
		if ( array() === $listed ) {
			return false;
		}
		foreach ( Services::member_repo()->current_for_users( array( $user_id ) )[ $user_id ] ?? array() as $membership ) {
			if ( $membership->is_current() && in_array( (int) $membership->org_id, $listed, true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function alias( string $alias ): string {
		return 1 === preg_match( '/^[a-z_]+$/', $alias ) ? $alias : 's';
	}
}
