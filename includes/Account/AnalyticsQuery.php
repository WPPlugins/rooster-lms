<?php

namespace RoosterLMS\Account;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class AnalyticsQuery {

	public const VERBS = array(
		'enrolled'  => Verb::ENROLLED,
		'started'   => Verb::STARTED,
		'completed' => Verb::COMPLETED,
	);

	private const ACTIVE_VERBS = array( Verb::STARTED, Verb::ITEM_DONE, Verb::COMPLETED, Verb::PASSED, Verb::FAILED, Verb::ATTEMPT_SUBMITTED );

	public static function status_now( AnalyticsScope $scope ): array {
		global $wpdb;
		$out = array();
		if ( 'org' === $scope->kind ) {
			$sql = SqlPart::of( 'SELECT course_id, assigned, not_started, in_progress, completed FROM %i WHERE org_id = %d', Db::table( 'org_course_stats' ), $scope->org_id );
			if ( $scope->course_id > 0 ) {
				$sql = $sql->add( SqlPart::of( ' AND course_id = %d', $scope->course_id ) );
			}
			foreach ( Db::rows( $sql ) as $row ) {
				$out[ (int) $row['course_id'] ] = array(
					'assigned'    => (int) $row['assigned'],
					'not_started' => (int) $row['not_started'],
					'in_progress' => (int) $row['in_progress'],
					'completed'   => (int) $row['completed'],
				);
			}
			return $out;
		}
		$sql = SqlPart::of( 'SELECT course_id, learners, in_progress, completions FROM %i', Db::table( 'course_stats' ) );
		if ( $scope->course_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' WHERE course_id = %d', $scope->course_id ) );
		} elseif ( 'courses' === $scope->kind ) {
			$ids = CourseRepository::ids( $scope->course_ids );
			if ( array() === $ids ) {
				return array();
			}
			$sql = $sql->add( SqlPart::of( ' WHERE course_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) );
		}
		foreach ( Db::rows( $sql ) as $row ) {
			$learners                       = (int) $row['learners'];
			$going                          = (int) $row['in_progress'];
			$done                           = (int) $row['completions'];
			$out[ (int) $row['course_id'] ] = array(
				'assigned'    => $learners,
				'not_started' => max( 0, $learners - $going - $done ),
				'in_progress' => $going,
				'completed'   => $done,
			);
		}
		return $out;
	}

	public static function courses( AnalyticsScope $scope, array $courses ): array {
		$all = 'courses' === $scope->kind ? CourseRepository::ids( $scope->course_ids ) : CourseRepository::ids( $courses );
		if ( $scope->course_id > 0 ) {
			return in_array( $scope->course_id, $all, true ) || 'site' === $scope->kind ? array( $scope->course_id ) : array();
		}
		return $all;
	}

	public static function events( AnalyticsScope $scope, AnalyticsWindow $window, array $courses ): array {
		global $wpdb;
		$len   = $window->sql_length();
		$range = SqlPart::of( 'e.occurred_at >= %s AND e.occurred_at < %s', $window->start_utc(), $window->end_utc() );
		$group = ' GROUP BY e.verb, e.course_id, t';
		$head  = SqlPart::of( 'SELECT e.verb, e.course_id, LEFT(e.occurred_at, %d) AS t, COUNT(*) AS n FROM %i e', $len, Db::table( 'events' ) );
		$parts = array();
		if ( 'org' === $scope->kind ) {
			$enrolled = $head->add( SqlPart::of( ' WHERE e.org_id = %d AND e.verb = %d AND ', $scope->org_id, Verb::ENROLLED->value ) )->add( $range );
			if ( $scope->course_id > 0 ) {
				$enrolled = $enrolled->add( SqlPart::of( ' AND e.course_id = %d', $scope->course_id ) );
			}
			$parts[] = $enrolled->add( $group );
			if ( array() !== $courses ) {
				$parts[] = $head->add( SqlPart::of( ' JOIN %i m ON m.org_id = %d AND m.user_id = e.user_id AND m.left_at IS NULL WHERE ', Db::table( 'org_members' ), $scope->org_id ) )->add( self::in( 'e.course_id', $courses ) )->add( self::granted( $scope, 'e' ) )->add( SqlPart::of( ' AND e.verb IN (%d, %d) AND ', Verb::STARTED->value, Verb::COMPLETED->value ) )->add( $range )->add( $group );
			}
		} else {
			if ( 'courses' === $scope->kind || $scope->course_id > 0 ) {
				if ( array() === $courses ) {
					return array();
				}
				$where = self::in( 'e.course_id', $courses )->add( ' AND ' );
			} else {
				$where = SqlPart::of( '' );
			}
			$parts[] = $head->add( ' WHERE ' )->add( $where )->add( SqlPart::of( 'e.verb IN (%d, %d, %d) AND ', Verb::ENROLLED->value, Verb::STARTED->value, Verb::COMPLETED->value ) )->add( $range )->add( $group );
		}
		$out = array();
		foreach ( Db::rows( SqlPart::join( ' UNION ALL ', $parts ) ) as $row ) {
			$out[] = array(
				'verb'      => (int) $row['verb'],
				'course_id' => (int) $row['course_id'],
				't'         => (string) $row['t'],
				'n'         => (int) $row['n'],
			);
		}
		return $out;
	}

	public static function certificates( AnalyticsScope $scope, AnalyticsWindow $window, array $courses ): array {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT c.course_id, COUNT(*) AS n FROM %i c', Db::table( 'certificates' ) );
		if ( 'org' === $scope->kind ) {
			$sql = $sql->add( SqlPart::of( ' JOIN %i m ON m.org_id = %d AND m.user_id = c.user_id AND m.left_at IS NULL', Db::table( 'org_members' ), $scope->org_id ) );
		}
		$sql = $sql->add( SqlPart::of( ' WHERE c.kind = %d AND c.revoked_at IS NULL AND c.issued_at >= %s AND c.issued_at < %s', \RoosterLMS\Certificates\CertificateKind::COURSE->value, $window->start_utc(), $window->end_utc() ) );
		if ( 'site' !== $scope->kind || $scope->course_id > 0 ) {
			if ( array() === $courses ) {
				return array();
			}
			$sql = $sql->add( SqlPart::of( ' AND ' )->add( self::in( 'c.course_id', $courses ) ) );
		}
		$sql = $sql->add( self::granted( $scope, 'c' ) );
		$out  = array();
		foreach ( Db::rows( $sql->add( ' GROUP BY c.course_id' ) ) as $row ) {
			$out[ (int) $row['course_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	public static function new_members( AnalyticsScope $scope, AnalyticsWindow $window ): ?array {
		if ( 'courses' === $scope->kind ) {
			return null;
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT LEFT(m.joined_at, %d) AS t, COUNT(*) AS n FROM %i m WHERE ( m.roles & %d ) <> 0 AND m.joined_at >= %s AND m.joined_at < %s', $window->sql_length(), Db::table( 'org_members' ), MemberRole::LEARNER->value, $window->start_utc(), $window->end_utc() );
		if ( 'org' === $scope->kind ) {
			$sql = $sql->add( SqlPart::of( ' AND m.org_id = %d', $scope->org_id ) );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( ' GROUP BY t' ) ) as $row ) {
			$out[] = array(
				't' => (string) $row['t'],
				'n' => (int) $row['n'],
			);
		}
		return $out;
	}

	public static function active_learners( AnalyticsScope $scope, AnalyticsWindow $window, array $courses ): int {
		global $wpdb;
		$verbs = array_map( static fn( Verb $v ): int => $v->value, self::ACTIVE_VERBS );
		$sql   = SqlPart::of( 'SELECT COUNT(DISTINCT e.user_id) FROM %i e', Db::table( 'events' ) );
		if ( 'org' === $scope->kind ) {
			$sql = $sql->add( SqlPart::of( ' JOIN %i m ON m.org_id = %d AND m.user_id = e.user_id AND m.left_at IS NULL', Db::table( 'org_members' ), $scope->org_id ) );
		}
		$sql = $sql->add( SqlPart::of( ' WHERE ' )->add( self::in( 'e.verb', $verbs ) )->add( SqlPart::of( ' AND e.occurred_at >= %s AND e.occurred_at < %s', $window->start_utc(), $window->end_utc() ) ) );
		if ( 'site' !== $scope->kind || $scope->course_id > 0 ) {
			if ( array() === $courses ) {
				return 0;
			}
			$sql = $sql->add( SqlPart::of( ' AND ' )->add( self::in( 'e.course_id', $courses ) ) );
		}
		$sql = $sql->add( self::granted( $scope, 'e' ) );
		return (int) Db::value( $sql );
	}

	public static function recent_completions( AnalyticsScope $scope, AnalyticsWindow $window, array $courses, int $limit = 10 ): array {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT e.user_id, e.course_id, e.occurred_at, u.display_name FROM %i e LEFT JOIN %i u ON u.ID = e.user_id', Db::table( 'events' ), $wpdb->users );
		if ( 'org' === $scope->kind ) {
			$sql = $sql->add( SqlPart::of( ' JOIN %i m ON m.org_id = %d AND m.user_id = e.user_id AND m.left_at IS NULL', Db::table( 'org_members' ), $scope->org_id ) );
		}
		$sql = $sql->add( SqlPart::of( ' WHERE e.verb = %d AND e.occurred_at >= %s AND e.occurred_at < %s', Verb::COMPLETED->value, $window->start_utc(), $window->end_utc() ) );
		if ( 'site' !== $scope->kind || $scope->course_id > 0 ) {
			if ( array() === $courses ) {
				return array();
			}
			$sql = $sql->add( SqlPart::of( ' AND ' )->add( self::in( 'e.course_id', $courses ) ) );
		}
		$sql = $sql->add( self::granted( $scope, 'e' ) );
		$out  = array();
		foreach ( Db::rows( $sql->add( SqlPart::of( ' ORDER BY e.occurred_at DESC, e.id DESC LIMIT %d', max( 1, $limit ) ) ) ) as $row ) {
			$out[] = array(
				'user_id'     => (int) $row['user_id'],
				'name'        => (string) ( $row['display_name'] ?? '' ),
				'course_id'   => (int) $row['course_id'],
				'occurred_at' => (string) $row['occurred_at'],
			);
		}
		return $out;
	}

	public static function series( array $rows, Verb $verb, AnalyticsWindow $window ): array {
		$out = array_fill_keys( $window->buckets(), 0 );
		foreach ( $rows as $row ) {
			if ( $row['verb'] === $verb->value ) {
				$key = $window->bucket_of( $row['t'] );
				if ( isset( $out[ $key ] ) ) {
					$out[ $key ] += $row['n'];
				}
			}
		}
		return $out;
	}

	private static function granted( AnalyticsScope $scope, string $alias ): SqlPart {
		if ( 'org' !== $scope->kind || $scope->org_id <= 0 || ! OrgScope::for_user( get_current_user_id() )->multi_org( $scope->org_id ) ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i rlb2g WHERE rlb2g.org_id = %d AND rlb2g.user_id = %i.user_id AND rlb2g.course_id = %i.course_id AND rlb2g.revoked_at IS NULL )', Db::table( 'grants' ), $scope->org_id, $alias, $alias );
	}

	private static function in( string $column, array $ids ): SqlPart {
		global $wpdb;
		$ids = array_values( array_map( 'intval', $ids ) );
		return SqlPart::of( $column . ' IN (' )->add( SqlPart::of( implode( ',', array_fill( 0, count( $ids ), '%d' ) ), $ids ) )->add( ')' );
	}
}
