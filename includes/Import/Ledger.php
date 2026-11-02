<?php

namespace RoosterLMS\Import;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;

defined( 'ABSPATH' ) || exit;

final class Ledger {

	public function __construct( private readonly string $source ) {}

	public function source(): string {
		return $this->source;
	}

	public function get_many( string $source_type, array $keys ): array {
		$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		if ( array() === $keys ) {
			return array();
		}
		$out  = array();
		$rows = Db::rows(

				'SELECT * FROM %i WHERE source_lms = %s AND source_type = %s AND source_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')',
				array_merge( array( Db::table( 'import_map' ), $this->source, $source_type ), $keys )

		);
		foreach ( $rows as $row ) {
			$out[ (string) $row['source_key'] ] = LedgerEntry::from_row( $row );
		}
		return $out;
	}

	public function put( string $source_type, string $source_key, ImportObject $type, int $object_id, string $checksum, LedgerMode $mode, ?array $prev = null, int $run_id = 0 ): string {
		$source_type = substr( $source_type, 0, 24 );
		$source_key  = substr( $source_key, 0, 64 );
		$checksum    = substr( $checksum, 0, 40 );
		$prev_json   = null === $prev ? null : (string) wp_json_encode( $prev );
		return (string) Transaction::run(
			function () use ( $source_type, $source_key, $type, $object_id, $checksum, $mode, $prev_json, $run_id ): string {
			$row = Db::row( 'SELECT object_type, object_id, checksum, mode, prev_json FROM %i WHERE source_lms = %s AND source_type = %s AND source_key = %s FOR UPDATE', Db::table( 'import_map' ), $this->source, $source_type, $source_key );
				if ( null === $row ) {
					if ( null === $prev_json ) {
						Db::query( 'INSERT INTO %i (source_lms, source_type, source_key, object_type, object_id, run_id, checksum, mode) VALUES (%s, %s, %s, %d, %d, %d, %s, %d)', Db::table( 'import_map' ), $this->source, $source_type, $source_key, $type->value, $object_id, $run_id, $checksum, $mode->value );
					} else {
						Db::query( 'INSERT INTO %i (source_lms, source_type, source_key, object_type, object_id, run_id, checksum, mode, prev_json) VALUES (%s, %s, %s, %d, %d, %d, %s, %d, %s)', Db::table( 'import_map' ), $this->source, $source_type, $source_key, $type->value, $object_id, $run_id, $checksum, $mode->value, $prev_json );
					}
					return 'created';
				}
				if ( (string) $row['checksum'] === $checksum && (int) $row['object_type'] === $type->value && (int) $row['object_id'] === $object_id && (int) $row['mode'] === $mode->value ) {
					return 'unchanged';
				}
				$keep_prev = null === $row['prev_json'] && null !== $prev_json;
				if ( $keep_prev ) {
					Db::query( 'UPDATE %i SET object_type = %d, object_id = %d, checksum = %s, mode = %d, prev_json = %s WHERE source_lms = %s AND source_type = %s AND source_key = %s', Db::table( 'import_map' ), $type->value, $object_id, $checksum, $mode->value, $prev_json, $this->source, $source_type, $source_key );
				} else {
					Db::query( 'UPDATE %i SET object_type = %d, object_id = %d, checksum = %s, mode = %d WHERE source_lms = %s AND source_type = %s AND source_key = %s', Db::table( 'import_map' ), $type->value, $object_id, $checksum, $mode->value, $this->source, $source_type, $source_key );
				}
				return 'updated';
			}
		);
	}

	public function of_run( int $run_id, ImportObject $type, int $after_object, int $limit ): array {
		$rows = Db::rows(

				'SELECT * FROM %i WHERE run_id = %d AND object_type = %d AND object_id > %d AND source_lms = %s ORDER BY object_id, source_type, source_key LIMIT %d',
				Db::table( 'import_map' ),
				$run_id,
				$type->value,
				$after_object,
				$this->source,
				max( 1, $limit )

		);
		return array_map( array( LedgerEntry::class, 'from_row' ), $rows );
	}

	public function of_object( int $run_id, ImportObject $type, int $object_id ): array {
		$rows = Db::rows(

				'SELECT * FROM %i WHERE run_id = %d AND object_type = %d AND object_id = %d AND source_lms = %s ORDER BY source_type, source_key',
				Db::table( 'import_map' ),
				$run_id,
				$type->value,
				$object_id,
				$this->source

		);
		return array_map( array( LedgerEntry::class, 'from_row' ), $rows );
	}

	public function insert_many( array $rows, int $run_id ): void {
		if ( array() === $rows ) {
			return;
		}
		global $wpdb;
		$values = array();
		foreach ( $rows as $row ) {
			$values[] = null === $row['prev']
				? SqlPart::of( '(%s, %s, %s, %d, %d, %d, %s, %d, NULL)', $this->source, substr( $row['source_type'], 0, 24 ), substr( $row['source_key'], 0, 64 ), $row['object_type'], $row['object_id'], $run_id, substr( $row['checksum'], 0, 40 ), $row['mode'] )
				: SqlPart::of( '(%s, %s, %s, %d, %d, %d, %s, %d, %s)', $this->source, substr( $row['source_type'], 0, 24 ), substr( $row['source_key'], 0, 64 ), $row['object_type'], $row['object_id'], $run_id, substr( $row['checksum'], 0, 40 ), $row['mode'], $row['prev'] );
		}
		Db::query( SqlPart::of( 'INSERT INTO %i (source_lms, source_type, source_key, object_type, object_id, run_id, checksum, mode, prev_json) VALUES ', Db::table( 'import_map' ) )->add( SqlPart::join( ', ', $values ) ) );
	}

	public function refresh_prev( string $source_type, string $source_key, array $prev, int $run_id ): bool {
		return Db::query(

				'UPDATE %i SET prev_json = %s, run_id = %d WHERE source_lms = %s AND source_type = %s AND source_key = %s',
				Db::table( 'import_map' ),
				(string) wp_json_encode( $prev ),
				$run_id,
				$this->source,
				substr( $source_type, 0, 24 ),
				substr( $source_key, 0, 64 )

		) > 0;
	}

	public function forget_type( int $run_id, string $source_type, int $limit = 1000 ): int {
		return Db::query( 'DELETE FROM %i WHERE run_id = %d AND source_lms = %s AND source_type = %s LIMIT %d', Db::table( 'import_map' ), $run_id, $this->source, substr( $source_type, 0, 24 ), max( 1, $limit ) );
	}

	public function forget_key( int $run_id, string $source_type, string $source_key ): void {
		Db::query( 'DELETE FROM %i WHERE run_id = %d AND source_lms = %s AND source_type = %s AND source_key = %s', Db::table( 'import_map' ), $run_id, $this->source, substr( $source_type, 0, 24 ), substr( $source_key, 0, 64 ) );
	}

	public function forget( int $run_id, ImportObject $type, array $object_ids ): void {
		$object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ), static fn( int $id ): bool => $id >= 0 ) ) );
		if ( array() === $object_ids ) {
			return;
		}
		Db::query(

				'DELETE FROM %i WHERE run_id = %d AND object_type = %d AND source_lms = %s AND object_id IN (' . implode( ',', array_fill( 0, count( $object_ids ), '%d' ) ) . ')',
				array_merge( array( Db::table( 'import_map' ), $run_id, $type->value, $this->source ), $object_ids )

		);
	}
}
