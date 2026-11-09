<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class GradingQueue {

	public function page( GradingScope $scope, int|array $org_id = 0, int|array $course_id = 0, string $after = '', int $limit = 50, int $offset = 0 ): array {
		$limit = max( 1, min( 50, $limit ) );
		$empty = array(
			'rows' => array(),
			'next' => null,
		);
		$parts = self::parts( $scope, $org_id, $course_id );
		if ( null === $parts ) {
			return $empty;
		}
		global $wpdb;
		list( $join, $where ) = $parts;
		if ( 1 === preg_match( '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d+)$/', $after, $m ) ) {
			$where = $where->add( SqlPart::of( ' AND ( a.submitted_at > %s OR ( a.submitted_at = %s AND a.id > %d ) )', $m[1], $m[1], (int) $m[2] ) );
		}
		$rows = Db::rows(
			SqlPart::of(
				'SELECT a.id, a.user_id, a.course_id, a.item_id, a.unit_id, a.submitted_at,
					( SELECT COUNT(*) FROM %i aa WHERE aa.attempt_id = a.id AND aa.verdict = 0 ) AS pending
				FROM %i a',
				Db::table( 'attempt_answers' ),
				Db::table( 'attempts' )
			)->add( $join->add( ' WHERE ' ) )->add( $where )->add( SqlPart::of( ' ORDER BY a.submitted_at, a.id LIMIT %d OFFSET %d', $limit + 1, max( 0, $offset ) ) )
		);
		$out  = array();
		foreach ( array_slice( $rows, 0, $limit ) as $row ) {
			$out[] = new GradingRow( (int) $row['id'], (int) $row['user_id'], (int) $row['course_id'], (int) $row['item_id'], (int) $row['unit_id'], (string) $row['submitted_at'], (int) $row['pending'] );
		}
		$next = null;
		if ( count( $rows ) > $limit && array() !== $out ) {
			$last = $out[ count( $out ) - 1 ];
			$next = $last->submitted_at . '|' . $last->attempt_id;
		}
		return array(
			'rows' => $out,
			'next' => $next,
		);
	}

	public function count( GradingScope $scope, int|array $org_id = 0, int|array $course_id = 0 ): int {
		$parts = self::parts( $scope, $org_id, $course_id );
		if ( null === $parts ) {
			return 0;
		}
		global $wpdb;
		list( $join, $where ) = $parts;
		return (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i a', Db::table( 'attempts' ) )->add( $join->add( ' WHERE ' )->add( $where ) ) );
	}

	private static function parts( GradingScope $scope, int|array $org_id, int|array $course_id ): ?array {
		if ( $scope->is_empty() ) {
			return null;
		}
		$orgs    = self::ids( $org_id );
		$courses = self::ids( $course_id );
		if ( array() !== $orgs ) {
			$orgs = array_values( array_filter( $orgs, array( $scope, 'covers' ) ) );
			if ( array() === $orgs ) {
				return null;
			}
		}
		if ( array() !== $courses && ! $scope->site && array() === $orgs && array() === array_intersect( $courses, $scope->course_ids ) && array() === $scope->org_ids && array() === $scope->units ) {
			return null;
		}
		return self::filter( $scope, $orgs, $courses );
	}

	private static function ids( int|array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	public function pending_count( GradingScope $scope, int $viewer_id = 0 ): int {
		if ( $scope->is_empty() ) {
			return 0;
		}
		$filter = self::filter( $scope, array(), array() );
		if ( null === $filter ) {
			return 0;
		}
		global $wpdb;
		list( $join, $where ) = $filter;
		if ( ! $scope->site && $viewer_id > 0 ) {
			$where = $where->add( SqlPart::of( ' AND a.user_id <> %d', $viewer_id ) );
		}
		return (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i a', Db::table( 'attempts' ) )->add( $join->add( ' WHERE ' ) )->add( $where ) );
	}

	public function waiting_counts( GradingScope $scope, int $viewer_id = 0 ): array {
		$out    = array(
			'quizzes'     => 0,
			'assignments' => 0,
		);
		$filter = $scope->is_empty() ? null : self::filter( $scope, array(), array() );
		if ( null === $filter ) {
			return $out;
		}
		global $wpdb;
		list( $join, $where ) = $filter;
		$mine                 = ! $scope->site && $viewer_id > 0;
		if ( $mine ) {
			$where = $where->add( SqlPart::of( ' AND a.user_id <> %d', $viewer_id ) );
		}
		$tries = SqlPart::of( 's.status = %d', SubmissionStatus::SUBMITTED->value );
		if ( ! $scope->site ) {
			$parts   = array();
			$courses = CourseRepository::ids( $scope->course_ids );
			if ( array() !== $courses ) {
				$parts[] = SqlPart::of( 's.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', $courses );
			}
			$orgs = $scope->orgs_sql( 'm' );
			if ( ! $orgs->is_empty() ) {
				$parts[] = SqlPart::of( 'EXISTS ( SELECT 1 FROM %i m JOIN %i g ON g.org_id = m.org_id AND g.user_id = m.user_id AND g.course_id = s.course_id AND g.revoked_at IS NULL WHERE m.user_id = s.user_id AND m.left_at IS NULL AND ', Db::table( 'org_members' ), Db::table( 'grants' ) )->add( $orgs )->add( ' )' );
			}
			$tries = $tries->add( SqlPart::of( ' AND ( ' )->add( SqlPart::join( ' OR ', $parts ) )->add( ' )' )->add( $mine ? SqlPart::of( ' AND s.user_id <> %d', $viewer_id ) : SqlPart::of( '' ) ) );
		}
		$row = Db::row(
			SqlPart::of( 'SELECT ( SELECT COUNT(*) FROM %i a', Db::table( 'attempts' ) )->add( $join->add( ' WHERE ' ) )->add( $where )->add( ' ) AS quizzes, ' )->add( SqlPart::of( '( SELECT COUNT(*) FROM %i s WHERE ', Db::table( 'submissions' ) ) )->add( $tries )->add( ' ) AS assignments /* outside-tx */' )
		);
		return array(
			'quizzes'     => (int) ( $row['quizzes'] ?? 0 ),
			'assignments' => (int) ( $row['assignments'] ?? 0 ),
		);
	}

	private static function filter( GradingScope $scope, array $org_ids, array $course_ids ): ?array {
		global $wpdb;
		$where = SqlPart::of( 'a.status = %d', AttemptStatus::NEEDS_REVIEW->value );
		$join = SqlPart::of( '' );
		$multi = $scope->site ? array() : Services::grade_access()->multi_org_of( $scope );
		if ( 1 === count( $course_ids ) ) {
			$where = $where->add( SqlPart::of( ' AND a.course_id = %d', $course_ids[0] ) );
		} elseif ( array() !== $course_ids ) {
			$where = $where->add( SqlPart::of( ' AND a.course_id IN (' )->add( SqlPart::in_list( $course_ids ) )->add( ')' ) );
		}
		if ( 1 === count( $org_ids ) ) {
			$org_id = $org_ids[0];
			$join   = SqlPart::of( ' JOIN %i m ON m.org_id = %d AND m.user_id = a.user_id AND m.left_at IS NULL JOIN %i g ON g.org_id = m.org_id AND g.user_id = a.user_id AND g.course_id = a.course_id AND g.revoked_at IS NULL', Db::table( 'org_members' ), $org_id, Db::table( 'grants' ) );
			$where  = $where->add( $scope->member_where( $org_id, 'm.location_id' ) );
			$where  = $where->add( SteeredAttempts::for_org( 'a', $org_id, in_array( $org_id, $multi, true ) ) );
		} elseif ( array() !== $org_ids ) {
			$each = array();
			foreach ( $org_ids as $org_id ) {
				$each[] = SqlPart::of( '( m.org_id = %d', $org_id )->add( $scope->member_where( $org_id, 'm.location_id' ) )->add( SteeredAttempts::for_org( 'a', $org_id, in_array( $org_id, $multi, true ) ) )->add( ' )' );
			}
			$where = $where->add( SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i m JOIN %i g ON g.org_id = m.org_id AND g.user_id = m.user_id AND g.course_id = a.course_id AND g.revoked_at IS NULL WHERE m.user_id = a.user_id AND m.left_at IS NULL AND ( ', Db::table( 'org_members' ), Db::table( 'grants' ) ) )->add( SqlPart::join( ' OR ', $each ) )->add( ' ) )' );
		} elseif ( ! $scope->site ) {
			$parts   = array();
			$courses = CourseRepository::ids( $scope->course_ids );
			if ( array() !== $course_ids ) {
				$courses = array_values( array_intersect( $courses, $course_ids ) );
			}
			if ( array() !== $courses ) {
				$parts[] = SqlPart::of( 'a.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', $courses );
			}
			$orgs = $scope->orgs_sql( 'm' );
			if ( ! $orgs->is_empty() ) {
				$parts[] = SqlPart::of( 'EXISTS ( SELECT 1 FROM %i m JOIN %i g ON g.org_id = m.org_id AND g.user_id = m.user_id AND g.course_id = a.course_id AND g.revoked_at IS NULL WHERE m.user_id = a.user_id AND m.left_at IS NULL AND ', Db::table( 'org_members' ), Db::table( 'grants' ) )->add( $orgs )->add( SteeredAttempts::for_scope( 'a', 'm', $multi ) )->add( ' )' );
			}
			if ( array() === $parts ) {
				return null;
			}
			$where = $where->add( SqlPart::of( ' AND ( ' )->add( SqlPart::join( ' OR ', $parts ) )->add( ' )' ) );
		}
		return array( $join, $where );
	}
}
