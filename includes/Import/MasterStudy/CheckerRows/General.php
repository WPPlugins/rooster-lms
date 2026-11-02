<?php

namespace RoosterLMS\Import\MasterStudy\CheckerRows;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\MasterStudy\Steps\EmailTemplatesStep;
use RoosterLMS\Import\MasterStudy\Steps\PointsStep;
use RoosterLMS\Points\PointsEvent;

defined( 'ABSPATH' ) || exit;

final class General {

	public static function rows( Site $site ): array {
		global $wpdb;
		$out    = array();
		$ledger = static fn( string $type ): int => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = %s AND object_id > 0', Db::table( 'import_map' ), Schema::SOURCE, $type );
		if ( $site->has( PointsStep::TABLE ) ) {
			$known  = array_values( array_filter( array_map( static fn( PointsEvent $e ): string => $e->ms_key(), PointsEvent::cases() ) ) );
			$source = (int) Db::value( 'SELECT COUNT(*) FROM %i p JOIN %i u ON u.ID = p.user_id WHERE p.action_id IN (' . implode( ',', array_fill( 0, count( $known ), '%s' ) ) . ')', array_merge( array( $wpdb->prefix . PointsStep::TABLE, $wpdb->users ), $known ) );
			$out[]  = self::row( 'points_rows', $source, $ledger( 'points' ) );
		}
		$differ = (int) Db::value( 'SELECT COUNT(*) FROM ( SELECT t.user_id FROM %i t LEFT JOIN %i l ON l.user_id = t.user_id GROUP BY t.user_id, t.total HAVING t.total <> COALESCE(SUM(l.points), 0) ) x', Db::table( 'points_totals' ), Db::table( 'points_ledger' ) );
		$out[]  = self::row( 'points_totals', 0, $differ );
		$staff  = (int) Db::value( 'SELECT COUNT(DISTINCT s.user_id) FROM %i s JOIN %i u ON u.ID = s.user_id', Db::table( 'course_staff' ), $wpdb->users );
		$people = (int) Db::value( 'SELECT COUNT(DISTINCT s.user_id) FROM %i s JOIN %i p ON p.user_id = s.user_id', Db::table( 'course_staff' ), Db::table( 'persons' ) );
		$out[]  = self::row( 'instructor_profiles', $staff, $people );
		$wanted = EmailTemplatesStep::wanted( false );
		$out[]  = self::row( 'email_templates', count( $wanted['rows'] ), $ledger( 'email_template' ) );
		$parsed = array();
		foreach ( Db::col( 'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'masterstudy_lms_email_sent_' ) . '%', $wpdb->esc_like( 'masterstudy_plugin_course_completion_' ) . '%' ) as $name ) {
			$m = EmailTemplatesStep::parse_marker( (string) $name );
			if ( null !== $m ) {
				$parsed[ $m['kind'] . ':' . $m['user'] . ':' . $m['post'] ] = $m;
			}
		}
		$users   = Reader::existing_users( array_column( $parsed, 'user' ) );
		$courses = Site::objects_of( ObjectType::COURSE, array_column( $parsed, 'post' ) );
		$markers = count( array_filter( $parsed, static fn( array $m ): bool => isset( $users[ $m['user'] ], $courses[ $m['post'] ] ) ) );
		$out[] = self::row( 'email_sent_markers', $markers, $ledger( 'email_sent' ) );
		return $out;
	}

	private static function row( string $check, int $expected, int $actual ): array {
		return array(
			'check'    => $check,
			'expected' => $expected,
			'actual'   => $actual,
			'ok'       => $expected === $actual ? 'yes' : 'no',
		);
	}
}
