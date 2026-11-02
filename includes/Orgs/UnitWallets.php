<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class UnitWallets {

	public const FILTER = 'rooster_lms_wallet_kinds';

	public const SEATS = 'seats';

	public static function kinds(): array {
		$kinds = array(
			self::SEATS => array(
				'label'   => __( 'Seats', 'rooster-lms' ),
				'balance' => array( self::class, 'seats_balance' ),
				'url'     => array( self::class, 'seats_url' ),
				'nearest' => array( self::class, 'seats_nearest' ),
			),
		);
		$filtered = apply_filters( 'rooster_lms_wallet_kinds', $kinds );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $kinds as $key => $kind ) {
			$key = is_string( $key ) ? sanitize_key( $key ) : '';
			if ( '' === $key || ! is_array( $kind ) || ! isset( $kind['label'] ) || ! is_string( $kind['label'] ) || '' === $kind['label'] || ! is_callable( $kind['balance'] ?? null ) || ! is_callable( $kind['url'] ?? null ) ) {
				continue;
			}
			$entry = array(
				'label'   => $kind['label'],
				'balance' => $kind['balance'],
				'url'     => $kind['url'],
			);
			if ( is_callable( $kind['nearest'] ?? null ) ) {
				$entry['nearest'] = $kind['nearest'];
			}
			$out[ $key ] = $entry;
		}
		return $out;
	}

	public static function nearest( int $unit_id, string $kind ): ?int {
		$kinds = self::kinds();
		$chain = self::chain( $unit_id );
		if ( ! isset( $kinds[ $kind ] ) || array() === $chain ) {
			return null;
		}
		if ( isset( $kinds[ $kind ]['nearest'] ) ) {
			$found = call_user_func( $kinds[ $kind ]['nearest'], $chain );
			return is_int( $found ) && $found > 0 ? $found : null;
		}
		foreach ( $chain as $id ) {
			if ( null !== call_user_func( $kinds[ $kind ]['balance'], array( $id ) ) ) {
				return $id;
			}
		}
		return null;
	}

	public static function balances( int $unit_id ): array {
		$chain = self::chain( $unit_id );
		$out   = array();
		foreach ( self::kinds() as $key => $kind ) {
			$value       = array() === $chain ? null : call_user_func( $kind['balance'], $chain );
			$out[ $key ] = is_int( $value ) ? $value : null;
		}
		return $out;
	}

	public static function own_balances( array $unit_ids ): array {
		$ids = array();
		foreach ( $unit_ids as $id ) {
			if ( (int) $id > 0 ) {
				$ids[ (int) $id ] = (int) $id;
			}
		}
		$out = array();
		if ( array() === $ids ) {
			return $out;
		}
		foreach ( self::kinds() as $key => $kind ) {
			if ( self::SEATS === $key && array( self::class, 'seats_balance' ) === $kind['balance'] ) {
				foreach ( self::seats_free( self::seats_pools( array_values( $ids ) ) ) as $unit => $free ) {
					$out[ $unit ][ $key ] = $free;
				}
				continue;
			}
			foreach ( $ids as $id ) {
				$value = call_user_func( $kind['balance'], array( $id ) );
				if ( is_int( $value ) ) {
					$out[ $id ][ $key ] = $value;
				}
			}
		}
		return $out;
	}

	public static function chain( int $unit_id ): array {
		return $unit_id > 0 ? array_reverse( Services::org_unit_repo()->ancestor_ids( $unit_id ) ) : array();
	}

	public static function seats_nearest( array $leaf_to_root ): ?int {
		$units = Services::org_unit_repo()->get_many( $leaf_to_root );
		foreach ( $leaf_to_root as $id ) {
			$unit = $units[ (int) $id ] ?? null;
			if ( null !== $unit && $unit->is_active() && null !== $unit->seat_limit ) {
				return $unit->id;
			}
		}
		return null;
	}

	public static function seats_balance( array $leaf_to_root ): ?int {
		$free = self::seats_free( self::seats_pools( $leaf_to_root ) );
		return array() === $free ? null : min( $free );
	}

	public static function seats_pools( array $leaf_to_root ): array {
		$units = Services::org_unit_repo()->get_many( $leaf_to_root );
		$out   = array();
		foreach ( $leaf_to_root as $id ) {
			$unit = $units[ (int) $id ] ?? null;
			if ( null !== $unit && $unit->is_active() && null !== $unit->seat_limit ) {
				$out[] = $unit->id;
			}
		}
		return $out;
	}

	public static function seats_free( array $pool_ids ): array {
		$units  = Services::org_unit_repo()->get_many( $pool_ids );
		$by_org = array();
		foreach ( $pool_ids as $id ) {
			$unit = $units[ (int) $id ] ?? null;
			if ( null !== $unit && null !== $unit->seat_limit ) {
				$by_org[ $unit->org_id ][] = $unit->id;
			}
		}
		$taken = array();
		foreach ( $by_org as $org_id => $ids ) {
			$taken += MemberService::pool_learners( (int) $org_id, $ids, 0, false, self::multi_unit( (int) $org_id ) );
		}
		$out = array();
		foreach ( $pool_ids as $id ) {
			$unit = $units[ (int) $id ] ?? null;
			if ( null !== $unit && null !== $unit->seat_limit ) {
				$out[ $unit->id ] = max( 0, $unit->seat_limit - ( $taken[ $unit->id ] ?? 0 ) );
			}
		}
		return $out;
	}

	public static function seats_url( int $unit_id ): string {
		$unit = Services::org_unit_repo()->get( $unit_id );
		if ( null === $unit || ! current_user_can( 'rooster_lms_manage_orgs' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return '';
		}
		return \RoosterLMS\Admin\AdminModule::page_url(
			\RoosterLMS\Admin\AdminModule::SEAT_POOLS_SLUG,
			array(
				'action' => 'edit',
				'id'     => $unit->id,
			)
		);
	}

	public static function learners_in( int $org_id, int $unit_id ): int {
		if ( self::multi_unit( $org_id ) ) {
			return count( Services::placement_repo()->members_in_subtrees( $org_id, array( $unit_id ), MemberRole::LEARNER->value ) );
		}
		global $wpdb;
		return (int) Db::value(
			SqlPart::of( 'SELECT COUNT(*) FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0', Db::table( 'org_members' ), $org_id, MemberRole::LEARNER->value )->add( OrgUnitRepository::subtree_where( 'm.location_id', array( $unit_id ) ) )
		);
	}

	private static function multi_unit( int $org_id ): bool {
		$seen = Services::member_repo()->org_settings_seen( $org_id );
		if ( null !== $seen ) {
			return $seen->multi_unit;
		}
		return OrgScope::for_user( get_current_user_id() )->multi_unit( $org_id );
	}
}
