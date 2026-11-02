<?php

namespace RoosterLMS\Import\ERoom;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Snapshot {

	private const OCCURRENCE_COLUMNS = array( 'id', 'starts_at', 'ends_at', 'provider_ref', 'state' );

	public static function take( int $session_id ): ?array {
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'live_sessions' ), $session_id );
		if ( null === $row ) {
			return null;
		}
		unset( $row['id'] );
		$occurrences = Db::rows( 'SELECT id, starts_at, ends_at, provider_ref, state FROM %i WHERE session_id = %d ORDER BY id', Db::table( 'live_occurrences' ), $session_id );
		return array(
			'row'         => $row,
			'occurrences' => array_values( $occurrences ),
		);
	}

	public static function restore( int $session_id, array $snapshot ): bool {
		$row = is_array( $snapshot['row'] ?? null ) ? $snapshot['row'] : array();
		if ( array() === $row ) {
			return false;
		}
		$done = (bool) Transaction::run(
			static function () use ( $session_id, $row, $snapshot ): bool {
				global $wpdb;
				$table = Db::table( 'live_sessions' );
				if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', $table, $session_id ) ) {
					return false;
				}
				$columns = array_map( 'strval', array_keys( (array) Db::row( 'SELECT * FROM %i WHERE id = %d', $table, $session_id ) ) );
				$parts   = array();
				foreach ( $row as $column => $value ) {
					if ( 'id' === $column || ! in_array( (string) $column, $columns, true ) ) {
						continue;
					}
					$parts[] = null === $value ? SqlPart::of( '%i = NULL', (string) $column ) : SqlPart::of( '%i = %s', (string) $column, (string) $value );
				}
				if ( array() !== $parts ) {
					Db::query( SqlPart::of( 'UPDATE %i SET ', $table )->add( SqlPart::join( ', ', $parts ) )->add( SqlPart::of( ' WHERE id = %d', $session_id ) ) );
				}
				$occ  = Db::table( 'live_occurrences' );
				$kept = array();
				foreach ( (array) ( $snapshot['occurrences'] ?? array() ) as $o ) {
					if ( ! is_array( $o ) || ! isset( $o['id'], $o['starts_at'], $o['ends_at'] ) ) {
						continue;
					}
					$kept[] = (int) $o['id'];
					$exists = null !== Db::value( 'SELECT id FROM %i WHERE id = %d AND session_id = %d', $occ, (int) $o['id'], $session_id );
					if ( $exists ) {
						Db::query( 'UPDATE %i SET starts_at = %s, ends_at = %s, provider_ref = %s, state = %d WHERE id = %d', $occ, (string) $o['starts_at'], (string) $o['ends_at'], (string) ( $o['provider_ref'] ?? '' ), (int) ( $o['state'] ?? 1 ), (int) $o['id'] );
					} else {
						Db::query( 'INSERT IGNORE INTO %i (id, session_id, starts_at, ends_at, provider_ref, state) VALUES (%d, %d, %s, %s, %s, %d)', $occ, (int) $o['id'], $session_id, (string) $o['starts_at'], (string) $o['ends_at'], (string) ( $o['provider_ref'] ?? '' ), (int) ( $o['state'] ?? 1 ) );
					}
				}
				$extra = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE session_id = %d', $occ, $session_id ) );
				$extra = array_values( array_diff( $extra, $kept ) );
				if ( array() !== $extra ) {
					Db::query( 'DELETE FROM %i WHERE occurrence_id IN (' . implode( ',', array_fill( 0, count( $extra ), '%d' ) ) . ')', array_merge( array( Db::table( 'attendance' ) ), $extra ) );
					Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $extra ), '%d' ) ) . ')', array_merge( array( $occ ), $extra ) );
				}
				return true;
			}
		);
		Services::live_session_repo()->forget();
		return $done;
	}

	public static function occurrence_columns(): array {
		return self::OCCURRENCE_COLUMNS;
	}
}
