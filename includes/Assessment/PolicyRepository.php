<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class PolicyRepository {

	private array $memo = array();

	public function layers( int $item_id, int $org_id, int $cohort_id ): array {
		$out = array();
		foreach ( $this->rows( $item_id, $org_id, $cohort_id ) as $level => $row ) {
			$out[ $level ] = $row['values'];
		}
		return $out;
	}

	public function rows( int $item_id, int $org_id, int $cohort_id ): array {
		$item_id   = max( 0, $item_id );
		$org_id    = max( 0, $org_id );
		$cohort_id = $org_id > 0 ? max( 0, $cohort_id ) : 0;
		$key       = $item_id . ':' . $org_id . ':' . $cohort_id;
		if ( isset( $this->memo[ $key ] ) ) {
			return $this->memo[ $key ];
		}
		if ( ! self::any() ) {
			$this->memo[ $key ] = array();
			return array();
		}
		$rows = Db::rows(

				'SELECT item_id, org_id, cohort_id, policy, locks FROM %i WHERE item_id IN (0, %d) AND org_id IN (0, %d) AND cohort_id IN (0, %d) AND NOT (item_id = 0 AND org_id = 0)',
				Db::table( 'assessment_policies' ),
				$item_id,
				$org_id,
				$cohort_id

		);
		$this->prime( $item_id, $org_id, $cohort_id, $rows );
		return $this->memo[ $key ];
	}

	public function prime( int $item_id, int $org_id, int $cohort_id, array $rows ): void {
		$out = array();
		foreach ( $rows as $row ) {
			$level = PolicyLevel::of_row( (int) $row['item_id'], (int) $row['org_id'], (int) $row['cohort_id'] );
			if ( null === $level ) {
				continue;
			}
			$out[ $level->value ] = array(
				'values'    => PolicyValues::from_json( (string) $row['policy'] ),
				'locks'     => (int) $row['locks'],
				'item_id'   => (int) $row['item_id'],
				'org_id'    => (int) $row['org_id'],
				'cohort_id' => (int) $row['cohort_id'],
			);
		}
		ksort( $out );
		$this->memo[ max( 0, $item_id ) . ':' . max( 0, $org_id ) . ':' . ( $org_id > 0 ? max( 0, $cohort_id ) : 0 ) ] = $out;
	}

	public function prime_org( array $item_ids, int $org_id ): void {
		$item_ids = CourseRepository::ids( $item_ids );
		$miss     = array_values( array_filter( $item_ids, fn( int $id ): bool => ! isset( $this->memo[ $id . ':' . max( 0, $org_id ) . ':0' ] ) ) );
		if ( array() === $miss ) {
			return;
		}
		if ( ! self::any() ) {
			foreach ( $miss as $id ) {
				$this->memo[ $id . ':' . max( 0, $org_id ) . ':0' ] = array();
			}
			return;
		}
		$items = array_merge( array( 0 ), $miss );
		$rows  = Db::rows( 'SELECT item_id, org_id, cohort_id, policy, locks FROM %i WHERE item_id IN (' . implode( ',', array_fill( 0, count( $items ), '%d' ) ) . ') AND org_id IN (0, %d) AND cohort_id = 0 AND NOT (item_id = 0 AND org_id = 0)', array_merge( array( Db::table( 'assessment_policies' ) ), $items, array( max( 0, $org_id ) ) ) );
		foreach ( $miss as $id ) {
			$this->prime( $id, $org_id, 0, array_values( array_filter( $rows, static fn( array $r ): bool => 0 === (int) $r['item_id'] || $id === (int) $r['item_id'] ) ) );
		}
	}

	public function put( int $item_id, int $org_id, int $cohort_id, ?PolicyValues $values, int $locks ): void {
		$level = PolicyLevel::of_row( $item_id, $org_id, $cohort_id );
		if ( null === $level ) {
			return;
		}
		foreach ( array_keys( $this->memo ) as $key ) {
			list( $i, $o, $c ) = array_map( 'intval', explode( ':', (string) $key ) );
			if ( ! in_array( $item_id, array( 0, $i ), true ) || ! in_array( $org_id, array( 0, $o ), true ) || ! in_array( $cohort_id, array( 0, $c ), true ) ) {
				continue;
			}
			if ( null === $values ) {
				unset( $this->memo[ $key ][ $level->value ] );
				continue;
			}
			$this->memo[ $key ][ $level->value ] = array(
				'values'    => $values,
				'locks'     => $locks,
				'item_id'   => $item_id,
				'org_id'    => $org_id,
				'cohort_id' => $cohort_id,
			);
			ksort( $this->memo[ $key ] );
		}
	}

	public function locks( int $item_id ): int {
		return (int) ( $this->rows( $item_id, 0, 0 )[ PolicyLevel::PLACEMENT->value ]['locks'] ?? 0 );
	}

	public function placements( array $item_ids ): array {
		$item_ids = CourseRepository::ids( $item_ids );
		if ( array() === $item_ids || ! self::any() ) {
			return array();
		}
		$out  = array();
		$miss = array();
		foreach ( $item_ids as $id ) {
			if ( isset( $this->memo[ $id . ':0:0' ] ) ) {
				$row = $this->memo[ $id . ':0:0' ][ PolicyLevel::PLACEMENT->value ] ?? null;
				if ( null !== $row ) {
					$out[ $id ] = array(
						'values' => $row['values'],
						'locks'  => $row['locks'],
					);
				}
			} else {
				$miss[] = $id;
			}
		}
		if ( array() !== $miss ) {
			$found = array();
			foreach ( Db::rows( 'SELECT item_id, org_id, cohort_id, policy, locks FROM %i WHERE item_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') AND org_id = 0 AND cohort_id = 0', array_merge( array( Db::table( 'assessment_policies' ) ), $miss ) ) as $row ) {
				$found[ (int) $row['item_id'] ] = $row;
			}
			foreach ( $miss as $id ) {
				$this->prime( $id, 0, 0, isset( $found[ $id ] ) ? array( $found[ $id ] ) : array() );
				if ( isset( $found[ $id ] ) ) {
					$out[ $id ] = array(
						'values' => PolicyValues::from_json( (string) $found[ $id ]['policy'] ),
						'locks'  => (int) $found[ $id ]['locks'],
					);
				}
			}
		}
		ksort( $out );
		return $out;
	}

	public static function any(): bool {
		return true === Settings::get( 'policies_in_use' );
	}

	public function forget(): void {
		$this->memo = array();
	}
}
