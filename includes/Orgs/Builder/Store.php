<?php

namespace RoosterLMS\Orgs\Builder;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;

defined( 'ABSPATH' ) || exit;

final class Store {

	public const KEEP_HOURS = 48;

	public const PRUNE_BATCH = 5000;

	public static function claim( int $org_id, string $op_key, int $user_id, int &$row_id ): ?array {
		$row_id = 0;
		if ( Db::query( "INSERT IGNORE INTO %i (org_id, op_key, user_id, created_at, result) VALUES (%d, %s, %d, %s, '{}')", Db::table( 'structure_ops' ), $org_id, $op_key, $user_id, Transaction::now() ) > 0 ) {
			$row_id = Db::insert_id();
			return null;
		}
		$row = Db::row( 'SELECT id, user_id, result FROM %i WHERE org_id = %d AND op_key = %s FOR UPDATE', Db::table( 'structure_ops' ), $org_id, $op_key );
		if ( null === $row ) {
			return null;
		}
		$result = json_decode( (string) $row['result'], true );
		return array(
			'id'      => (int) $row['id'],
			'user_id' => (int) $row['user_id'],
			'result'  => is_array( $result ) ? $result : array(),
		);
	}

	public static function finish( int $row_id, array $result, array $receipt ): void {
		$json = (string) wp_json_encode( $result );
		if ( array() === $receipt ) {
			Db::query( 'UPDATE %i SET result = %s WHERE id = %d', Db::table( 'structure_ops' ), $json, $row_id );
			return;
		}
		Db::query( 'UPDATE %i SET result = %s, receipt = %s WHERE id = %d', Db::table( 'structure_ops' ), $json, (string) wp_json_encode( $receipt ), $row_id );
	}

	public static function receipt( int $org_id, string $op_key ): ?array {
		$row = Db::row( 'SELECT id, receipt FROM %i WHERE org_id = %d AND op_key = %s FOR UPDATE', Db::table( 'structure_ops' ), $org_id, $op_key );
		if ( null === $row || null === $row['receipt'] ) {
			return null;
		}
		$receipt = json_decode( (string) $row['receipt'], true );
		return is_array( $receipt ) && array() !== $receipt && array_is_list( $receipt ) ? array(
			'id'      => (int) $row['id'],
			'receipt' => $receipt,
		) : null;
	}

	public static function spend( int $row_id ): void {
		Db::query( 'UPDATE %i SET receipt = NULL WHERE id = %d', Db::table( 'structure_ops' ), $row_id );
	}

	public static function recorded( int $org_id, int $id, string $field = 'created' ): bool {
		$field = 'types_added' === $field ? 'types_added' : 'created';
		return null !== Db::value( 'SELECT id FROM %i WHERE org_id = %d AND JSON_CONTAINS(result, %s, %s) LIMIT 1 FOR UPDATE', Db::table( 'structure_ops' ), $org_id, (string) $id, '$.' . $field );
	}

	public static function member_roles( int $org_id, int $user_id ): ?int {
		$roles = Db::value( 'SELECT roles FROM %i WHERE org_id = %d AND user_id = %d AND left_at IS NULL FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
		return null === $roles ? null : (int) $roles;
	}

	public static function open_assignment( int $org_id, int $user_id, int $unit_id ): ?array {
		return Db::row( 'SELECT id, roles, starts_on, ends_on FROM %i WHERE org_id = %d AND user_id = %d AND unit_id = %d AND open_slot = 1 FOR UPDATE', Db::table( 'role_assignments' ), $org_id, $user_id, $unit_id );
	}

	public static function assignment( int $org_id, int $id, bool $lock = true ): ?array {
		if ( ! $lock ) {
			return Db::row( 'SELECT id, org_id, user_id, unit_id FROM %i WHERE id = %d AND org_id = %d /* stable under tree lock */', Db::table( 'role_assignments' ), $id, $org_id );
		}
		return Db::row( 'SELECT id, org_id, user_id, unit_id, roles, open_slot, starts_on, ends_on FROM %i WHERE id = %d AND org_id = %d FOR UPDATE', Db::table( 'role_assignments' ), $id, $org_id );
	}

	public static function prune( string $before = '' ): int {
		$before = '' !== $before ? $before : gmdate( 'Y-m-d H:i:s', Clock::timestamp() - self::KEEP_HOURS * HOUR_IN_SECONDS );
		$total  = 0;
		do {
			$gone   = Db::query( 'DELETE FROM %i WHERE created_at < %s LIMIT %d', Db::table( 'structure_ops' ), $before, self::PRUNE_BATCH );
			$total += $gone;
		} while ( $gone >= self::PRUNE_BATCH );
		return $total;
	}
}
