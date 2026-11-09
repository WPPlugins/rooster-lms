<?php

namespace RoosterLMS\Content;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class CurriculumRepository {

	private array $outlines = array();

	private array $items = array();

	private array $placements = array();

	public function outline( int $course_id ): Outline {
		if ( isset( $this->outlines[ $course_id ] ) ) {
			return $this->outlines[ $course_id ];
		}
		$sections = array();
		$position = array();
		foreach ( Db::rows( 'SELECT id, course_id, position, title FROM %i WHERE course_id = %d ORDER BY position, id', Db::table( 'sections' ), $course_id ) as $row ) {
			$section                  = Section::from_row( $row );
			$sections[]               = $section;
			$position[ $section->id ] = count( $sections );
		}
		$rows  = Db::rows(

				'SELECT i.*, u.unit_type AS u_type, u.home_post_id AS u_home, u.state AS u_state, u.quiz_mode AS u_mode FROM %i i JOIN %i u ON u.id = i.unit_id AND u.state = 1 WHERE i.course_id = %d AND i.state = 1',
				Db::table( 'items' ),
				Db::table( 'units' ),
				$course_id

		);
		$items = array();
		$units = Services::unit_repo();
		foreach ( $rows as $row ) {
			$item                     = Item::from_row( $row );
			$items[]                  = $item;
			$this->items[ $item->id ] = $item;
			$units->remember( $item->unit_id, $row['u_type'], $row['u_home'], $row['u_state'], $row['u_mode'] ?? 1 );
		}
		usort(
			$items,
			static function ( Item $a, Item $b ) use ( $position ): int {
				$sa = null === $a->section_id ? 0 : ( $position[ $a->section_id ] ?? PHP_INT_MAX );
				$sb = null === $b->section_id ? 0 : ( $position[ $b->section_id ] ?? PHP_INT_MAX );
				return array( $sa, $a->position, $a->id ) <=> array( $sb, $b->position, $b->id );
			}
		);
		$this->outlines[ $course_id ] = new Outline( $course_id, $sections, $items );
		return $this->outlines[ $course_id ];
	}

	public function items( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$miss = array_values( array_diff( $ids, array_keys( $this->items ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->items[ $id ] = null;
			}
			$rows  = Db::rows(

					'SELECT i.*, u.unit_type AS u_type, u.home_post_id AS u_home, u.state AS u_state, u.quiz_mode AS u_mode FROM %i i LEFT JOIN %i u ON u.id = i.unit_id WHERE i.id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'items' ), Db::table( 'units' ) ), $miss )

			);
			$units = Services::unit_repo();
			foreach ( $rows as $row ) {
				$item                     = Item::from_row( $row );
				$this->items[ $item->id ] = $item;
				if ( null !== $row['u_type'] ) {
					$units->remember( $item->unit_id, $row['u_type'], $row['u_home'], $row['u_state'], $row['u_mode'] ?? 1 );
				}
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->items[ $id ] ) {
				$out[ $id ] = $this->items[ $id ];
			}
		}
		return $out;
	}

	public function placements_for_units( array $unit_ids ): array {
		$unit_ids = CourseRepository::ids( $unit_ids );
		$miss     = array_values( array_diff( $unit_ids, array_keys( $this->placements ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->placements[ $id ] = array();
			}
			$rows = Db::rows(

					'SELECT i.* FROM %i i JOIN %i c ON c.id = i.course_id AND c.state IN (1, 2)
					WHERE i.unit_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') AND i.state = 1
					ORDER BY i.unit_id, i.course_id',
					array_merge( array( Db::table( 'items' ), Db::table( 'courses' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$item                                 = Item::from_row( $row );
				$this->placements[ $item->unit_id ][] = $item;
				$this->items[ $item->id ]             = $item;
			}
		}
		$out = array();
		foreach ( $unit_ids as $id ) {
			$out[ $id ] = $this->placements[ $id ];
		}
		return $out;
	}

	public function placements_of_course( int $course_id ): array {
		$rows = Db::rows(

				'SELECT i.*, u.state AS rl_unit_state, u.home_post_id AS rl_unit_home, s.position AS rl_section_position
				FROM %i i
				JOIN %i u ON u.id = i.unit_id
				LEFT JOIN %i s ON s.id = i.section_id
				WHERE i.course_id = %d AND i.state = 1
				ORDER BY i.section_id IS NOT NULL, s.position, s.id, i.position, i.id',
				Db::table( 'items' ),
				Db::table( 'units' ),
				Db::table( 'sections' ),
				$course_id

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$item                     = Item::from_row( $row );
			$this->items[ $item->id ] = $item;
			$out[]                    = new Placement( $item, ObjectState::tryFrom( (int) $row['rl_unit_state'] ) ?? ObjectState::DRAFT, (int) $row['rl_unit_home'] );
		}
		return $out;
	}

	public function course_ids_for_units( array $unit_ids ): array {
		$unit_ids = CourseRepository::ids( $unit_ids );
		if ( array() === $unit_ids ) {
			return array();
		}
		$ids = Db::col(

				'SELECT DISTINCT course_id FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') AND state = 1 ORDER BY course_id',
				array_merge( array( Db::table( 'items' ) ), $unit_ids )

		);
		return array_map( 'intval', $ids );
	}

	public function placements_of_unit( int $unit_id ): array {
		if ( $unit_id <= 0 ) {
			return array();
		}
		$rows = Db::rows(

				'SELECT i.*, c.state AS rl_course_state, s.title AS rl_section_title
				FROM %i i
				JOIN %i c ON c.id = i.course_id AND c.state <> %d
				LEFT JOIN %i s ON s.id = i.section_id
				WHERE i.unit_id = %d AND i.state = %d
				ORDER BY i.course_id, i.id',
				Db::table( 'items' ),
				Db::table( 'courses' ),
				ObjectState::TRASHED->value,
				Db::table( 'sections' ),
				$unit_id,
				ItemState::ACTIVE->value

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$item                     = Item::from_row( $row );
			$this->items[ $item->id ] = $item;
			$out[]                    = array(
				'item'          => $item,
				'course_state'  => ObjectState::tryFrom( (int) $row['rl_course_state'] ) ?? ObjectState::DRAFT,
				'section_title' => null === $row['rl_section_title'] ? null : (string) $row['rl_section_title'],
			);
		}
		return $out;
	}

	public function sections_of_courses( array $course_ids ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		if ( array() === $course_ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows(

				'SELECT id, course_id, position, title FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY course_id, position, id',
				array_merge( array( Db::table( 'sections' ) ), $course_ids )

		) as $row ) {
			$section                      = Section::from_row( $row );
			$out[ $section->course_id ][] = $section;
		}
		return $out;
	}

	public function find_item_by_unit_post_slug( int $course_id, string $slug, string $lang = '' ): ?ItemRef {
		if ( '' === $slug ) {
			return null;
		}
		global $wpdb;
		$row = Db::row(

				'SELECT i.id, i.unit_id, op.post_id, u.unit_type AS u_type, u.home_post_id AS u_home, u.state AS u_state, u.quiz_mode AS u_mode
				FROM %i i
				JOIN %i op ON op.object_type = %d AND op.object_id = i.unit_id
				JOIN %i p ON p.ID = op.post_id
				LEFT JOIN %i u ON u.id = i.unit_id
				WHERE i.course_id = %d AND i.state = 1 AND p.post_name = %s
				ORDER BY (op.lang = %s) DESC, i.position, i.id
				LIMIT 1',
				Db::table( 'items' ),
				Db::table( 'object_posts' ),
				ObjectType::UNIT->value,
				$wpdb->posts,
				Db::table( 'units' ),
				$course_id,
				$slug,
				'' !== $lang ? $lang : Switcher::current()

		);
		if ( null === $row ) {
			return null;
		}
		if ( null !== $row['u_type'] ) {
			Services::unit_repo()->remember( (int) $row['unit_id'], $row['u_type'], $row['u_home'], $row['u_state'], $row['u_mode'] ?? 1 );
		}
		return new ItemRef( (int) $row['id'], (int) $row['unit_id'], (int) $row['post_id'] );
	}

	public function forget(): void {
		$this->outlines   = array();
		$this->items      = array();
		$this->placements = array();
	}

	public function rev( int $course_id ): string {
		$sections = array();
		foreach ( Db::rows( 'SELECT id, course_id, position, title FROM %i WHERE course_id = %d ORDER BY position, id', Db::table( 'sections' ), $course_id ) as $row ) {
			$sections[] = Section::from_row( $row );
		}
		$items = array();
		foreach ( Db::rows( 'SELECT id, section_id, position FROM %i WHERE course_id = %d AND state = %d ORDER BY id', Db::table( 'items' ), $course_id, ItemState::ACTIVE->value ) as $row ) {
			$items[] = array( (int) $row['id'], null === $row['section_id'] ? 0 : (int) $row['section_id'], (int) $row['position'] );
		}
		return self::rev_of( $sections, $items );
	}

	public static function rev_of( array $sections, array $items ): string {
		$s = array();
		foreach ( $sections as $section ) {
			$s[ $section->id ] = array( $section->id, $section->title, $section->position );
		}
		ksort( $s );
		usort( $items, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		return sha1( (string) wp_json_encode( array( array_values( $s ), $items ) ) );
	}
}
