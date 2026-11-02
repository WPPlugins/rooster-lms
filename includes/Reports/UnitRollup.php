<?php

namespace RoosterLMS\Reports;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\UnitStats;

defined( 'ABSPATH' ) || exit;

final class UnitRollup {

	private const SUMS = 'COALESCE(SUM(rlur_s.members), 0) AS members, COALESCE(SUM(rlur_s.assigned), 0) AS assigned, COALESCE(SUM(rlur_s.not_started), 0) AS not_started, COALESCE(SUM(rlur_s.in_progress), 0) AS in_progress, COALESCE(SUM(rlur_s.completed), 0) AS completed';

	public static function ready( int $org_id ): bool {
		$status = $org_id > 0 ? UnitStats::status( $org_id ) : null;
		return null !== $status && 1 === $status['state'];
	}

	public static function roots( int $org_id, ?array $scope ): array {
		if ( null !== $scope ) {
			return CourseRepository::ids( $scope );
		}
		$root = Services::org_unit_repo()->root( $org_id )?->id;
		return null === $root ? array() : array( (int) $root );
	}

	public static function members( int $org_id, array $roots, ?bool $multi_unit = null ): ?int {
		$roots = CourseRepository::ids( $roots );
		if ( $org_id <= 0 ) {
			return null;
		}
		if ( array() === $roots ) {
			return 0;
		}
		$read = self::read( $org_id, $roots, array(), 'members', $multi_unit );
		if ( null === $read ) {
			return null;
		}
		return ( $read[0][0]['members'] ?? 0 ) + ( $read[1][0]['members'] ?? 0 );
	}

	public static function totals( int $org_id, array $roots, array $course_ids = array(), ?bool $multi_unit = null ): ?ReportCounts {
		$roots = CourseRepository::ids( $roots );
		if ( $org_id <= 0 ) {
			return null;
		}
		if ( array() === $roots ) {
			return new ReportCounts( 0, 0, 0, 0 );
		}
		$read = self::read( $org_id, $roots, CourseRepository::ids( $course_ids ), 'scope', $multi_unit );
		if ( null === $read ) {
			return null;
		}
		$row  = $read[0][0] ?? self::ZERO;
		$live = $read[1][0] ?? self::ZERO;
		return new ReportCounts(
			$row['assigned'] + $live['assigned'],
			$row['not_started'] + $live['not_started'],
			$row['in_progress'] + $live['in_progress'],
			$row['completed'] + $live['completed']
		);
	}

	public static function per_course( int $org_id, array $roots, array $course_ids = array(), ?bool $multi_unit = null ): ?array {
		$roots = CourseRepository::ids( $roots );
		if ( $org_id <= 0 ) {
			return null;
		}
		if ( array() === $roots ) {
			return array();
		}
		$read = self::read( $org_id, $roots, CourseRepository::ids( $course_ids ), 'course', $multi_unit );
		if ( null === $read ) {
			return null;
		}
		$out = array();
		foreach ( $read[0] + array_fill_keys( array_keys( $read[1] ), self::ZERO ) as $course => $have ) {
			$add            = $read[1][ $course ] ?? self::ZERO;
			$out[ $course ] = array(
				'assigned'    => $have['assigned'] + $add['assigned'],
				'not_started' => $have['not_started'] + $add['not_started'],
				'in_progress' => $have['in_progress'] + $add['in_progress'],
				'completed'   => $have['completed'] + $add['completed'],
			);
		}
		ksort( $out );
		return array_filter( $out, static fn( array $f ): bool => $f['assigned'] > 0 );
	}

	public static function per_unit( int $org_id, array $unit_ids, array $course_ids = array(), ?bool $multi_unit = null ): ?array {
		$units = CourseRepository::ids( $unit_ids );
		if ( $org_id <= 0 ) {
			return null;
		}
		if ( array() === $units ) {
			return array();
		}
		global $wpdb;
		$courses = CourseRepository::ids( $course_ids );
		$in      = implode( ',', $units );
		$course  = array() === $courses ? SqlPart::of( ' AND rlur_s.course_id = 0' ) : SqlPart::of( ' AND rlur_s.course_id > 0' )->add( SqlPart::and_in( 'rlur_s.course_id', $courses ) );
		$sums    = array() === $courses ? self::SUMS : self::sums_without_members();
		$sql  = self::meta_sql( $org_id );
		$sql = $sql->add( SqlPart::of( ' UNION ALL SELECT 0, rlur_p.ancestor_id, ' . $sums )->add( SqlPart::of( ' FROM %i rlur_p JOIN %i rlur_s ON rlur_s.org_id = %d AND rlur_s.unit_id = rlur_p.descendant_id', Db::table( 'org_unit_paths' ), Db::table( 'unit_stats' ), $org_id ) )->add( $course )->add( ' WHERE rlur_p.ancestor_id IN (' . $in . ') GROUP BY rlur_p.ancestor_id' ) );
		$sql = $sql->add( SqlPart::of( ' UNION ALL SELECT 0, rlur_r.id, ' . $sums )->add( SqlPart::of( ' FROM %i rlur_r JOIN %i rlur_s ON rlur_s.org_id = rlur_r.org_id AND rlur_s.unit_id = 0', Db::table( 'org_units' ), Db::table( 'unit_stats' ) ) )->add( $course )->add( SqlPart::of( ' WHERE rlur_r.org_id = %d AND rlur_r.root_slot = 1 AND rlur_r.id IN (', $org_id ) )->add( $in . ') GROUP BY rlur_r.id' ) );
		if ( array() !== $courses ) {
			$sql = $sql->add( SqlPart::of( ' UNION ALL SELECT 0, rlur_p.ancestor_id, COALESCE(SUM(rlur_s.members), 0), 0, 0, 0, 0' )->add( SqlPart::of( ' FROM %i rlur_p JOIN %i rlur_s ON rlur_s.org_id = %d AND rlur_s.unit_id = rlur_p.descendant_id AND rlur_s.course_id = 0', Db::table( 'org_unit_paths' ), Db::table( 'unit_stats' ), $org_id ) )->add( ' WHERE rlur_p.ancestor_id IN (' . $in . ') GROUP BY rlur_p.ancestor_id' ) );
			$sql = $sql->add( SqlPart::of( ' UNION ALL SELECT 0, rlur_r.id, COALESCE(SUM(rlur_s.members), 0), 0, 0, 0, 0' )->add( SqlPart::of( ' FROM %i rlur_r JOIN %i rlur_s ON rlur_s.org_id = rlur_r.org_id AND rlur_s.unit_id = 0 AND rlur_s.course_id = 0 WHERE rlur_r.org_id = %d AND rlur_r.root_slot = 1 AND rlur_r.id IN (', Db::table( 'org_units' ), Db::table( 'unit_stats' ), $org_id ) )->add( $in . ') GROUP BY rlur_r.id' ) );
		}
		if ( $multi_unit ?? self::multi_unit( $org_id ) ) {
			$sql = $sql->add( SqlPart::of( ' UNION ALL ' )->add( self::extras_sql( $org_id, $units, $courses, 'unit' ) ) );
		}
		$parts = self::parts( Db::rows( $sql ) );
		if ( null === $parts ) {
			return null;
		}
		$zero = array( 'members' => 0 ) + self::ZERO;
		$out  = array_fill_keys( $units, $zero );
		foreach ( array( 0, 1 ) as $kind ) {
			foreach ( $parts[ $kind ] as $unit => $add ) {
				if ( isset( $out[ $unit ] ) ) {
					foreach ( $zero as $col => $unused ) {
						$out[ $unit ][ $col ] += $add[ $col ];
					}
				}
			}
		}
		return $out;
	}

	public static function org_members( int $org_id ): ?int {
		$sums = self::org_sums( $org_id );
		return null === $sums ? null : $sums['members'];
	}

	public static function org_sums( int $org_id ): ?array {
		if ( $org_id <= 0 ) {
			return null;
		}
		global $wpdb;
		$parts = self::parts( Db::rows( self::meta_sql( $org_id )->add( SqlPart::of( ' UNION ALL SELECT 0, 0, COALESCE(SUM(rlur_s.members), 0), COALESCE(SUM(rlur_s.assigned), 0), 0, 0, 0 FROM %i rlur_s WHERE rlur_s.org_id = %d AND rlur_s.course_id = 0', Db::table( 'unit_stats' ), $org_id ) ) ) );
		return null === $parts ? null : array(
			'members'  => (int) ( $parts[0][0]['members'] ?? 0 ),
			'assigned' => (int) ( $parts[0][0]['assigned'] ?? 0 ),
		);
	}

	public static function stored_assigned_sql( int $org_id ): SqlPart {
		global $wpdb;
		return SqlPart::of( ' ( SELECT IF( rlos.state = 1, ( SELECT COALESCE(SUM(rlus.assigned), 0) FROM %i rlus WHERE rlus.org_id = rlos.org_id AND rlus.course_id = 0 ), -1 ) FROM %i rlos WHERE rlos.org_id = %d )', Db::table( 'unit_stats' ), Db::table( 'unit_stats_orgs' ), $org_id );
	}

	public static function primaries_sql( int $org_id ): array {
		global $wpdb;
		return array(
			'stored' => SqlPart::of( 'SELECT 1 AS rl_kind, rlur_s.unit_id AS rl_unit, SUM(rlur_s.members) AS n FROM %i rlur_s WHERE rlur_s.org_id = %d AND rlur_s.course_id = 0 AND EXISTS ( SELECT 1 FROM %i rlur_f WHERE rlur_f.org_id = %d AND rlur_f.state = 1 ) GROUP BY rlur_s.unit_id UNION ALL ', Db::table( 'unit_stats' ), $org_id, Db::table( 'unit_stats_orgs' ), $org_id ),
			'guard'  => SqlPart::of( ' AND NOT EXISTS ( SELECT 1 FROM %i rlur_n WHERE rlur_n.org_id = %d AND rlur_n.state = 1 )', Db::table( 'unit_stats_orgs' ), $org_id ),
		);
	}

	public static function unit_primaries_sql( int $org_id, ?array $scope ): array {
		global $wpdb;
		$where = null === $scope ? SqlPart::of( '' ) : SqlPart::of( ' AND rlur_s.unit_id > 0' )->add( \RoosterLMS\Orgs\OrgUnitRepository::subtree_where( 'rlur_s.unit_id', $scope ) );
		return array(
			'stored' => SqlPart::of( 'SELECT rlur_s.unit_id AS rl_unit, SUM(rlur_s.members) AS n FROM %i rlur_s WHERE rlur_s.org_id = %d AND rlur_s.course_id = 0', Db::table( 'unit_stats' ), $org_id )->add( $where )->add( SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i rlur_f WHERE rlur_f.org_id = %d AND rlur_f.state = 1 ) GROUP BY rlur_s.unit_id UNION ALL ', Db::table( 'unit_stats_orgs' ), $org_id ) ),
			'guard'  => self::primaries_sql( $org_id )['guard'],
		);
	}

	public static function primaries( int $org_id ): ?array {
		if ( $org_id <= 0 ) {
			return null;
		}
		global $wpdb;
		$parts = self::parts( Db::rows( self::meta_sql( $org_id )->add( SqlPart::of( ' UNION ALL SELECT 0, rlur_s.unit_id, COALESCE(SUM(rlur_s.members), 0), 0, 0, 0, 0 FROM %i rlur_s WHERE rlur_s.org_id = %d AND rlur_s.course_id = 0 GROUP BY rlur_s.unit_id', Db::table( 'unit_stats' ), $org_id ) ) ) );
		if ( null === $parts ) {
			return null;
		}
		$out = array();
		foreach ( $parts[0] as $unit => $row ) {
			if ( $row['members'] > 0 ) {
				$out[ (int) $unit ] = (int) $row['members'];
			}
		}
		return $out;
	}

	private const ZERO = array(
		'members'     => 0,
		'assigned'    => 0,
		'not_started' => 0,
		'in_progress' => 0,
		'completed'   => 0,
	);

	private static function read( int $org_id, array $roots, array $courses, string $mode, ?bool $multi_unit ): ?array {
		global $wpdb;
		$per_course = 'course' === $mode;
		$sql        = self::meta_sql( $org_id )->add( ' UNION ALL SELECT 0, ' . ( $per_course ? 'rlur_s.course_id' : '0' ) . ', ' . self::SUMS . ' FROM' )->add( self::closure( $org_id, $roots ) )->add( SqlPart::of( ' JOIN %i rlur_s ON rlur_s.org_id = %d AND rlur_s.unit_id = rlur_u.unit_id', Db::table( 'unit_stats' ), $org_id ) )->add( array() === $courses && ! $per_course ? SqlPart::of( ' AND rlur_s.course_id = 0' ) : SqlPart::of( ' AND rlur_s.course_id > 0' )->add( SqlPart::and_in( 'rlur_s.course_id', $courses ) ) )->add( ( $per_course ? ' GROUP BY rlur_s.course_id' : '' ) );
		if ( $multi_unit ?? self::multi_unit( $org_id ) ) {
			$sql = $sql->add( SqlPart::of( ' UNION ALL ' )->add( self::extras_sql( $org_id, $roots, $courses, $mode ) ) );
		}
		return self::parts( Db::rows( $sql ) );
	}

	private static function meta_sql( int $org_id ): SqlPart {
		global $wpdb;
		return SqlPart::of( 'SELECT 2 AS rlur_x, rlur_o.state AS rlur_key, 0 AS members, 0 AS assigned, 0 AS not_started, 0 AS in_progress, 0 AS completed FROM %i rlur_o WHERE rlur_o.org_id = %d', Db::table( 'unit_stats_orgs' ), $org_id );
	}

	private static function parts( array $rows ): ?array {
		$state = null;
		$out   = array(
			0 => array(),
			1 => array(),
		);
		foreach ( $rows as $row ) {
			$kind = (int) $row['rlur_x'];
			if ( 2 === $kind ) {
				$state = (int) $row['rlur_key'];
				continue;
			}
			$key = (int) $row['rlur_key'];
			foreach ( self::ZERO as $col => $unused ) {
				$out[ $kind ][ $key ][ $col ] = ( $out[ $kind ][ $key ][ $col ] ?? 0 ) + (int) $row[ $col ];
			}
		}
		return 1 === $state ? $out : null;
	}

	private static function closure( int $org_id, array $roots ): SqlPart {
		global $wpdb;
		$in = implode( ',', array_map( 'intval', $roots ) );
		return SqlPart::of( ' ( SELECT rlur_p.descendant_id AS unit_id FROM %i rlur_p WHERE rlur_p.ancestor_id IN (', Db::table( 'org_unit_paths' ) )->add( $in . ')' )->add( SqlPart::of( ' UNION SELECT 0 FROM %i rlur_r WHERE rlur_r.org_id = %d AND rlur_r.root_slot = 1 AND rlur_r.id IN (', Db::table( 'org_units' ), $org_id ) )->add( $in . ') ) rlur_u' );
	}

	private static function extras_sql( int $org_id, array $units, array $courses, string $mode ): SqlPart {
		global $wpdb;
		$in    = implode( ',', array_map( 'intval', $units ) );
		$paths = Db::table( 'org_unit_paths' );
		$unit  = 'unit' === $mode ? 'rlux_q.ancestor_id' : '0';
		$key   = 'course' === $mode ? 'rlux_g.course_id' : 'rlux_d.rlux_unit';
		$root  = 'unit' === $mode ? SqlPart::of( ' AND NOT EXISTS ( SELECT 1 FROM %i rlux_r WHERE rlux_r.id = rlux_q.ancestor_id AND rlux_r.root_slot = 1 )', Db::table( 'org_units' ) ) : SqlPart::of( '' );
		$sql   = SqlPart::of( 'SELECT 1, ' . $key . ', COUNT(DISTINCT rlux_m.user_id), ' . ( 'members' === $mode ? '0, 0, 0, 0' : 'COUNT(rlux_p.user_id), COALESCE(SUM(rlux_p.status = 0), 0), COALESCE(SUM(rlux_p.status = 1), 0), COALESCE(SUM(rlux_p.status = 2), 0)' ) . ' FROM ( SELECT DISTINCT ' . $unit . ' AS rlux_unit, rlux_x.user_id' )->add( SqlPart::of( ' FROM %i rlux_q JOIN %i rlux_x ON rlux_x.unit_id = rlux_q.descendant_id AND rlux_x.open_slot = 1 AND rlux_x.org_id = %d WHERE rlux_q.ancestor_id IN (', $paths, Db::table( 'member_placements' ), $org_id ) )->add( $in . ')' )->add( $root )->add( ' ) rlux_d' )->add( SqlPart::of( ' JOIN %i rlux_m ON rlux_m.org_id = %d AND rlux_m.user_id = rlux_d.user_id AND rlux_m.left_at IS NULL', Db::table( 'org_members' ), $org_id ) );
		if ( 'members' !== $mode ) {
			$sql = $sql->add( SqlPart::of( ( 'course' === $mode ? '' : ' LEFT' ) )->add( SqlPart::of( ' JOIN ( %i rlux_g JOIN %i rlux_e ON rlux_e.user_id = rlux_g.user_id AND rlux_e.course_id = rlux_g.course_id JOIN %i rlux_p ON rlux_p.user_id = rlux_g.user_id AND rlux_p.course_id = rlux_g.course_id AND rlux_p.cycle = rlux_e.cycle ) ON rlux_g.org_id = rlux_m.org_id AND rlux_g.user_id = rlux_m.user_id AND rlux_g.revoked_at IS NULL', Db::table( 'grants' ), Db::table( 'enrolments' ), Db::table( 'progress' ) ) )->add( SqlPart::and_in( 'rlux_g.course_id', $courses ) ) );
		}
		$sql = $sql->add( 'unit' === $mode
			? SqlPart::of( ' WHERE NOT EXISTS ( SELECT 1 FROM %i rlux_a WHERE rlux_a.descendant_id = rlux_m.location_id AND rlux_a.ancestor_id = rlux_d.rlux_unit )', $paths )
			: SqlPart::of( ' WHERE NOT EXISTS ( SELECT 1 FROM %i rlux_a WHERE rlux_a.descendant_id = rlux_m.location_id AND rlux_a.ancestor_id IN (', $paths )->add( $in . ') )' )->add( SqlPart::of( ' AND NOT EXISTS ( SELECT 1 FROM %i rlux_r WHERE rlux_r.org_id = %d AND rlux_r.root_slot = 1 AND rlux_r.id IN (', Db::table( 'org_units' ), $org_id ) )->add( $in . ') )' ) );
		return $sql->add( ' GROUP BY ' . $key );
	}

	private static function sums_without_members(): string {
		return '0 AS members, ' . substr( self::SUMS, strpos( self::SUMS, 'COALESCE(SUM(rlur_s.assigned)' ) );
	}

	private static function multi_unit( int $org_id ): bool {
		return true === Services::org_repo()->get( $org_id )?->settings?->multi_unit;
	}
}
