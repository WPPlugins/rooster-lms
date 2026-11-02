<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Attendance\AttendanceStatus;
use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Progress\CompletedBy;

defined( 'ABSPATH' ) || exit;

final class AttendanceRules {

	public function register(): void {
		add_filter( 'rooster_lms_item_completion_veto', array( self::class, 'veto' ), 10, 5 );
		add_action( 'rooster_lms_attendance_marked', array( self::class, 'marked' ), 10, 2 );
		add_action( 'rooster_lms_live_session_changed', array( self::class, 'session_changed' ), 20, 2 );
	}

	public static function required( int $course_id ): bool {
		return $course_id > 0 && true === Services::course_repo()->get( $course_id )?->attendance_required;
	}

	public static function set_course( int $course_id, bool $required, Actor $actor ): int {
		if ( null === Services::course_repo()->get( $course_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_trusted() && ( $actor->is_learner() || ! Services::live_visibility()->can_edit_course( $course_id, $actor->user_id ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		Services::delivery()->set_attendance_required( $course_id, $required, Actor::system() );
		$n = 0;
		foreach ( Services::live_session_repo()->for_course( $course_id ) as $session ) {
			$n += self::sync_item( $session, $required ) ? 1 : 0;
		}
		return $n;
	}

	public static function session_changed( $session_id, $change ): void {
		$session = Services::live_session_repo()->get( (int) $session_id );
		if ( null === $session || $session->course_id <= 0 || 'created' !== $change || ! self::required( $session->course_id ) ) {
			return;
		}
		self::sync_item( $session, true );
	}

	public static function veto( $reason, $user_id, $item_id, $actor, $by ) {
		if ( null !== $reason || CompletedBy::LEARNER !== $by ) {
			return $reason;
		}
		$item = Services::curriculum_repo()->items( array( (int) $item_id ) )[ (int) $item_id ] ?? null;
		if ( null === $item || ! isset( LiveData::live_units()[ $item->unit_id ] ) ) {
			return $reason;
		}
		if ( ! self::required( $item->course_id ) ) {
			return $reason;
		}
		foreach ( Services::live_session_repo()->for_unit( $item->unit_id ) as $session ) {
			if ( $session->is_active() && $session->course_id === $item->course_id ) {
				return self::attended( (int) $user_id, $session ) ? $reason : 'attendance_required';
			}
		}
		return $reason;
	}

	public static function marked( $occurrence_id, $user_ids ): void {
		$o = Services::live_session_repo()->occurrence( (int) $occurrence_id );
		$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $s || $s->course_id <= 0 || $s->unit_id <= 0 || ! self::required( $s->course_id ) ) {
			return;
		}
		$item = self::item_of( $s );
		if ( 0 === $item ) {
			return;
		}
		$marks = Services::attendance()->marks( $o->id );
		foreach ( (array) $user_ids as $user_id ) {
			$mark = $marks[ (int) $user_id ] ?? null;
			if ( null === $mark || ! in_array( $mark['status'], array( AttendanceStatus::PRESENT, AttendanceStatus::LATE ), true ) ) {
				continue;
			}
			try {
				Services::progress()->complete_item( (int) $user_id, $item, Actor::system(), CompletedBy::SYSTEM );
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
	}

	public static function attended( int $user_id, Session $s ): bool {
		global $wpdb;
		$found = \RoosterLMS\Data\Db::value( SqlPart::of( 'SELECT a.status FROM %i a JOIN %i o ON o.id = a.occurrence_id WHERE o.session_id = %d AND a.user_id = %d AND a.status IN (%d, %d) LIMIT 1', \RoosterLMS\Data\Db::table( 'attendance' ), \RoosterLMS\Data\Db::table( 'live_occurrences' ), $s->id, $user_id, AttendanceStatus::PRESENT->value, AttendanceStatus::LATE->value ) );
		return null !== $found;
	}

	private static function sync_item( Session $s, bool $required ): bool {
		if ( Placement::LESSON !== $s->placement || SessionState::TRASHED === $s->state ) {
			return false;
		}
		$item = self::item_of( $s );
		if ( $item > 0 ) {
			Services::curriculum()->set_item_flags( $item, $required, null, Actor::system() );
		}
		return $item > 0;
	}

	private static function item_of( Session $s ): int {
		foreach ( Services::curriculum_repo()->placements_for_units( array( $s->unit_id ) )[ $s->unit_id ] ?? array() as $item ) {
			if ( $item->course_id === $s->course_id ) {
				return $item->id;
			}
		}
		return 0;
	}
}
