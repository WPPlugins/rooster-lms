<?php

namespace RoosterLMS\Attendance;

use RoosterLMS\Content\Delivery;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class Tickets {

	public const MAC_HEX = 20;

	public const PATTERN = '/T\.([ie])([1-9][0-9]{0,18})\.([0-9a-f]{20})/';

	public const INVITEE = 'i';

	public const ENROLMENT = 'e';

	public static function for_invitee( int $invitee_id, int $invitation_id, string $created_at ): string {
		return 'T.' . self::INVITEE . $invitee_id . '.' . self::mac( self::INVITEE, $invitee_id, $invitation_id . '|' . $created_at );
	}

	public static function for_invitee_row( array $row ): string {
		return self::for_invitee( (int) ( $row['invitee_id'] ?? $row['id'] ?? 0 ), (int) ( $row['invitation_id'] ?? 0 ), (string) ( $row['invitee_created_at'] ?? $row['created_at'] ?? '' ) );
	}

	public static function for_enrolment( int $enrolment_id, int $user_id, int $course_id ): string {
		return 'T.' . self::ENROLMENT . $enrolment_id . '.' . self::mac( self::ENROLMENT, $enrolment_id, $user_id . '|' . $course_id );
	}

	private static function mac( string $kind, int $id, string $bind ): string {
		return substr( hash_hmac( 'sha256', 'door-ticket|' . $kind . '|' . $id . '|' . $bind, wp_salt( 'auth' ) ), 0, self::MAC_HEX );
	}

	public static function parse( string $text ): ?array {
		if ( strlen( $text ) > 2000 || 1 !== preg_match( self::PATTERN, $text, $m ) ) {
			return null;
		}
		return array(
			'kind' => $m[1],
			'id'   => (int) $m[2],
			'code' => $m[0],
		);
	}

	public static function resolve( string $text ): ?array {
		$t = self::parse( $text );
		if ( null === $t ) {
			return null;
		}
		if ( self::INVITEE === $t['kind'] ) {
			$row = Db::row( 'SELECT /* outside-tx */ i.id, i.invitation_id, i.user_id, i.email, i.first_name, i.last_name, i.created_at, i.answer, i.outcome, v.kind, v.state, v.course_id, v.unit_id, v.occurrence_id, c.org_id AS cohort_org FROM %i i JOIN %i v ON v.id = i.invitation_id LEFT JOIN %i c ON c.id = v.target_cohort_id WHERE i.id = %d', Db::table( 'invitees' ), Db::table( 'invitations' ), Db::table( 'cohorts' ), $t['id'] );
			if ( null === $row || ! hash_equals( self::for_invitee_row( $row ), $t['code'] ) || ( (int) $row['user_id'] <= 0 && '' === (string) $row['email'] ) ) {
				return null;
			}
		} else {
			$row = Db::row( 'SELECT /* outside-tx */ id, user_id, course_id, status FROM %i WHERE id = %d', Db::table( 'enrolments' ), $t['id'] );
			if ( null === $row || ! hash_equals( self::for_enrolment( (int) $row['id'], (int) $row['user_id'], (int) $row['course_id'] ), $t['code'] ) ) {
				return null;
			}
		}
		$t['row'] = $row;
		return $t;
	}

	public static function session_has_tickets( Session $s ): bool {
		return in_array( $s->delivery, array( Delivery::IN_PERSON, Delivery::HYBRID ), true );
	}

	public static function invitation_has_tickets( int $course_id, int $unit_id, int $occurrence_id, ?int $delivery = null ): bool {
		if ( $occurrence_id > 0 && null !== $delivery ) {
			return in_array( Delivery::tryFrom( $delivery ), array( Delivery::IN_PERSON, Delivery::HYBRID ), true );
		}
		return null !== self::invitation_session( $course_id, $unit_id, $occurrence_id );
	}

	public static function invitation_session( int $course_id, int $unit_id, int $occurrence_id ): ?Session {
		if ( $occurrence_id > 0 ) {
			$o = Services::live_session_repo()->occurrence( $occurrence_id );
			$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
			return null !== $s && self::session_has_tickets( $s ) ? $s : null;
		}
		$column = $unit_id > 0 ? 'unit_id' : 'course_id';
		$value  = $unit_id > 0 ? $unit_id : $course_id;
		if ( $value <= 0 ) {
			return null;
		}
		$id = (int) Db::value( 'SELECT /* outside-tx */ id FROM %i WHERE %i = %d AND state = %d AND delivery IN (%d, %d) ORDER BY id LIMIT 1', Db::table( 'live_sessions' ), $column, $value, SessionState::ACTIVE->value, Delivery::IN_PERSON->value, Delivery::HYBRID->value );
		return $id > 0 ? Services::live_session_repo()->get( $id ) : null;
	}

	public static function invitation_covers( int $course_id, int $unit_id, int $occurrence_id, Occurrence $o, Session $s ): bool {
		if ( ! self::session_has_tickets( $s ) ) {
			return false;
		}
		if ( $occurrence_id > 0 ) {
			return $occurrence_id === $o->id;
		}
		if ( $unit_id > 0 ) {
			return $s->unit_id > 0 && $unit_id === $s->unit_id;
		}
		return $course_id > 0 && $course_id === $s->course_id;
	}
}
