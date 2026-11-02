<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class SteeringResolver {

	public function org_for( int $user_id, int $course_id, int $cycle = 0 ): int {
		return $this->resolve( $user_id, $course_id, $cycle, false );
	}

	public function org_for_locked( int $user_id, int $course_id, int $cycle = 0 ): int {
		return $this->resolve( $user_id, $course_id, $cycle, true );
	}

	private function resolve( int $user_id, int $course_id, int $cycle, bool $locked ): int {
		if ( $user_id <= 0 || $course_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		$cycle_sql = $cycle > 0
			? SqlPart::of( '%d', $cycle )
			: SqlPart::of( '( SELECT rlse.cycle FROM %i rlse WHERE rlse.user_id = rlsq.user_id AND rlse.course_id = rlsq.course_id )', Db::table( 'enrolments' ) );
		$rows   = Db::rows(
			SqlPart::of(
				'SELECT rlsp.steer_org_id, rlsg.id AS grant_id, rlsg.org_id, rlso.status AS org_status, rlsm.user_id AS member
				FROM ( SELECT %d AS user_id, %d AS course_id ) rlsq
				LEFT JOIN %i rlsp ON rlsp.user_id = rlsq.user_id AND rlsp.course_id = rlsq.course_id AND rlsp.cycle = ',
				$user_id,
				$course_id,
				Db::table( 'progress' )
			)->add( $cycle_sql )->add( SqlPart::of(
				'
				LEFT JOIN %i rlsg ON rlsg.user_id = rlsq.user_id AND rlsg.course_id = rlsq.course_id AND rlsg.revoked_at IS NULL
				LEFT JOIN %i rlso ON rlso.id = rlsg.org_id
				LEFT JOIN %i rlsm ON rlsm.org_id = rlsg.org_id AND rlsm.user_id = rlsg.user_id AND rlsm.left_at IS NULL
				ORDER BY rlsg.id',
				Db::table( 'grants' ),
				Db::table( 'orgs' ),
				Db::table( 'org_members' )
			) )->add( ( $locked ? ' LOCK IN SHARE MODE' : '' ) )
		);
		$pin    = null;
		$grants = array();
		foreach ( $rows as $row ) {
			if ( null !== $row['steer_org_id'] ) {
				$pin = (int) $row['steer_org_id'];
			}
			if ( null !== $row['grant_id'] ) {
				$grants[] = self::grant_fact( $row );
			}
		}
		return self::decide( $pin, $grants );
	}

	public static function steer_sql( string $progress_alias, string|SqlPart $user_col, string|SqlPart $course_col ): SqlPart {
		global $wpdb;
		$p      = $progress_alias;
		$active = OrgStatus::ACTIVE->value;
		return SqlPart::of( 'CASE WHEN ' . $p . '.steer_org_id IS NOT NULL AND (' . ' ( ' . $p . '.steer_org_id = 0 AND EXISTS ( SELECT 1 FROM ' )->add( SqlPart::of( '%i', Db::table( 'grants' ) ) )->add( ' rlsg0 WHERE rlsg0.org_id = 0 AND rlsg0.user_id = ' )->add( $user_col )->add( ' AND rlsg0.course_id = ' )->add( $course_col )->add( ' AND rlsg0.revoked_at IS NULL ) )' . ' OR ( ' . $p . '.steer_org_id > 0 AND EXISTS ( SELECT 1 FROM ' )->add( SqlPart::of( '%i', Db::table( 'orgs' ) ) )->add( ' rlso1' . ' JOIN ' )->add( SqlPart::of( '%i', Db::table( 'org_members' ) ) )->add( ' rlsm1 ON rlsm1.org_id = rlso1.id AND rlsm1.user_id = ' )->add( $user_col )->add( ' AND rlsm1.left_at IS NULL' . ' JOIN ' )->add( SqlPart::of( '%i', Db::table( 'grants' ) ) )->add( ' rlsg1 ON rlsg1.org_id = rlso1.id AND rlsg1.user_id = ' )->add( $user_col )->add( ' AND rlsg1.course_id = ' )->add( $course_col )->add( ' AND rlsg1.revoked_at IS NULL' . ' WHERE rlso1.id = ' . $p . '.steer_org_id AND rlso1.status = ' . $active . ' ) ) )' . ' THEN ' . $p . '.steer_org_id' . ' ELSE COALESCE( ( SELECT rlsg3.org_id FROM ' )->add( SqlPart::of( '%i', Db::table( 'grants' ) ) )->add( ' rlsg3' . ' LEFT JOIN ' )->add( SqlPart::of( '%i', Db::table( 'orgs' ) ) )->add( ' rlso3 ON rlso3.id = rlsg3.org_id' . ' LEFT JOIN ' )->add( SqlPart::of( '%i', Db::table( 'org_members' ) ) )->add( ' rlsm3 ON rlsm3.org_id = rlsg3.org_id AND rlsm3.user_id = rlsg3.user_id AND rlsm3.left_at IS NULL' . ' WHERE rlsg3.user_id = ' )->add( $user_col )->add( ' AND rlsg3.course_id = ' )->add( $course_col )->add( ' AND rlsg3.revoked_at IS NULL' . ' AND ( rlsg3.org_id = 0 OR ( rlso3.status = ' . $active . ' AND rlsm3.user_id IS NOT NULL ) )' . ' ORDER BY rlsg3.id LIMIT 1 ), 0 )' . ' END' );
	}

	public static function multi_member_sql( string|SqlPart $user_col, string $org_expr ): SqlPart {
		global $wpdb;
		return SqlPart::of( 'EXISTS ( SELECT 1 FROM ' )->add( SqlPart::of( '%i', Db::table( 'org_members' ) ) )->add( ' rlso2 WHERE rlso2.user_id = ' )->add( $user_col )->add( ' AND rlso2.org_id <> ' . $org_expr . ' AND rlso2.left_at IS NULL )' );
	}

	public function orgs_for( int $user_id, array $course_ids ): array {
		$course_ids = \RoosterLMS\Content\CourseRepository::ids( $course_ids );
		$out        = array_fill_keys( $course_ids, 0 );
		if ( $user_id <= 0 || array() === $course_ids ) {
			return $out;
		}
		$pins   = array();
		$grants = array();
		foreach ( Db::rows(

				'SELECT rlsg.course_id, rlsp.steer_org_id, rlsg.id AS grant_id, rlsg.org_id, rlso.status AS org_status, rlsm.user_id AS member
				FROM %i rlsg
				LEFT JOIN %i rlse ON rlse.user_id = rlsg.user_id AND rlse.course_id = rlsg.course_id
				LEFT JOIN %i rlsp ON rlsp.user_id = rlse.user_id AND rlsp.course_id = rlse.course_id AND rlsp.cycle = rlse.cycle
				LEFT JOIN %i rlso ON rlso.id = rlsg.org_id
				LEFT JOIN %i rlsm ON rlsm.org_id = rlsg.org_id AND rlsm.user_id = rlsg.user_id AND rlsm.left_at IS NULL
				WHERE rlsg.user_id = %d AND rlsg.revoked_at IS NULL AND rlsg.course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ')
				ORDER BY rlsg.course_id, rlsg.id',
				array_merge( array( Db::table( 'grants' ), Db::table( 'enrolments' ), Db::table( 'progress' ), Db::table( 'orgs' ), Db::table( 'org_members' ), $user_id ), $course_ids )

		) as $row ) {
			$course = (int) $row['course_id'];
			if ( null !== $row['steer_org_id'] ) {
				$pins[ $course ] = (int) $row['steer_org_id'];
			}
			$grants[ $course ][] = self::grant_fact( $row );
		}
		foreach ( $grants as $course => $list ) {
			$out[ $course ] = self::decide( $pins[ $course ] ?? null, $list );
		}
		return $out;
	}

	public static function decide( ?int $pin, array $grants ): int {
		if ( null !== $pin ) {
			foreach ( $grants as $grant ) {
				if ( $grant['org'] === $pin && $grant['eligible'] ) {
					return $pin;
				}
			}
		}
		foreach ( $grants as $grant ) {
			if ( $grant['eligible'] ) {
				return $grant['org'];
			}
		}
		return 0;
	}

	private static function grant_fact( array $row ): array {
		$org = (int) $row['org_id'];
		return array(
			'org'      => $org,
			'eligible' => 0 === $org || ( OrgStatus::ACTIVE->value === (int) $row['org_status'] && null !== $row['member'] ),
		);
	}

	public function handover_locked( int $user_id, int $org_id, Actor $actor, ?array $course_ids = null ): void {
		if ( $user_id <= 0 || $org_id < 0 || ( null === $course_ids && 0 === $org_id ) ) {
			return;
		}
		if ( count( Db::col( 'SELECT org_id FROM %i WHERE user_id = %d AND left_at IS NULL LOCK IN SHARE MODE', Db::table( 'org_members' ), $user_id ) ) < 2 ) {
			return;
		}
		if ( null === $course_ids ) {
			$course_ids = Db::col( 'SELECT course_id FROM %i WHERE org_id = %d AND user_id = %d AND revoked_at IS NULL ORDER BY course_id LOCK IN SHARE MODE', Db::table( 'grants' ), $org_id, $user_id );
		}
		$course_ids = \RoosterLMS\Content\CourseRepository::ids( $course_ids );
		if ( array() === $course_ids ) {
			return;
		}
		sort( $course_ids );
		$open = array();
		foreach ( Db::rows( 'SELECT p.course_id, p.cycle, p.status, p.steer_org_id FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle WHERE e.user_id = %d AND e.course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY e.course_id FOR UPDATE', array_merge( array( Db::table( 'enrolments' ), Db::table( 'progress' ), $user_id ), $course_ids ) ) as $row ) {
			if ( \RoosterLMS\Progress\ProgressStatus::COMPLETED->value !== (int) $row['status'] ) {
				$open[ (int) $row['course_id'] ] = array( (int) $row['cycle'], null === $row['steer_org_id'] ? null : (int) $row['steer_org_id'] );
			}
		}
		if ( array() === $open ) {
			return;
		}
		$grants = array();
		foreach ( Db::rows( 'SELECT g.id AS grant_id, g.org_id, g.course_id, o.status AS org_status, m.user_id AS member FROM %i g LEFT JOIN %i o ON o.id = g.org_id LEFT JOIN %i m ON m.org_id = g.org_id AND m.user_id = g.user_id AND m.left_at IS NULL WHERE g.user_id = %d AND g.revoked_at IS NULL AND g.course_id IN (' . implode( ',', array_fill( 0, count( $open ), '%d' ) ) . ') ORDER BY g.course_id, g.id LOCK IN SHARE MODE', array_merge( array( Db::table( 'grants' ), Db::table( 'orgs' ), Db::table( 'org_members' ), $user_id ), array_keys( $open ) ) ) as $row ) {
			$grants[ (int) $row['course_id'] ][] = self::grant_fact( $row );
		}
		$events  = array();
		$changed = array();
		foreach ( $open as $course_id => $cycle ) {
			list( $number, $pin ) = $cycle;
			$facts                = $grants[ $course_id ] ?? array();
			$from                 = self::decide( $pin, $facts );
			if ( $from !== $org_id ) {
				continue;
			}
			$left = array_values( array_filter( $facts, static fn( array $g ): bool => $g['org'] !== $org_id ) );
			$to   = array() === $left ? null : self::decide( null, $left );
			if ( null === $to ) {
				Db::query( 'UPDATE %i SET steer_org_id = NULL WHERE user_id = %d AND course_id = %d AND cycle = %d', Db::table( 'progress' ), $user_id, $course_id, $number );
			} else {
				Db::query( 'UPDATE %i SET steer_org_id = %d WHERE user_id = %d AND course_id = %d AND cycle = %d', Db::table( 'progress' ), $to, $user_id, $course_id, $number );
			}
			if ( $org_id > 0 ) {
				OfferingService::withdraw_cycle_locked( $org_id, $user_id, $course_id, $number );
			}
			$events[]  = new Event( Verb::STEERING_CHANGED, $actor, $user_id, $course_id, 0, $to ?? 0, $number, (float) $from, $course_id );
			$changed[] = array( $course_id, $number, $from, $to ?? 0 );
		}
		if ( array() === $changed ) {
			return;
		}
		( new EventWriter() )->record( ...$events );
		Services::programme_gate()->forget( $user_id );
		Services::progress_repo()->forget( $user_id );
		Services::gate()->forget();
		Services::policy_resolver()->forget();
		Services::progress()->refresh_denominators( $user_id, array_map( static fn( array $c ): int => $c[0], $changed ), $actor );
		Transaction::after_commit(
			static function () use ( $user_id, $changed ): void {
				foreach ( $changed as $c ) {
					do_action( 'rooster_lms_steering_changed', $user_id, $c[0], $c[1], $c[2], $c[3] );
				}
			}
		);
	}
}
