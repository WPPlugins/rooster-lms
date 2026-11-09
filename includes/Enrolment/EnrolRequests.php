<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class EnrolRequests {

	public const NOTE_MAX = 1000;

	public const MAX = 200;

	public const USED_OPTION = 'rooster_lms_enrol_requests_used';

	public static function used(): bool {
		return '1' === (string) ( wp_load_alloptions()[ self::USED_OPTION ] ?? '' );
	}

	public const OK            = '';
	public const NOT_LOGGED_IN = 'not_logged_in';
	public const NOT_FOUND     = 'not_found';
	public const NOT_ACTIVE    = 'not_active';
	public const NOT_APPROVAL  = 'not_approval';
	public const ENROLLED      = 'enrolled';
	public const PREREQUISITE  = 'prerequisite';
	public const NOT_OPEN      = 'not_open';
	public const PENDING       = 'pending';

	public static function table(): string {
		return Db::table( 'enrol_requests' );
	}

	public static function get( int $id ): ?array {
		return $id > 0 ? Db::row( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ) : null;
	}

	public static function get_many( array $ids ): array {
		$ids = CourseRepository::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE id IN (', self::table() )->add( SqlPart::in_list( $ids ) )->add( ') ORDER BY id' ) ) as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	public static function latest( int $user_id, int $course_id ): ?array {
		if ( $user_id <= 0 || $course_id <= 0 ) {
			return null;
		}
		return Db::row( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d ORDER BY id DESC LIMIT 1', self::table(), $user_id, $course_id );
	}

	public static function pending_of( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND status = %d ORDER BY requested_at DESC, id DESC LIMIT %d', self::table(), $user_id, RequestStatus::PENDING->value, self::MAX ) as $row ) {
			$out[ (int) $row['course_id'] ] = $row;
		}
		return $out;
	}

	public static function pending_count( int $course_id ): int {
		return $course_id > 0 ? (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND status = %d', self::table(), $course_id, RequestStatus::PENDING->value ) : 0;
	}

	public static function org_for( int $user_id, int $course_id ): int {
		return (int) Db::value(
			'SELECT m.org_id FROM %i m JOIN %i c ON c.org_id = m.org_id AND c.course_id = %d JOIN %i o ON o.id = m.org_id AND o.status = %d WHERE m.user_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 ORDER BY m.org_id LIMIT 1',
			Db::table( 'org_members' ),
			Db::table( 'org_catalogue' ),
			$course_id,
			Db::table( 'orgs' ),
			OrgStatus::ACTIVE->value,
			$user_id,
			MemberRole::LEARNER->value
		);
	}

	public static function can_request( int $user_id, int $course_id ): string {
		if ( $user_id <= 0 ) {
			return self::NOT_LOGGED_IN;
		}
		$gate = Services::gate();
		if ( $course_id <= 0 || ! $gate->can_view_course( $user_id, $course_id )->allowed ) {
			return self::NOT_FOUND;
		}
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || ! $course->is_active() ) {
			return self::NOT_ACTIVE;
		}
		if ( EnrolPolicy::APPROVAL !== $course->enrol_policy ) {
			return self::NOT_APPROVAL;
		}
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		if ( null !== $enrolment && $enrolment->is_active() ) {
			return self::ENROLLED;
		}
		if ( array() !== $gate->missing_prerequisites( $user_id, $course_id ) ) {
			return self::PREREQUISITE;
		}
		if ( ! \RoosterLMS\CourseInfo\ComingSoon::enrolment_open( $course, Clock::now() ) ) {
			return self::NOT_OPEN;
		}
		$latest = self::latest( $user_id, $course_id );
		if ( null !== $latest && RequestStatus::PENDING->value === (int) $latest['status'] ) {
			return self::PENDING;
		}
		return self::OK;
	}

	public static function request( int $user_id, int $course_id, string $note = '' ): int {
		$why = self::can_request( $user_id, $course_id );
		if ( self::PENDING === $why ) {
			return (int) self::latest( $user_id, $course_id )['id'];
		}
		if ( self::OK !== $why ) {
			$code = match ( $why ) {
				self::NOT_LOGGED_IN => ErrorCode::FORBIDDEN,
				self::NOT_FOUND => ErrorCode::NOT_FOUND,
				default => ErrorCode::NOT_OPEN,
			};
			DomainError::raise( $code, array( 'reason' => $why ) );
		}
		$note = self::clean_note( $note );
		$org  = self::org_for( $user_id, $course_id );
		$id   = Transaction::run(
			static function () use ( $user_id, $course_id, $note, $org ): int {
				Services::people()->lock( $user_id );
				$open = Db::value( 'SELECT id FROM %i WHERE course_id = %d AND user_id = %d AND open_slot = 1 FOR UPDATE', self::table(), $course_id, $user_id );
				if ( null !== $open ) {
					return (int) $open;
				}
				$now = Transaction::now();
				Db::query( 'INSERT INTO %i (course_id, user_id, org_id, status, open_slot, note, requested_at) VALUES (%d, %d, %d, %d, 1, %s, %s)', self::table(), $course_id, $user_id, $org, RequestStatus::PENDING->value, $note, $now );
				$id = Db::insert_id();
				( new EventWriter() )->record( new Event( Verb::ENROL_REQUESTED, Actor::learner( $user_id ), $user_id, $course_id, 0, $org, 0, null, $id ) );
				if ( ! self::used() ) {
					update_option( self::USED_OPTION, '1', true );
				}
				Transaction::after_commit(
					static function () use ( $id ): void {
						do_action( 'rooster_lms_enrol_request_created', $id );
					}
				);
				return $id;
			}
		);
		return (int) $id;
	}

	public static function withdraw( int $user_id, int $course_id ): bool {
		if ( $user_id <= 0 || $course_id <= 0 ) {
			return false;
		}
		return (bool) Transaction::run(
			static function () use ( $user_id, $course_id ): bool {
				Services::people()->lock( $user_id );
				$row = Db::row( 'SELECT * FROM %i WHERE course_id = %d AND user_id = %d AND open_slot = 1 FOR UPDATE', self::table(), $course_id, $user_id );
				if ( null === $row ) {
					return false;
				}
				self::close( $row, RequestStatus::WITHDRAWN, Actor::learner( $user_id ), '' );
				return true;
			}
		);
	}

	public static function can_decide( int $user_id, array $row ): bool {
		if ( self::grants_at_site( $user_id, (int) ( $row['course_id'] ?? 0 ) ) ) {
			return true;
		}
		$org = (int) ( $row['org_id'] ?? 0 );
		return $org > 0 && OrgScope::for_user( $user_id )->can_manage( $org )
			&& self::org_for( (int) ( $row['user_id'] ?? 0 ), (int) ( $row['course_id'] ?? 0 ) ) === $org;
	}

	private static function grants_at_site( int $user_id, int $course_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( Users::can( $user_id, AdminModule::ORGS_CAP ) ) {
			return true;
		}
		return $course_id > 0 && \RoosterLMS\CourseBuilder\Access::OK === \RoosterLMS\CourseBuilder\Access::check( $course_id, $user_id );
	}

	public static function scope_sql( int $user_id ): ?SqlPart {
		if ( $user_id <= 0 ) {
			return SqlPart::of( ' AND 1 = 0' );
		}
		if ( Users::can( $user_id, AdminModule::ORGS_CAP ) ) {
			return null;
		}
		$courses = array_values(
			array_filter(
				Services::course_staff()->course_ids_of( $user_id ),
				static fn( int $course ): bool => \RoosterLMS\CourseBuilder\Access::OK === \RoosterLMS\CourseBuilder\Access::check( $course, $user_id )
			)
		);
		$orgs    = OrgScope::for_user( $user_id )->org_ids( MemberRole::MANAGER->value );
		if ( array() === $courses && array() === $orgs ) {
			return SqlPart::of( ' AND 1 = 0' );
		}
		$parts = array();
		if ( array() !== $courses ) {
			$parts[] = SqlPart::of( 'r.course_id IN (' )->add( SqlPart::in_list( $courses ) )->add( ')' );
		}
		if ( array() !== $orgs ) {
			$parts[] = SqlPart::of( 'r.org_id IN (' )->add( SqlPart::in_list( $orgs ) )->add( ')' );
		}
		$sql = SqlPart::of( ' AND ( ' )->add( $parts[0] );
		if ( isset( $parts[1] ) ) {
			$sql = $sql->add( ' OR ' )->add( $parts[1] );
		}
		return $sql->add( ' )' );
	}

	public static function pending_for( int $user_id ): int {
		$scope = self::scope_sql( $user_id );
		return (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i r WHERE r.status = %d', self::table(), RequestStatus::PENDING->value )->add( $scope ?? '' ) );
	}

	public static function decide( array $ids, RequestStatus $to, int $decider, string $note = '' ): array {
		if ( RequestStatus::APPROVED !== $to && RequestStatus::REJECTED !== $to ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
		}
		$note   = self::clean_note( $note );
		$done   = 0;
		$failed = 0;
		$rows   = self::get_many( array_slice( CourseRepository::ids( $ids ), 0, self::MAX ) );
		$asked  = count( array_slice( CourseRepository::ids( $ids ), 0, self::MAX ) );
		foreach ( $rows as $id => $row ) {
			if ( RequestStatus::PENDING->value !== (int) $row['status'] || ! self::can_decide( $decider, $row ) ) {
				continue;
			}
			try {
				$changed = Transaction::run(
					static function () use ( $id, $to, $decider, $note ): bool {
						$row = Db::row( 'SELECT * FROM %i WHERE id = %d', self::table(), $id );
						if ( null === $row ) {
							return false;
						}
						Services::people()->lock( (int) $row['user_id'] );
						$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', self::table(), $id );
						if ( null === $row || RequestStatus::PENDING->value !== (int) $row['status'] ) {
							return false;
						}
						$actor = Actor::staff( $decider );
						if ( RequestStatus::APPROVED === $to ) {
							self::enrol( $row, $actor );
						}
						self::close( $row, $to, $actor, $note );
						return true;
					}
				);
				$done   += $changed ? 1 : 0;
			} catch ( DomainError | \RoosterLMS\Data\DbError $e ) {
				unset( $e );
				++$failed;
			}
		}
		return array( $done, $asked - $done - $failed, $failed );
	}

	public static function capacity_warnings( array $rows ): array {
		$asked = array();
		foreach ( $rows as $row ) {
			$course           = (int) $row['course_id'];
			$asked[ $course ] = ( $asked[ $course ] ?? 0 ) + 1;
		}
		$limits = array();
		foreach ( array() === $asked ? array() : Services::course_repo()->get_many( array_keys( $asked ) ) as $course ) {
			if ( $course->capacity > 0 ) {
				$limits[ $course->id ] = $course->capacity;
			}
		}
		if ( array() === $limits ) {
			return array();
		}
		$taken = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT course_id, learners FROM %i WHERE course_id IN (', Db::table( 'course_stats' ) )->add( SqlPart::in_list( array_keys( $limits ) ) )->add( ')' ) ) as $stat ) {
			$taken[ (int) $stat['course_id'] ] = (int) $stat['learners'];
		}
		$out = array();
		foreach ( $limits as $course_id => $capacity ) {
			$now  = $taken[ $course_id ] ?? 0;
			$over = $now + $asked[ $course_id ] - $capacity;
			if ( $over <= 0 ) {
				continue;
			}
			$out[ $course_id ] = $now >= $capacity
				/* translators: 1: learners in the course, 2: its places, 3: learners the approval adds over the limit. */
				? sprintf( _n( 'This course is full (%1$s of %2$s places): approving adds %3$s learner over its limit.', 'This course is full (%1$s of %2$s places): approving adds %3$s learners over its limit.', $over, 'rooster-lms' ), number_format_i18n( $now ), number_format_i18n( $capacity ), number_format_i18n( $over ) )
				/* translators: 1: learners in the course, 2: its places, 3: learners the approval adds over the limit. */
				: sprintf( _n( 'This course has %1$s of %2$s places taken: approving these requests adds %3$s learner over its limit.', 'This course has %1$s of %2$s places taken: approving these requests adds %3$s learners over its limit.', $over, 'rooster-lms' ), number_format_i18n( $now ), number_format_i18n( $capacity ), number_format_i18n( $over ) );
		}
		return $out;
	}

	private static function enrol( array $row, Actor $actor ): void {
		$user   = (int) $row['user_id'];
		$course = (int) $row['course_id'];
		$org    = (int) $row['org_id'];
		if ( $org > 0 && self::org_for( $user, $course ) !== $org ) {
			if ( ! self::grants_at_site( $actor->user_id, $course ) ) {
				DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'org_no_longer_offers' ) );
			}
			$org = 0;
		}
		Services::grants()->grant( $org, $user, $course, GrantSource::MANUAL, $actor );
	}

	private static function close( array $row, RequestStatus $to, Actor $actor, string $note ): void {
		$id = (int) $row['id'];
		Db::query( 'UPDATE %i SET status = %d, open_slot = NULL, decision_note = %s, decided_at = %s, decided_by = %d WHERE id = %d', self::table(), $to->value, $note, Transaction::now(), max( 0, $actor->user_id ), $id );
		( new EventWriter() )->record( new Event( Verb::ENROL_REQUEST_DECIDED, $actor, (int) $row['user_id'], (int) $row['course_id'], 0, (int) $row['org_id'], 0, (float) $to->value, $id ) );
		if ( RequestStatus::WITHDRAWN === $to ) {
			return;
		}
		Transaction::after_commit(
			static function () use ( $id ): void {
				do_action( 'rooster_lms_enrol_request_decided', $id );
			}
		);
	}

	public static function course_state_changed( $course_id = 0, $old_state = 0, $new_state = 0 ): int {
		unset( $old_state );
		$course_id = (int) $course_id;
		if ( $course_id <= 0 || \RoosterLMS\Content\ObjectState::ARCHIVED->value !== (int) $new_state || ! self::used() ) {
			return 0;
		}
		$closed = 0;
		foreach ( array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d AND status = %d ORDER BY id', self::table(), $course_id, RequestStatus::PENDING->value ) ) as $id ) {
			$closed += (int) Transaction::run(
				static function () use ( $id ): bool {
					$row = Db::row( 'SELECT * FROM %i WHERE id = %d', self::table(), $id );
					if ( null === $row ) {
						return false;
					}
					Services::people()->lock( (int) $row['user_id'] );
					$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', self::table(), $id );
					if ( null === $row || RequestStatus::PENDING->value !== (int) $row['status'] ) {
						return false;
					}
					self::close( $row, RequestStatus::CLOSED, Actor::system(), '' );
					return true;
				}
			);
		}
		return $closed;
	}

	public static function org_gone( int $user_id, array $row ): bool {
		$org    = (int) ( $row['org_id'] ?? 0 );
		$course = (int) ( $row['course_id'] ?? 0 );
		return $org > 0 && RequestStatus::PENDING->value === (int) ( $row['status'] ?? 0 ) && ! self::grants_at_site( $user_id, $course )
			&& OrgScope::for_user( $user_id )->can_manage( $org ) && self::org_for( (int) ( $row['user_id'] ?? 0 ), $course ) !== $org;
	}

	public static function org_gone_text( int $n ): string {
		if ( 1 === $n ) {
			return __( 'This learner is no longer in your organisation, or it no longer offers this course: the request stays waiting for a site administrator or the course\'s staff.', 'rooster-lms' );
		}
		/* translators: %s: number of requests. */
		return sprintf( _n( '%s learner is no longer in your organisation, or it no longer offers their course: the request stays waiting for a site administrator or the course\'s staff.', '%s learners are no longer in your organisation, or it no longer offers their course: their requests stay waiting for a site administrator or the course\'s staff.', $n, 'rooster-lms' ), number_format_i18n( $n ) );
	}

	public static function course_deleted( int $course_id ): int {
		return $course_id > 0 ? (int) Db::query( 'DELETE FROM %i WHERE course_id = %d', self::table(), $course_id ) : 0;
	}

	public static function clean_note( string $note ): string {
		$note = trim( sanitize_textarea_field( $note ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $note, 0, self::NOTE_MAX ) : substr( $note, 0, self::NOTE_MAX );
	}
}
