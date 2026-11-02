<?php

namespace RoosterLMS\Import\MasterStudy\CheckerRows;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Faq\FaqTarget;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\MasterStudy\Steps\CourseContentStep;
use RoosterLMS\Import\MasterStudy\Steps\FaqStep;

defined( 'ABSPATH' ) || exit;

final class Content {

	public static function rows( Site $site ): array {
		global $wpdb;
		$groups = $site->courses();
		$homes  = array_map( static fn( Group $g ): int => $g->home, $groups );
		$keys   = array_merge( array( 'level', 'status', 'featured', 'is_featured', 'lock_lesson', 'is_lock_lesson', 'faq' ), CourseContentStep::keys() );
		$meta   = Reader::post_meta( $homes, $keys );
		$course = array();
		foreach ( $site->ledger->get_many( 'course_group', array_map( 'strval', $homes ) ) as $home => $entry ) {
			$course[ (int) $home ] = $entry->object_id;
		}
		$ids = array_values( $course );
		$col = array();
		if ( array() !== $ids ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT id, level_id, badge_id, is_featured, sequential, coming_soon_flags FROM %i WHERE 1 = 1', Db::table( 'courses' ) )->add( SqlPart::and_in( 'id', $ids ) ) ) as $row ) {
				$col[ (int) $row['id'] ] = $row;
			}
		}
		$texts  = self::by_course( 'course_texts', 'kind', $ids );
		$points = self::by_course( 'course_points', 'kind', $ids );
		$files  = self::by_course( 'course_files', 'access', $ids );
		$links  = array();
		if ( array() !== $ids ) {
			foreach ( Db::col( SqlPart::of( 'SELECT DISTINCT target_id FROM %i WHERE target_type = %d', Db::table( 'faq_links' ), FaqTarget::COURSE->value )->add( SqlPart::and_in( 'target_id', $ids ) ) ) as $id ) {
				$links[ (int) $id ] = true;
			}
		}
		$levels = ( new \RoosterLMS\Import\MasterStudy\Steps\LevelsStep( $site ) )->named();
		$badges = ( new \RoosterLMS\Import\MasterStudy\Steps\BadgesStep( $site ) )->named();
		$checks = array(
			'ma_course_level'       => array( fn( array $m ): bool => isset( $levels[ sanitize_key( Reader::str( $m['level'] ?? '' ) ) ] ), static fn( int $id ): bool => (int) ( $col[ $id ]['level_id'] ?? 0 ) > 0 ),
			'ma_course_badge'       => array( fn( array $m ): bool => isset( $badges[ sanitize_key( Reader::str( $m['status'] ?? '' ) ) ] ), static fn( int $id ): bool => (int) ( $col[ $id ]['badge_id'] ?? 0 ) > 0 ),
			'ma_course_featured'    => array( fn( array $m ): bool => Reader::flag( $m['featured'] ?? '' ) || Reader::flag( $m['is_featured'] ?? '' ), static fn( int $id ): bool => 1 === (int) ( $col[ $id ]['is_featured'] ?? 0 ) ),
			'ma_course_sequential'  => array( fn( array $m ): bool => Reader::flag( $m['lock_lesson'] ?? '' ) || Reader::flag( $m['is_lock_lesson'] ?? '' ), static fn( int $id ): bool => 1 === (int) ( $col[ $id ]['sequential'] ?? 0 ) ),
			'ma_course_coming_soon' => array( fn( array $m ): bool => Reader::flag( $m['coming_soon_status'] ?? '' ), static fn( int $id ): bool => 0 !== ( (int) ( $col[ $id ]['coming_soon_flags'] ?? 0 ) & 1 ) ),
			'ma_course_files'       => array( fn( array $m ): bool => '' !== trim( Reader::str( $m['course_files'] ?? '' ), "[] \t" ), static fn( int $id ): bool => isset( $files[ $id ] ) ),
			'ma_course_faq'         => array( fn( array $m ): bool => array() !== FaqStep::items( $m['faq'] ?? '' ), static fn( int $id ): bool => isset( $links[ $id ] ) ),
		);
		foreach ( CourseContentStep::TEXTS as $key => $kind ) {
			$checks[ 'ma_text_' . $key ] = array( fn( array $m ): bool => '' !== CourseContentStep::html( $m[ $key ] ?? '' ), static fn( int $id ): bool => isset( $texts[ $id ][ $kind->value ] ) );
		}
		foreach ( CourseContentStep::POINTS as $key => $kind ) {
			$checks[ 'ma_points_' . $key ] = array( fn( array $m ): bool => array() !== CourseContentStep::split( CourseContentStep::html( $m[ $key ] ?? '' ) ), static fn( int $id ): bool => isset( $points[ $id ][ $kind->value ] ) );
		}
		$out = array();
		foreach ( $checks as $name => $pair ) {
			$expected = 0;
			$actual   = 0;
			foreach ( $homes as $home ) {
				if ( ! $pair[0]( $meta[ $home ] ?? array() ) ) {
					continue;
				}
				++$expected;
				$actual += isset( $course[ $home ] ) && $pair[1]( $course[ $home ] ) ? 1 : 0;
			}
			$out[] = self::row( $name, $expected, $actual );
		}
		$out[]   = self::row( 'ma_levels', count( $levels ), count( $site->ledger->get_many( 'level', array_map( 'strval', array_keys( $levels ) ) ) ) );
		$out[]   = self::row( 'ma_badges', count( $badges ), count( $site->ledger->get_many( 'badge', array_map( 'strval', array_keys( $badges ) ) ) ) );
		$widgets = FaqStep::widgets();
		$keys    = array();
		foreach ( $widgets as $key => $widget ) {
			if ( array() !== $widget['items'] ) {
				$keys[] = 'el:' . $key;
			}
		}
		$out[] = self::row( 'ma_elementor_faq_widgets', count( $keys ), count( $site->ledger->get_many( 'faq_group', $keys ) ) );
		unset( $widgets );
		return $out;
	}

	private static function by_course( string $table, string $column, array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT DISTINCT course_id, %i AS v FROM %i WHERE 1 = 1', $column, Db::table( $table ) )->add( SqlPart::and_in( 'course_id', $ids ) ) ) as $row ) {
			$out[ (int) $row['course_id'] ][ (int) $row['v'] ] = true;
		}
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
