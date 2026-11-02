<?php

namespace RoosterLMS\Chat;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Reports\MyCoursesQuery;

defined( 'ABSPATH' ) || exit;

final class LearnerContext {

	private const COURSES = 6;

	private const NEXT_LESSONS = 3;

	private const CERTIFICATES = 4;

	public const MAX_CHARS = 700;

	public static function text( $text, $user_id = 0 ): string {
		$text    = is_string( $text ) ? $text : '';
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || get_current_user_id() !== $user_id ) {
			return $text;
		}
		try {
			$own = self::build( $user_id );
		} catch ( DomainError | DbError $e ) {
			unset( $e );
			return $text;
		}
		if ( '' === $own ) {
			return $text;
		}
		return '' === $text ? $own : rtrim( $text ) . "\n" . $own;
	}

	public static function build( int $user_id ): string {
		$page = Services::my_courses()->page( $user_id, new MyCoursesQuery( null, 1, self::COURSES ) );
		$rows = $page->rows;
		if ( array() === $rows ) {
			return '';
		}
		$lines = array();
		/* translators: %d: number of courses. */
		$lines[] = sprintf( _n( 'Enrolled in %d course.', 'Enrolled in %d courses.', $page->total, 'rooster-lms' ), $page->total );
		$next    = self::next_lessons( $user_id, array_slice( $rows, 0, self::NEXT_LESSONS ) );
		foreach ( $rows as $row ) {
			if ( ProgressStatus::COMPLETED === $row->status ) {
				$lines[] = sprintf(
					/* translators: 1: course title, 2: date. */
					__( '- %1$s: completed on %2$s.', 'rooster-lms' ),
					$row->title,
					null !== $row->completed_at ? Format::date( $row->completed_at ) : __( 'an earlier date', 'rooster-lms' )
				);
				continue;
			}
			$parts = array();
			if ( ProgressStatus::NOT_STARTED === $row->status ) {
				$parts[] = __( 'not started yet', 'rooster-lms' );
			} else {
				/* translators: 1: percent complete, 2: lessons done, 3: lessons in total. */
				$parts[] = sprintf( __( '%1$d %% complete (%2$d of %3$d lessons)', 'rooster-lms' ), $row->percent, $row->items_done, $row->items_total );
			}
			if ( '' !== ( $next[ $row->course_id ] ?? '' ) ) {
				/* translators: %s: lesson title. */
				$parts[] = sprintf( __( 'next lesson: %s', 'rooster-lms' ), $next[ $row->course_id ] );
			}
			if ( null !== $row->last_activity_at ) {
				/* translators: %s: a human time difference ("3 days"). */
				$parts[] = sprintf( __( 'last activity %s ago', 'rooster-lms' ), human_time_diff( (int) strtotime( $row->last_activity_at . ' UTC' ), Clock::timestamp() ) );
			}
			$lines[] = '- ' . $row->title . ': ' . implode( '; ', $parts ) . '.';
		}
		$certificates = self::certificates( $user_id );
		if ( '' !== $certificates ) {
			$lines[] = $certificates;
		}
		$text = implode( "\n", $lines );
		if ( mb_strlen( $text ) > self::MAX_CHARS ) {
			$text = rtrim( mb_substr( $text, 0, self::MAX_CHARS - 1 ) ) . '…';
		}
		return $text;
	}

	private static function next_lessons( int $user_id, array $rows ): array {
		$out        = array();
		$course_ids = array();
		foreach ( $rows as $row ) {
			if ( ProgressStatus::COMPLETED !== $row->status ) {
				$course_ids[] = $row->course_id;
			}
		}
		if ( array() === $course_ids ) {
			return $out;
		}
		$enrolments = Services::enrolment_repo()->for_user( $user_id, $course_ids );
		$units      = array();
		foreach ( $course_ids as $course_id ) {
			$enrolment = $enrolments[ $course_id ] ?? null;
			if ( null === $enrolment ) {
				continue;
			}
			$outline  = Services::curriculum_repo()->outline( $course_id );
			$statuses = Services::progress_repo()->item_statuses( $user_id, $course_id, $enrolment->cycle );
			foreach ( $outline->items as $item ) {
				if ( ProgressStatus::COMPLETED !== ( $statuses[ $item->id ] ?? ProgressStatus::NOT_STARTED ) ) {
					$units[ $course_id ] = $item->unit_id;
					break;
				}
			}
		}
		if ( array() === $units ) {
			return $out;
		}
		$posts = Services::posts()->for_objects( ObjectType::UNIT, array_values( $units ) );
		foreach ( $units as $course_id => $unit_id ) {
			$post_id = (int) ( $posts[ $unit_id ] ?? 0 );
			if ( $post_id > 0 ) {
				$out[ $course_id ] = Services::posts()->title( $post_id );
			}
		}
		return $out;
	}

	private static function certificates( int $user_id ): string {
		$certificates = array_values( array_filter( Services::certificate_repo()->for_user( $user_id, 0, self::CERTIFICATES ), static fn( $c ): bool => null === $c->revoked_at ) );
		if ( array() === $certificates ) {
			return '';
		}
		$posts = Services::posts()->for_objects( ObjectType::COURSE, array_map( static fn( $c ): int => $c->course_id, $certificates ) );
		$names = array();
		foreach ( $certificates as $c ) {
			$post_id = (int) ( $posts[ $c->course_id ] ?? 0 );
			$title   = $post_id > 0 ? Services::posts()->title( $post_id ) : '';
			if ( '' !== $title ) {
				$names[] = $title . ' (' . Format::date( $c->issued_at ) . ')';
			}
		}
		/* translators: %s: list of course titles with dates. */
		return array() === $names ? '' : sprintf( __( 'Certificates earned: %s.', 'rooster-lms' ), implode( ', ', $names ) );
	}
}
