<?php

namespace RoosterLMS\Attendance;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Enrolment\GrantScope;
use RoosterLMS\Enrolment\ScopeKind;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Session;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\SteeringResolver;

defined( 'ABSPATH' ) || exit;

final class AttendanceService {

	public const CHECKIN_WINDOW_MIN = 30;

	public const LATE_AFTER_MIN = 10;

	public function mark( int $occurrence_id, int $user_id, AttendanceStatus $status, AttendanceMethod $method, Actor $actor ): bool {
		return 1 === $this->mark_many( $occurrence_id, array( $user_id => $status ), $method, $actor );
	}

	public function mark_many( int $occurrence_id, array $marks, AttendanceMethod $method, Actor $actor, ?string $marked_at = null ): int {
		list( $o, $s ) = $this->load( $occurrence_id );
		foreach ( array_keys( $marks ) as $user_id ) {
			if ( (int) $user_id <= 0 || null === Users::get( (int) $user_id ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'learner' ) );
			}
			$this->authorize( $s, (int) $user_id, $actor );
		}
		if ( array() === $marks ) {
			return 0;
		}
		return (int) Transaction::run(
			static function () use ( $o, $s, $marks, $method, $actor, $marked_at ): int {
			$ids = array_map( 'intval', array_keys( $marks ) );
				sort( $ids );
				$old = array();
				foreach ( Db::rows( 'SELECT user_id, status, method FROM %i WHERE occurrence_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') FOR UPDATE', array_merge( array( Db::table( 'attendance' ), $o->id ), $ids ) ) as $row ) {
					$old[ (int) $row['user_id'] ] = array( (int) $row['status'], (int) $row['method'] );
				}
				$now     = null !== $marked_at && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $marked_at ) ? $marked_at : Transaction::now();
				$events  = array();
				$changed = 0;
				foreach ( $ids as $user_id ) {
					$status = $marks[ $user_id ];
					if ( isset( $old[ $user_id ] ) && $old[ $user_id ][0] === $status->value && $old[ $user_id ][1] === $method->value ) {
						continue;
					}
					Db::query( 'INSERT INTO %i (occurrence_id, user_id, status, method, marked_by, marked_at) VALUES (%d, %d, %d, %d, %d, %s) ON DUPLICATE KEY UPDATE status = VALUES(status), method = VALUES(method), marked_by = VALUES(marked_by), marked_at = VALUES(marked_at)', Db::table( 'attendance' ), $o->id, $user_id, $status->value, $method->value, $actor->user_id, $now );
					$events[] = new Event( Verb::ATTENDANCE_MARKED, $actor, $user_id, $s->course_id, 0, 0, 0, (float) $status->value, $o->id );
					++$changed;
				}
				if ( array() !== $events ) {
					( new EventWriter() )->record( ...$events );
					$by_status = array();
					foreach ( $ids as $user_id ) {
						$by_status[ $marks[ $user_id ]->value ][] = $user_id;
					}
					foreach ( $by_status as $status => $users ) {
						self::marked_after_commit( $o->id, $users, (int) $status );
					}
				}
				return $changed;
			}
		);
	}

	public function clear( int $occurrence_id, int $user_id, Actor $actor ): bool {
		list( $o, $s ) = $this->load( $occurrence_id );
		$this->authorize( $s, $user_id, $actor );
		return (bool) Transaction::run(
			static function () use ( $o, $user_id ): bool {
			if ( null === Db::row( 'SELECT status FROM %i WHERE occurrence_id = %d AND user_id = %d FOR UPDATE', Db::table( 'attendance' ), $o->id, $user_id ) ) {
					return false;
				}
				Db::query( 'DELETE FROM %i WHERE occurrence_id = %d AND user_id = %d', Db::table( 'attendance' ), $o->id, $user_id );
				self::marked_after_commit( $o->id, array( $user_id ), 0 );
				return true;
			}
		);
	}

	private static function marked_after_commit( int $occurrence_id, array $user_ids, int $status ): void {
		Transaction::after_commit(
			static function () use ( $occurrence_id, $user_ids, $status ): void {
				do_action( 'rooster_lms_attendance_marked', $occurrence_id, $user_ids, $status );
			}
		);
	}

	public function marks( int $occurrence_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT /* outside-tx */ user_id, status, method, marked_by, marked_at FROM %i WHERE occurrence_id = %d ORDER BY user_id', Db::table( 'attendance' ), $occurrence_id ) as $row ) {
			$out[ (int) $row['user_id'] ] = array(
				'status'    => AttendanceStatus::tryFrom( (int) $row['status'] ) ?? AttendanceStatus::PRESENT,
				'method'    => AttendanceMethod::tryFrom( (int) $row['method'] ) ?? AttendanceMethod::MANUAL,
				'marked_by' => (int) $row['marked_by'],
				'marked_at' => (string) $row['marked_at'],
			);
		}
		return $out;
	}

	public function roster( int $occurrence_id ): array {
		list( , $s ) = $this->load( $occurrence_id );
		$users = array();
		if ( $s->course_id > 0 ) {
			$users = array_map( 'intval', Db::col( 'SELECT /* outside-tx */ user_id FROM %i WHERE course_id = %d AND status = %d ORDER BY user_id', Db::table( 'enrolments' ), $s->course_id, EnrolmentStatus::ACTIVE->value ) );
			$users = $this->without_scoped_out( $users, $s );
		}
		$marks = $this->marks( $occurrence_id );
		$all   = array_values( array_unique( array_merge( $users, array_keys( $marks ) ) ) );
		sort( $all );
		$out = array();
		foreach ( $all as $user_id ) {
			$out[] = array(
				'user_id' => $user_id,
				'mark'    => $marks[ $user_id ] ?? null,
			);
		}
		return $out;
	}

	public function checkin_token( int $occurrence_id ): string {
		list( $o ) = $this->load( $occurrence_id );
		return self::sign( $o );
	}

	public function checkin( string $token, int $user_id ): AttendanceStatus {
		if ( 1 !== preg_match( '/^(\d{1,20})\.([0-9a-f]{32})$/', $token, $m ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'token' ) );
		}
		$loaded = $this->load( (int) $m[1], false );
		if ( null === $loaded || ! hash_equals( self::sign( $loaded[0] ), $token ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'token' ) );
		}
		list( $o, $s ) = $loaded;
		return $this->self_mark( $o, $s, $user_id, AttendanceMethod::QR );
	}

	public function scan_attend( int $occurrence_id, int $user_id, AttendanceMethod $method = AttendanceMethod::MATERIAL_QR ): ?AttendanceStatus {
		$loaded = $this->load( $occurrence_id, false );
		if ( null === $loaded ) {
			return null;
		}
		try {
			return $this->self_mark( $loaded[0], $loaded[1], $user_id, $method );
		} catch ( DomainError $e ) {
			unset( $e );
			return null;
		}
	}

	public function open_windows( array $session_ids ): array {
		$session_ids = array_values( array_filter( array_map( 'intval', $session_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $session_ids ) {
			return array();
		}
		$now  = Clock::timestamp();
		$from = gmdate( 'Y-m-d H:i:s', $now + self::CHECKIN_WINDOW_MIN * 60 );
		$to   = gmdate( 'Y-m-d H:i:s', $now - self::CHECKIN_WINDOW_MIN * 60 );
		return array_map(
			'intval',
			Db::col(

					'SELECT /* outside-tx */ id FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $session_ids ), '%d' ) ) . ') AND state <> %d AND starts_at <= %s AND ends_at >= %s ORDER BY starts_at DESC, id DESC LIMIT 20',
					array_merge( array( Db::table( 'live_occurrences' ) ), $session_ids, array( Occurrence::CANCELLED, $from, $to ) )

			)
		);
	}

	private function self_mark( Occurrence $o, Session $s, int $user_id, AttendanceMethod $method ): AttendanceStatus {
		$now = new \DateTimeImmutable( '@' . Clock::timestamp() );
		if ( $now < $o->start()->modify( '-' . self::CHECKIN_WINDOW_MIN . ' minutes' ) || $now > $o->end()->modify( '+' . self::CHECKIN_WINDOW_MIN . ' minutes' ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'window' ) );
		}
		if ( $user_id <= 0 || ! Services::live_visibility()->can_join( $s, $user_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$existing = $this->marks( $o->id )[ $user_id ] ?? null;
		if ( null !== $existing ) {
			return $existing['status'];
		}
		$status = $now > $o->start()->modify( '+' . self::LATE_AFTER_MIN . ' minutes' ) ? AttendanceStatus::LATE : AttendanceStatus::PRESENT;
		$this->mark_many( $o->id, array( $user_id => $status ), $method, Actor::learner( $user_id ) );
		return $status;
	}

	private static function sign( Occurrence $o ): string {
		return $o->id . '.' . substr( hash_hmac( 'sha256', 'checkin|' . $o->id . '|' . $o->starts_at, wp_salt( 'auth' ) ), 0, 32 );
	}

	private function authorize( Session $s, int $user_id, Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() ) {
			if ( $actor->user_id === $user_id && $user_id > 0 ) {
				return;
			}
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( $actor->user_id > 0 && Services::live_visibility()->can_edit( $s, $actor->user_id ) ) {
			return;
		}
		if ( $actor->user_id > 0 ) {
			$managed     = OrgScope::for_user( $actor->user_id )->org_ids( MemberRole::MANAGER->value );
			$memberships = Services::member_repo()->current_for_users( array( $user_id ) )[ $user_id ] ?? array();
			$hits        = array();
			foreach ( $memberships as $membership ) {
				if ( in_array( $membership->org_id, $managed, true ) ) {
					$hits[] = (int) $membership->org_id;
				}
			}
			if ( array() !== $hits && count( $memberships ) >= 2 ) {
				$hits = $this->viewable_orgs( $s, array( $user_id => $hits ) )[ $user_id ] ?? array();
			}
			if ( array() !== $hits ) {
				return;
			}
			if ( DoorAccess::may_mark( $s, $actor->user_id, $user_id ) ) {
				return;
			}
		}
		DomainError::raise( ErrorCode::FORBIDDEN );
	}

	public function viewable_orgs( Session $s, array $candidates ): array {
		$session = Services::live_session_repo()->org_ids( $s->id );
		$out     = array();
		$need    = array();
		foreach ( $candidates as $user_id => $orgs ) {
			foreach ( $orgs as $org_id ) {
				if ( in_array( (int) $org_id, $session, true ) ) {
					$out[ (int) $user_id ][] = (int) $org_id;
				} elseif ( ! $s->orgs_only && $s->course_id > 0 ) {
					$need[ (int) $user_id ] = true;
				}
			}
		}
		if ( array() === $need ) {
			return $out;
		}
		global $wpdb;
		$users = array_keys( $need );
		$rows = Db::rows(
			SqlPart::of( 'SELECT /* outside-tx */ p.user_id, ' )->add( SteeringResolver::steer_sql( 'p', 'p.user_id', 'p.course_id' ) )->add( ' AS steer' )->add( SqlPart::of(
				' FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle WHERE e.course_id = %d AND e.user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')',
				array_merge( array( Db::table( 'enrolments' ), Db::table( 'progress' ), $s->course_id ), $users )
			) )
		);
		foreach ( $rows as $row ) {
			$user_id = (int) $row['user_id'];
			$steer   = (int) $row['steer'];
			if ( $steer > 0 && in_array( $steer, $candidates[ $user_id ] ?? array(), true ) && ! in_array( $steer, $out[ $user_id ] ?? array(), true ) ) {
				$out[ $user_id ][] = $steer;
			}
		}
		return $out;
	}

	private function without_scoped_out( array $users, Session $s ): array {
		if ( array() === $users || ! GrantScope::in_use() || $s->unit_id <= 0 ) {
			return $users;
		}
		$item = null;
		foreach ( Services::curriculum_repo()->placements_for_units( array( $s->unit_id ) )[ $s->unit_id ] ?? array() as $placement ) {
			if ( $placement->course_id === $s->course_id ) {
				$item = $placement;
			}
		}
		if ( null === $item ) {
			return $users;
		}
		$rows   = Db::rows( 'SELECT /* outside-tx */ g.user_id, g.id, g.sources, s.kind, s.scope_id FROM %i g LEFT JOIN %i s ON s.grant_id = g.id WHERE g.course_id = %d AND g.revoked_at IS NULL ORDER BY g.user_id', Db::table( 'grants' ), Db::table( 'grant_scope' ), $s->course_id );
		$opens  = array();
		$scoped = array();
		foreach ( $rows as $row ) {
			$user_id = (int) $row['user_id'];
			if ( null === $row['kind'] || GrantScope::opens_whole( (int) $row['sources'] ) ) {
				$opens[ $user_id ] = true;
				continue;
			}
			$scoped[ $user_id ] = true;
			if ( ( ScopeKind::ITEM->value === (int) $row['kind'] && (int) $row['scope_id'] === $item->id )
				|| ( ScopeKind::SECTION->value === (int) $row['kind'] && null !== $item->section_id && (int) $row['scope_id'] === $item->section_id ) ) {
				$opens[ $user_id ] = true;
			}
		}
		return array_values( array_filter( $users, static fn( int $u ): bool => isset( $opens[ $u ] ) || ! isset( $scoped[ $u ] ) ) );
	}

	private function load( int $occurrence_id, bool $required = true ): ?array {
		$row = Db::row( 'SELECT /* outside-tx */ * FROM %i WHERE id = %d', Db::table( 'live_occurrences' ), $occurrence_id );
		$o   = null === $row ? null : Occurrence::from_row( $row );
		$s   = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $o || null === $s ) {
			if ( $required ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			return null;
		}
		if ( $o->is_cancelled() ) {
			if ( $required ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'occurrence' ) );
			}
			return null;
		}
		return array( $o, $s );
	}
}
