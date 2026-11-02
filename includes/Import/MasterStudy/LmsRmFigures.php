<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class LmsRmFigures {

	public static function hotel( Site $site, int $hotel ): array {
		global $wpdb;
		$out = array(
			'assignments' => 0,
			'completed'   => 0,
			'in_progress' => 0,
			'enrolled'    => 0,
			'other'       => 0,
			'cross'       => 0,
		);
		if ( $hotel <= 0 || ! $site->has( Schema::USER_COURSES ) ) {
			return $out;
		}
		$fix   = LmsRm::feature( Schema::OPT_STATUS_FIX );
		$types = array( Schema::element_type( Schema::COURSE ), Schema::element_type( PostTypes::COURSE ) );
		$ph    = $site->placeholder( $hotel );
		if ( $site->has_icl() ) {
			$group = 'COALESCE(tg.trid, -uc.course_id)';
			$join  = SqlPart::of( ' LEFT JOIN %i tg ON tg.element_id = uc.course_id AND tg.element_type IN (%s, %s)', Schema::table( Schema::ICL ), $types[0], $types[1] );
			$live  = SqlPart::of( " OR ( g.grp > 0 AND EXISTS ( SELECT 1 FROM %i t2 JOIN %i p2 ON p2.ID = t2.element_id AND p2.post_status <> 'trash' WHERE t2.trid = g.grp AND t2.element_type IN (%s, %s) ) )", Schema::table( Schema::ICL ), $wpdb->posts, $types[0], $types[1] );
		} else {
			$group = '-uc.course_id';
			$join = SqlPart::of( '' );
			$live = SqlPart::of( '' );
		}
		$rank = $fix
			? "CASE uc.status WHEN 'completed' THEN 3 WHEN 'passed' THEN 3 WHEN 'failed' THEN 2 WHEN 'in_progress' THEN 2 WHEN 'enrolled' THEN 1 ELSE 0 END"
			: "CASE uc.status WHEN 'completed' THEN 3 WHEN 'in_progress' THEN 2 WHEN 'enrolled' THEN 1 ELSE 0 END";
		$sql  = SqlPart::of( 'SELECT g.status_rank AS r, COUNT(*) AS n FROM ( SELECT uc.user_id, ' . $group . ' AS grp, MIN(uc.course_id) AS any_course, MAX(' . $rank . ') AS status_rank FROM %i uc', Schema::table( Schema::USER_COURSES ) )->add( $join )->add( ' WHERE uc.enterprise_id = %d GROUP BY uc.user_id, grp ) g JOIN %i u ON u.ID = g.user_id LEFT JOIN %i p ON p.ID = g.any_course WHERE g.user_id <> %d AND ( p.ID IS NOT NULL', $hotel, $wpdb->users, $wpdb->posts, $ph )->add( $live )->add( ' ) GROUP BY g.status_rank' );
		$rows = Db::rows( $sql );
		foreach ( $rows as $row ) {
			$n                   = (int) $row['n'];
			$out['assignments'] += $n;
			$key                 = match ( (int) $row['r'] ) {
				3 => 'completed',
				2 => 'in_progress',
				1 => 'enrolled',
				default => 'other',
			};
			$out[ $key ] += $n;
		}
		$out['cross'] = self::cross( $hotel, $group, $join, $ph );
		return $out;
	}

	private static function cross( int $hotel, string $group, SqlPart $join, int $ph ): int {
		$sql = SqlPart::of( 'SELECT COUNT(*) FROM ( SELECT uc.user_id, ' . $group . ' AS grp, MAX(uc.enterprise_id = %d) AS here, MAX(uc.enterprise_id <> %d) AS elsewhere FROM %i uc', $hotel, $hotel, Schema::table( Schema::USER_COURSES ) )->add( $join )->add( ' WHERE uc.user_id <> %d AND uc.user_id IN ( SELECT user_id FROM %i WHERE enterprise_id = %d ) GROUP BY uc.user_id, grp ) x WHERE x.here = 1 AND x.elsewhere = 1', $ph, Schema::table( Schema::USER_COURSES ), $hotel );
		return (int) Db::value( $sql );
	}

	public static function per_hotel( Site $site ): array {
		$out = array();
		foreach ( $site->hotels() as $group ) {
			$sum = array(
				'assignments' => 0,
				'completed'   => 0,
				'in_progress' => 0,
				'enrolled'    => 0,
				'other'       => 0,
				'cross'       => 0,
			);
			foreach ( $group->ids() as $hotel ) {
				foreach ( self::hotel( $site, $hotel ) as $key => $n ) {
					$sum[ $key ] += $n;
				}
			}
			$out[ $group->home ] = $sum;
		}
		return $out;
	}
}
