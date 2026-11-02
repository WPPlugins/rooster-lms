<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class CohortRepository {

	private array $memo = array();

	public function get( int $id ): ?Cohort {
		if ( $id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $id, $this->memo ) ) {
			$row               = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'cohorts' ), $id );
			$this->memo[ $id ] = null === $row ? null : Cohort::from_row( $row );
		}
		return $this->memo[ $id ];
	}

	public function get_many( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$need = array_values( array_filter( $ids, fn( int $id ): bool => ! array_key_exists( $id, $this->memo ) ) );
		if ( array() !== $need ) {
			foreach ( $need as $id ) {
				$this->memo[ $id ] = null;
			}
			foreach ( Db::rows( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $need ), '%d' ) ) . ')', array_merge( array( Db::table( 'cohorts' ) ), $need ) ) as $row ) {
				$cohort                    = Cohort::from_row( $row );
				$this->memo[ $cohort->id ] = $cohort;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== ( $this->memo[ $id ] ?? null ) ) {
				$out[ $id ] = $this->memo[ $id ];
			}
		}
		return $out;
	}

	public function for_org( int $org_id, int $course_id = 0, bool $archived = false, int $kind = 0, int $unit_id = 0, ?array $within = null, int $limit = 500 ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT * FROM %i WHERE org_id = %d', Db::table( 'cohorts' ), $org_id );
		if ( $course_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND course_id = %d', $course_id ) );
		}
		if ( ! $archived ) {
			$sql = $sql->add( SqlPart::of( ' AND state = %d', Cohort::ACTIVE ) );
		}
		if ( $kind > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND kind = %d', $kind ) );
		}
		if ( $unit_id > 0 ) {
			$sql = $sql->add( OrgUnitRepository::subtree_where( 'unit_id', array( $unit_id ) ) );
		}
		if ( null !== $within ) {
			$units = array_values( array_filter( array_map( 'intval', $within ), static fn( int $id ): bool => $id > 0 ) );
			if ( array() === $units ) {
				$sql = $sql->add( ' AND unit_id = 0' );
			} else {
				$below = SqlPart::of( 'SELECT p.descendant_id FROM %i p WHERE p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_unit_paths' ) ), $units ) );
				$above = SqlPart::of( 'SELECT a.ancestor_id FROM %i a WHERE a.descendant_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_unit_paths' ) ), $units ) );
				$sql = $sql->add( SqlPart::of( ' AND ( unit_id = 0 OR unit_id IN (' )->add( $below )->add( ') OR unit_id IN (' )->add( $above )->add( ') )' ) );
			}
		}
		return $this->typed( Db::rows( $sql->add( ' ORDER BY starts_at DESC, id DESC' )->add( $limit > 0 ? SqlPart::of( ' LIMIT %d', $limit ) : SqlPart::of( '' ) ) ) );
	}

	public function state_counts( int $org_id, int $course_id = 0, int $kind = 0, int $unit_id = 0, ?array $within = null ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT state, COUNT(*) AS n FROM %i WHERE org_id = %d', Db::table( 'cohorts' ), $org_id );
		if ( $course_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND course_id = %d', $course_id ) );
		}
		if ( $kind > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND kind = %d', $kind ) );
		}
		if ( $unit_id > 0 ) {
			$sql = $sql->add( OrgUnitRepository::subtree_where( 'unit_id', array( $unit_id ) ) );
		}
		if ( null !== $within ) {
			$units = array_values( array_filter( array_map( 'intval', $within ), static fn( int $id ): bool => $id > 0 ) );
			if ( array() === $units ) {
				$sql = $sql->add( ' AND unit_id = 0' );
			} else {
				$below = SqlPart::of( 'SELECT p.descendant_id FROM %i p WHERE p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_unit_paths' ) ), $units ) );
				$above = SqlPart::of( 'SELECT a.ancestor_id FROM %i a WHERE a.descendant_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_unit_paths' ) ), $units ) );
				$sql = $sql->add( SqlPart::of( ' AND ( unit_id = 0 OR unit_id IN (' )->add( $below )->add( ') OR unit_id IN (' )->add( $above )->add( ') )' ) );
			}
		}
		$out = array();
		foreach ( Db::rows( $sql->add( ' GROUP BY state' ) ) as $row ) {
			$out[ (int) $row['state'] ] = (int) $row['n'];
		}
		return $out;
	}

	public function for_programme( int $programme_id, bool $archived = false ): array {
		if ( $programme_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT * FROM %i WHERE programme_id = %d', Db::table( 'cohorts' ), $programme_id );
		if ( ! $archived ) {
			$sql = $sql->add( SqlPart::of( ' AND state = %d', Cohort::ACTIVE ) );
		}
		return $this->typed( Db::rows( $sql->add( ' ORDER BY starts_at DESC, id DESC LIMIT 500' ) ) );
	}

	public function memberships( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		return $this->typed( Db::rows( 'SELECT c.* FROM %i cm JOIN %i c ON c.id = cm.cohort_id WHERE cm.user_id = %d AND cm.left_at IS NULL ORDER BY c.starts_at DESC, c.id DESC LIMIT 500', Db::table( 'cohort_members' ), Db::table( 'cohorts' ), $user_id ) );
	}

	public function member_counts( array $ids, ?OrgScope $scope = null, int $org_id = 0 ): array {
		$ids = CourseRepository::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		list( $intakes, $programmes ) = $this->split( $ids );
		global $wpdb;
		$within = SqlPart::of( '' );
		if ( null !== $scope && $org_id > 0 ) {
			$predicate = Branch::where( $scope, $org_id, 'rlm', OrgScope::REPORT_MASK );
			if ( ! $predicate->is_empty() ) {
				$within = SqlPart::of( ' AND user_id IN (SELECT rlm.user_id FROM %i rlm WHERE rlm.org_id = %d AND rlm.left_at IS NULL', Db::table( 'org_members' ), $org_id )->add( $predicate )->add( ')' );
			}
		}
		$out = array();
		if ( array() !== $intakes ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT cohort_id, COUNT(*) AS n FROM %i WHERE cohort_id IN (' . implode( ',', array_fill( 0, count( $intakes ), '%d' ) ) . ') AND revoked_at IS NULL', array_merge( array( Db::table( 'grants' ) ), $intakes ) )->add( $within )->add( ' GROUP BY cohort_id' ) ) as $row ) {
				$out[ (int) $row['cohort_id'] ] = (int) $row['n'];
			}
		}
		if ( array() !== $programmes ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT cohort_id, COUNT(*) AS n FROM %i WHERE cohort_id IN (' . implode( ',', array_fill( 0, count( $programmes ), '%d' ) ) . ') AND left_at IS NULL', array_merge( array( Db::table( 'cohort_members' ) ), $programmes ) )->add( $within )->add( ' GROUP BY cohort_id' ) ) as $row ) {
				$out[ (int) $row['cohort_id'] ] = (int) $row['n'];
			}
		}
		return $out;
	}

	public function member_ids( int $id ): array {
		if ( $id <= 0 ) {
			return array();
		}
		$cohort = $this->get( $id );
		if ( null !== $cohort && $cohort->is_programme() ) {
			return array_map( 'intval', Db::col( 'SELECT user_id FROM %i WHERE cohort_id = %d AND left_at IS NULL ORDER BY user_id LIMIT 5000', Db::table( 'cohort_members' ), $id ) );
		}
		return array_map( 'intval', Db::col( 'SELECT user_id FROM %i WHERE cohort_id = %d AND revoked_at IS NULL ORDER BY user_id LIMIT 5000', Db::table( 'grants' ), $id ) );
	}

	public function member_ids_after( int $id, int $after, int $limit ): array {
		if ( $id <= 0 ) {
			return array();
		}
		global $wpdb;
		$cohort = $this->get( $id );
		$sql    = null !== $cohort && $cohort->is_programme()
			? SqlPart::of( 'SELECT user_id FROM %i WHERE cohort_id = %d AND left_at IS NULL AND user_id > %d ORDER BY user_id LIMIT %d', Db::table( 'cohort_members' ), $id, max( 0, $after ), max( 1, $limit ) )
			: SqlPart::of( 'SELECT DISTINCT user_id FROM %i WHERE cohort_id = %d AND revoked_at IS NULL AND user_id > %d ORDER BY user_id LIMIT %d', Db::table( 'grants' ), $id, max( 0, $after ), max( 1, $limit ) );
		return array_map( 'intval', Db::col( $sql ) );
	}

	public function is_member( int $id, int $user_id ): bool {
		$cohort = $this->get( $id );
		if ( null === $cohort || $user_id <= 0 ) {
			return false;
		}
		global $wpdb;
		$sql = $cohort->is_programme()
			? SqlPart::of( 'SELECT 1 FROM %i WHERE cohort_id = %d AND user_id = %d AND left_at IS NULL', Db::table( 'cohort_members' ), $id, $user_id )
			: SqlPart::of( 'SELECT 1 FROM %i WHERE cohort_id = %d AND user_id = %d AND revoked_at IS NULL LIMIT 1', Db::table( 'grants' ), $id, $user_id );
		return null !== Db::value( $sql );
	}

	public function prime( Cohort $cohort ): void {
		$this->memo[ $cohort->id ] = $cohort;
	}

	public function forget(): void {
		$this->memo = array();
	}

	private function split( array $ids ): array {
		$cohorts    = $this->get_many( $ids );
		$intakes    = array();
		$programmes = array();
		foreach ( $ids as $id ) {
			if ( isset( $cohorts[ $id ] ) && $cohorts[ $id ]->is_programme() ) {
				$programmes[] = $id;
			} else {
				$intakes[] = $id;
			}
		}
		return array( $intakes, $programmes );
	}

	private function typed( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$cohort                    = Cohort::from_row( $row );
			$this->memo[ $cohort->id ] = $cohort;
			$out[]                     = $cohort;
		}
		return $out;
	}
}
