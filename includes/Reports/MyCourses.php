<?php

namespace RoosterLMS\Reports;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class MyCourses {

	public function past( int $user_id, string $lang = '', int $limit = 50 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$rows = Db::rows(

				'SELECT e.course_id, e.status AS enrolment_status, e.enrolled_at, e.ended_at, e.access_until, p.status, p.percent, p.items_done, p.items_total, p.completed_at, p.last_activity_at FROM %i e LEFT JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle WHERE e.user_id = %d AND e.status IN (%d, %d) ORDER BY COALESCE(e.ended_at, e.access_until, e.updated_at) DESC, e.course_id DESC LIMIT %d',
				Db::table( 'enrolments' ),
				Db::table( 'progress' ),
				$user_id,
				EnrolmentStatus::ENDED->value,
				EnrolmentStatus::EXPIRED->value,
				max( 1, min( 100, $limit ) )

		);
		if ( array() === $rows ) {
			return array();
		}
		$courses = array_map( static fn( array $r ): int => (int) $r['course_id'], $rows );
		$posts   = Services::posts()->for_objects( ObjectType::COURSE, $courses, $lang, true );
		$out     = array();
		foreach ( $rows as $row ) {
			$course_id = (int) $row['course_id'];
			$post_id   = $posts[ $course_id ] ?? 0;
			$out[]     = new MyCoursesRow(
				$course_id,
				$post_id,
				/* translators: %d: course ID. */
				$post_id > 0 ? Services::posts()->title( $post_id ) : sprintf( __( 'Unavailable course #%d', 'rooster-lms' ), $course_id ),
				$post_id > 0 ? Services::posts()->permalink( $post_id ) : '',
				null,
				EnrolmentStatus::tryFrom( (int) $row['enrolment_status'] ) ?? EnrolmentStatus::ENDED,
				ProgressStatus::tryFrom( (int) ( $row['status'] ?? 0 ) ) ?? ProgressStatus::NOT_STARTED,
				(int) ( $row['percent'] ?? 0 ),
				(int) ( $row['items_done'] ?? 0 ),
				(int) ( $row['items_total'] ?? 0 ),
				(string) $row['enrolled_at'],
				isset( $row['completed_at'] ) ? (string) $row['completed_at'] : null,
				isset( $row['last_activity_at'] ) ? (string) $row['last_activity_at'] : null,
				0,
				null,
				isset( $row['ended_at'] ) ? (string) $row['ended_at'] : ( isset( $row['access_until'] ) ? (string) $row['access_until'] : null )
			);
		}
		return $out;
	}

	public function page( int $user_id, MyCoursesQuery $q ): MyCoursesPage {
		if ( $user_id <= 0 ) {
			return new MyCoursesPage( array(), 0, 0 );
		}
		global $wpdb;
		$per_page = max( 1, min( 100, $q->per_page ) );
		$page     = max( 1, $q->page );
		$from     = SqlPart::of(
			'FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle WHERE e.user_id = %d AND e.status = %d',
			Db::table( 'enrolments' ),
			Db::table( 'progress' ),
			$user_id,
			EnrolmentStatus::ACTIVE->value
		);
		if ( null !== $q->status ) {
			$from = $from->add( SqlPart::of( ' AND p.status = %d', $q->status->value ) );
		}
		$rows  = Db::rows(
			SqlPart::of( 'SELECT e.course_id, e.status AS enrolment_status, e.enrolled_at, p.status, p.percent, p.items_done, p.items_total, p.completed_at, p.last_activity_at, ' )->add( SqlPart::of( '( SELECT c.prereq_count FROM %i c WHERE c.id = e.course_id ) AS prereq_count ', Db::table( 'courses' ) ) )->add( $from )->add( ' ORDER BY (p.last_activity_at IS NULL), p.last_activity_at DESC, e.enrolled_at DESC, e.course_id DESC' )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page ) )
		);
		$total = ( 1 === $page && count( $rows ) < $per_page ) ? count( $rows ) : (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) );
		if ( array() === $rows ) {
			return new MyCoursesPage( array(), $total, (int) ceil( $total / $per_page ) );
		}
		$courses = array_map( static fn( array $r ): int => (int) $r['course_id'], $rows );
		$posts   = Services::posts()->for_objects( ObjectType::COURSE, $courses, $q->lang, true );
		$thumbs  = array();
		foreach ( $posts as $post_id ) {
			$thumb = (int) get_post_thumbnail_id( $post_id );
			if ( $thumb > 0 ) {
				$thumbs[] = $thumb;
			}
		}
		if ( array() !== $thumbs ) {
			_prime_post_caches( $thumbs, false, true );
		}
		$scoped = Services::progress_repo()->scoped()->for_learner( $user_id, $courses );
		$out    = array();
		foreach ( $rows as $row ) {
			$course_id = (int) $row['course_id'];
			$post_id   = $posts[ $course_id ] ?? 0;
			$thumb     = $post_id > 0 ? (int) get_post_thumbnail_id( $post_id ) : 0;
			$out[]     = new MyCoursesRow(
				$course_id,
				$post_id,
				/* translators: %d: course ID. */
				$post_id > 0 ? Services::posts()->title( $post_id ) : sprintf( __( 'Unavailable course #%d', 'rooster-lms' ), $course_id ),
				$post_id > 0 ? Services::posts()->permalink( $post_id ) : '',
				$thumb > 0 ? $thumb : null,
				EnrolmentStatus::tryFrom( (int) $row['enrolment_status'] ) ?? EnrolmentStatus::ACTIVE,
				ProgressStatus::tryFrom( (int) $row['status'] ) ?? ProgressStatus::NOT_STARTED,
				(int) $row['percent'],
				(int) $row['items_done'],
				(int) $row['items_total'],
				(string) $row['enrolled_at'],
				null === $row['completed_at'] ? null : (string) $row['completed_at'],
				null === $row['last_activity_at'] ? null : (string) $row['last_activity_at'],
				(int) ( $row['prereq_count'] ?? 0 ),
				$scoped[ $course_id ] ?? null
			);
		}
		return new MyCoursesPage( $out, $total, (int) ceil( $total / $per_page ) );
	}
}
