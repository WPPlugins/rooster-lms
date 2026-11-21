<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\StaffRole;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class CourseTeachers {

	public const MAX = 100;

	public static function of_courses( array $course_ids ): array {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $course_ids ) ) ) ), 0, self::MAX );
		if ( array() === $ids ) {
			return array();
		}
		$rows = Db::rows(
			self::pairs( 'l.target_id', $ids, 's.course_id', $ids )
				->add( SqlPart::of( ' ) x JOIN %i p ON p.id = x.person_id AND p.state = %d GROUP BY x.course_id, p.id, p.slug, p.given_name, p.family_name, p.flags ORDER BY x.course_id, MIN( x.pos ), p.id', Db::table( 'persons' ), PersonState::PUBLISHED->value ) )
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$flags                            = (int) $row['flags'];
			$out[ (int) $row['course_id'] ][] = array(
				'id'   => (int) $row['id'],
				'name' => Person::full_name( (string) $row['given_name'], (string) $row['family_name'] ),
				'url'  => ( $flags & PersonFlags::HAS_PAGE ) !== 0 ? Urls::profile( (string) $row['slug'] ) : '',
			);
		}
		return $out;
	}

	public static function counts( array $person_ids ): array {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $person_ids ) ) ) ), 0, self::MAX );
		if ( array() === $ids ) {
			return array();
		}
		$rows = Db::rows(
			self::pairs( 'l.person_id', $ids, 'sp.id', $ids )
				->add( SqlPart::of( ' ) x JOIN %i c ON c.id = x.course_id AND c.state = %d AND c.visibility = %d GROUP BY x.person_id', Db::table( 'courses' ), ObjectState::ACTIVE->value, CourseVisibility::PUBLIC->value ) )
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['person_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	private static function pairs( string $link_column, array $link_ids, string $staff_column, array $staff_ids ): SqlPart {
		$select = 'l.target_id' === $link_column ? 'SELECT x.course_id, p.id, p.slug, p.given_name, p.family_name, p.flags FROM ( ' : 'SELECT x.person_id, COUNT( DISTINCT x.course_id ) AS n FROM ( ';
		return SqlPart::of(
			$select . 'SELECT l.target_id AS course_id, l.person_id, l.position AS pos FROM %i l WHERE l.target_type = %d AND l.state = %d AND ( l.ends_on IS NULL OR l.ends_on >= %s )',
			Db::table( 'person_links' ),
			PersonTarget::COURSE->value,
			LinkState::ACTIVE->value,
			Clock::site_today()
		)
			->add( SqlPart::and_in( $link_column, $link_ids ) )
			->add( SqlPart::of( ' UNION ALL SELECT s.course_id, sp.id AS person_id, s.position AS pos FROM %i s JOIN %i sp ON sp.user_id = s.user_id WHERE s.role IN ( %d, %d )', Db::table( 'course_staff' ), Db::table( 'persons' ), StaffRole::INSTRUCTOR->value, StaffRole::PRINCIPAL->value ) )
			->add( SqlPart::and_in( $staff_column, $staff_ids ) );
	}
}
