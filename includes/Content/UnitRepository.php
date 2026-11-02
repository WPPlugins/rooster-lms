<?php

namespace RoosterLMS\Content;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class UnitRepository {

	private array $units = array();

	private array $post_map = array();

	private array $settings = array();

	public function get_many( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$miss = array_values( array_diff( $ids, array_keys( $this->units ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->units[ $id ] = null;
			}
			$rows = Db::rows(

					'SELECT id, unit_type, home_post_id, state, quiz_mode, lesson_kind, duration_sec, duration_label FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'units' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$unit                     = Unit::from_row( $row );
				$this->units[ $unit->id ] = $unit;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->units[ $id ] ) {
				$out[ $id ] = $this->units[ $id ];
			}
		}
		return $out;
	}

	public function lesson_fields( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$miss = array();
		foreach ( $ids as $id ) {
			if ( ! array_key_exists( $id, $this->units ) || ( null !== $this->units[ $id ] && null === $this->units[ $id ]->lesson_kind ) ) {
				$miss[] = $id;
			}
		}
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				unset( $this->units[ $id ] );
			}
			$this->get_many( $miss );
		}
		return $this->get_many( $ids );
	}

	public function settings( int $unit_id ): array {
		if ( ! array_key_exists( $unit_id, $this->settings ) ) {
			$json                       = $unit_id > 0 ? Db::value( 'SELECT settings FROM %i WHERE id = %d', Db::table( 'units' ), $unit_id ) : null;
			$data                       = is_string( $json ) ? json_decode( $json, true ) : null;
			$this->settings[ $unit_id ] = is_array( $data ) ? $data : array();
		}
		return $this->settings[ $unit_id ];
	}

	public function settings_many( array $unit_ids ): array {
		$ids  = CourseRepository::ids( $unit_ids );
		$miss = array_values( array_diff( $ids, array_keys( $this->settings ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->settings[ $id ] = array();
			}
			$rows = Db::rows(

					'SELECT id, settings FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') AND settings IS NOT NULL',
					array_merge( array( Db::table( 'units' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$data                               = json_decode( (string) $row['settings'], true );
				$this->settings[ (int) $row['id'] ] = is_array( $data ) ? $data : array();
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = $this->settings[ $id ] ?? array();
		}
		return $out;
	}

	public function id_for_post( int $post_id ): int {
		return $this->ids_for_posts( array( $post_id ) )[ $post_id ] ?? 0;
	}

	public function ids_for_posts( array $post_ids ): array {
		$out = array();
		foreach ( $this->load( $post_ids ) as $post_id => $entry ) {
			if ( $entry[0] > 0 ) {
				$out[ $post_id ] = $entry[0];
			}
		}
		return $out;
	}

	public function langs_for_posts( array $post_ids ): array {
		$out = array();
		foreach ( $this->load( $post_ids ) as $post_id => $entry ) {
			if ( $entry[0] > 0 ) {
				$out[ $post_id ] = $entry[1];
			}
		}
		return $out;
	}

	public function knows_post( int $post_id ): bool {
		return isset( $this->post_map[ $post_id ] );
	}

	public function remember_posts( array $entries ): void {
		foreach ( $entries as $post_id => $entry ) {
			$this->post_map[ (int) $post_id ] = array( (int) $entry[0], (string) $entry[1] );
		}
	}

	public function forget( array $unit_ids = array(), array $post_ids = array() ): void {
		foreach ( $unit_ids as $id ) {
			unset( $this->units[ (int) $id ], $this->settings[ (int) $id ] );
		}
		foreach ( $post_ids as $id ) {
			unset( $this->post_map[ (int) $id ] );
		}
	}

	public function remember( int $unit_id, $unit_type, $home, $state, $quiz_mode = 1 ): void {
		$this->units[ $unit_id ] = Unit::from_row(
			array(
				'id'           => $unit_id,
				'unit_type'    => $unit_type,
				'home_post_id' => $home,
				'state'        => $state,
				'quiz_mode'    => $quiz_mode,
			)
		);
	}

	private function load( array $post_ids ): array {
		$post_ids = CourseRepository::ids( $post_ids );
		$miss     = array_values( array_diff( $post_ids, array_keys( $this->post_map ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->post_map[ $id ] = array( 0, '' );
			}
			$rows = Db::rows(

					'SELECT op.post_id, op.object_id, op.lang, u.unit_type, u.home_post_id, u.state, u.quiz_mode, u.lesson_kind, u.duration_sec, u.duration_label FROM %i op LEFT JOIN %i u ON u.id = op.object_id WHERE op.object_type = %d AND op.post_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'object_posts' ), Db::table( 'units' ), ObjectType::UNIT->value ), $miss )

			);
			foreach ( $rows as $row ) {
				$unit_id                                 = (int) $row['object_id'];
				$this->post_map[ (int) $row['post_id'] ] = array( $unit_id, (string) $row['lang'] );
				if ( null !== $row['unit_type'] ) {
					$this->units[ $unit_id ] = Unit::from_row( array( 'id' => $unit_id ) + $row );
				}
			}
		}
		$out = array();
		foreach ( $post_ids as $id ) {
			$out[ $id ] = $this->post_map[ $id ];
		}
		return $out;
	}
}
