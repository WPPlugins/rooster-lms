<?php

namespace RoosterLMS\Import;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;

defined( 'ABSPATH' ) || exit;

final class ArchiveRepository {

	public const ORPHAN = 1;

	public const AWAITING_API = 2;

	public const ORDER_HISTORY = 3;

	public function put( int $run_id, string $source, string $table, string $key, int $user_id, int $course_id, int $reason, array $payload ): bool {
		$json = (string) wp_json_encode( $payload );
		return (bool) Transaction::run(
			static function () use ( $run_id, $source, $table, $key, $user_id, $course_id, $reason, $json ): bool {
			$row = Db::row( 'SELECT id, payload, reason, user_id, course_id FROM %i WHERE source_lms = %s AND source_table = %s AND source_key = %s FOR UPDATE', Db::table( 'import_archive' ), $source, $table, $key );
				if ( null === $row ) {
					Db::query( 'INSERT INTO %i (run_id, source_lms, source_table, source_key, user_id, course_id, reason, payload, archived_at) VALUES (%d, %s, %s, %s, %d, %d, %d, %s, %s)', Db::table( 'import_archive' ), $run_id, $source, $table, $key, $user_id, $course_id, $reason, $json, Clock::now() );
					return true;
				}
				if ( (string) $row['payload'] === $json && (int) $row['reason'] === $reason && (int) $row['user_id'] === $user_id && (int) $row['course_id'] === $course_id ) {
					return false;
				}
				Db::query( 'UPDATE %i SET payload = %s, reason = %d, user_id = %d, course_id = %d WHERE id = %d', Db::table( 'import_archive' ), $json, $reason, $user_id, $course_id, (int) $row['id'] );
				return true;
			}
		);
	}

	public function delete_run( int $run_id, int $limit ): int {
		return Db::query( 'DELETE FROM %i WHERE run_id = %d ORDER BY id LIMIT %d', Db::table( 'import_archive' ), $run_id, max( 1, $limit ) );
	}

	public function delete_run_table( int $run_id, string $source, string $table, int $limit ): int {
		return Db::query( 'DELETE FROM %i WHERE run_id = %d AND source_lms = %s AND source_table = %s ORDER BY id LIMIT %d', Db::table( 'import_archive' ), $run_id, $source, $table, max( 1, $limit ) );
	}

	public function delete_key( string $source, string $table, string $key ): bool {
		return Db::query( 'DELETE FROM %i WHERE source_lms = %s AND source_table = %s AND source_key = %s', Db::table( 'import_archive' ), $source, $table, $key ) > 0;
	}

	public function delete_user( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		return Db::query( 'DELETE FROM %i WHERE user_id = %d', Db::table( 'import_archive' ), $user_id );
	}

	public function count_run( int $run_id ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE run_id = %d', Db::table( 'import_archive' ), $run_id );
	}
}
