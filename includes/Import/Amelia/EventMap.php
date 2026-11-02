<?php

namespace RoosterLMS\Import\Amelia;

use RoosterLMS\Import\Ledger;

defined( 'ABSPATH' ) || exit;

final class EventMap {

	public static function of( array $event_ids ): array {
		$keys = array_values( array_unique( array_map( 'strval', array_filter( array_map( 'intval', $event_ids ), static fn( int $id ): bool => $id > 0 ) ) ) );
		if ( array() === $keys ) {
			return array();
		}
		$out = array();
		foreach ( ( new Ledger( AmeliaSource::ID ) )->get_many( 'event', $keys ) as $key => $entry ) {
			if ( is_array( $entry->prev ) ) {
				$out[ (int) $key ] = $entry->prev;
			}
		}
		return $out;
	}

	public static function get( int $event_id ): ?array {
		return self::of( array( $event_id ) )[ $event_id ] ?? null;
	}
}
