<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class SnapshotRepository {

	private array $home = array();

	private array $translated = array();

	public function home( array $version_ids ): array {
		$version_ids = CourseRepository::ids( $version_ids );
		$miss        = array_values( array_diff( $version_ids, array_keys( $this->home ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->home[ $id ] = null;
			}
			$rows = Db::rows(

					"SELECT version_id, display, exact FROM %i WHERE lang = '' AND version_id IN (" . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'question_snapshots' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$this->home[ (int) $row['version_id'] ] = QuestionDisplay::from_json( (string) $row['display'], 1 === (int) $row['exact'] );
			}
		}
		$out = array();
		foreach ( $version_ids as $id ) {
			if ( null !== $this->home[ $id ] ) {
				$out[ $id ] = $this->home[ $id ];
			}
		}
		return $out;
	}

	public function translated( array $version_ids, string $lang ): array {
		$version_ids = CourseRepository::ids( $version_ids );
		if ( '' === $lang || array() === $version_ids ) {
			return array();
		}
		$memo = $this->translated[ $lang ] ?? array();
		$miss = array_values( array_diff( $version_ids, array_keys( $memo ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$memo[ $id ] = null;
			}
			$rows = Db::rows(

					'SELECT version_id, display FROM %i WHERE lang = %s AND frozen_at IS NOT NULL AND version_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'question_snapshots' ), $lang ), $miss )

			);
			foreach ( $rows as $row ) {
				$memo[ (int) $row['version_id'] ] = QuestionDisplay::texts_from_json( (string) $row['display'] );
			}
			$this->translated[ $lang ] = $memo;
		}
		$out = array();
		foreach ( $version_ids as $id ) {
			if ( null !== $memo[ $id ] ) {
				$out[ $id ] = $memo[ $id ];
			}
		}
		return $out;
	}

	public function prime( int $version_id, string $lang, string $json, bool $exact ): void {
		if ( '' === $lang ) {
			$this->home[ $version_id ] = QuestionDisplay::from_json( $json, $exact );
			return;
		}
		$this->translated[ $lang ][ $version_id ] = QuestionDisplay::texts_from_json( $json );
	}

	public function prime_missing( int $version_id ): void {
		$this->home[ $version_id ] = null;
	}

	public function forget(): void {
		$this->home       = array();
		$this->translated = array();
	}
}
