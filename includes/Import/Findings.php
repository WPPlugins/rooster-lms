<?php

namespace RoosterLMS\Import;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class Findings {

	public function add( int $run_id, string $check, ImportObject $type, int $object_id, array $detail = array() ): void {
		$check = substr( sanitize_key( $check ), 0, 32 );
		if ( array() === $detail ) {
			Db::query( 'INSERT INTO %i (run_id, check_key, object_type, object_id, status) VALUES (%d, %s, %d, %d, 1)', Db::table( 'findings' ), $run_id, $check, $type->value, max( 0, $object_id ) );
			return;
		}
		Db::query( 'INSERT INTO %i (run_id, check_key, object_type, object_id, detail, status) VALUES (%d, %s, %d, %d, %s, 1)', Db::table( 'findings' ), $run_id, $check, $type->value, max( 0, $object_id ), (string) wp_json_encode( $detail ) );
	}

	public function page( int $run_id, int $after_id = 0, int $limit = 100, int $offset = 0 ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT id, check_key, object_type, object_id, detail FROM %i WHERE run_id = %d AND id > %d ORDER BY id LIMIT %d OFFSET %d', Db::table( 'findings' ), $run_id, max( 0, $after_id ), max( 1, min( 500, $limit ) ), max( 0, $offset ) ) as $row ) {
			$detail = is_string( $row['detail'] ) ? json_decode( $row['detail'], true ) : null;
			$out[]  = array(
				'id'          => (int) $row['id'],
				'check'       => (string) $row['check_key'],
				'object_type' => (int) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
				'detail'      => is_array( $detail ) ? $detail : array(),
			);
		}
		return $out;
	}

	public function counts( int $run_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT check_key, COUNT(*) AS n FROM %i WHERE run_id = %d GROUP BY check_key ORDER BY check_key', Db::table( 'findings' ), $run_id ) as $row ) {
			$out[ (string) $row['check_key'] ] = (int) $row['n'];
		}
		return $out;
	}
}
