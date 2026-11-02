<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;

defined( 'ABSPATH' ) || exit;

final class UserData {

	public const MAX_BYTES = 1048576;

	public static function get( int $content_id, int $user_id, int $unit_id, int $cycle, string $data_type, int $sub = 0 ): ?string {
		return Db::value( 'SELECT data FROM %i WHERE content_id = %d AND user_id = %d AND unit_id = %d AND cycle = %d AND data_type = %s AND sub_content_id = %d', Db::table( 'h5p_user_data' ), $content_id, $user_id, $unit_id, $cycle, $data_type, $sub );
	}

	public static function set( int $content_id, int $user_id, int $unit_id, int $cycle, string $data_type, int $sub, string $data, bool $preload, bool $invalidate ): bool {
		if ( strlen( $data ) > self::MAX_BYTES || '' === $data_type || strlen( $data_type ) > 127 ) {
			return false;
		}
		Db::query(

				'INSERT INTO %i (content_id, user_id, sub_content_id, data_type, unit_id, cycle, data, preload, invalidate, updated_at) VALUES (%d, %d, %d, %s, %d, %d, %s, %d, %d, %s) ON DUPLICATE KEY UPDATE data = VALUES(data), preload = VALUES(preload), invalidate = VALUES(invalidate), updated_at = VALUES(updated_at)',
				Db::table( 'h5p_user_data' ),
				$content_id,
				$user_id,
				$sub,
				$data_type,
				$unit_id,
				$cycle,
				$data,
				$preload ? 1 : 0,
				$invalidate ? 1 : 0,
				Transaction::now()

		);
		return true;
	}

	public static function delete( int $content_id, int $user_id, int $unit_id, int $cycle, string $data_type, int $sub = 0 ): void {
		Db::query( 'DELETE FROM %i WHERE content_id = %d AND user_id = %d AND unit_id = %d AND cycle = %d AND data_type = %s AND sub_content_id = %d', Db::table( 'h5p_user_data' ), $content_id, $user_id, $unit_id, $cycle, $data_type, $sub );
	}

	public static function preload( int $content_id, int $user_id, int $unit_id, int $cycle ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT sub_content_id, data_type, data FROM %i WHERE content_id = %d AND user_id = %d AND unit_id = %d AND cycle = %d AND preload = 1', Db::table( 'h5p_user_data' ), $content_id, $user_id, $unit_id, $cycle ) as $row ) {
			$out[ (int) $row['sub_content_id'] ][ (string) $row['data_type'] ] = (string) $row['data'];
		}
		if ( array() === $out && ( $unit_id > 0 || 1 !== $cycle ) ) {
			return self::preload( $content_id, $user_id, 0, 1 );
		}
		return $out;
	}

	public static function invalidate( int $content_id ): void {
		Db::query( 'DELETE FROM %i WHERE content_id = %d AND invalidate = 1', Db::table( 'h5p_user_data' ), $content_id );
	}
}
