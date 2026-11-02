<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class CatalogueRepository {

	private array $memo = array();

	public function course_ids( OrgScope $scope, int $org_id ): array {
		$scope->require_reports( $org_id );
		return array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE org_id = %d ORDER BY added_at, course_id', Db::table( 'org_catalogue' ), $org_id ) );
	}

	public function contains( int $org_id, array $course_ids ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		$miss       = array();
		foreach ( $course_ids as $id ) {
			if ( ! isset( $this->memo[ $org_id . ':' . $id ] ) ) {
				$miss[]                            = $id;
				$this->memo[ $org_id . ':' . $id ] = false;
			}
		}
		if ( array() !== $miss && $org_id > 0 ) {
			$found = Db::col(

					'SELECT course_id FROM %i WHERE org_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'org_catalogue' ), $org_id ), $miss )

			);
			foreach ( $found as $id ) {
				$this->memo[ $org_id . ':' . (int) $id ] = true;
			}
		}
		$out = array();
		foreach ( $course_ids as $id ) {
			$out[ $id ] = $this->memo[ $org_id . ':' . $id ];
		}
		return $out;
	}

	public function prime( int $org_id, array $course_bool ): void {
		foreach ( $course_bool as $course_id => $listed ) {
			$key = $org_id . ':' . (int) $course_id;
			if ( ! isset( $this->memo[ $key ] ) ) {
				$this->memo[ $key ] = (bool) $listed;
			}
		}
	}

	public function forget(): void {
		$this->memo = array();
	}
}
