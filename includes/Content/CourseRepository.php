<?php

namespace RoosterLMS\Content;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class CourseRepository {

	private array $courses = array();

	private array $post_map = array();

	public function get( int $course_id ): ?Course {
		return $this->get_many( array( $course_id ) )[ $course_id ] ?? null;
	}

	public function get_many( array $ids ): array {
		$ids  = self::ids( $ids );
		$miss = array_values( array_diff( $ids, array_keys( $this->courses ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->courses[ $id ] = null;
			}
			$rows = Db::rows(

					'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'courses' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$course                       = Course::from_row( $row );
				$this->courses[ $course->id ] = $course;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->courses[ $id ] ) {
				$out[ $id ] = $this->courses[ $id ];
			}
		}
		return $out;
	}

	public function prime( array $rows ): void {
		foreach ( $rows as $id => $row ) {
			$id = (int) $id;
			if ( $id > 0 && ! array_key_exists( $id, $this->courses ) ) {
				$this->courses[ $id ] = null === $row ? null : Course::from_row( $row );
			}
		}
	}

	public function reportable_ids( int $limit = 500 ): array {
		return array_map(
			'intval',
			Db::col( 'SELECT id FROM %i WHERE state IN (%d, %d) ORDER BY id DESC LIMIT %d', Db::table( 'courses' ), ObjectState::ACTIVE->value, ObjectState::ARCHIVED->value, max( 1, $limit ) )
		);
	}

	public function archived_ids( array $ids ): array {
		$out = array();
		foreach ( $this->get_many( $ids ) as $course ) {
			if ( $course->is_archived() ) {
				$out[ $course->id ] = true;
			}
		}
		return $out;
	}

	public function active_ids( int $limit = 500 ): array {
		return array_map(
			'intval',
			Db::col( 'SELECT id FROM %i WHERE state = %d ORDER BY id DESC LIMIT %d', Db::table( 'courses' ), ObjectState::ACTIVE->value, max( 1, $limit ) )
		);
	}

	public function id_for_post( int $post_id ): int {
		return $this->ids_for_posts( array( $post_id ) )[ $post_id ] ?? 0;
	}

	public function ids_for_posts( array $post_ids ): array {
		$post_ids = self::ids( $post_ids );
		$miss     = array_values( array_diff( $post_ids, array_keys( $this->post_map ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->post_map[ $id ] = 0;
			}
			$rows = Db::rows(

					'SELECT post_id, object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'object_posts' ), ObjectType::COURSE->value ), $miss )

			);
			foreach ( $rows as $row ) {
				$this->post_map[ (int) $row['post_id'] ] = (int) $row['object_id'];
			}
		}
		$out = array();
		foreach ( $post_ids as $id ) {
			if ( $this->post_map[ $id ] > 0 ) {
				$out[ $id ] = $this->post_map[ $id ];
			}
		}
		return $out;
	}

	public function remember_posts( array $entries ): void {
		foreach ( $entries as $post_id => $course_id ) {
			$this->post_map[ (int) $post_id ] = (int) $course_id;
		}
	}

	public function forget( array $course_ids = array(), array $post_ids = array() ): void {
		foreach ( $course_ids as $id ) {
			unset( $this->courses[ (int) $id ] );
		}
		foreach ( $post_ids as $id ) {
			unset( $this->post_map[ (int) $id ] );
		}
	}

	public static function ids( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}
}
