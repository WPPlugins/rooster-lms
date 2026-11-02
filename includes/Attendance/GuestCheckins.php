<?php

namespace RoosterLMS\Attendance;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class GuestCheckins {

	public const TABLE = 'guest_checkins';

	public static function at( int $invitee_id, int $occurrence_id, bool $lock = false ): ?string {
		global $wpdb;
		$at = Db::value( SqlPart::of( ( $lock ? 'SELECT ' : 'SELECT /* outside-tx */ ' ) )->add( SqlPart::of( 'checked_in_at FROM %i WHERE invitee_id = %d AND occurrence_id = %d', Db::table( self::TABLE ), $invitee_id, $occurrence_id ) )->add( ( $lock ? ' FOR UPDATE' : '' ) ) );
		return null === $at ? null : (string) $at;
	}

	public static function add( int $invitee_id, int $occurrence_id, string $at, int $by ): bool {
		return 1 === Db::query( 'INSERT IGNORE INTO %i (invitee_id, occurrence_id, checked_in_at, checked_in_by) VALUES (%d, %d, %s, %d)', Db::table( self::TABLE ), $invitee_id, $occurrence_id, $at, max( 0, $by ) );
	}

	public static function for_date( int $occurrence_id, array $invitee_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $invitee_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT /* outside-tx */ invitee_id, checked_in_at FROM %i WHERE occurrence_id = %d', Db::table( self::TABLE ), $occurrence_id )->add( SqlPart::and_in( 'invitee_id', $ids ) ) ) as $row ) {
			$out[ (int) $row['invitee_id'] ] = (string) $row['checked_in_at'];
		}
		return $out;
	}

	public static function of_account( int $user_id, int $state ): array {
		return Db::rows( 'SELECT /* outside-tx */ g.occurrence_id, MIN(g.checked_in_at) AS checked_in_at, MIN(g.checked_in_by) AS checked_in_by, o.starts_at FROM %i g JOIN %i i ON i.id = g.invitee_id JOIN %i o ON o.id = g.occurrence_id WHERE i.user_id = %d AND o.state = %d GROUP BY g.occurrence_id, o.starts_at ORDER BY o.starts_at, g.occurrence_id', Db::table( self::TABLE ), Db::table( 'invitees' ), Db::table( 'live_occurrences' ), $user_id, $state );
	}

	public static function of_invitees( array $invitee_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $invitee_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT /* outside-tx */ g.invitee_id, g.occurrence_id, g.checked_in_at, o.starts_at FROM %i g LEFT JOIN %i o ON o.id = g.occurrence_id WHERE 1 = 1', Db::table( self::TABLE ), Db::table( 'live_occurrences' ) )->add( SqlPart::and_in( 'g.invitee_id', $ids ) )->add( ' ORDER BY g.invitee_id, g.checked_in_at' ) ) as $row ) {
			$out[ (int) $row['invitee_id'] ][] = array(
				'occurrence_id' => (int) $row['occurrence_id'],
				'checked_in_at' => (string) $row['checked_in_at'],
				'starts_at'     => (string) ( $row['starts_at'] ?? '' ),
			);
		}
		return $out;
	}

	public static function delete_where( SqlPart $where ): int {
		global $wpdb;
		return max( 0, Db::query( SqlPart::of( 'DELETE g FROM %i g JOIN %i i ON i.id = g.invitee_id WHERE ', Db::table( self::TABLE ), Db::table( 'invitees' ) )->add( $where ) ) );
	}

	public static function delete_for_session( int $session_id ): int {
		return max( 0, Db::query( 'DELETE g FROM %i g JOIN %i o ON o.id = g.occurrence_id WHERE o.session_id = %d', Db::table( self::TABLE ), Db::table( 'live_occurrences' ), $session_id ) );
	}
}
