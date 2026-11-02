<?php

namespace RoosterLMS\Account;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\MemberRole;

defined( 'ABSPATH' ) || exit;

final class StaffSummary {

	public static function org_status( ?array $org_ids ): array {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT org_id, SUM(assigned) AS assigned, SUM(not_started) AS not_started, SUM(in_progress) AS in_progress, SUM(completed) AS completed FROM %i', Db::table( 'org_course_stats' ) );
		if ( null !== $org_ids ) {
			$org_ids = CourseRepository::ids( $org_ids );
			if ( array() === $org_ids ) {
				return array();
			}
			$sql = $sql->add( SqlPart::of( ' WHERE org_id IN (' . implode( ',', array_fill( 0, count( $org_ids ), '%d' ) ) . ')', $org_ids ) );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( ' GROUP BY org_id' ) ) as $row ) {
			$out[ (int) $row['org_id'] ] = array(
				'assigned'    => (int) $row['assigned'],
				'not_started' => (int) $row['not_started'],
				'in_progress' => (int) $row['in_progress'],
				'completed'   => (int) $row['completed'],
			);
		}
		return $out;
	}

	public static function org_members( ?array $org_ids ): array {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT org_id, COUNT(*) AS members, SUM(CASE WHEN ( roles & %d ) <> 0 THEN 1 ELSE 0 END) AS learners FROM %i WHERE left_at IS NULL', MemberRole::LEARNER->value, Db::table( 'org_members' ) );
		if ( null !== $org_ids ) {
			$org_ids = CourseRepository::ids( $org_ids );
			if ( array() === $org_ids ) {
				return array();
			}
			$sql = $sql->add( SqlPart::of( ' AND org_id IN (' . implode( ',', array_fill( 0, count( $org_ids ), '%d' ) ) . ')', $org_ids ) );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( ' GROUP BY org_id ORDER BY members DESC, org_id' ) ) as $row ) {
			$out[ (int) $row['org_id'] ] = array(
				'members'  => (int) $row['members'],
				'learners' => (int) $row['learners'],
			);
		}
		return $out;
	}

	public static function course_status( array $course_ids ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		if ( array() === $course_ids ) {
			return array();
		}
		$out = array_fill_keys(
			$course_ids,
			array(
				'learners'    => 0,
				'in_progress' => 0,
				'completions' => 0,
			)
		);
		foreach ( Db::rows( 'SELECT course_id, learners, in_progress, completions FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'course_stats' ) ), $course_ids ) ) as $row ) {
			$out[ (int) $row['course_id'] ] = array(
				'learners'    => (int) $row['learners'],
				'in_progress' => (int) $row['in_progress'],
				'completions' => (int) $row['completions'],
			);
		}
		return $out;
	}

	public static function completions( ?array $org_ids, ?array $course_ids, AnalyticsWindow $window ): int {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT COUNT(*) FROM %i e', Db::table( 'events' ) );
		if ( null !== $org_ids ) {
			$org_ids = CourseRepository::ids( $org_ids );
			if ( array() === $org_ids ) {
				return 0;
			}
			list( $on, $off ) = self::split_multi_org( $org_ids );
			$sql = $sql->add( SqlPart::of( ' WHERE e.course_id IN ( SELECT s.course_id FROM %i s WHERE s.org_id IN (' . implode( ',', array_fill( 0, count( $org_ids ), '%d' ) ) . ') )', array_merge( array( Db::table( 'org_course_stats' ) ), $org_ids ) ) );
			if ( array() === $on ) {
				$sql = $sql->add( SqlPart::of( ' AND e.verb = %d AND EXISTS ( SELECT 1 FROM %i m WHERE m.user_id = e.user_id AND m.left_at IS NULL AND m.org_id IN (' . implode( ',', array_fill( 0, count( $org_ids ), '%d' ) ) . ') )', array_merge( array( Verb::COMPLETED->value, Db::table( 'org_members' ) ), $org_ids ) ) );
			} else {
				$sides = array();
				if ( array() !== $off ) {
					$sides[] = SqlPart::of( 'EXISTS ( SELECT 1 FROM %i m WHERE m.user_id = e.user_id AND m.left_at IS NULL AND m.org_id IN (' . implode( ',', array_fill( 0, count( $off ), '%d' ) ) . ') )', array_merge( array( Db::table( 'org_members' ) ), $off ) );
				}
				$sides[] = SqlPart::of( 'EXISTS ( SELECT 1 FROM %i rlb2m JOIN %i rlb2g ON rlb2g.org_id = rlb2m.org_id AND rlb2g.user_id = rlb2m.user_id AND rlb2g.course_id = e.course_id AND rlb2g.revoked_at IS NULL WHERE rlb2m.user_id = e.user_id AND rlb2m.left_at IS NULL AND rlb2m.org_id IN (' . implode( ',', array_fill( 0, count( $on ), '%d' ) ) . ') )', array_merge( array( Db::table( 'org_members' ), Db::table( 'grants' ) ), $on ) );
				$sql = $sql->add( SqlPart::of( ' AND e.verb = %d AND ', Verb::COMPLETED->value )->add( 1 === count( $sides ) ? $sides[0] : SqlPart::of( '( ' )->add( SqlPart::join( ' OR ', $sides ) )->add( ' )' ) ) );
			}
		} else {
			$sql = $sql->add( SqlPart::of( ' WHERE e.verb = %d', Verb::COMPLETED->value ) );
		}
		if ( null !== $course_ids ) {
			$course_ids = CourseRepository::ids( $course_ids );
			if ( array() === $course_ids ) {
				return 0;
			}
			$sql = $sql->add( SqlPart::of( ' AND e.course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ')', $course_ids ) );
		}
		return (int) Db::value( $sql->add( SqlPart::of( ' AND e.occurred_at >= %s AND e.occurred_at < %s', $window->start_utc(), $window->end_utc() ) ) );
	}

	private static function split_multi_org( array $org_ids ): array {
		$scope = \RoosterLMS\Orgs\OrgScope::for_user( get_current_user_id() );
		$on    = array();
		$off   = array();
		foreach ( $org_ids as $org_id ) {
			if ( $scope->multi_org( (int) $org_id ) ) {
				$on[] = (int) $org_id;
			} else {
				$off[] = (int) $org_id;
			}
		}
		return array( $on, $off );
	}
}
