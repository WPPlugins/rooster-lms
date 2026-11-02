<?php

namespace RoosterLMS\Ledger;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgDeletion;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldValues;

defined( 'ABSPATH' ) || exit;

final class UnitStats {

	public const SHARDS = 1;

	public const COURSE0_SHARDS = 8;

	public const CHUNK = 500;

	public const MOVE = 0;

	public const JOIN = 1;

	public const LEAVE = 2;

	private const FILL_PASSES = 3;

	private const COLS = array( 'members', 'assigned', 'not_started', 'in_progress', 'completed' );

	public const FILL_HOOK = 'rooster_lms_unit_stats_fill';

	public const FILL_SLICE = 20.0;

	public const NIGHTLY_BUDGET = 240.0;

	public static function apply( array $rows ): int {
		$merged = array();
		foreach ( $rows as $r ) {
			if ( (int) $r[0] <= 0 || (int) $r[1] < 0 || (int) $r[2] < 0 ) {
				continue;
			}
			$key = self::key( (int) $r[0], (int) $r[1], (int) $r[2], (int) $r[3] );
			$old = $merged[ $key ] ?? array( (int) $r[0], (int) $r[1], (int) $r[2], (int) $r[3], 0, 0, 0, 0, 0 );
			for ( $i = 4; $i <= 8; $i++ ) {
				$old[ $i ] += (int) $r[ $i ];
			}
			$merged[ $key ] = $old;
		}
		$merged = array_filter( $merged, static fn( array $r ): bool => 0 !== $r[4] || 0 !== $r[5] || 0 !== $r[6] || 0 !== $r[7] || 0 !== $r[8] );
		if ( array() === $merged ) {
			return 0;
		}
		ksort( $merged, SORT_STRING );
		global $wpdb;
		$table = Db::table( 'unit_stats' );
		$now   = Transaction::now();
		foreach ( array_chunk( array_values( $merged ), self::CHUNK ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $r ) {
				$values[] = SqlPart::of( 'SELECT %d AS o, %d AS u, %d AS c, %d AS s, %d AS m, %d AS a, %d AS ns, %d AS ip, %d AS cp', $r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[6], $r[7], $r[8] );
			}
			Db::delta(
				SqlPart::of( 'INSERT INTO %i (org_id, unit_id, course_id, shard, members, assigned, not_started, in_progress, completed, updated_at) SELECT rlus_d.o, rlus_d.u, rlus_d.c, rlus_d.s, GREATEST(0, rlus_d.m), GREATEST(0, rlus_d.a), GREATEST(0, rlus_d.ns), GREATEST(0, rlus_d.ip), GREATEST(0, rlus_d.cp), %s FROM ( ', $table, $now )->add( SqlPart::join( ' UNION ALL ', $values ) )->add( ' ) rlus_d ORDER BY rlus_d.o, rlus_d.u, rlus_d.c, rlus_d.s' . self::on_duplicate( $table, 'rlus_d.m', 'rlus_d.a', 'rlus_d.ns', 'rlus_d.ip', 'rlus_d.cp' ) )
			);
		}
		return count( $merged );
	}

	public static function people( array $deltas ): void {
		$merged = array();
		foreach ( $deltas as $d ) {
			if ( (int) $d[0] <= 0 || (int) $d[1] <= 0 || (int) $d[2] <= 0 ) {
				continue;
			}
			$key = sprintf( '%020d:%020d:%020d', (int) $d[0], (int) $d[1], (int) $d[2] );
			$old = $merged[ $key ] ?? array( (int) $d[0], (int) $d[1], (int) $d[2], 0, 0, 0, 0 );
			for ( $i = 3; $i <= 6; $i++ ) {
				$old[ $i ] += (int) $d[ $i ];
			}
			$merged[ $key ] = $old;
		}
		$merged = array_filter( $merged, static fn( array $d ): bool => 0 !== $d[3] || 0 !== $d[4] || 0 !== $d[5] || 0 !== $d[6] );
		if ( array() === $merged ) {
			return;
		}
		ksort( $merged, SORT_STRING );
		global $wpdb;
		$table = Db::table( 'unit_stats' );
		$now   = Transaction::now();
		foreach ( array_chunk( array_values( $merged ), self::CHUNK ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $d ) {
				$values[] = SqlPart::of( 'SELECT %d AS o, %d AS u, %d AS c, %d AS a, %d AS ns, %d AS ip, %d AS cp', $d[0], $d[1], $d[2], $d[3], $d[4], $d[5], $d[6] );
			}
			Db::delta(
				SqlPart::of( 'INSERT INTO %i (org_id, unit_id, course_id, shard, members, assigned, not_started, in_progress, completed, updated_at) SELECT rlus_m.org_id, COALESCE(rlus_m.location_id, 0), rlus_k.k * rlus_d.c, IF( rlus_k.k = 0, rlus_m.user_id %% %d, rlus_m.user_id %% %d ), 0, GREATEST(0, rlus_d.a), GREATEST(0, rlus_d.ns), GREATEST(0, rlus_d.ip), GREATEST(0, rlus_d.cp), %s FROM ( ', $table, self::COURSE0_SHARDS, self::SHARDS, $now )->add( SqlPart::join( ' UNION ALL ', $values ) )->add( SqlPart::of( ' ) rlus_d JOIN %i rlus_m ON rlus_m.org_id = rlus_d.o AND rlus_m.user_id = rlus_d.u AND rlus_m.left_at IS NULL JOIN ( SELECT 0 AS k UNION ALL SELECT 1 ) rlus_k ORDER BY 1, 2, 3, 4', Db::table( 'org_members' ) ) )->add( self::on_duplicate( $table, '0', 'rlus_d.a', 'rlus_d.ns', 'rlus_d.ip', 'rlus_d.cp' ) )
			);
		}
	}

	public static function person( array $org_ids, int $user_id, int $course_id, int $assigned, int $not_started, int $in_progress, int $completed ): void {
		$deltas = array();
		foreach ( $org_ids as $org_id ) {
			$deltas[] = array( (int) $org_id, $user_id, $course_id, $assigned, $not_started, $in_progress, $completed );
		}
		self::people( $deltas );
	}

	public static function track( int $org_id, array $user_ids, callable $work, int $kind = self::MOVE, bool $fresh = false ): mixed {
		$user_ids = CourseRepository::ids( $user_ids );
		if ( $org_id <= 0 || array() === $user_ids ) {
			return $work();
		}
		if ( ! Transaction::in_transaction() ) {
			return Transaction::run( static fn() => self::track( $org_id, $user_ids, $work, $kind, $fresh ) );
		}
		sort( $user_ids );
		$before = self::JOIN === $kind ? array() : self::contribution( $org_id, $user_ids );
		$result = $work();
		$after  = self::LEAVE === $kind ? array() : self::contribution( $org_id, $user_ids );
		self::apply( self::difference( $after, $before ) );
		if ( self::MOVE !== $kind && ! ( self::JOIN === $kind && $fresh ) ) {
			self::sync_fields( $org_id, $user_ids, self::JOIN === $kind );
		}
		return $result;
	}

	private static function sync_fields( int $org_id, array $user_ids, bool $joined ): void {
		if ( ! FieldValues::ready() || ! FieldValues::has_values( $org_id ) ) {
			return;
		}
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org || ! FieldSet::for_settings( $org->settings )->has_fields() ) {
			return;
		}
		foreach ( $user_ids as $user_id ) {
			FieldValues::membership_changed( $org, $user_id, $joined, $joined && \RoosterLMS\Orgs\MemberService::parks( $org_id, $user_id ) );
		}
	}

	public static function begin( int $org_id, array $user_ids ): array {
		$user_ids = CourseRepository::ids( $user_ids );
		sort( $user_ids );
		return array( $org_id, $user_ids, $org_id >= 0 && array() !== $user_ids ? self::contribution( $org_id, $user_ids ) : array() );
	}

	public static function finish( array $token ): void {
		if ( $token[0] < 0 || array() === $token[1] ) {
			return;
		}
		self::apply( self::difference( self::contribution( $token[0], $token[1] ), $token[2] ) );
	}

	public static function contribution( int $org_id, array $user_ids ): array {
		global $wpdb;
		$out = array();
		foreach ( $org_id > 0 ? array_chunk( $user_ids, self::CHUNK ) : array_map( static fn( int $u ): array => array( $u ), $user_ids ) as $chunk ) {
			$who = $org_id > 0
				? SqlPart::of( 'rlus_m.org_id = %d', $org_id )->add( SqlPart::and_in( 'rlus_m.user_id', $chunk ) )
				: SqlPart::of( 'rlus_m.user_id = %d', (int) $chunk[0] );
			$out = self::fold( Db::delta_rows( SqlPart::of( '(' )->add( self::members_sql( $who ) )->add( ' LOCK IN SHARE MODE) UNION ALL (' )->add( self::grants_sql( $who ) )->add( ' LOCK IN SHARE MODE)' ) ), $out );
		}
		return $out;
	}

	public static function move_unit( int $org_id, int $from, int $to ): int {
		if ( $org_id <= 0 || $from <= 0 || $to < 0 || $from === $to ) {
			return 0;
		}
		global $wpdb;
		$table = Db::table( 'unit_stats' );
		$rows  = Db::delta_rows( 'SELECT unit_id FROM %i WHERE org_id = %d AND unit_id IN (%d, %d) ORDER BY unit_id, course_id, shard FOR UPDATE', $table, $org_id, min( $from, $to ), max( $from, $to ) );
		$moved = count( array_filter( $rows, static fn( array $r ): bool => (int) $r['unit_id'] === $from ) );
		if ( 0 === $moved ) {
			return 0;
		}
		Db::delta(
			SqlPart::of( 'INSERT INTO %i (org_id, unit_id, course_id, shard, members, assigned, not_started, in_progress, completed, updated_at) SELECT rlus_s.org_id, %d, rlus_s.course_id, rlus_s.shard, rlus_s.members, rlus_s.assigned, rlus_s.not_started, rlus_s.in_progress, rlus_s.completed, %s FROM %i rlus_s WHERE rlus_s.org_id = %d AND rlus_s.unit_id = %d ORDER BY rlus_s.course_id, rlus_s.shard', $table, $to, Transaction::now(), $table, $org_id, $from )->add( self::on_duplicate( $table, 'VALUES(`members`)', 'VALUES(`assigned`)', 'VALUES(`not_started`)', 'VALUES(`in_progress`)', 'VALUES(`completed`)' ) )
		);
		Db::delta( 'DELETE FROM %i WHERE org_id = %d AND unit_id = %d', $table, $org_id, $from );
		return $moved;
	}

	public static function created( int $org_id ): void {
		if ( $org_id <= 0 ) {
			return;
		}
		$now = Transaction::now();
		Db::query( 'INSERT INTO %i (org_id, state, filled_at, verified_at, mismatches, updated_at) VALUES (%d, 1, %s, NULL, 0, %s) ON DUPLICATE KEY UPDATE state = 1, filled_at = VALUES(filled_at), mismatches = 0, updated_at = VALUES(updated_at)', Db::table( 'unit_stats_orgs' ), $org_id, $now, $now );
	}

	public static function unit_deleted( int $org_id, int $unit_id ): void {
		if ( $org_id <= 0 || $unit_id <= 0 ) {
			return;
		}
		Db::query( 'DELETE FROM %i WHERE org_id = %d AND unit_id = %d', Db::table( 'unit_stats' ), $org_id, $unit_id );
	}

	public static function delete_org( int $org_id, int $limit = 0 ): int {
		if ( $org_id <= 0 ) {
			return 0;
		}
		$rows = $limit > 0
			? Db::query( 'DELETE FROM %i WHERE org_id = %d LIMIT %d', Db::table( 'unit_stats' ), $org_id, $limit )
			: Db::query( 'DELETE FROM %i WHERE org_id = %d', Db::table( 'unit_stats' ), $org_id );
		if ( $limit <= 0 || $rows < $limit ) {
			$rows += Db::query( 'DELETE FROM %i WHERE org_id = %d', Db::table( 'unit_stats_orgs' ), $org_id );
		}
		return $rows;
	}

	public static function expected( int $org_id ): array {
		global $wpdb;
		$who = SqlPart::of( 'rlus_m.org_id = %d', $org_id );
		return self::fold( Db::rows( self::members_sql( $who )->add( ' UNION ALL ' )->add( self::grants_sql( $who ) )->add( ' /* consistent snapshot */' ) ) );
	}

	public static function stored( int $org_id, ?array &$zeros = null ): array {
		$out   = array();
		$zeros = array();
		foreach ( Db::rows( 'SELECT unit_id, course_id, shard, members, assigned, not_started, in_progress, completed FROM %i WHERE org_id = %d /* consistent snapshot */', Db::table( 'unit_stats' ), $org_id ) as $r ) {
			$row = array( $org_id, (int) $r['unit_id'], (int) $r['course_id'], (int) $r['shard'], (int) $r['members'], (int) $r['assigned'], (int) $r['not_started'], (int) $r['in_progress'], (int) $r['completed'] );
			if ( 0 !== $row[4] || 0 !== $row[5] || 0 !== $row[6] || 0 !== $row[7] || 0 !== $row[8] ) {
				$out[ self::key( $org_id, $row[1], $row[2], $row[3] ) ] = $row;
			} else {
				$zeros[ self::key( $org_id, $row[1], $row[2], $row[3] ) ] = $row;
			}
		}
		return $out;
	}

	public static function check( int $org_id, bool $repair ): array {
		if ( $repair && ! self::lock( $org_id ) ) {
			return array(
				'org'        => $org_id,
				'rows'       => 0,
				'mismatches' => 0,
				'repaired'   => 0,
				'units'      => array(),
				'busy'       => true,
			);
		}
		try {
			$zeros               = array();
			list( $want, $have ) = Transaction::run(
				static function () use ( $org_id, &$zeros ): array {
					return array( self::expected( $org_id ), self::stored( $org_id, $zeros ) );
				}
			);
			$diff                = self::difference( $want, $have );
			$units               = array_values( array_unique( array_map( static fn( array $r ): int => $r[1], $diff ) ) );
			sort( $units );
			$repaired = 0;
			if ( $repair && ( array() !== $diff || array() !== $zeros ) ) {
				$repaired = (int) Transaction::run(
					static function () use ( $diff, $zeros ): int {
						$n = self::apply( $diff );
						$keys = $diff + $zeros;
						ksort( $keys, SORT_STRING );
						self::prune( $keys );
						return $n;
					}
				);
			}
		} finally {
			if ( $repair ) {
				self::unlock( $org_id );
			}
		}
		return array(
			'org'        => $org_id,
			'rows'       => count( $want + $have ),
			'mismatches' => count( $diff ),
			'repaired'   => $repaired,
			'units'      => $units,
			'busy'       => false,
		);
	}

	public static function fill( int $org_id ): array {
		$first = null;
		$last  = null;
		$pass  = 0;
		while ( $pass < self::FILL_PASSES ) {
			++$pass;
			$last    = self::check( $org_id, true );
			$first ??= $last;
			if ( $last['busy'] || 0 === $last['mismatches'] ) {
				break;
			}
		}
		if ( $last['busy'] ) {
			return $first + array(
				'passes' => $pass,
				'left'   => 0,
				'filled' => false,
			);
		}
		$left = 0 === (int) $last['mismatches'] ? 0 : (int) self::check( $org_id, false )['mismatches'];
		if ( $left > 0 ) {
			error_log( sprintf( 'rooster-lms: unit stats not filled, org %d, rows still differing %d after %d passes', $org_id, $left, $pass ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, IDs and counts only (P10).
		}
		self::mark( $org_id, 0 === $left, $left );
		return $first + array(
			'passes' => $pass,
			'left'   => $left,
			'filled' => 0 === $left,
		);
	}

	public static function fill_pending( float $seconds = self::FILL_SLICE ): array {
		$until = microtime( true ) + self::budget( $seconds );
		$orgs  = array_map( 'intval', Db::col( 'SELECT o.id FROM %i o LEFT JOIN %i s ON s.org_id = o.id WHERE o.status <> %d AND COALESCE(s.state, 0) <> 1 ORDER BY ( s.verified_at IS NOT NULL ), s.verified_at, o.id /* outside-tx */', Db::table( 'orgs' ), Db::table( 'unit_stats_orgs' ), OrgStatus::DELETED->value ) );
		$out   = array(
			'filled' => 0,
			'busy'   => 0,
			'left'   => 0,
		);
		foreach ( $orgs as $i => $org_id ) {
			if ( microtime( true ) >= $until ) {
				$out['left'] = count( $orgs ) - $i;
				break;
			}
			if ( OrgDeletion::in_progress( $org_id ) ) {
				continue;
			}
			$result = self::fill( $org_id );
			if ( $result['busy'] ) {
				++$out['busy'];
				++$out['left'];
				continue;
			}
			if ( $result['filled'] ) {
				++$out['filled'];
				error_log( sprintf( 'rooster-lms: unit stats filled, org %d, rows %d, written %d, passes %d', $org_id, $result['rows'], $result['repaired'], $result['passes'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, IDs and counts only (P10).
			} else {
				++$out['left'];
			}
		}
		return $out;
	}

	public static function schedule_fill(): bool {
		if ( ! did_action( 'action_scheduler_init' ) ) {
			if ( false === has_action( 'action_scheduler_init', array( self::class, 'schedule_fill' ) ) ) {
				add_action( 'action_scheduler_init', array( self::class, 'schedule_fill' ) );
			}
			return false;
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}
		if ( 0 === self::summary( 0 )['unfilled'] || as_has_scheduled_action( self::FILL_HOOK, array(), \RoosterLMS\Jobs\Runs::GROUP ) ) {
			return false;
		}
		as_enqueue_async_action( self::FILL_HOOK, array(), \RoosterLMS\Jobs\Runs::GROUP, true );
		return true;
	}

	public static function run_fill(): array {
		$out = self::fill_pending();
		if ( $out['left'] > 0 && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::FILL_HOOK, array(), \RoosterLMS\Jobs\Runs::GROUP, true );
		}
		return $out;
	}

	public static function budget( float $cap ): float {
		$max = (int) ini_get( 'max_execution_time' );
		if ( $max <= 0 ) {
			return max( 1.0, $cap );
		}
		$start   = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		$elapsed = max( 0.0, microtime( true ) - $start );
		return max( 1.0, min( $cap, $max - $elapsed - 5.0 ) );
	}

	public static function nightly( float $seconds = self::NIGHTLY_BUDGET ): array {
		$until = microtime( true ) + self::budget( $seconds );
		$orgs  = Db::rows( 'SELECT o.id, COALESCE(s.state, 0) AS state FROM %i o LEFT JOIN %i s ON s.org_id = o.id WHERE o.status <> %d ORDER BY ( s.verified_at IS NOT NULL ), s.verified_at, o.id /* outside-tx */', Db::table( 'orgs' ), Db::table( 'unit_stats_orgs' ), OrgStatus::DELETED->value );
		$out   = array(
			'checked'              => 0,
			'filled'               => 0,
			'mismatches'           => 0,
			'orgs_with_mismatches' => array(),
			'left'                 => 0,
			'fields_repaired'      => 0,
			'field_duplicates'     => 0,
		);
		$with_fields = FieldValues::ready() && array() !== $orgs ? Services::org_repo()->get_many( array_map( static fn( array $r ): int => (int) $r['id'], $orgs ) ) : array();
		foreach ( $orgs as $i => $row ) {
			if ( microtime( true ) >= $until ) {
				$out['left'] = count( $orgs ) - $i;
				break;
			}
			$org_id = (int) $row['id'];
			if ( OrgDeletion::in_progress( $org_id ) ) {
				continue;
			}
			if ( isset( $with_fields[ $org_id ] ) && FieldSet::for_settings( $with_fields[ $org_id ]->settings )->has_fields() ) {
				list( $repaired, $dupes )  = FieldValues::nightly( $with_fields[ $org_id ] );
				$out['fields_repaired']   += $repaired;
				$out['field_duplicates']  += $dupes;
				if ( $repaired > 0 || $dupes > 0 ) {
					error_log( sprintf( 'rooster-lms: field values checked, org %d, repaired %d, duplicates %d', $org_id, $repaired, $dupes ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, IDs and counts only (P10).
				}
			}
			if ( 1 !== (int) $row['state'] ) {
				$result = self::fill( $org_id );
				if ( $result['filled'] ) {
					++$out['filled'];
					error_log( sprintf( 'rooster-lms: unit stats filled, org %d, rows %d, written %d, passes %d', $org_id, $result['rows'], $result['repaired'], $result['passes'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, IDs and counts only (P10).
				}
				continue;
			}
			$result = self::check( $org_id, true );
			if ( $result['busy'] ) {
				continue;
			}
			self::mark( $org_id, false, $result['mismatches'], false );
			++$out['checked'];
			if ( $result['mismatches'] > 0 ) {
				$out['mismatches']            += $result['mismatches'];
				$out['orgs_with_mismatches'][] = $org_id;
				error_log( sprintf( 'rooster-lms: unit stats repaired, org %d, rows %d of %d, units %s', $org_id, $result['mismatches'], $result['rows'], implode( ',', array_slice( $result['units'], 0, 20 ) ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, IDs and counts only (P10).
			}
		}
		return $out;
	}

	public static function status( int $org_id ): ?array {
		$row = Db::row( 'SELECT state, filled_at, verified_at, mismatches FROM %i WHERE org_id = %d /* outside-tx */', Db::table( 'unit_stats_orgs' ), $org_id );
		return null === $row ? null : array(
			'state'       => (int) $row['state'],
			'filled_at'   => null === $row['filled_at'] ? null : (string) $row['filled_at'],
			'verified_at' => null === $row['verified_at'] ? null : (string) $row['verified_at'],
			'mismatches'  => (int) $row['mismatches'],
		);
	}

	public static function summary( int $limit = 10 ): array {
		$unfilled   = (int) Db::value( 'SELECT COUNT(*) FROM %i o LEFT JOIN %i s ON s.org_id = o.id WHERE o.status <> %d AND COALESCE(s.state, 0) <> 1 /* outside-tx */', Db::table( 'orgs' ), Db::table( 'unit_stats_orgs' ), OrgStatus::DELETED->value );
		$mismatched = array();
		$checked    = 0;
		foreach ( Db::rows( 'SELECT org_id, mismatches FROM %i WHERE state = 1 AND verified_at IS NOT NULL ORDER BY mismatches DESC, org_id /* outside-tx */', Db::table( 'unit_stats_orgs' ) ) as $row ) {
			++$checked;
			if ( (int) $row['mismatches'] > 0 && count( $mismatched ) < $limit ) {
				$mismatched[ (int) $row['org_id'] ] = (int) $row['mismatches'];
			}
		}
		return array(
			'unfilled'   => $unfilled,
			'mismatched' => $mismatched,
			'checked'    => $checked,
		);
	}

	private static function mark( int $org_id, bool $filled, int $mismatches, bool $fill = true ): void {
		Transaction::run(
			static function () use ( $org_id, $filled, $mismatches, $fill ): void {
			$now = Transaction::now();
				if ( $fill ) {
					Db::query( "INSERT INTO %i (org_id, state, filled_at, verified_at, mismatches, updated_at) SELECT o.id, %d, NULLIF(%s, ''), %s, %d, %s FROM %i o WHERE o.id = %d AND o.status <> %d ON DUPLICATE KEY UPDATE state = VALUES(state), filled_at = COALESCE(VALUES(filled_at), filled_at), verified_at = VALUES(verified_at), mismatches = VALUES(mismatches), updated_at = VALUES(updated_at)", Db::table( 'unit_stats_orgs' ), $filled ? 1 : 0, $filled ? $now : '', $now, $mismatches, $now, Db::table( 'orgs' ), $org_id, OrgStatus::DELETED->value );
					return;
				}
				Db::query( 'UPDATE %i SET verified_at = %s, mismatches = %d, updated_at = %s WHERE org_id = %d', Db::table( 'unit_stats_orgs' ), $now, $mismatches, $now, $org_id );
			}
		);
	}

	private static function prune( array $diff ): void {
		global $wpdb;
		$table = Db::table( 'unit_stats' );
		foreach ( array_chunk( array_values( $diff ), self::CHUNK ) as $chunk ) {
			$keys = array();
			foreach ( $chunk as $r ) {
				$keys[] = SqlPart::of( '(%d, %d, %d, %d)', $r[0], $r[1], $r[2], $r[3] );
			}
			Db::delta( SqlPart::of( 'DELETE FROM %i WHERE (org_id, unit_id, course_id, shard) IN (', $table )->add( SqlPart::join( ', ', $keys ) )->add( ') AND members = 0 AND assigned = 0 AND not_started = 0 AND in_progress = 0 AND completed = 0' ) );
		}
	}

	private static function lock( int $org_id ): bool {
		return '1' === (string) Db::value( 'SELECT GET_LOCK(%s, 0)', self::lock_name( $org_id ) );
	}

	private static function unlock( int $org_id ): void {
		Db::value( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $org_id ) );
	}

	private static function lock_name( int $org_id ): string {
		global $wpdb;
		return 'rlus:' . substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix ), 0, 16 ) . ':' . $org_id;
	}

	private static function members_sql( SqlPart $who ): SqlPart {
		global $wpdb;
		return SqlPart::of( 'SELECT 0 AS rlus_part, rlus_m.org_id, COALESCE(rlus_m.location_id, 0) AS unit_id, 0 AS course_id, rlus_m.user_id %% %d AS shard, rlus_m.user_id %% %d AS shard0, COUNT(*) AS n, 0 AS ns, 0 AS ip, 0 AS cp FROM %i rlus_m WHERE ', self::COURSE0_SHARDS, self::COURSE0_SHARDS, Db::table( 'org_members' ) )->add( $who )->add( SqlPart::of( ' AND rlus_m.left_at IS NULL GROUP BY rlus_m.org_id, COALESCE(rlus_m.location_id, 0), rlus_m.user_id %% %d', self::COURSE0_SHARDS ) );
	}

	private static function grants_sql( SqlPart $who ): SqlPart {
		global $wpdb;
		return SqlPart::of( 'SELECT 1, rlus_m.org_id, COALESCE(rlus_m.location_id, 0), rlus_g.course_id, rlus_m.user_id %% %d, rlus_m.user_id %% %d, COUNT(*), COALESCE(SUM(rlus_p.status = 0), 0), COALESCE(SUM(rlus_p.status = 1), 0), COALESCE(SUM(rlus_p.status = 2), 0) FROM %i rlus_m JOIN %i rlus_g ON rlus_g.org_id = rlus_m.org_id AND rlus_g.user_id = rlus_m.user_id AND rlus_g.revoked_at IS NULL JOIN %i rlus_e ON rlus_e.user_id = rlus_g.user_id AND rlus_e.course_id = rlus_g.course_id JOIN %i rlus_p ON rlus_p.user_id = rlus_g.user_id AND rlus_p.course_id = rlus_g.course_id AND rlus_p.cycle = rlus_e.cycle WHERE ', self::SHARDS, self::COURSE0_SHARDS, Db::table( 'org_members' ), Db::table( 'grants' ), Db::table( 'enrolments' ), Db::table( 'progress' ) )->add( $who )->add( SqlPart::of( ' AND rlus_m.left_at IS NULL GROUP BY rlus_m.org_id, COALESCE(rlus_m.location_id, 0), rlus_g.course_id, rlus_m.user_id %% %d, rlus_m.user_id %% %d', self::SHARDS, self::COURSE0_SHARDS ) );
	}

	private static function fold( array $rows, array $out = array() ): array {
		$add = static function ( int $org, int $unit, int $course, int $shard, array $v ) use ( &$out ): void {
			$key = self::key( $org, $unit, $course, $shard );
			$old = $out[ $key ] ?? array( $org, $unit, $course, $shard, 0, 0, 0, 0, 0 );
			for ( $i = 0; $i < 5; $i++ ) {
				$old[ 4 + $i ] += $v[ $i ];
			}
			$out[ $key ] = $old;
		};
		foreach ( $rows as $r ) {
			$org   = (int) $r['org_id'];
			$unit  = (int) $r['unit_id'];
			$shard = (int) $r['shard'];
			if ( 0 === (int) $r['rlus_part'] ) {
				$add( $org, $unit, 0, $shard, array( (int) $r['n'], 0, 0, 0, 0 ) );
				continue;
			}
			$v = array( 0, (int) $r['n'], (int) $r['ns'], (int) $r['ip'], (int) $r['cp'] );
			$add( $org, $unit, (int) $r['course_id'], $shard, $v );
			$add( $org, $unit, 0, (int) $r['shard0'], $v );
		}
		return $out;
	}

	private static function difference( array $a, array $b ): array {
		$out = array();
		foreach ( $a + $b as $key => $base ) {
			$row  = array( $base[0], $base[1], $base[2], $base[3], 0, 0, 0, 0, 0 );
			$zero = true;
			for ( $i = 4; $i <= 8; $i++ ) {
				$row[ $i ] = (int) ( $a[ $key ][ $i ] ?? 0 ) - (int) ( $b[ $key ][ $i ] ?? 0 );
				$zero      = $zero && 0 === $row[ $i ];
			}
			if ( ! $zero ) {
				$out[ $key ] = $row;
			}
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	private static function on_duplicate( string $table, string $m, string $a, string $ns, string $ip, string $cp ): string {
		$set = array();
		foreach ( array_combine( self::COLS, array( $m, $a, $ns, $ip, $cp ) ) as $col => $delta ) {
			$set[] = '0' === $delta ? null : "`{$col}` = GREATEST(0, CAST(`{$table}`.`{$col}` AS SIGNED) + {$delta})";
		}
		return ' ON DUPLICATE KEY UPDATE ' . implode( ', ', array_filter( $set ) ) . ', `updated_at` = VALUES(`updated_at`)';
	}

	private static function key( int $org, int $unit, int $course, int $shard ): string {
		return sprintf( '%020d:%020d:%020d:%03d', $org, $unit, $course, $shard );
	}
}
