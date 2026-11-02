<?php

namespace RoosterLMS\Attendance;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Invitations\Events as InvitationEvents;
use RoosterLMS\Invitations\InvitationKind;
use RoosterLMS\Invitations\InvitationRepository;
use RoosterLMS\Invitations\InvitationState;
use RoosterLMS\Invitations\InviteeOutcome;
use RoosterLMS\Invitations\RsvpAnswer;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class DoorCheckin {

	public const DOOR_OPEN_H = 12;

	public const BATCH_MAX = 200;

	public const SEARCH_MAX = 20;

	public const EVERYONE = array(
		'all'  => true,
		'orgs' => array(),
	);

	private const QUEUE_MAX_AGE = DAY_IN_SECONDS;

	public static function context( int $occurrence_id, int $scanner ): array {
		$o = Services::live_session_repo()->occurrence( $occurrence_id );
		$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $o || null === $s ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$scope = DoorAccess::scope( $s, $scanner );
		if ( null === $scope ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		return array( $o, $s, $scope );
	}

	public static function has_tickets( Session $s ): bool {
		return Tickets::session_has_tickets( $s );
	}

	public static function scan( int $occurrence_id, string $code, int $scanner ): array {
		list( $o, $s, $scope ) = self::context( $occurrence_id, $scanner );
		return self::answer( $o, $s, $scope, $code, $scanner, Clock::timestamp() );
	}

	public static function batch( int $occurrence_id, array $scans, int $scanner, int $phone_now = 0 ): array {
		if ( count( $scans ) > self::BATCH_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'batch' ) );
		}
		list( $o, $s, $scope ) = self::context( $occurrence_id, $scanner );
		$offset                = $phone_now > 0 ? Clock::timestamp() - $phone_now : 0;
		$out                   = array();
		foreach ( $scans as $scan ) {
			$scan  = is_array( $scan ) ? $scan : array();
			$id    = substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( is_scalar( $scan['id'] ?? null ) ? $scan['id'] : '' ) ), 0, 40 );
			$code  = is_scalar( $scan['code'] ?? null ) ? (string) $scan['code'] : '';
			$at    = is_numeric( $scan['at'] ?? null ) ? (int) $scan['at'] : 0;
			$out[] = array( 'id' => $id ) + self::answer( $o, $s, $scope, $code, $scanner, self::when( $at, $offset ) );
		}
		return $out;
	}

	public static function when( int $at, int $offset = 0 ): int {
		$now = Clock::timestamp();
		if ( $at <= 0 ) {
			return $now;
		}
		return max( $now - self::QUEUE_MAX_AGE, min( $now, $at + $offset ) );
	}

	private static function answer( Occurrence $o, Session $s, array $scope, string $code, int $scanner, int $at ): array {
		try {
			return self::scan_in( $o, $s, $scope, $code, $scanner, $at );
		} catch ( DomainError $e ) {
			return self::red( ErrorCode::FORBIDDEN === $e->error ? 'not_invited' : 'invalid' );
		} catch ( DbError $e ) {
			unset( $e );
			return self::red( 'retry' );
		}
	}

	private static function scan_in( Occurrence $o, Session $s, array $scope, string $code, int $scanner, int $at ): array {
		if ( $o->is_cancelled() ) {
			return self::red( 'date_cancelled' );
		}
		$ticket = Tickets::resolve( trim( $code ) );
		if ( null === $ticket ) {
			return self::red( 'invalid' );
		}
		$moment = new \DateTimeImmutable( '@' . $at );
		if ( $moment < $o->start()->modify( '-' . self::DOOR_OPEN_H . ' hours' ) || $moment > $o->end()->modify( '+' . self::DOOR_OPEN_H . ' hours' ) ) {
			return self::red( 'not_today' );
		}
		$status = $moment > $o->start()->modify( '+' . AttendanceService::LATE_AFTER_MIN . ' minutes' ) ? AttendanceStatus::LATE : AttendanceStatus::PRESENT;
		$stamp  = gmdate( 'Y-m-d H:i:s', $at );
		return Tickets::INVITEE === $ticket['kind']
			? self::invitee( $o, $s, $scope, $ticket['row'], $scanner, $stamp, $status )
			: self::enrolment( $o, $s, $scope, $ticket['row'], $scanner, $stamp, $status );
	}

	private static function actor( array $scope, int $scanner ): Actor {
		return $scope['all'] ? Actor::staff( $scanner ) : Actor::manager( $scanner );
	}

	private static function enrolment( Occurrence $o, Session $s, array $scope, array $row, int $scanner, string $stamp, AttendanceStatus $status ): array {
		$user = (int) $row['user_id'];
		if ( $s->course_id <= 0 || (int) $row['course_id'] !== $s->course_id ) {
			return self::red( 'wrong_date' );
		}
		if ( EnrolmentStatus::ACTIVE->value !== (int) $row['status'] ) {
			return self::red( 'cancelled' );
		}
		if ( ! Services::live_visibility()->can_join( $s, $user ) ) {
			return self::red( 'not_invited' );
		}
		if ( ! $scope['all'] && ! isset( DoorAccess::members( $s, $scope['orgs'], array( $user ) )[ $user ] ) ) {
			return self::red( 'not_invited' );
		}
		$name = self::account_names( array( $user ) )[ $user ] ?? '#' . $user;
		$mark = self::attended_mark( $o->id, $user );
		if ( null !== $mark ) {
			return self::amber( $name, $mark );
		}
		Services::attendance()->mark_many( $o->id, array( $user => $status ), AttendanceMethod::DOOR, self::actor( $scope, $scanner ), $stamp );
		return self::green( $name, $stamp, $status );
	}

	private static function invitee( Occurrence $o, Session $s, array $scope, array $row, int $scanner, string $stamp, AttendanceStatus $status ): array {
		$user = (int) $row['user_id'];
		if ( InvitationKind::RSVP->value !== (int) $row['kind'] || ( $user <= 0 && '' === (string) $row['email'] ) ) {
			return self::red( 'invalid' );
		}
		if ( ! Tickets::invitation_covers( (int) $row['course_id'], (int) $row['unit_id'], (int) $row['occurrence_id'], $o, $s ) ) {
			return self::red( 'wrong_date' );
		}
		if ( InvitationState::CANCELLED->value === (int) $row['state'] || RsvpAnswer::YES->value !== (int) $row['answer'] ) {
			return self::red( 'cancelled' );
		}
		if ( ! $scope['all'] && ! self::in_scope( $s, $scope, $user, (int) ( $row['cohort_org'] ?? 0 ) ) ) {
			return self::red( 'not_invited' );
		}
		$name = $user > 0 ? ( self::account_names( array( $user ) )[ $user ] ?? '#' . $user ) : self::guest_name( (string) $row['first_name'], (string) $row['last_name'] );
		$done = GuestCheckins::at( (int) $row['id'], $o->id );
		if ( null !== $done ) {
			return self::amber( $name, $done );
		}
		$mark = $user > 0 ? self::attended_mark( $o->id, $user ) : null;
		if ( null !== $mark ) {
			return self::amber( $name, $mark );
		}
		$actor = self::actor( $scope, $scanner );
		$won   = Transaction::run(
			static function () use ( $row, $user, $scanner, $stamp, $o, $status, $actor ): string {
			$now = Db::row( 'SELECT outcome FROM %i WHERE id = %d FOR UPDATE', Db::table( 'invitees' ), (int) $row['id'] );
				if ( null === $now ) {
					return 'gone';
				}
				$first = GuestCheckins::at( (int) $row['id'], $o->id, true );
				if ( null !== $first ) {
					return $first;
				}
				GuestCheckins::add( (int) $row['id'], $o->id, $stamp, $scanner );
				$guest_attends = $user <= 0 && InviteeOutcome::NONE->value === (int) $now['outcome'];
				if ( $guest_attends ) {
					Db::query( 'UPDATE %i SET outcome = %d, outcome_at = %s WHERE id = %d', Db::table( 'invitees' ), InviteeOutcome::ATTENDED->value, Transaction::now(), (int) $row['id'] );
					( new EventWriter() )->record( new Event( Verb::INVITATION_OUTCOME, $actor, 0, (int) $row['course_id'], (int) $row['unit_id'], 0, 0, (float) InviteeOutcome::ATTENDED->value, (int) $row['id'] ) );
					$context = array(
						'course_id'     => (int) $row['course_id'],
						'unit_id'       => (int) $row['unit_id'],
						'occurrence_id' => $o->id,
						'invitation_id' => (int) $row['invitation_id'],
						'invitee_id'    => (int) $row['id'],
						'outcome'       => InviteeOutcome::ATTENDED->slug(),
					);
					Transaction::after_commit(
						static function () use ( $context ): void {
							InvitationRepository::forget();
							InvitationEvents::fire( 'invitation_attended', $context );
						}
					);
				}
				if ( $user > 0 ) {
					Services::attendance()->mark_many( $o->id, array( $user => $status ), AttendanceMethod::DOOR, $actor, $stamp );
				}
				return '';
			}
		);
		if ( 'gone' === $won ) {
			return self::red( 'invalid' );
		}
		return '' === $won ? self::green( $name, $stamp, $status ) : self::amber( $name, $won );
	}

	private static function in_scope( Session $s, array $scope, int $user, int $cohort_org ): bool {
		if ( $scope['all'] ) {
			return true;
		}
		if ( $user > 0 ) {
			return isset( DoorAccess::members( $s, $scope['orgs'], array( $user ) )[ $user ] );
		}
		return $cohort_org > 0 && in_array( $cohort_org, $scope['orgs'], true );
	}

	public static function registered( $user_id ): int {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return 0;
		}
		$written = 0;
		$seen    = array();
		foreach ( GuestCheckins::of_account( $user_id, Occurrence::SCHEDULED ) as $row ) {
			$occurrence = (int) $row['occurrence_id'];
			if ( isset( $seen[ $occurrence ] ) ) {
				continue;
			}
			$seen[ $occurrence ] = true;
			$late                = (int) strtotime( (string) $row['checked_in_at'] . ' UTC' ) > (int) strtotime( (string) $row['starts_at'] . ' UTC' ) + AttendanceService::LATE_AFTER_MIN * MINUTE_IN_SECONDS;
			if ( null !== self::attended_mark( $occurrence, $user_id ) ) {
				continue;
			}
			try {
				$written += Services::attendance()->mark_many( $occurrence, array( $user_id => $late ? AttendanceStatus::LATE : AttendanceStatus::PRESENT ), AttendanceMethod::DOOR, Actor::staff( (int) $row['checked_in_by'] ), (string) $row['checked_in_at'] );
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
		return $written;
	}

	private static function attended_mark( int $occurrence_id, int $user_id ): ?string {
		$at = Db::value( 'SELECT /* outside-tx */ marked_at FROM %i WHERE occurrence_id = %d AND user_id = %d AND status IN (%d, %d)', Db::table( 'attendance' ), $occurrence_id, $user_id, AttendanceStatus::PRESENT->value, AttendanceStatus::LATE->value );
		return null === $at ? null : (string) $at;
	}

	public static function counter( Occurrence $o, Session $s, array $scope ): array {
		$people = self::people( $o, $s, $scope );
		$in     = 0;
		foreach ( $people as $person ) {
			$in += '' !== $person['at'] ? 1 : 0;
		}
		return array(
			'in'       => $in,
			'expected' => count( $people ),
		);
	}

	public static function search( Occurrence $o, Session $s, string $search, array $scope ): array {
		$search = trim( $search );
		if ( mb_strlen( $search ) < 2 ) {
			return array();
		}
		$out = array();
		foreach ( self::people( $o, $s, $scope ) as $person ) {
			if ( '' === $person['ref'] || false === mb_stripos( $person['name'], $search ) ) {
				continue;
			}
			$out[] = array(
				'ref'  => $person['ref'],
				'name' => $person['name'],
				'in'   => '' !== $person['at'],
				'time' => '' === $person['at'] ? '' : self::local_time( $person['at'] ),
			);
			if ( count( $out ) >= self::SEARCH_MAX ) {
				break;
			}
		}
		usort( $out, static fn( array $a, array $b ): int => strnatcasecmp( $a['name'], $b['name'] ) );
		return $out;
	}

	private static function people( Occurrence $o, Session $s, array $scope ): array {
		global $wpdb;
		$roster = $o->is_cancelled() ? array() : Services::attendance()->roster( $o->id );
		$marked = array();
		$users  = array();
		foreach ( $roster as $r ) {
			$users[ $r['user_id'] ] = true;
			if ( null !== $r['mark'] && in_array( $r['mark']['status'], array( AttendanceStatus::PRESENT, AttendanceStatus::LATE ), true ) ) {
				$marked[ $r['user_id'] ] = $r['mark']['marked_at'];
			}
		}
		$answers = array();
		if ( self::has_tickets( $s ) ) {
			foreach (
				Db::rows(

						'SELECT /* outside-tx */ i.id, i.invitation_id, i.created_at, i.user_id, i.first_name, i.last_name, v.course_id, v.unit_id, v.occurrence_id, c.org_id AS cohort_org FROM %i i JOIN %i v ON v.id = i.invitation_id LEFT JOIN %i c ON c.id = v.target_cohort_id WHERE v.kind = %d AND v.state <> %d AND i.answer = %d AND ( i.user_id > 0 OR i.email <> %s ) AND ( v.occurrence_id = %d OR ( v.occurrence_id = 0 AND ( ( v.unit_id > 0 AND v.unit_id = %d ) OR ( v.unit_id = 0 AND v.course_id > 0 AND v.course_id = %d ) ) ) ) ORDER BY i.id',
						Db::table( 'invitees' ),
						Db::table( 'invitations' ),
						Db::table( 'cohorts' ),
						InvitationKind::RSVP->value,
						InvitationState::CANCELLED->value,
						RsvpAnswer::YES->value,
						'',
						$o->id,
						$s->unit_id,
						$s->course_id

				) as $a
			) {
				if ( Tickets::invitation_covers( (int) $a['course_id'], (int) $a['unit_id'], (int) $a['occurrence_id'], $o, $s ) ) {
					$answers[] = $a;
				}
			}
		}
		if ( ! $scope['all'] ) {
			$accounts = array_keys( $users );
			foreach ( $answers as $a ) {
				$accounts[] = (int) $a['user_id'];
			}
			$keep    = DoorAccess::members( $s, $scope['orgs'], $accounts );
			$users   = array_intersect_key( $users, $keep );
			$answers = array_values(
				array_filter(
					$answers,
					static fn( array $a ): bool => (int) $a['user_id'] > 0 ? isset( $keep[ (int) $a['user_id'] ] ) : in_array( (int) $a['cohort_org'], $scope['orgs'], true )
				)
			);
		}
		$checked = GuestCheckins::for_date( $o->id, array_map( static fn( array $a ): int => (int) $a['id'], $answers ) );
		$tickets = array();
		if ( $s->course_id > 0 && array() !== $users ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT /* outside-tx */ id, user_id FROM %i WHERE course_id = %d AND status = %d', Db::table( 'enrolments' ), $s->course_id, EnrolmentStatus::ACTIVE->value )->add( SqlPart::and_in( 'user_id', array_keys( $users ) ) ) ) as $e ) {
				$tickets[ (int) $e['user_id'] ] = Tickets::for_enrolment( (int) $e['id'], (int) $e['user_id'], $s->course_id );
			}
		}
		$accounts = array_keys( $users );
		foreach ( $answers as $a ) {
			if ( (int) $a['user_id'] > 0 ) {
				$accounts[] = (int) $a['user_id'];
			}
		}
		$names = self::account_names( $accounts );
		$out   = array();
		foreach ( array_keys( $users ) as $user ) {
			$out[ 'u' . $user ] = array(
				'ref'  => $tickets[ $user ] ?? '',
				'name' => $names[ $user ] ?? '#' . $user,
				'at'   => (string) ( $marked[ $user ] ?? '' ),
			);
		}
		foreach ( $answers as $a ) {
			$user   = (int) $a['user_id'];
			$ticket = Tickets::for_invitee_row( $a );
			$at     = $checked[ (int) $a['id'] ] ?? '';
			if ( $user > 0 ) {
				$key = 'u' . $user;
				if ( isset( $out[ $key ] ) ) {
					$out[ $key ]['ref'] = '' !== $out[ $key ]['ref'] ? $out[ $key ]['ref'] : $ticket;
					$out[ $key ]['at']  = '' !== $out[ $key ]['at'] ? $out[ $key ]['at'] : $at;
					continue;
				}
				$out[ $key ] = array(
					'ref'  => $ticket,
					'name' => $names[ $user ] ?? '#' . $user,
					'at'   => (string) ( $marked[ $user ] ?? $at ),
				);
				continue;
			}
			$out[ 'g' . (int) $a['id'] ] = array(
				'ref'  => $ticket,
				'name' => self::guest_name( (string) $a['first_name'], (string) $a['last_name'] ),
				'at'   => $at,
			);
		}
		return $out;
	}

	private static function account_names( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT /* outside-tx */ ID, display_name FROM %i WHERE 1 = 1', $wpdb->users )->add( SqlPart::and_in( 'ID', $ids ) ) ) as $row ) {
			$out[ (int) $row['ID'] ] = (string) $row['display_name'];
		}
		return $out;
	}

	private static function guest_name( string $first, string $last ): string {
		$first = trim( $first );
		$last  = trim( $last );
		if ( '' === $first && '' === $last ) {
			return __( 'Guest', 'rooster-lms' );
		}
		return trim( $first . ( '' !== $last ? ' ' . mb_substr( $last, 0, 1 ) . '.' : '' ) );
	}

	public static function local_time( string $utc ): string {
		$ts = (int) strtotime( $utc . ' UTC' );
		return $ts > 0 ? (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $ts ) : '';
	}

	private static function green( string $name, string $utc, AttendanceStatus $status ): array {
		$time = self::local_time( $utc );
		return array(
			'result'  => 'green',
			'reason'  => '',
			/* translators: 1: the person's name, 2: time. */
			'message' => sprintf( __( '%1$s — checked in %2$s', 'rooster-lms' ), $name, $time ),
			'name'    => $name,
			'time'    => $time,
			'status'  => $status->slug(),
			'retry'   => false,
		);
	}

	private static function amber( string $name, string $utc ): array {
		$time = self::local_time( $utc );
		return array(
			'result'  => 'amber',
			'reason'  => 'already',
			/* translators: 1: the person's name, 2: time. */
			'message' => sprintf( __( '%1$s — already checked in at %2$s', 'rooster-lms' ), $name, $time ),
			'name'    => $name,
			'time'    => $time,
			'status'  => '',
			'retry'   => false,
		);
	}

	private static function red( string $reason ): array {
		return array(
			'result'  => 'red',
			'reason'  => $reason,
			'message' => self::reason_text( $reason ),
			'name'    => '',
			'time'    => '',
			'status'  => '',
			'retry'   => 'retry' === $reason,
		);
	}

	public static function reason_text( string $reason ): string {
		return match ( $reason ) {
			'wrong_date' => __( 'This ticket is for another event or date.', 'rooster-lms' ),
			'cancelled' => __( 'This booking was cancelled.', 'rooster-lms' ),
			'not_invited' => __( 'This person is not on the list for this date.', 'rooster-lms' ),
			'date_cancelled' => __( 'This date was cancelled.', 'rooster-lms' ),
			/* translators: %d: hours. */
			'not_today' => sprintf( __( 'Door check-in for this date is open from %d hours before the start to the same after the end.', 'rooster-lms' ), self::DOOR_OPEN_H ),
			'retry' => __( 'Not saved yet: this scan stays on the phone and is sent again.', 'rooster-lms' ),
			default => __( 'This is not a valid ticket.', 'rooster-lms' ),
		};
	}
}
