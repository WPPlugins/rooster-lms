<?php

namespace RoosterLMS\Categories;

use RoosterLMS\Content\Course;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Content\Viewer;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CategoryCounts {

	public const CHUNK = 500;

	public static function countable_course( Course $course ): bool {
		return $course->is_active() && CourseVisibility::PUBLIC === $course->visibility;
	}

	public static function countable_row( ObjectType $type, array $row ): bool {
		if ( ObjectState::ACTIVE->value !== (int) $row['state'] ) {
			return false;
		}
		return ObjectType::UNIT === $type || CourseVisibility::PUBLIC->value === (int) ( $row['visibility'] ?? 0 );
	}

	public function apply( ObjectType $type, int $object_id, array $old_filing, bool $old_countable, array $new_filing, bool $new_countable ): void {
		unset( $type, $object_id );
		$old = CourseRepository::ids( $old_filing );
		$new = CourseRepository::ids( $new_filing );
		if ( ( ! $old_countable || array() === $old ) && ( ! $new_countable || array() === $new ) ) {
			return;
		}
		$union = array_values( array_unique( array_merge( $old_countable ? $old : array(), $new_countable ? $new : array() ) ) );
		$rows    = Db::rows(

				'SELECT ancestor_id, descendant_id FROM %i WHERE descendant_id IN (' . implode( ',', array_fill( 0, count( $union ), '%d' ) ) . ') LOCK IN SHARE MODE',
				array_merge( array( Db::table( 'category_paths' ) ), $union )

		);
		$by_desc = array();
		foreach ( $rows as $row ) {
			$by_desc[ (int) $row['descendant_id'] ][] = (int) $row['ancestor_id'];
		}
		$subtree = static function ( array $set ) use ( $by_desc ): array {
			$out = array();
			foreach ( $set as $id ) {
				foreach ( $by_desc[ $id ] ?? array() as $ancestor ) {
					$out[ $ancestor ] = true;
				}
			}
			return $out;
		};
		$direct    = static function ( array $set ) use ( $by_desc ): array {
			$out = array();
			foreach ( $set as $id ) {
				if ( isset( $by_desc[ $id ] ) ) {
					$out[ $id ] = true;
				}
			}
			return $out;
		};
		$s_old     = $old_countable ? $subtree( $old ) : array();
		$s_new     = $new_countable ? $subtree( $new ) : array();
		$d_old     = $old_countable ? $direct( $old ) : array();
		$d_new     = $new_countable ? $direct( $new ) : array();
		$d_subtree = array();
		$d_direct  = array();
		foreach ( array_keys( $s_old + $s_new ) as $id ) {
			$delta = ( isset( $s_new[ $id ] ) ? 1 : 0 ) - ( isset( $s_old[ $id ] ) ? 1 : 0 );
			if ( 0 !== $delta ) {
				$d_subtree[ $id ] = $delta;
			}
		}
		foreach ( array_keys( $d_old + $d_new ) as $id ) {
			$delta = ( isset( $d_new[ $id ] ) ? 1 : 0 ) - ( isset( $d_old[ $id ] ) ? 1 : 0 );
			if ( 0 !== $delta ) {
				$d_direct[ $id ] = $delta;
			}
		}
		$touched = array_values( array_unique( array_merge( array_keys( $d_subtree ), array_keys( $d_direct ) ) ) );
		if ( array() === $touched ) {
			return;
		}
		sort( $touched );
		Db::col(

				'SELECT id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $touched ), '%d' ) ) . ') ORDER BY id FOR UPDATE',
				array_merge( array( Db::table( 'categories' ) ), $touched )

		);
		Db::query( self::delta_sql( $touched, $d_direct, $d_subtree ) );
		Services::category_repo()->forget();
	}

	public function recount( CategoryTaxonomy $taxonomy, array $category_ids ): void {
		$category_ids = CourseRepository::ids( $category_ids );
		sort( $category_ids );
		foreach ( array_chunk( $category_ids, self::CHUNK ) as $chunk ) {
			$counts = self::expected_many( $taxonomy, $chunk );
			global $wpdb;
			$direct = SqlPart::of( '' );
			$subtree = SqlPart::of( '' );
			foreach ( $chunk as $id ) {
				$direct = $direct->add( SqlPart::of( ' WHEN %d THEN %d', $id, $counts[ $id ]['direct'] ?? 0 ) );
				$subtree = $subtree->add( SqlPart::of( ' WHEN %d THEN %d', $id, $counts[ $id ]['subtree'] ?? 0 ) );
			}
			Db::query(
				SqlPart::of( 'UPDATE %i SET direct_count = CASE id', Db::table( 'categories' ) )->add( $direct )->add( ' ELSE direct_count END, subtree_count = CASE id' )->add( $subtree )->add( ' ELSE subtree_count END' )->add( SqlPart::of( ' WHERE id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', $chunk ) )
			);
		}
		Services::category_repo()->forget();
	}

	public static function expected_many( CategoryTaxonomy $taxonomy, array $category_ids ): array {
		$category_ids = CourseRepository::ids( $category_ids );
		if ( array() === $category_ids ) {
			return array();
		}
		global $wpdb;
		$type = $taxonomy->object_type();
		$join = ObjectType::COURSE === $type
			? SqlPart::of( 'JOIN %i k ON k.id = co.object_id AND k.state = %d AND k.visibility = %d', Db::table( 'courses' ), ObjectState::ACTIVE->value, CourseVisibility::PUBLIC->value )
			: SqlPart::of( 'JOIN %i k ON k.id = co.object_id AND k.state = %d', Db::table( 'units' ), ObjectState::ACTIVE->value );
		$rows = Db::rows(
			SqlPart::of(
				'SELECT /* consistent read: tree lock X held */ p.ancestor_id AS id, COUNT(DISTINCT co.object_id) AS subtree, COUNT(DISTINCT IF( p.depth = 0, co.object_id, NULL )) AS direct
				FROM %i p
				JOIN %i co ON co.category_id = p.descendant_id AND co.object_type = %d ',
				Db::table( 'category_paths' ),
				Db::table( 'category_objects' ),
				$type->value
			)->add( $join )->add( SqlPart::of( ' WHERE p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $category_ids ), '%d' ) ) . ') GROUP BY p.ancestor_id', $category_ids ) )
		);
		$out  = array_fill_keys(
			$category_ids,
			array(
				'direct'  => 0,
				'subtree' => 0,
			)
		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = array(
				'direct'  => (int) $row['direct'],
				'subtree' => (int) $row['subtree'],
			);
		}
		return $out;
	}

	public function for_viewer( Viewer $viewer, CategoryTaxonomy $taxonomy, array $category_ids ): array {
		$category_ids = CourseRepository::ids( $category_ids );
		$repo         = Services::category_repo();
		$scope = $viewer->user_id . '|' . Services::visibility()->generation( $viewer ) . '|' . $taxonomy->value . '|' . ( $viewer->guest_hidden ? 'h' : '' ) . ( $viewer->org_wide ? 'w' : '' ) . ( $viewer->own_only ? 'o' : '' );
		$known = $repo->remembered_counts( $scope, $category_ids );
		$miss  = array_values( array_diff( $category_ids, array_keys( $known ) ) );
		if ( array() !== $miss ) {
			$found = $this->for_viewer_uncached( $viewer, $taxonomy, $miss );
			$fresh = array();
			foreach ( $miss as $id ) {
				$fresh[ $id ] = $found[ $id ] ?? null;
			}
			$repo->remember_counts( $scope, $fresh );
			$known += $fresh;
		}
		$out = array();
		foreach ( $category_ids as $id ) {
			if ( null !== ( $known[ $id ] ?? null ) ) {
				$out[ $id ] = $known[ $id ];
			}
		}
		return $out;
	}

	public function subtree_courses( Viewer $viewer, array $category_ids, bool $lessons ): array {
		$category_ids = CourseRepository::ids( $category_ids );
		if ( array() === $category_ids ) {
			return array();
		}
		global $wpdb;
		$extra = Services::visibility()->extra_listed_sql( $viewer, 'rlc' );
		if ( ! $viewer->lists_public() && ! $extra->is_empty() ) {
			$visible = $extra;
		} else {
			$visible = SqlPart::of( 'rlc.visibility = %d', CourseVisibility::PUBLIC->value )->add( $extra->is_empty() ? SqlPart::of( '' ) : SqlPart::of( ' OR ( rlc.visibility <> %d AND ', CourseVisibility::PUBLIC->value )->add( $extra )->add( ' )' ) );
		}
		$select = 'SELECT /* outside-tx */ p.ancestor_id AS id, COUNT(DISTINCT rlc.id) AS courses, MIN(rlc.id) AS course';
		$join = SqlPart::of( '' );
		if ( $lessons ) {
			$select .= ', COUNT(DISTINCT u.id) AS lessons';
			$join    = SqlPart::of(
				' LEFT JOIN %i i ON i.course_id = rlc.id AND i.state = %d LEFT JOIN %i u ON u.id = i.unit_id AND u.unit_type = %d AND u.state = %d',
				Db::table( 'items' ),
				ItemState::ACTIVE->value,
				Db::table( 'units' ),
				UnitType::LESSON->value,
				ObjectState::ACTIVE->value
			);
		}
		$rows = Db::rows(
			SqlPart::of( $select )->add( SqlPart::of(
				' FROM %i p
				JOIN %i co ON co.category_id = p.descendant_id AND co.object_type = %d
				JOIN %i rlc ON rlc.id = co.object_id AND rlc.state = %d AND ( ',
				Db::table( 'category_paths' ),
				Db::table( 'category_objects' ),
				ObjectType::COURSE->value,
				Db::table( 'courses' ),
				ObjectState::ACTIVE->value
			) )->add( $visible )->add( ' )' )->add( $join )->add( SqlPart::of( ' WHERE p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $category_ids ), '%d' ) ) . ') GROUP BY p.ancestor_id', $category_ids ) )
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = array(
				'courses' => (int) $row['courses'],
				'course'  => (int) $row['course'],
				'lessons' => (int) ( $row['lessons'] ?? 0 ),
			);
		}
		return $out;
	}

	private function for_viewer_uncached( Viewer $viewer, CategoryTaxonomy $taxonomy, array $category_ids ): array {
		$out = array();
		foreach ( Services::category_repo()->get_many( $category_ids ) as $id => $category ) {
			if ( $category->taxonomy !== $taxonomy || ! $category->is_active() ) {
				continue;
			}
			$out[ $id ] = array(
				'direct'  => $category->direct_count,
				'subtree' => $category->subtree_count,
			);
		}
		if ( array() === $out || $viewer->is_guest() || CategoryTaxonomy::COURSE !== $taxonomy ) {
			return $out;
		}
		$extra = Services::visibility()->extra_listed_sql( $viewer, 'rlc' );
		if ( $extra->is_empty() ) {
			return $out;
		}
		$own_only = ! $viewer->lists_public();
		if ( $own_only ) {
			foreach ( $out as $id => $unused ) {
				$out[ $id ] = array(
					'direct'  => 0,
					'subtree' => 0,
				);
			}
		}
		global $wpdb;
		$ids  = array_keys( $out );
		$rows = Db::rows(
			SqlPart::of(
				'SELECT /* outside-tx */ p.ancestor_id AS id, COUNT(DISTINCT co.object_id) AS subtree, COUNT(DISTINCT IF( p.depth = 0, co.object_id, NULL )) AS direct
				FROM %i p
				JOIN %i co ON co.category_id = p.descendant_id AND co.object_type = %d
				JOIN %i rlc ON rlc.id = co.object_id AND rlc.state = %d AND rlc.visibility <> %d
				WHERE p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND ',
				array_merge(
					array( Db::table( 'category_paths' ), Db::table( 'category_objects' ), ObjectType::COURSE->value, Db::table( 'courses' ), ObjectState::ACTIVE->value, $own_only ? 0 : CourseVisibility::PUBLIC->value ),
					$ids
				)
			)->add( $extra )->add( ' GROUP BY p.ancestor_id' )
		);
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			if ( isset( $out[ $id ] ) ) {
				$out[ $id ]['direct']  += (int) $row['direct'];
				$out[ $id ]['subtree'] += (int) $row['subtree'];
			}
		}
		return $out;
	}

	private static function delta_sql( array $ids, array $d_direct, array $d_subtree ): SqlPart {
		global $wpdb;
		$direct = SqlPart::of( '' );
		$subtree = SqlPart::of( '' );
		foreach ( $ids as $id ) {
			$direct = $direct->add( SqlPart::of( ' WHEN %d THEN %d', $id, $d_direct[ $id ] ?? 0 ) );
			$subtree = $subtree->add( SqlPart::of( ' WHEN %d THEN %d', $id, $d_subtree[ $id ] ?? 0 ) );
		}
		return SqlPart::of( 'UPDATE %i SET direct_count = GREATEST(0, CAST(direct_count AS SIGNED) + CASE id', Db::table( 'categories' ) )->add( $direct )->add( ' ELSE 0 END), subtree_count = GREATEST(0, CAST(subtree_count AS SIGNED) + CASE id' )->add( $subtree )->add( ' ELSE 0 END)' )->add( SqlPart::of( ' WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) );
	}
}
