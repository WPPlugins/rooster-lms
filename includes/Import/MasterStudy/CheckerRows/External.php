<?php

namespace RoosterLMS\Import\MasterStudy\CheckerRows;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\External\ExternalOrigin;
use RoosterLMS\External\ExternalProvider;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\MasterStudy\Steps\UdemyStep;

defined( 'ABSPATH' ) || exit;

final class External {

	public static function rows( Site $site ): array {
		$info    = UdemyStep::describe_many( $site->courses() );
		$courses = array() === $info ? array() : Site::objects_of( ObjectType::COURSE, array_keys( $info ) );
		$all     = array();
		$udemy   = array();
		$outline = array();
		$no_link = 0;
		foreach ( $info as $home => $item ) {
			if ( '' !== $item['skip'] ) {
				++$no_link;
				continue;
			}
			$course = $courses[ $home ] ?? 0;
			$all[]  = $course;
			if ( 'udemy' === $item['fields']['provider'] ) {
				$udemy[] = $course;
			}
			if ( array() !== ( $item['fields']['outline'] ?? array() ) ) {
				$outline[] = $course;
			}
		}
		$origin = ExternalOrigin::MASTERSTUDY->value;
		return array(
			self::row( 'external_courses', count( $all ), self::count_in( $all, 'source = ' . $origin ) ),
			self::row( 'external_courses_udemy', count( $udemy ), self::count_in( $udemy, 'source = ' . $origin . ' AND provider = ' . ExternalProvider::UDEMY->value ) ),
			self::row( 'external_outlines', count( $outline ), self::count_in( $outline, 'source = ' . $origin . ' AND outline IS NOT NULL' ) ),
			self::row( 'external_without_link', 0, $no_link ),
		);
	}

	private static function count_in( array $ids, string $where ): int {
		global $wpdb;
		$total = 0;
		foreach ( array_chunk( Reader::ids( $ids ), Reader::CHUNK ) as $chunk ) {
			$total += (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE ', Db::table( 'external_courses' ) )->add( $where )->add( SqlPart::of( ' AND course_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', $chunk ) ) );
		}
		return $total;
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
